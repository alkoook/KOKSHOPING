<?php

namespace App\Livewire\Admin;

use App\Enums\DocumentStatus;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FundOwnership;
use App\Enums\OpenItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TreasuryAccountType;
use App\Jobs\GenerateDailyBusinessSummary;
use App\Models\AccountingConfiguration;
use App\Models\DailyBusinessSummary;
use App\Models\Expense;
use App\Models\InventoryLevel;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\TreasuryAccount;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingReportService;
use App\Services\DailyBusinessSummaryService;
use App\Services\DailyExchangeRateService;
use App\Services\ReportCenterService;
use App\Services\TelegramService;
use App\Services\UserFacingMessage;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class Dashboard extends Component
{
    public string $dateFrom;

    public string $dateTo;

    public string $currency = 'USD';

    public string $summaryDate = '';

    public string $summaryPreview = '';

    public string $previewedDate = '';

    public function mount(): void
    {
        $this->dateFrom = now()->subDays(29)->toDateString();
        $this->dateTo = now()->toDateString();
        $this->summaryDate = now(config('app.business_timezone'))->toDateString();
    }

    public function previewEndOfDay(): void
    {
        abort_unless(auth()->user()?->can('reports.daily-summary.send'), 403);
        $this->validate(['summaryDate' => ['required', 'date_format:Y-m-d']]);
        try {
            $snapshot = app(DailyBusinessSummaryService::class)->snapshot($this->summaryDate);
            $this->summaryPreview = app(DailyBusinessSummaryService::class)->message($snapshot);
            $this->previewedDate = $this->summaryDate;
        } catch (DomainException $exception) {
            $this->addError('summaryDate', UserFacingMessage::fromException($exception));
        }
    }

    public function queueEndOfDay(bool $regenerate = false): void
    {
        $permission = $regenerate ? 'reports.daily-summary.regenerate' : 'reports.daily-summary.send';
        abort_unless(auth()->user()?->can($permission), 403);
        $this->validate(['summaryDate' => ['required', 'date_format:Y-m-d']]);
        if ($this->previewedDate !== $this->summaryDate || $this->summaryPreview === '') {
            $this->addError('summaryDate', 'يجب معاينة ملخص هذا التاريخ قبل التأكيد.');

            return;
        }
        if (! app(TelegramService::class)->enabledFor('administrative')) {
            $this->addError('summaryDate', 'فعّل Telegram وإشعارات الأحداث الإدارية أولاً.');

            return;
        }
        Cache::lock('daily-summary-submit:'.$this->summaryDate, 10)->block(3, function () use ($regenerate): void {
            $latest = DailyBusinessSummary::query()->whereDate('business_date', $this->summaryDate)->latest('revision')->first();
            if ($latest && ! $regenerate) {
                $this->addError('summaryDate', 'يوجد ملخص لهذا اليوم بالفعل. استخدم إعادة الإنشاء المصرح بها عند الحاجة.');

                return;
            }
            $summary = DB::transaction(function () use ($latest): DailyBusinessSummary {
                return DailyBusinessSummary::query()->create([
                    'business_date' => $this->summaryDate,
                    'revision' => ($latest?->revision ?? 0) + 1,
                    'requested_by' => auth()->id(),
                    'status' => 'queued',
                ]);
            });
            GenerateDailyBusinessSummary::dispatch($summary->id)->afterCommit();
            $this->dispatch('kok-toast', type: 'info', message: 'أُضيف ملخص نهاية اليوم إلى الطابور.');
            $this->summaryPreview = '';
            $this->previewedDate = '';
        });
    }

    public function render()
    {
        $validated = validator(
            ['date_from' => $this->dateFrom, 'date_to' => $this->dateTo, 'currency' => $this->currency],
            ['date_from' => ['required', 'date'], 'date_to' => ['required', 'date', 'after_or_equal:date_from'], 'currency' => ['required', 'string', 'size:3']],
        )->validate();

        $from = CarbonImmutable::parse($validated['date_from'])->startOfDay();
        $to = CarbonImmutable::parse($validated['date_to'])->endOfDay();
        $days = (int) $from->diffInDays($to) + 1;
        $previousTo = $from->subSecond();
        $previousFrom = $previousTo->subDays($days - 1)->startOfDay();
        $current = $this->periodSummary($from, $to, $validated['currency']);
        $previous = $this->periodSummary($previousFrom, $previousTo, $validated['currency']);

        $lowStock = InventoryLevel::query()
            ->with([
                'variant' => fn ($query) => $query->withTrashed()->select('id', 'product_id', 'sku', 'deleted_at'),
                'variant.product' => fn ($query) => $query->withTrashed()->select('id', 'name', 'deleted_at'),
                'warehouse:id,name',
            ])
            ->whereColumn('quantity', '<=', 'reorder_point')
            ->orderBy('quantity')
            ->limit(8)
            ->get();
        $recentOrders = Order::query()->with('customer')->latest('id')->limit(6)->get();
        $recentSales = SalesInvoice::query()->with('customer')->latest('id')->limit(6)->get();
        $topProducts = DB::table('sales_invoice_items as items')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'items.sales_invoice_id')
            ->where('invoices.status', DocumentStatus::Posted->value)
            ->where('invoices.currency', $validated['currency'])
            ->where('invoices.invoice_date', '>=', $from->toDateString())
            ->where('invoices.invoice_date', '<', $to->addDay()->toDateString())
            ->groupBy('items.product_name')
            ->selectRaw('items.product_name, SUM(items.quantity) as units, SUM(items.line_total) as revenue')
            ->orderByDesc('revenue')
            ->limit(6)
            ->get();

        $latestSummary = DailyBusinessSummary::query()->whereDate('business_date', $this->summaryDate)->latest('revision')->first();
        $summaryNeedsRecalculation = $latestSummary?->generated_at !== null
            && DB::table('journal_entries')->whereDate('entry_date', '<=', $this->summaryDate)
                ->where('posted_at', '>', $latestSummary->generated_at)->exists();

        $merchantOverview = null;
        if (auth()->user()?->can('reports.view')) {
            $availableBalances = TreasuryAccount::query()->where('fund_ownership', FundOwnership::Platform)
                ->where('is_active', true)->where('type', '!=', TreasuryAccountType::Courier)
                ->selectRaw('currency_code, SUM(balance) original, SUM(functional_balance) functional')
                ->groupBy('currency_code')->orderBy('currency_code')->get();
            $inactiveBalances = TreasuryAccount::query()->where('fund_ownership', FundOwnership::Platform)
                ->where('is_active', false)->where('type', '!=', TreasuryAccountType::Courier)
                ->where('balance', '!=', 0)
                ->selectRaw('currency_code, SUM(balance) original')
                ->groupBy('currency_code')->orderBy('currency_code')->get();
            $courierBalances = TreasuryAccount::query()->where('fund_ownership', FundOwnership::Platform)
                ->where('type', TreasuryAccountType::Courier)->where('balance', '!=', 0)
                ->selectRaw('currency_code, SUM(balance) original, SUM(functional_balance) functional')
                ->groupBy('currency_code')->orderBy('currency_code')->get();
            $debts = OpenItem::query()->whereIn('type', [OpenItemType::Receivable, OpenItemType::Payable])
                ->whereNotIn('status', ['draft', 'cancelled'])
                ->where('outstanding_amount', '>', 0)
                ->selectRaw('type, currency_code, SUM(outstanding_amount) original, SUM(outstanding_functional_amount) functional')
                ->groupBy('type', 'currency_code')->orderBy('currency_code')->get();
            $inventoryValues = InventoryLevel::query()->whereNotNull('valuation_currency_code')
                ->selectRaw('valuation_currency_code currency_code, SUM(valuation_value) total')
                ->groupBy('valuation_currency_code')->orderBy('valuation_currency_code')->get();
            $unvaluedInventoryCount = InventoryLevel::query()->where('quantity', '>', 0)->whereNull('valuation_currency_code')->count();
            $configuration = AccountingConfiguration::query()->where('singleton_key', 1)->first();
            $functionalCurrency = $configuration?->functional_currency_code;
            $income = null;
            $grossProfit = null;
            if ($functionalCurrency && $configuration?->activated_at) {
                $reports = app(AccountingReportService::class);
                $trial = $reports->trialBalance($from->toDateString(), $to->toDateString(), $functionalCurrency);
                $income = $trial['closing_debit'] === $trial['closing_credit'] ? $reports->incomeStatement($trial) : null;
                if ($income !== null) {
                    $mappings = collect(app(AccountingAccountMappingService::class)->overview())->keyBy('purpose');
                    $requiredGrossPurposes = [FinancialAccountPurpose::ProductSalesRevenue, FinancialAccountPurpose::SalesReturnsAndAllowances, FinancialAccountPurpose::CostOfGoodsSold];
                    if (collect($requiredGrossPurposes)->every(fn (FinancialAccountPurpose $purpose): bool => $mappings->get($purpose->value)['status'] === 'valid')) {
                        $grossProfit = collect(app(ReportCenterService::class)->profitLossRows($trial, $income))
                            ->firstWhere('item', 'الربح الإجمالي')['amount'] ?? null;
                    }
                }
            }
            $merchantOverview = compact('availableBalances', 'inactiveBalances', 'courierBalances', 'debts', 'inventoryValues', 'unvaluedInventoryCount', 'functionalCurrency', 'income', 'grossProfit') + [
                'pendingOrders' => Order::query()->whereIn('status', [OrderStatus::Pending, OrderStatus::Confirmed])->count(),
                'pendingCollections' => Order::query()->where('status', OrderStatus::Delivered)
                    ->where('payment_method', PaymentMethod::CashOnDelivery)->where('payment_status', '!=', PaymentStatus::Paid)->count(),
                'dailyRate' => app(DailyExchangeRateService::class)->effectiveFor($this->summaryDate),
            ];
        }

        return view('livewire.admin.dashboard', compact('current', 'previous', 'lowStock', 'recentOrders', 'recentSales', 'topProducts', 'latestSummary', 'summaryNeedsRecalculation', 'merchantOverview'))
            ->layout('layouts.app', ['title' => 'لوحة القيادة']);
    }

    /** @return array<string, string|int> */
    private function periodSummary(CarbonImmutable $from, CarbonImmutable $to, string $currency): array
    {
        $sales = SalesInvoice::query()
            ->where('status', DocumentStatus::Posted->value)
            ->where('currency', $currency)
            ->where('invoice_date', '>=', $from->toDateString())
            ->where('invoice_date', '<', $to->addDay()->toDateString())
            ->selectRaw('COALESCE(SUM(grand_total), 0) sales, COALESCE(SUM(profit_total), 0) profit, COUNT(*) documents')
            ->first();
        $purchases = PurchaseInvoice::query()->where('status', DocumentStatus::Posted->value)->where('currency', $currency)->where('invoice_date', '>=', $from->toDateString())->where('invoice_date', '<', $to->addDay()->toDateString())->sum('grand_total');
        $expenses = Expense::query()->where('status', DocumentStatus::Posted->value)->where('currency', $currency)->where('expense_date', '>=', $from->toDateString())->where('expense_date', '<', $to->addDay()->toDateString())->sum('amount');

        return [
            'sales' => (string) $sales->sales,
            'profit' => (string) $sales->profit,
            'purchases' => (string) $purchases,
            'expenses' => (string) $expenses,
            'documents' => (int) $sales->documents,
            'orders' => Order::query()->whereBetween('created_at', [$from, $to])->count(),
        ];
    }
}

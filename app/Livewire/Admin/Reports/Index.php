<?php

namespace App\Livewire\Admin\Reports;

use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Models\AccountingConfiguration;
use App\Models\AccountingControlAccount;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Services\AccountingReportService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $dateFrom = '';

    public string $dateTo = '';

    public string $currency = 'USD';

    public string $movementType = '';

    public string $accountId = '';

    public function mount(): void
    {
        $this->dateFrom = now()->startOfMonth()->toDateString();
        $this->dateTo = now()->toDateString();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['dateFrom', 'dateTo', 'currency', 'movementType'], true)) {
            $this->resetPage();
        }

        if (in_array($property, ['dateFrom', 'dateTo', 'currency', 'accountId'], true)) {
            $this->resetPage('ledgerPage');
        }
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('reports.view'), 403);

        $validated = validator(
            ['from' => $this->dateFrom, 'to' => $this->dateTo, 'currency' => $this->currency],
            ['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'currency' => ['required', 'string', 'size:3']],
        )->validate();
        $from = CarbonImmutable::parse($validated['from'])->startOfDay();
        $to = CarbonImmutable::parse($validated['to'])->endOfDay();
        $currency = strtoupper($validated['currency']);
        $configuredCurrency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
        $financialConfigured = $configuredCurrency !== null;
        $financialCurrency = $configuredCurrency ?? $currency;

        $sales = SalesInvoice::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('COALESCE(SUM(grand_total), 0) revenue, COALESCE(SUM(cost_total), 0) cost, COALESCE(SUM(profit_total), 0) gross_profit, COALESCE(SUM(paid_total), 0) collected, COALESCE(SUM(refunded_total), 0) refunded, COUNT(*) documents')->firstOrFail();
        $purchases = PurchaseInvoice::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('COALESCE(SUM(grand_total), 0) total, COALESCE(SUM(paid_total), 0) paid, COUNT(*) documents')->firstOrFail();
        $expenses = (string) Expense::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])->sum('amount');

        $dailySales = SalesInvoice::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('invoice_date')->selectRaw('invoice_date, SUM(grand_total) total, SUM(profit_total) profit, COUNT(*) documents')->orderBy('invoice_date')->limit(366)->get();
        $paymentSummary = Payment::query()->where('currency', $currency)->where('status', 'completed')->whereBetween('paid_at', [$from, $to])
            ->groupBy('direction', 'method')->selectRaw('direction, method, SUM(amount) total, COUNT(*) transactions')->orderBy('direction')->orderBy('method')->get();
        $salesPaymentTotals = Payment::query()->where('currency', $currency)->where('status', 'completed')
            ->where('payable_type', (new SalesInvoice)->getMorphClass())->whereBetween('paid_at', [$from, $to])
            ->groupBy('direction')->selectRaw('direction, SUM(amount) total')->pluck('total', 'direction');
        $topCustomers = DB::table('sales_invoices as invoices')->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)->whereBetween('invoices.invoice_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('invoices.customer_id', 'customers.name')->selectRaw("COALESCE(customers.name, 'Direct sale') customer_name, SUM(invoices.grand_total) total, COUNT(*) documents")->orderByDesc('total')->limit(10)->get();
        $topSuppliers = DB::table('purchase_invoices as invoices')->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
            ->where('invoices.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)->whereBetween('invoices.invoice_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('invoices.supplier_id', 'suppliers.name')->selectRaw('suppliers.name supplier_name, SUM(invoices.grand_total) total, COUNT(*) documents')->orderByDesc('total')->limit(10)->get();
        $stock = DB::table('inventory_levels as levels')->join('product_variants as variants', 'variants.id', '=', 'levels.product_variant_id')->join('products', 'products.id', '=', 'variants.product_id')
            ->selectRaw('COALESCE(SUM(levels.quantity), 0) units, SUM(CASE WHEN levels.quantity <= levels.reorder_point THEN 1 ELSE 0 END) low_levels')->first();
        $movements = StockMovement::query()->with([
            'variant' => fn ($query) => $query->withTrashed()->select('id', 'product_id', 'sku', 'deleted_at'),
            'variant.product' => fn ($query) => $query->withTrashed()->select('id', 'name', 'deleted_at'),
            'warehouse:id,name', 'creator:id,name',
        ])
            ->whereBetween('occurred_at', [$from, $to])->when($this->movementType !== '', fn ($query) => $query->where('type', $this->movementType))
            ->latest('occurred_at')->latest('id')->paginate(20);

        $accountingReports = app(AccountingReportService::class);
        $cashMovements = $accountingReports->cashMovements($from->toDateString(), $to->toDateString());
        $classifiedCashFlow = $accountingReports->classifiedCashFlow($from->toDateString(), $to->toDateString());
        $currentAging = $accountingReports->agingAsOf($to->toDateString());
        $trialBalance = $accountingReports->trialBalance($from->toDateString(), $to->toDateString(), $financialCurrency);
        $incomeStatement = $accountingReports->incomeStatement($trialBalance);
        $asOfTrialBalance = $accountingReports->trialBalance('1900-01-01', $to->toDateString(), $financialCurrency);
        $balanceSheet = $accountingReports->balanceSheet($to->toDateString(), $financialCurrency, $asOfTrialBalance);
        $inventoryAccountId = AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::InventoryAsset)->value('account_id');
        $inventoryRow = $inventoryAccountId === null ? null : $asOfTrialBalance['accounts']->firstWhere('account.id', (int) $inventoryAccountId);
        $inventoryBookValue = $inventoryAccountId === null ? null : bcsub($inventoryRow['closing_debit'] ?? '0.0000', $inventoryRow['closing_credit'] ?? '0.0000', 4);
        $ledger = $this->accountId !== '' && ctype_digit($this->accountId) && $trialBalance['accounts']->contains(fn (array $row): bool => $row['account']->id === (int) $this->accountId)
            ? $accountingReports->ledger((int) $this->accountId, $from->toDateString(), $to->toDateString(), $financialCurrency)
            : null;

        return view('livewire.admin.reports.index', compact('sales', 'purchases', 'expenses', 'dailySales', 'paymentSummary', 'salesPaymentTotals', 'topCustomers', 'topSuppliers', 'stock', 'movements', 'trialBalance', 'ledger', 'incomeStatement', 'balanceSheet', 'inventoryBookValue', 'financialCurrency', 'financialConfigured', 'cashMovements', 'classifiedCashFlow', 'currentAging'))
            ->layout('layouts.app', ['title' => 'التقارير']);
    }
}

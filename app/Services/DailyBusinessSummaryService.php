<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\FinancialAccountPurpose;
use App\Enums\OrderStatus;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\Courier;
use App\Models\CourierFinancialAdjustment;
use App\Models\CourierSettlement;
use App\Models\Customer;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryBatch;
use App\Models\Expense;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class DailyBusinessSummaryService
{
    public function __construct(
        private AccountingReportService $reports,
        private DailyExchangeRateService $rates,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(string $businessDate): array
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $businessDate);
        if ($date === false || $date->toDateString() !== $businessDate) {
            throw new DomainException('تاريخ الملخص غير صالح.');
        }
        $currency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
        if (! $currency) {
            throw new DomainException('يجب اعتماد العملة الوظيفية قبل إنشاء الملخص.');
        }

        $trial = $this->reports->trialBalance($businessDate, $businessDate, $currency);
        $income = $this->reports->incomeStatement($trial);
        $costAccount = AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::CostOfGoodsSold->value)->value('account_id');
        $cogs = '0.0000';
        $operatingExpenses = '0.0000';
        $shippingIncome = '0.0000';
        $operatingAccount = AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::OperatingExpenses->value)->value('account_id');
        $shippingAccount = AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::ShippingRevenue->value)->value('account_id');
        foreach ($trial['accounts'] as $row) {
            if ($row['account']->id === $costAccount) {
                $cogs = bcsub((string) $row['debit'], (string) $row['credit'], 4);
            } elseif ($row['account']->id === $operatingAccount) {
                $operatingExpenses = bcsub((string) $row['debit'], (string) $row['credit'], 4);
            } elseif ($row['account']->id === $shippingAccount) {
                $shippingIncome = bcsub((string) $row['credit'], (string) $row['debit'], 4);
            }
        }

        $rate = $this->rates->effectiveFor($businessDate);
        $startUtc = CarbonImmutable::parse($businessDate, config('app.business_timezone'))->startOfDay()->utc();
        $endUtc = $startUtc->addDay();
        $warnings = [];
        if (! $rate) {
            $warnings[] = 'لا يوجد سعر USD/SYP معتمد لهذا اليوم أو قبله.';
        }
        if (! $costAccount) {
            $warnings[] = 'حساب تكلفة البضاعة المباعة غير مربوط.';
        }
        if (bccomp($trial['closing_debit'], $trial['closing_credit'], 4) !== 0) {
            $warnings[] = 'ميزان المراجعة غير متوازن.';
        }

        return [
            'date' => $businessDate,
            'functional_currency' => $currency,
            'rate' => $rate ? ['value' => (string) $rate->rate, 'date' => $rate->effective_on->toDateString()] : null,
            'sales' => $this->moneyByCurrency(SalesInvoice::class, 'invoice_date', $businessDate),
            'purchases' => $this->moneyByCurrency(PurchaseInvoice::class, 'invoice_date', $businessDate),
            'sales_returns' => $this->returnTotals('sales_returns', 'sales_invoices', 'sales_invoice_id', $businessDate),
            'purchase_returns' => $this->returnTotals('purchase_returns', 'purchase_invoices', 'purchase_invoice_id', $businessDate),
            'discounts' => $this->moneyByCurrency(SalesInvoice::class, 'invoice_date', $businessDate, 'discount_total'),
            'promotional_discounts' => $this->promotionalDiscounts($businessDate),
            'shipping' => $this->moneyByCurrency(SalesInvoice::class, 'invoice_date', $businessDate, 'shipping_total'),
            'expenses' => $this->moneyByCurrency(Expense::class, 'expense_date', $businessDate, 'amount'),
            'revenue' => $income['revenue'],
            'cogs' => $cogs,
            'gross_profit' => bcsub($income['revenue'], $cogs, 4),
            'operating_expenses' => $operatingExpenses,
            'shipping_income' => $shippingIncome,
            'net_profit' => $income['net_income'],
            'payments' => SettlementPayment::query()->whereIn('status', ['posted', 'partially_applied', 'applied', 'refunded'])->whereDate('paid_on', $businessDate)
                ->selectRaw('direction, party_type, currency_code, SUM(normalized_amount) amount, SUM(functional_amount) functional_amount')
                ->groupBy('direction', 'party_type', 'currency_code')->get()->toArray(),
            'cash_flow' => $this->reports->cashMovements($businessDate, $businessDate),
            'aging' => $this->reports->agingAsOf($businessDate),
            'treasury' => TreasuryAccount::query()->where('fund_ownership', 'platform')->get(['id', 'name', 'type', 'currency_code'])
                ->map(function (TreasuryAccount $account) use ($businessDate): array {
                    $movements = TreasuryMovement::query()->where('treasury_account_id', $account->id)->where('status', 'posted');

                    return [
                        'name' => $account->name, 'type' => $account->type->value, 'currency' => $account->currency_code,
                        'opening' => (string) ((clone $movements)->whereDate('occurred_on', '<', $businessDate)->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN normalized_amount ELSE -normalized_amount END), 0) balance")->value('balance')),
                        'closing' => (string) ((clone $movements)->whereDate('occurred_on', '<=', $businessDate)->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN normalized_amount ELSE -normalized_amount END), 0) balance")->value('balance')),
                    ];
                })->all(),
            'orders' => Order::query()->where('created_at', '>=', $startUtc)->where('created_at', '<', $endUtc)->selectRaw('status, COUNT(*) total')->groupBy('status')->pluck('total', 'status')->all(),
            'delivery' => [
                'active_couriers' => Courier::query()->where('is_active', true)->count(),
                'batches_dispatched' => DeliveryBatch::query()->where('dispatched_at', '>=', $startUtc)->where('dispatched_at', '<', $endUtc)->count(),
                'delivered' => DeliveryAssignment::query()->where('outcome', 'delivered')->whereNotNull('confirmed_by')->where('confirmed_at', '>=', $startUtc)->where('confirmed_at', '<', $endUtc)->count(),
                'failed' => DeliveryAssignment::query()->whereIn('outcome', ['customer_unavailable', 'customer_refused', 'incorrect_address', 'returned_to_store', 'other'])->whereNotNull('confirmed_by')->where('confirmed_at', '>=', $startUtc)->where('confirmed_at', '<', $endUtc)->count(),
                'pending_review' => DeliveryAssignment::query()->where('status', 'reported')->count(),
                'awaiting_receipt' => DeliveryAssignment::query()->where('status', 'failed')->count(),
                'quarantined' => DeliveryAssignment::query()->where('status', 'quarantined')->count(),
                'received_today' => DeliveryAssignment::query()->where('status', 'received')->where('parcel_received_at', '>=', $startUtc)->where('parcel_received_at', '<', $endUtc)->count(),
                'overdue' => DeliveryAssignment::query()->where('status', 'dispatched')->where('dispatched_at', '<', now()->subDay())->count(),
                'discrepancies_open' => CourierFinancialAdjustment::query()->whereIn('kind', ['shortage', 'overcollection'])->whereIn('status', ['pending', 'reviewed_unresolved'])->count(),
                'fees_today' => CourierFinancialAdjustment::query()->where('kind', 'fee')->where('status', 'approved')->where('reviewed_at', '>=', $startUtc)->where('reviewed_at', '<', $endUtc)
                    ->selectRaw('currency_code, SUM(normalized_amount) amount')->groupBy('currency_code')->pluck('amount', 'currency_code')->all(),
                'custody' => DB::table('courier_treasury_accounts as links')->join('treasury_accounts as accounts', 'accounts.id', '=', 'links.treasury_account_id')
                    ->selectRaw('accounts.currency_code, SUM(accounts.balance) amount')->groupBy('accounts.currency_code')->pluck('amount', 'currency_code')->all(),
                'settled_today' => CourierSettlement::query()->where('created_at', '>=', $startUtc)->where('created_at', '<', $endUtc)
                    ->selectRaw('currency_code, SUM(normalized_amount) amount')->groupBy('currency_code')->pluck('amount', 'currency_code')->all(),
            ],
            'order_transitions' => OrderStatusHistory::query()->where('created_at', '>=', $startUtc)->where('created_at', '<', $endUtc)
                ->selectRaw('to_status, COUNT(*) total')->groupBy('to_status')->pluck('total', 'to_status')->all(),
            'stock_movements' => DB::table('stock_movements')->where('occurred_at', '>=', $startUtc)->where('occurred_at', '<', $endUtc)->count(),
            'low_stock' => InventoryLevel::query()->whereColumn('quantity', '<=', 'reorder_point')->count(),
            'out_of_stock' => InventoryLevel::query()->where('quantity', '<=', 0)->count(),
            'top_products' => DB::table('sales_invoice_items as items')->join('sales_invoices as invoices', 'invoices.id', '=', 'items.sales_invoice_id')
                ->where('invoices.status', DocumentStatus::Posted->value)->whereDate('invoices.invoice_date', $businessDate)
                ->selectRaw('items.product_name, SUM(items.quantity) quantity')->groupBy('items.product_name')->orderByDesc('quantity')->limit(5)->get()->toArray(),
            'warnings' => $warnings,
        ];
    }

    /** @return array<string, array{count:int, amount:string}> */
    private function moneyByCurrency(string $model, string $dateColumn, string $date, string $amount = 'grand_total'): array
    {
        return $model::query()->where('status', DocumentStatus::Posted->value)->whereDate($dateColumn, $date)
            ->selectRaw("currency, COUNT(*) documents, SUM(CASE WHEN currency = 'SYP' AND syp_denomination = 'old' THEN ".$amount.' / '.CurrencyConversionService::SYP_OLD_TO_NEW_RATIO.' ELSE '.$amount.' END) amount')->groupBy('currency')->get()
            ->mapWithKeys(fn ($row): array => [$row->currency => ['count' => (int) $row->documents, 'amount' => (string) $row->amount]])->all();
    }

    /** @return array<string, array{count:int, amount:string}> */
    private function returnTotals(string $returns, string $invoices, string $invoiceKey, string $date): array
    {
        return DB::table($returns.' as returns')->join($invoices.' as invoices', 'invoices.id', '=', 'returns.'.$invoiceKey)
            ->where('returns.status', DocumentStatus::Posted->value)->whereDate('returns.return_date', $date)
            ->selectRaw("invoices.currency, COUNT(*) documents, SUM(CASE WHEN invoices.currency = 'SYP' AND invoices.syp_denomination = 'old' THEN returns.total / ".CurrencyConversionService::SYP_OLD_TO_NEW_RATIO.' ELSE returns.total END) amount')->groupBy('invoices.currency')->get()
            ->mapWithKeys(fn ($row): array => [$row->currency => ['count' => (int) $row->documents, 'amount' => (string) $row->amount]])->all();
    }

    /** @return array<string, array{count:int, amount:string}> */
    private function promotionalDiscounts(string $date): array
    {
        return DB::table('sales_invoice_items as items')->join('sales_invoices as invoices', 'invoices.id', '=', 'items.sales_invoice_id')
            ->where('invoices.status', DocumentStatus::Posted->value)->whereDate('invoices.invoice_date', $date)
            ->whereNotNull('items.promotion_id')
            ->selectRaw("invoices.currency, COUNT(DISTINCT invoices.id) documents, SUM(CASE WHEN invoices.currency = 'SYP' AND invoices.syp_denomination = 'old' THEN items.discount_total / ".CurrencyConversionService::SYP_OLD_TO_NEW_RATIO.' ELSE items.discount_total END) amount')
            ->groupBy('invoices.currency')->get()
            ->mapWithKeys(fn ($row): array => [$row->currency => ['count' => (int) $row->documents, 'amount' => (string) $row->amount]])->all();
    }

    /** @param array<string, mixed> $data */
    public function message(array $data): string
    {
        $format = static fn (array $totals): string => $totals === [] ? 'لا يوجد' : collect($totals)
            ->map(fn (array $row, string $currency): string => $row['amount'].' '.$currency.' ('.$row['count'].')')->implode('، ');
        $lines = [
            '✦ كوكيلو | نهاية اليوم '.$data['date'],
            'سعر USD/SYP: '.($data['rate'] ? $data['rate']['value'].' — تاريخ المصدر '.$data['rate']['date'] : 'غير متاح'),
            'المبيعات: '.$format($data['sales']),
            'المشتريات: '.$format($data['purchases']),
            'مرتجعات المبيعات: '.$format($data['sales_returns']),
            'مرتجعات المشتريات: '.$format($data['purchase_returns']),
            'خصومات البيع: '.$format($data['discounts']),
            'منها خصومات العروض: '.$format($data['promotional_discounts']),
            'رسوم شحن العملاء: '.$format($data['shipping']),
            'المصروفات: '.$format($data['expenses']),
            'الإيراد الدفتري: '.$data['revenue'].' '.$data['functional_currency'],
            'تكلفة البضاعة: '.$data['cogs'].' '.$data['functional_currency'],
            'الربح الإجمالي: '.$data['gross_profit'].' '.$data['functional_currency'],
            'المصروفات التشغيلية: '.$data['operating_expenses'].' '.$data['functional_currency'],
            'إيراد الشحن الدفتري: '.$data['shipping_income'].' '.$data['functional_currency'],
            'صافي النتيجة: '.$data['net_profit'].' '.$data['functional_currency'],
            'الطلبات الجديدة: '.array_sum($data['orders']).' (بحالتها الحالية)',
            'التوصيل: مندوبون نشطون '.$data['delivery']['active_couriers'].'، دفعات خرجت '.$data['delivery']['batches_dispatched'].'، سُلّمت '.$data['delivery']['delivered'].'، فشلت '.$data['delivery']['failed'].'، تنتظر الاعتماد '.$data['delivery']['pending_review'],
            'الطرود: تنتظر الاستلام '.$data['delivery']['awaiting_receipt'].'، معزولة '.$data['delivery']['quarantined'].'، استُلمت اليوم '.$data['delivery']['received_today'].'، تكليفات متأخرة '.$data['delivery']['overdue'],
            'فروقات التحصيل المفتوحة للمراجعة: '.$data['delivery']['discrepancies_open'].' (دون شطب تلقائي)',
            'حركة المخزون: '.$data['stock_movements'].'، منخفض: '.$data['low_stock'].'، نفد: '.$data['out_of_stock'],
        ];
        foreach ($data['order_transitions'] as $status => $count) {
            $lines[] = 'انتقال إلى '.(OrderStatus::tryFrom($status)?->label() ?? 'غير معروفة').': '.$count;
        }
        foreach ($data['delivery']['custody'] as $currency => $amount) {
            $lines[] = 'عهدة مندوبين غير مسواة: '.$amount.' '.$currency;
        }
        foreach ($data['delivery']['settled_today'] as $currency => $amount) {
            $lines[] = 'تسويات عهدة اليوم: '.$amount.' '.$currency;
        }
        foreach ($data['delivery']['fees_today'] as $currency => $amount) {
            $lines[] = 'أجور مندوبين معتمدة اليوم: '.$amount.' '.$currency;
        }
        foreach ($data['payments'] as $payment) {
            $party = match ($payment['party_type']) {
                Customer::class => 'عملاء',
                Supplier::class => 'موردين',
                default => 'أطراف أخرى',
            };
            $lines[] = ($payment['direction'] === 'receipt' ? 'مقبوضات ' : 'مدفوعات ').$party.': '.$payment['amount'].' '.$payment['currency_code'].' = '.$payment['functional_amount'].' '.$data['functional_currency'];
        }
        foreach ($data['treasury'] as $account) {
            $lines[] = 'خزينة '.$account['name'].': '.$account['opening'].' ← '.$account['closing'].' '.$account['currency'];
        }
        foreach ($data['cash_flow'] as $currency => $flow) {
            $lines[] = 'نقد '.$currency.': وارد '.$flow['receipts'].' / صادر '.$flow['disbursements'];
        }
        foreach ($data['aging'] as $row) {
            $lines[] = 'ذمم '.($row['type'] === 'receivable' ? 'مدينة (عملاء وشركات توصيل)' : 'موردين').' '.$row['currency'].': '.$row['total'];
        }
        foreach ($data['top_products'] as $product) {
            $lines[] = 'الأكثر مبيعاً: '.$product->product_name.' — '.$product->quantity;
        }
        foreach ($data['warnings'] as $warning) {
            $lines[] = 'تنبيه: '.$warning;
        }

        return implode("\n", $lines);
    }
}

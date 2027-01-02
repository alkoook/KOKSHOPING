<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\FinancialAccountPurpose;
use App\Enums\PaymentMethod;
use App\Models\AccountingConfiguration;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReportCenterService
{
    private const METRIC_FIELDS = [
        'sales' => ['grand_total' => 'إجمالي الفواتير', 'discount_total' => 'خصومات', 'shipping_total' => 'إيراد شحن', 'paid_total' => 'مدفوع حتى نهاية الفترة'],
        'purchases' => ['grand_total' => 'إجمالي المشتريات', 'discount_total' => 'خصومات', 'shipping_total' => 'شحن', 'paid_total' => 'مدفوع حتى نهاية الفترة'],
        'product-profitability' => ['line_total' => 'إيراد البنود', 'returned_total' => 'مرتجعات', 'line_cost' => 'تكلفة تاريخية', 'gross_profit' => 'ربح إجمالي'],
        'expenses' => ['amount' => 'مصروفات مسجلة'],
        'inventory-valuation' => ['quantity' => 'وحدات مملوكة', 'reserved_quantity' => 'وحدات محجوزة', 'valuation_value' => 'قيمة المخزون'],
        'inventory-movements' => ['quantity_change' => 'صافي تغير الكمية'],
        'inventory-performance' => ['quantity' => 'وحدات حالية', 'reserved_quantity' => 'وحدات محجوزة'],
        'orders' => ['grand_total' => 'قيمة طلبات تشغيلية'],
        'customers' => ['purchases' => 'قيمة فواتير', 'paid' => 'مدفوع حتى الآن'],
        'suppliers' => ['purchases' => 'قيمة مشتريات', 'paid' => 'مدفوع حتى الآن'],
        'couriers' => ['orders' => 'تكليفات', 'delivered' => 'تسليمات', 'failed' => 'محاولات فاشلة', 'confirmed_collection' => 'تحصيل مؤكد', 'settled_total' => 'عهدة مسوّاة', 'approved_fees' => 'أجور معتمدة', 'outstanding_custody' => 'عهدة متبقية'],
        'returns' => ['quantity' => 'وحدات مرتجعة', 'total' => 'قيمة المرتجعات', 'settled_total' => 'مبالغ مستردة أو معادة', 'outstanding_total' => 'مبالغ مستحقة', 'historical_cost' => 'تكلفة وظيفية تاريخية'],
        'payments' => ['receipt_amount' => 'مقبوضات مكتملة', 'disbursement_amount' => 'مدفوعات مكتملة', 'failed_count' => 'عمليات فاشلة'],
        'promotions' => ['usage_count' => 'إجمالي استخدامات مسجلة'],
    ];

    public const CATALOG = [
        'sales' => ['المبيعات', 'المبيعات والطلبات'],
        'purchases' => ['المشتريات', 'المشتريات والموردون'],
        'profit-loss' => ['الأرباح والخسائر', 'المالية والمحاسبة'],
        'product-profitability' => ['ربحية المنتجات', 'المبيعات والطلبات'],
        'expenses' => ['المصروفات', 'المالية والمحاسبة'],
        'inventory-valuation' => ['تقييم المخزون', 'المخزون'],
        'inventory-movements' => ['حركة المخزون', 'المخزون'],
        'inventory-performance' => ['أداء المخزون', 'المخزون'],
        'orders' => ['تحليل الطلبات', 'المبيعات والطلبات'],
        'customers' => ['تحليل العملاء', 'العملاء والذمم'],
        'suppliers' => ['تحليل الموردين', 'المشتريات والموردون'],
        'receivables' => ['ذمم العملاء', 'العملاء والذمم'],
        'payables' => ['ذمم الموردين', 'المشتريات والموردون'],
        'treasury' => ['الخزائن والتدفقات النقدية', 'المالية والمحاسبة'],
        'payments' => ['المدفوعات والتحصيل', 'التوصيل والتحصيل'],
        'couriers' => ['أداء المندوبين والتوصيل', 'التوصيل والتحصيل'],
        'returns' => ['المرتجعات والاسترداد والتالف', 'المبيعات والطلبات'],
        'promotions' => ['العروض والخصومات', 'العروض والأداء'],
        'exchange-rates' => ['العملات وأسعار الصرف', 'المالية والمحاسبة'],
        'financial-position' => ['المركز المالي والرقابة المحاسبية', 'المالية والمحاسبة'],
    ];

    public function __construct(private AccountingReportService $accounting) {}

    /** @return array{title:string,group:string,columns:array<string,string>,rows:LengthAwarePaginator,basis:string,warning:?string,summary:array<string,string>} */
    public function report(string $slug, string $from, string $to, string $currency, string $search = '', array $filters = []): array
    {
        abort_unless(isset(self::CATALOG[$slug]), 404);
        [$title, $group] = self::CATALOG[$slug];
        if (in_array($slug, ['inventory-valuation', 'inventory-performance'], true)
            && $to < CarbonImmutable::today(config('app.business_timezone'))->toDateString()) {
            return compact('title', 'group') + [
                'columns' => [], 'rows' => $this->paginate(collect()), 'basis' => 'لقطة المخزون الحالية لا تمثل تاريخاً سابقاً',
                'warning' => 'لا توجد لقطة تقييم تاريخية مكتملة لكل الأصناف في هذا المسار؛ لا يُعرض الرصيد الحالي على أنه رصيد تاريخي.',
                'summary' => [], 'comparison' => [],
            ];
        }
        $configured = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
        if ($slug === 'product-profitability') {
            [$previousFrom, $previousTo] = $this->previousPeriod($from, $to);
            $warning = $this->productProfitabilityWarning($from, $to, $currency)
                ?? $this->productProfitabilityWarning($previousFrom, $previousTo, $currency);
            if ($warning !== null) {
                return compact('title', 'group', 'warning') + [
                    'columns' => [], 'rows' => $this->paginate(collect()), 'basis' => 'ربحية المنتجات غير متاحة حتى اكتمال المطابقة',
                    'summary' => [], 'comparison' => [],
                ];
            }
        }
        if (in_array($slug, ['profit-loss', 'receivables', 'payables', 'treasury', 'financial-position'], true)) {
            if ($configured === null) {
                return compact('title', 'group') + [
                    'columns' => [], 'rows' => $this->paginate(collect()), 'basis' => 'العملة الوظيفية غير مهيأة',
                    'warning' => 'لم تُعتمد العملة الوظيفية؛ لا يمكن إصدار تقرير مالي موثوق.', 'summary' => [], 'comparison' => [],
                ];
            }
            [$columns, $rows, $warning] = $this->financial($slug, $from, $to, $configured);

            $comparison = [];
            if ($slug === 'profit-loss') {
                [$previousFrom, $previousTo] = $this->previousPeriod($from, $to);
                $comparison = $this->financialSummary($slug, $this->financial($slug, $previousFrom, $previousTo, $configured)[1]);
            }

            return compact('title', 'group', 'columns', 'warning', 'comparison') + [
                'rows' => $this->paginate(collect($rows)), 'basis' => $configured.' · قيود مرحّلة',
                'summary' => $this->financialSummary($slug, $rows),
            ];
        }

        [$columns, $query, $basis] = $this->operational($slug, $from, $to, $currency, $search, $filters);

        $comparison = $this->operationalComparison($slug, $from, $to, $currency, $search, $filters);

        return compact('title', 'group', 'columns', 'basis', 'comparison') + [
            'rows' => $query->paginate(25), 'warning' => null,
            'summary' => $this->operationalSummary($slug, $query),
        ];
    }

    /** @return array{title:string,columns:array<string,string>,rows:iterable,basis:string,warning:?string} */
    public function exportSource(string $slug, string $from, string $to, string $currency, string $search = '', array $filters = []): array
    {
        abort_unless(isset(self::CATALOG[$slug]), 404);
        $title = self::CATALOG[$slug][0];
        if (in_array($slug, ['inventory-valuation', 'inventory-performance'], true)
            && $to < CarbonImmutable::today(config('app.business_timezone'))->toDateString()) {
            throw new DomainException('لا يمكن تصدير لقطة المخزون الحالية كتقرير تاريخي؛ اختر تاريخ اليوم أو استخدم حركة المخزون.');
        }
        if (in_array($slug, ['profit-loss', 'receivables', 'payables', 'treasury', 'financial-position'], true)) {
            $functional = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
            if ($functional === null) {
                throw new DomainException('العملة الوظيفية غير مهيأة؛ لا يمكن تصدير تقرير مالي.');
            }
            [$columns, $rows, $warning] = $this->financial($slug, $from, $to, $functional);

            $comparison = [];
            if ($slug === 'profit-loss') {
                [$previousFrom, $previousTo] = $this->previousPeriod($from, $to);
                $comparison = $this->financialSummary($slug, $this->financial($slug, $previousFrom, $previousTo, $functional)[1]);
            }

            return compact('title', 'columns', 'rows', 'warning', 'comparison') + [
                'basis' => $functional.' · قيود مرحّلة', 'summary' => $this->financialSummary($slug, $rows),
            ];
        }
        [$columns, $query, $basis] = $this->operational($slug, $from, $to, $currency, $search, $filters);

        $comparison = $this->operationalComparison($slug, $from, $to, $currency, $search, $filters);

        return compact('title', 'columns', 'basis', 'comparison') + [
            'rows' => $query->cursor(), 'warning' => null,
            'summary' => $this->operationalSummary($slug, $query),
        ];
    }

    /** @return array{array<string,string>,list<array<string,string>>,?string} */
    private function financial(string $slug, string $from, string $to, string $functional): array
    {
        if ($slug === 'profit-loss') {
            $trial = $this->accounting->trialBalance($from, $to, $functional);
            $income = $this->accounting->incomeStatement($trial);

            return [['item' => 'البند', 'amount' => 'القيمة'], $this->profitLossRows($trial, $income),
                $trial['closing_debit'] === $trial['closing_credit'] ? null : 'ميزان المراجعة غير متوازن؛ راجع القيود.'];
        }
        if ($slug === 'financial-position') {
            $trial = $this->accounting->trialBalance('1900-01-01', $to, $functional);
            $balance = $this->accounting->balanceSheet($to, $functional, $trial);
            $labels = ['assets' => 'الأصول', 'liabilities' => 'الخصوم', 'equity' => 'حقوق الملكية', 'retained_earnings' => 'النتيجة غير المقفلة', 'liabilities_and_equity' => 'الخصوم وحقوق الملكية', 'difference' => 'فرق التوازن'];
            $rows = [];
            foreach ($labels as $key => $label) {
                $rows[] = ['item' => $label, 'amount' => $balance[$key]];
            }

            return [['item' => 'البند', 'amount' => 'القيمة'], $rows, bccomp($balance['difference'], '0', 4) === 0 ? null : 'المركز المالي غير متوازن؛ لا تعتمد التقرير قبل المطابقة.'];
        }
        if (in_array($slug, ['receivables', 'payables'], true)) {
            $type = $slug === 'receivables' ? 'receivable' : 'payable';
            $rows = [];
            foreach ($this->accounting->agingAsOf($to) as $row) {
                if ($row['type'] === $type) {
                    $rows[] = $row;
                }
            }

            return [['currency' => 'العملة', 'not_due' => 'غير مستحق', 'days_1_30' => '1–30 يوماً', 'days_31_60' => '31–60 يوماً', 'days_61_90' => '61–90 يوماً', 'days_over_90' => 'أكثر من 90 يوماً', 'total' => 'الإجمالي'], $rows, null];
        }
        $rows = [];
        foreach ($this->accounting->classifiedCashFlow($from, $to) as $type => $amounts) {
            $rows[] = ['activity' => match ($type) {
                'operating' => 'تشغيلي', 'investing' => 'استثماري', 'financing' => 'تمويلي', default => 'غير مصنف'
            }, ...$amounts];
        }

        return [['activity' => 'النشاط', 'receipts' => 'المقبوضات', 'disbursements' => 'المدفوعات', 'net' => 'الصافي'], $rows, $rows[3]['net'] === '0.0000' ? null : 'توجد تدفقات غير مصنفة؛ لا تنسبها إلى نشاط دون مراجعة.'];
    }

    /** @return array{array<string,string>,Builder,string} */
    private function operational(string $slug, string $from, string $to, string $currency, string $search, array $filters = []): array
    {
        $posted = DocumentStatus::Posted->value;
        $startUtc = CarbonImmutable::parse($from, config('app.business_timezone'))->startOfDay()->utc()->toDateTimeString();
        $endUtc = CarbonImmutable::parse($to, config('app.business_timezone'))->addDay()->startOfDay()->utc()->toDateTimeString();
        $exclusiveDateEnd = CarbonImmutable::parse($to)->addDay()->toDateString();

        $report = match ($slug) {
            'sales' => [
                ['invoice_number' => 'الفاتورة', 'invoice_date' => 'التاريخ', 'subtotal' => 'قبل الخصم', 'discount_total' => 'الخصم', 'shipping_total' => 'الشحن', 'tax_total' => 'الضريبة', 'grand_total' => 'الإجمالي', 'paid_total' => 'مدفوع حتى نهاية الفترة'],
                DB::table('sales_invoices')->leftJoinSub($this->paidAsOf((new SalesInvoice)->getMorphClass(), 'receipt', $to), 'paid', 'paid.payable_id', '=', 'sales_invoices.id')
                    ->where('sales_invoices.status', $posted)->where('sales_invoices.currency', $currency)->where('sales_invoices.invoice_date', '>=', $from)->where('sales_invoices.invoice_date', '<', $exclusiveDateEnd)->when($search, fn ($q) => $q->where('sales_invoices.invoice_number', 'like', '%'.$search.'%'))
                    ->select('sales_invoices.id as record_id', 'sales_invoices.invoice_number', 'sales_invoices.invoice_date')
                    ->selectRaw($this->normalizedInvoiceColumns('sales_invoices', ['subtotal', 'discount_total', 'shipping_total', 'tax_total', 'grand_total']))
                    ->selectRaw('COALESCE(paid.paid_total, 0) paid_total')->orderByDesc('sales_invoices.invoice_date'),
                $currency.' · فواتير مرحّلة؛ المدفوع حتى نهاية الفترة، والمرتجعات في تقرير مستقل',
            ],
            'purchases' => [
                ['invoice_number' => 'الفاتورة', 'supplier_name' => 'المورد', 'invoice_date' => 'التاريخ', 'subtotal' => 'القيمة', 'discount_total' => 'الخصم', 'shipping_total' => 'الشحن', 'grand_total' => 'الإجمالي', 'paid_total' => 'مدفوع حتى نهاية الفترة'],
                DB::table('purchase_invoices as invoices')->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
                    ->leftJoinSub($this->paidAsOf((new PurchaseInvoice)->getMorphClass(), 'disbursement', $to), 'paid', 'paid.payable_id', '=', 'invoices.id')
                    ->where('invoices.status', $posted)->where('invoices.currency', $currency)->where('invoices.invoice_date', '>=', $from)->where('invoices.invoice_date', '<', $exclusiveDateEnd)->when($search, fn ($q) => $q->where('invoices.invoice_number', 'like', '%'.$search.'%'))
                    ->select('invoices.id as record_id', 'invoices.invoice_number', 'suppliers.name as supplier_name', 'invoices.invoice_date')
                    ->selectRaw($this->normalizedInvoiceColumns('invoices', ['subtotal', 'discount_total', 'shipping_total', 'grand_total']))
                    ->selectRaw('COALESCE(paid.paid_total, 0) paid_total')->orderByDesc('invoices.invoice_date'),
                $currency.' · فواتير شراء مرحّلة',
            ],
            'product-profitability' => $this->productProfitability($from, $to, $currency, $search),
            'expenses' => [
                ['expense_number' => 'المستند', 'expense_date' => 'التاريخ', 'category_name' => 'التصنيف', 'description' => 'البيان', 'payment_method' => 'طريقة الدفع', 'amount' => 'المبلغ'],
                DB::table('expenses')->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')->where('expenses.status', $posted)->where('expenses.currency', $currency)->where('expenses.expense_date', '>=', $from)->where('expenses.expense_date', '<', $exclusiveDateEnd)->when($search, fn ($q) => $q->where('expenses.description', 'like', '%'.$search.'%'))
                    ->select('expenses.expense_number', 'expenses.expense_date', 'expense_categories.name as category_name', 'expenses.description', 'expenses.payment_method', 'expenses.amount')->orderByDesc('expenses.expense_date'),
                $currency.' · مصروفات مرحّلة',
            ],
            'inventory-valuation' => [
                ['product_name' => 'المنتج', 'sku' => 'الرمز', 'warehouse_name' => 'المستودع', 'quantity' => 'الكمية المملوكة', 'reserved_quantity' => 'المحجوز', 'valuation_quantity' => 'الكمية المقوّمة', 'valuation_value' => 'القيمة الوظيفية'],
                DB::table('inventory_levels as levels')->join('product_variants as variants', 'variants.id', '=', 'levels.product_variant_id')->join('products', 'products.id', '=', 'variants.product_id')->join('warehouses', 'warehouses.id', '=', 'levels.warehouse_id')
                    ->when($search, fn ($q) => $q->where('products.name', 'like', '%'.$search.'%'))
                    ->select('products.name as product_name', 'variants.sku', 'warehouses.name as warehouse_name', 'levels.quantity', 'levels.reserved_quantity', 'levels.valuation_quantity', 'levels.valuation_value')->orderBy('products.name'),
                'القيمة الوظيفية المسجلة؛ إتاحة المورد ليست مخزوناً مملوكاً',
            ],
            'inventory-movements' => [
                ['occurred_at' => 'الوقت', 'sku' => 'الصنف', 'warehouse_name' => 'المستودع', 'type' => 'النوع', 'quantity_before' => 'قبل', 'quantity_change' => 'التغير', 'quantity_after' => 'بعد'],
                DB::table('stock_movements as movements')->leftJoin('product_variants as variants', 'variants.id', '=', 'movements.product_variant_id')->leftJoin('warehouses', 'warehouses.id', '=', 'movements.warehouse_id')->where('movements.occurred_at', '>=', $startUtc)->where('movements.occurred_at', '<', $endUtc)
                    ->when($search, fn ($q) => $q->where('variants.sku', 'like', '%'.$search.'%'))
                    ->select('movements.occurred_at', 'variants.sku', 'warehouses.name as warehouse_name', 'movements.type', 'movements.quantity_before', 'movements.quantity_change', 'movements.quantity_after')->orderByDesc('movements.occurred_at'),
                'حركة كمية تاريخية، لا قيمة مالية',
            ],
            'inventory-performance' => [
                ['product_name' => 'المنتج', 'sku' => 'الرمز', 'warehouse_name' => 'المستودع', 'quantity' => 'المخزون', 'reserved_quantity' => 'المحجوز', 'reorder_point' => 'حد إعادة الطلب'],
                DB::table('inventory_levels as levels')->join('product_variants as variants', 'variants.id', '=', 'levels.product_variant_id')->join('products', 'products.id', '=', 'variants.product_id')->join('warehouses', 'warehouses.id', '=', 'levels.warehouse_id')
                    ->when($search, fn ($q) => $q->where('products.name', 'like', '%'.$search.'%'))
                    ->select('products.name as product_name', 'variants.sku', 'warehouses.name as warehouse_name', 'levels.quantity', 'levels.reserved_quantity', 'levels.reorder_point')->orderBy('levels.quantity'),
                'مستويات المخزون الحالية؛ الدوران والغطاء يحتاجان فترة مبيعات مكتملة',
            ],
            'orders' => [
                ['order_number' => 'الطلب', 'created_at' => 'التاريخ', 'status' => 'المرحلة', 'payment_status' => 'الدفع', 'currency' => 'العملة', 'grand_total' => 'قيمة الطلب'],
                DB::table('orders')->where('currency', $currency)->where('created_at', '>=', $startUtc)->where('created_at', '<', $endUtc)->when($search, fn ($q) => $q->where('order_number', 'like', '%'.$search.'%'))
                    ->select('id as record_id', 'order_number', 'created_at', 'status', 'payment_status', 'currency', 'grand_total')->orderByDesc('created_at'),
                $currency.' · قيم الطلبات التشغيلية لا إيراد دفتري',
            ],
            'customers' => [
                ['customer_name' => 'العميل', 'invoices' => 'فواتير', 'purchases' => 'المشتريات', 'paid' => 'المدفوع'],
                DB::table('sales_invoices as invoices')->join('customers', 'customers.id', '=', 'invoices.customer_id')
                    ->leftJoinSub($this->paidAsOf((new SalesInvoice)->getMorphClass(), 'receipt', $to), 'paid', 'paid.payable_id', '=', 'invoices.id')
                    ->where('invoices.status', $posted)->where('invoices.currency', $currency)->where('invoices.invoice_date', '>=', $from)->where('invoices.invoice_date', '<', $exclusiveDateEnd)->when($search, fn ($q) => $q->where('customers.name', 'like', '%'.$search.'%'))
                    ->selectRaw('customers.name customer_name, COUNT(*) invoices, SUM(invoices.grand_total) purchases, SUM(COALESCE(paid.paid_total, 0)) paid')->groupBy('customers.id', 'customers.name')->orderByDesc('purchases'),
                $currency.' · فواتير العملاء المرحّلة ومدفوعاتها حتى نهاية الفترة',
            ],
            'suppliers' => [
                ['supplier_name' => 'المورد', 'invoices' => 'فواتير', 'purchases' => 'المشتريات', 'paid' => 'المدفوع'],
                DB::table('purchase_invoices as invoices')->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
                    ->leftJoinSub($this->paidAsOf((new PurchaseInvoice)->getMorphClass(), 'disbursement', $to), 'paid', 'paid.payable_id', '=', 'invoices.id')
                    ->where('invoices.status', $posted)->where('invoices.currency', $currency)->where('invoices.invoice_date', '>=', $from)->where('invoices.invoice_date', '<', $exclusiveDateEnd)->when($search, fn ($q) => $q->where('suppliers.name', 'like', '%'.$search.'%'))
                    ->selectRaw('suppliers.name supplier_name, COUNT(*) invoices, SUM(invoices.grand_total) purchases, SUM(COALESCE(paid.paid_total, 0)) paid')->groupBy('suppliers.id', 'suppliers.name')->orderByDesc('purchases'),
                $currency.' · فواتير الموردين المرحّلة ومدفوعاتها حتى نهاية الفترة',
            ],
            'payments' => [
                ['payment_number' => 'العملية', 'paid_at' => 'التاريخ', 'method' => 'الوسيلة', 'direction' => 'الاتجاه', 'status' => 'الحالة', 'amount' => 'المبلغ', 'receipt_amount' => 'مقبوض مكتمل', 'disbursement_amount' => 'مدفوع مكتمل'],
                DB::table('payments')->where('currency', $currency)->where('paid_at', '>=', $startUtc)->where('paid_at', '<', $endUtc)->when($search, fn ($q) => $q->where('payment_number', 'like', '%'.$search.'%'))
                    ->select('payment_number', 'paid_at', 'method', 'direction', 'status', 'amount')
                    ->selectRaw("CASE WHEN status = 'completed' AND direction = 'receipt' THEN amount ELSE 0 END receipt_amount,
                        CASE WHEN status = 'completed' AND direction = 'disbursement' THEN amount ELSE 0 END disbursement_amount,
                        CASE WHEN status = 'failed' THEN 1 ELSE 0 END failed_count")
                    ->orderByDesc('paid_at'),
                $currency.' · دفعات مسجلة؛ تشمل حالات غير مكتملة، افحص الحالة',
            ],
            'couriers' => $this->courierPerformance($from, $to, $currency, $search),
            'returns' => $this->returnsQuery($from, $to, $currency, $search),
            'promotions' => [
                ['title' => 'العرض', 'scope' => 'النطاق', 'starts_at' => 'البداية', 'ends_at' => 'النهاية', 'usage_count' => 'مرات الاستخدام', 'discount_type' => 'نوع الخصم', 'value' => 'القيمة'],
                DB::table('promotions')->whereNull('deleted_at')->when($search, fn ($q) => $q->where('title', 'like', '%'.$search.'%'))
                    ->select('title', 'scope', 'starts_at', 'ends_at', 'usage_count', 'discount_type', 'value')->orderByDesc('starts_at'),
                'استخدامات العرض المسجلة؛ ليست عائداً إضافياً مثبتاً',
            ],
            'exchange-rates' => [
                ['effective_on' => 'تاريخ السعر', 'base_currency_code' => 'من', 'quote_currency_code' => 'إلى', 'rate_type' => 'نوع السعر', 'rate' => 'السعر', 'source' => 'المصدر'],
                DB::table('exchange_rates')->whereBetween('effective_on', [$from, $to])->when($search, fn ($q) => $q->where('source', 'like', '%'.$search.'%'))
                    ->select('effective_on', 'base_currency_code', 'quote_currency_code', 'rate_type', 'rate', 'source')->orderByDesc('effective_on'),
                'أسعار تاريخية محفوظة؛ لا يعاد تقييم القيود القديمة بها',
            ],
        };

        [$columns, $query, $basis] = $report;
        $filterColumns = match ($slug) {
            'sales' => ['customer_id' => 'sales_invoices.customer_id'],
            'purchases' => ['supplier_id' => 'invoices.supplier_id'],
            'expenses' => ['category_id' => 'expenses.expense_category_id'],
            'inventory-valuation', 'inventory-performance' => ['warehouse_id' => 'levels.warehouse_id', 'variant_id' => 'levels.product_variant_id'],
            'inventory-movements' => ['warehouse_id' => 'movements.warehouse_id', 'variant_id' => 'movements.product_variant_id'],
            'product-profitability' => ['variant_id' => 'items.product_variant_id'],
            'orders' => ['area_id' => 'orders.shipping_area_id', 'shipping_method_id' => 'orders.shipping_method_id', 'payment_method' => 'orders.payment_method'],
            'payments' => ['payment_method' => 'payments.method'],
            'couriers' => ['courier_id' => 'batches.courier_id'],
            default => [],
        };
        foreach ($filterColumns as $key => $column) {
            if (($filters[$key] ?? '') !== '') {
                $query->where($column, $filters[$key]);
            }
        }

        return [$columns, $query, $basis];
    }

    /** @return array{array<string,string>,Builder,string} */
    private function productProfitability(string $from, string $to, string $currency, string $search): array
    {
        if (($warning = $this->productProfitabilityWarning($from, $to, $currency)) !== null) {
            throw new DomainException($warning);
        }
        $returns = DB::table('sales_return_items as items')->join('sales_returns as returns', 'returns.id', '=', 'items.sales_return_id')
            ->where('returns.status', DocumentStatus::Posted->value)
            ->whereDate('returns.return_date', '<=', $to)
            ->selectRaw('items.sales_invoice_item_id, SUM(items.line_total) returned_total, SUM(items.line_cost) returned_cost')->groupBy('items.sales_invoice_item_id');
        $discounts = DB::table('sales_invoice_discount_allocations as allocations')
            ->join('sales_invoice_discounts as discounts', 'discounts.id', '=', 'allocations.sales_invoice_discount_id')
            ->where('discounts.status', DocumentStatus::Posted->value)->whereDate('discounts.posted_at', '<=', $to)
            ->selectRaw('allocations.sales_invoice_item_id, SUM(allocations.amount) allocated_discount')->groupBy('allocations.sales_invoice_item_id');

        return [
            ['product_name' => 'المنتج', 'sku' => 'الرمز', 'quantity' => 'المباع', 'line_total' => 'إيراد البنود', 'discount_total' => 'الخصومات', 'returned_total' => 'المرتجع', 'line_cost' => 'التكلفة التاريخية', 'gross_profit' => 'ربح إجمالي بعد المرتجع'],
            DB::table('sales_invoice_items as items')->join('sales_invoices as invoices', 'invoices.id', '=', 'items.sales_invoice_id')->leftJoinSub($returns, 'returned', 'returned.sales_invoice_item_id', '=', 'items.id')
                ->leftJoinSub($discounts, 'allocated', 'allocated.sales_invoice_item_id', '=', 'items.id')
                ->where('invoices.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)->where('invoices.invoice_date', '>=', $from)->where('invoices.invoice_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
                ->when($search, fn ($q) => $q->where('items.product_name', 'like', '%'.$search.'%'))
                ->selectRaw('items.product_name, items.sku, SUM(items.quantity) quantity, SUM(items.line_total - COALESCE(allocated.allocated_discount, 0)) line_total, SUM(items.discount_total + COALESCE(allocated.allocated_discount, 0)) discount_total, SUM(COALESCE(returned.returned_total, 0)) returned_total, SUM(items.line_cost) line_cost, SUM(items.line_total - COALESCE(allocated.allocated_discount, 0) - COALESCE(returned.returned_total, 0) - items.line_cost + COALESCE(returned.returned_cost, 0)) gross_profit')
                ->groupBy('items.product_variant_id', 'items.product_name', 'items.sku')
                ->orderByDesc('gross_profit'),
            $currency.' · ربح إجمالي من البنود وتكلفتها التاريخية، لا صافي ربح',
        ];
    }

    private function productProfitabilityWarning(string $from, string $to, string $currency): ?string
    {
        $functional = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
        if ($functional === null || strtoupper($currency) !== $functional) {
            return 'لا يمكن مقارنة إيراد البنود بتكلفتها التاريخية بعملتين مختلفتين؛ اختر العملة الوظيفية.';
        }
        if (! DB::table('accounting_account_mappings')->where('purpose', FinancialAccountPurpose::CostOfGoodsSold->value)->exists()) {
            return 'حساب تكلفة البضاعة غير مرتبط؛ لا يمكن عرض الربحية قبل اكتمال الإعداد.';
        }
        $invoices = DB::table('sales_invoices')->where('status', DocumentStatus::Posted->value)
            ->where('currency', $currency)->whereDate('invoice_date', '>=', $from)->whereDate('invoice_date', '<=', $to);
        if (strtoupper($currency) === 'SYP' && (clone $invoices)->where(function ($query): void {
            $query->whereNull('syp_denomination')->orWhere('syp_denomination', '<>', 'new');
        })->exists()) {
            return 'تتضمن الفواتير تسمية ليرة غير متوافقة؛ يلزم فصل التسميات قبل حساب الربحية.';
        }
        if (DB::table('sales_invoice_items as items')->join('sales_invoices as invoices', 'invoices.id', '=', 'items.sales_invoice_id')
            ->where('invoices.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)
            ->whereDate('invoices.invoice_date', '>=', $from)->whereDate('invoices.invoice_date', '<=', $to)
            ->whereNull('items.line_cost')->exists()) {
            return 'توجد بنود لا تتوفر لها تكلفة تاريخية؛ يلزم مطابقتها قبل عرض الربحية.';
        }
        $incomplete = DB::table('sales_invoice_discounts as discounts')
            ->join('sales_invoices as invoices', 'invoices.id', '=', 'discounts.sales_invoice_id')
            ->where('invoices.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)
            ->whereDate('invoices.invoice_date', '>=', $from)->whereDate('invoices.invoice_date', '<=', $to)
            ->where('discounts.status', DocumentStatus::Posted->value)
            ->where(function ($query) use ($to): void {
                $query->whereNull('discounts.posted_at')->orWhereDate('discounts.posted_at', '<=', $to);
            })
            ->where(function ($query): void {
                $query->whereNull('discounts.posted_at')->orWhereRaw('(SELECT COALESCE(SUM(allocations.amount), 0) FROM sales_invoice_discount_allocations allocations JOIN sales_invoice_items allocated_items ON allocated_items.id = allocations.sales_invoice_item_id WHERE allocations.sales_invoice_discount_id = discounts.id AND allocated_items.sales_invoice_id = discounts.sales_invoice_id) <> discounts.amount');
            })
            ->exists();

        if ($incomplete) {
            return 'توجد خصومات تاريخية لم يوثق توزيعها على البنود؛ يلزم مطابقتها قبل عرض الربحية.';
        }

        $wrongInvoice = DB::table('sales_invoice_discount_allocations as allocations')
            ->join('sales_invoice_discounts as discounts', 'discounts.id', '=', 'allocations.sales_invoice_discount_id')
            ->join('sales_invoice_items as items', 'items.id', '=', 'allocations.sales_invoice_item_id')
            ->join('sales_invoices as source_invoice', 'source_invoice.id', '=', 'discounts.sales_invoice_id')
            ->join('sales_invoices as item_invoice', 'item_invoice.id', '=', 'items.sales_invoice_id')
            ->where('discounts.status', DocumentStatus::Posted->value)
            ->where(fn ($query) => $query->whereNull('discounts.posted_at')->orWhereDate('discounts.posted_at', '<=', $to))
            ->whereColumn('discounts.sales_invoice_id', '<>', 'items.sales_invoice_id')
            ->where(function ($query) use ($from, $to, $currency): void {
                foreach (['source_invoice', 'item_invoice'] as $invoice) {
                    $query->orWhere(function ($subquery) use ($invoice, $from, $to, $currency): void {
                        $subquery->where($invoice.'.status', DocumentStatus::Posted->value)
                            ->where($invoice.'.currency', $currency)
                            ->whereDate($invoice.'.invoice_date', '>=', $from)
                            ->whereDate($invoice.'.invoice_date', '<=', $to);
                    });
                }
            })->exists();

        return $wrongInvoice ? 'توجد توزيعات خصم مرتبطة ببنود فواتير أخرى؛ يلزم مطابقتها قبل عرض الربحية.' : null;
    }

    /** @return array{array<string,string>,Builder,string} */
    private function returnsQuery(string $from, string $to, string $currency, string $search): array
    {
        $salesItems = DB::table('sales_return_items')->selectRaw('sales_return_id, SUM(quantity) quantity, SUM(functional_cost) historical_cost')->groupBy('sales_return_id');
        $purchaseItems = DB::table('purchase_return_items')->selectRaw('purchase_return_id, SUM(quantity) quantity, SUM(functional_cost) historical_cost')->groupBy('purchase_return_id');
        $sales = DB::table('sales_returns as returns')->join('sales_invoices as invoices', 'invoices.id', '=', 'returns.sales_invoice_id')
            ->leftJoinSub($salesItems, 'items', 'items.sales_return_id', '=', 'returns.id')
            ->where('returns.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)->where('returns.return_date', '>=', $from)->where('returns.return_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->selectRaw("returns.return_number, returns.return_date, 'بيع' return_type, returns.total, returns.refund_total settled_total, (returns.refund_liability - returns.refund_total) outstanding_total, items.quantity, items.historical_cost, returns.reason");
        $purchases = DB::table('purchase_returns as returns')->join('purchase_invoices as invoices', 'invoices.id', '=', 'returns.purchase_invoice_id')
            ->leftJoinSub($purchaseItems, 'items', 'items.purchase_return_id', '=', 'returns.id')
            ->where('returns.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)->where('returns.return_date', '>=', $from)->where('returns.return_date', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->selectRaw("returns.return_number, returns.return_date, 'شراء' return_type, returns.total, returns.reimbursed_total settled_total, (returns.reimbursement_due - returns.reimbursed_total) outstanding_total, items.quantity, items.historical_cost, returns.reason");

        return [
            ['return_number' => 'المستند', 'return_date' => 'التاريخ', 'return_type' => 'النوع', 'quantity' => 'الكمية', 'total' => 'القيمة', 'settled_total' => 'المسدّد فعلياً', 'outstanding_total' => 'المستحق', 'historical_cost' => 'التكلفة الوظيفية التاريخية', 'reason' => 'السبب'],
            DB::query()->fromSub($sales->unionAll($purchases), 'combined')->when($search, fn ($q) => $q->where('return_number', 'like', '%'.$search.'%'))->orderByDesc('return_date'),
            $currency.' · إشعارات مرحّلة؛ الاستردادات النقدية في المدفوعات',
        ];
    }

    private function paidAsOf(string $payableType, string $direction, string $to): Builder
    {
        $cutoff = CarbonImmutable::parse($to, config('app.business_timezone'))->addDay()->startOfDay()->utc()->toDateTimeString();

        $allocations = DB::table('open_items as items')
            ->join('payment_allocations as allocations', 'allocations.open_item_id', '=', 'items.id')
            ->join('journal_entries as entries', 'entries.id', '=', 'allocations.journal_entry_id')
            ->where('items.source_type', $payableType)->where('allocations.status', 'posted')->where('entries.status', 'posted')
            ->where('allocations.allocated_on', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->selectRaw('items.source_id payable_id, SUM(allocations.document_amount) paid_total')->groupBy('items.source_id');
        if ($payableType !== (new SalesInvoice)->getMorphClass()) {
            return $allocations;
        }
        $collections = DB::table('delivery_company_collections as collections')->join('payments', 'payments.id', '=', 'collections.payment_id')
            ->where('payments.status', 'completed')->where('payments.paid_at', '<', $cutoff)
            ->selectRaw('collections.sales_invoice_id payable_id, SUM(collections.normalized_amount) paid_total')->groupBy('collections.sales_invoice_id');

        return DB::query()->fromSub($allocations->unionAll($collections), 'receipts')->selectRaw('payable_id, SUM(paid_total) paid_total')->groupBy('payable_id');
    }

    /** @param list<string> $fields */
    private function normalizedInvoiceColumns(string $table, array $fields): string
    {
        return implode(', ', array_map(fn (string $field): string => "CASE WHEN {$table}.currency = 'SYP' AND {$table}.syp_denomination = 'old' THEN {$table}.{$field} / ".CurrencyConversionService::SYP_OLD_TO_NEW_RATIO." ELSE {$table}.{$field} END AS {$field}", $fields));
    }

    /** @return array{array<string,string>,Builder,string} */
    private function courierPerformance(string $from, string $to, string $currency, string $search): array
    {
        $cutoff = CarbonImmutable::parse($to, config('app.business_timezone'))->addDay()->startOfDay()->utc()->toDateTimeString();
        $start = CarbonImmutable::parse($from, config('app.business_timezone'))->startOfDay()->utc()->toDateTimeString();
        $collections = DB::table('delivery_assignments as assignments')
            ->join('sales_invoices as invoices', 'invoices.order_id', '=', 'assignments.order_id')
            ->join('payments', function ($join): void {
                $join->on('payments.payable_id', '=', 'invoices.id')->where('payments.payable_type', '=', (new SalesInvoice)->getMorphClass());
            })
            ->join('settlement_payments as receipts', 'receipts.id', '=', 'payments.settlement_payment_id')
            ->where('assignments.status', 'confirmed')->where('payments.status', 'completed')
            ->where('payments.method', PaymentMethod::CashOnDelivery->value)->where('receipts.currency_code', $currency)
            ->where('payments.paid_at', '<', $cutoff)
            ->selectRaw('assignments.delivery_batch_id, SUM(receipts.normalized_amount) confirmed_collection')
            ->groupBy('assignments.delivery_batch_id');
        $settlements = DB::table('courier_settlements')->where('currency_code', $currency)->where('created_at', '<', $cutoff)
            ->selectRaw('delivery_batch_id, SUM(normalized_amount) settled_total')->groupBy('delivery_batch_id');
        $fees = DB::table('courier_financial_adjustments')->where('kind', 'fee')->where('status', 'approved')
            ->where('currency_code', $currency)->where('reviewed_at', '<', $cutoff)
            ->selectRaw('delivery_batch_id, SUM(normalized_amount) approved_fees')->groupBy('delivery_batch_id');
        $query = DB::table('delivery_batches as batches')->join('couriers', 'couriers.id', '=', 'batches.courier_id')
            ->leftJoin('delivery_assignments as assignments', 'assignments.delivery_batch_id', '=', 'batches.id')
            ->leftJoinSub($collections, 'collected', 'collected.delivery_batch_id', '=', 'batches.id')
            ->leftJoinSub($settlements, 'settled', 'settled.delivery_batch_id', '=', 'batches.id')
            ->leftJoinSub($fees, 'fees', 'fees.delivery_batch_id', '=', 'batches.id')
            ->where('batches.created_at', '>=', $start)->where('batches.created_at', '<', $cutoff)
            ->when($search, fn ($query) => $query->where('batches.batch_number', 'like', '%'.$search.'%'))
            ->selectRaw("batches.batch_number, couriers.name courier_name, batches.created_at, batches.status,
                COUNT(assignments.id) orders,
                SUM(CASE WHEN assignments.outcome = 'delivered' AND assignments.confirmed_by IS NOT NULL THEN 1 ELSE 0 END) delivered,
                SUM(CASE WHEN assignments.outcome IN ('customer_unavailable', 'customer_refused', 'incorrect_address', 'returned_to_store', 'other') AND assignments.confirmed_by IS NOT NULL THEN 1 ELSE 0 END) failed,
                COALESCE(MAX(collected.confirmed_collection), 0) confirmed_collection,
                COALESCE(MAX(settled.settled_total), 0) settled_total,
                COALESCE(MAX(fees.approved_fees), 0) approved_fees,
                (COALESCE(MAX(collected.confirmed_collection), 0) - COALESCE(MAX(settled.settled_total), 0) - COALESCE(MAX(fees.approved_fees), 0)) outstanding_custody")
            ->groupBy('batches.id', 'batches.batch_number', 'couriers.name', 'batches.created_at', 'batches.status')
            ->orderByDesc('batches.created_at');

        return [
            ['batch_number' => 'الدفعة', 'courier_name' => 'المندوب', 'created_at' => 'تاريخ الإنشاء', 'status' => 'الحالة',
                'orders' => 'التكليفات', 'delivered' => 'المسلّم', 'failed' => 'الفاشل', 'confirmed_collection' => 'تحصيل مؤكد',
                'settled_total' => 'مسوّى', 'approved_fees' => 'أجور معتمدة', 'outstanding_custody' => 'عهدة متبقية'],
            $query,
            $currency.' · تحصيل COD المؤكد والتسويات والأجور المعتمدة حتى نهاية الفترة؛ لا جمع بين العملات',
        ];
    }

    /** @param array<string, mixed> $trial @param array{revenue:string,expenses:string,net_income:string} $income @return list<array{item:string,amount:string}> */
    public function profitLossRows(array $trial, array $income): array
    {
        $rows = $trial['accounts']->keyBy(fn (array $row): int => $row['account']->id);
        $mappings = DB::table('accounting_account_mappings')->pluck('account_id', 'purpose');
        $controls = DB::table('accounting_control_accounts')->pluck('account_id', 'purpose');
        $period = static function (mixed $accountId, string $positiveSide) use ($rows): string {
            $row = $accountId === null ? null : $rows->get((int) $accountId);
            if ($row === null) {
                return '0.0000';
            }

            return bcsub($row[$positiveSide], $row[$positiveSide === 'debit' ? 'credit' : 'debit'], 4);
        };
        $sales = $period($mappings[FinancialAccountPurpose::ProductSalesRevenue->value] ?? null, 'credit');
        $returns = $period($mappings[FinancialAccountPurpose::SalesReturnsAndAllowances->value] ?? null, 'debit');
        $shipping = $period($mappings[FinancialAccountPurpose::ShippingRevenue->value] ?? null, 'credit');
        $cogs = $period($mappings[FinancialAccountPurpose::CostOfGoodsSold->value] ?? null, 'debit');
        $categoryAccounts = DB::table('expense_categories')->whereNotNull('ledger_account_id')->pluck('ledger_account_id')->all();
        $excludedOperatingAccounts = array_filter([
            $mappings[FinancialAccountPurpose::CostOfGoodsSold->value] ?? null,
            $mappings[FinancialAccountPurpose::InventoryLossesAndAdjustments->value] ?? null,
            $controls[ControlAccountPurpose::RealizedFxLoss->value] ?? null,
            $mappings[FinancialAccountPurpose::UnrealizedFxLoss->value] ?? null,
        ]);
        $operatingAccounts = array_unique(array_diff(array_filter([
            $mappings[FinancialAccountPurpose::OperatingExpenses->value] ?? null, ...$categoryAccounts,
        ]), $excludedOperatingAccounts));
        $operating = '0.0000';
        foreach ($operatingAccounts as $accountId) {
            $operating = bcadd($operating, $period($accountId, 'debit'), 4);
        }
        $realized = bcsub(
            $period($controls[ControlAccountPurpose::RealizedFxGain->value] ?? null, 'credit'),
            $period($controls[ControlAccountPurpose::RealizedFxLoss->value] ?? null, 'debit'), 4
        );
        $unrealized = bcsub(
            $period($mappings[FinancialAccountPurpose::UnrealizedFxGain->value] ?? null, 'credit'),
            $period($mappings[FinancialAccountPurpose::UnrealizedFxLoss->value] ?? null, 'debit'), 4
        );
        $netSales = bcsub($sales, $returns, 4);
        $grossProfit = bcsub(bcadd($netSales, $shipping, 4), $cogs, 4);
        $knownNet = bcadd(bcsub($grossProfit, $operating, 4), bcadd($realized, $unrealized, 4), 4);
        $otherNet = bcsub($income['net_income'], $knownNet, 4);

        return [
            ['item' => 'إيراد مبيعات المنتجات', 'amount' => $sales],
            ['item' => 'مردودات ومسموحات المبيعات', 'amount' => bcsub('0', $returns, 4)],
            ['item' => 'صافي المبيعات', 'amount' => $netSales],
            ['item' => 'إيراد الشحن', 'amount' => $shipping],
            ['item' => 'تكلفة البضاعة المباعة', 'amount' => bcsub('0', $cogs, 4)],
            ['item' => 'الربح الإجمالي', 'amount' => $grossProfit],
            ['item' => 'مصروفات تشغيلية', 'amount' => bcsub('0', $operating, 4)],
            ['item' => 'صافي فروق الصرف المحققة', 'amount' => $realized],
            ['item' => 'صافي فروق الصرف غير المحققة', 'amount' => $unrealized],
            ['item' => 'صافي بنود معترف بها أخرى', 'amount' => $otherNet],
            ['item' => 'صافي النتيجة', 'amount' => $income['net_income']],
        ];
    }

    /** @return array{string,string} */
    private function previousPeriod(string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        $days = (int) $start->diffInDays($end) + 1;
        $previousEnd = $start->subDay();

        return [$previousEnd->subDays($days - 1)->toDateString(), $previousEnd->toDateString()];
    }

    /** @return array<string, string> */
    private function operationalComparison(string $slug, string $from, string $to, string $currency, string $search, array $filters = []): array
    {
        if (! in_array($slug, ['sales', 'purchases', 'product-profitability', 'expenses', 'inventory-movements', 'orders', 'couriers', 'returns', 'payments', 'customers', 'suppliers'], true)) {
            return [];
        }
        [$previousFrom, $previousTo] = $this->previousPeriod($from, $to);
        [, $query] = $this->operational($slug, $previousFrom, $previousTo, $currency, $search, $filters);

        return $this->operationalSummary($slug, $query);
    }

    /** @param list<array<string, string>> $rows @return array<string, string> */
    private function financialSummary(string $slug, array $rows): array
    {
        return match ($slug) {
            'profit-loss' => [
                'صافي المبيعات' => $rows[2]['amount'],
                'الربح الإجمالي' => $rows[5]['amount'],
                'صافي النتيجة' => $rows[10]['amount'],
            ],
            'financial-position' => [
                'الأصول' => $rows[0]['amount'],
                'الخصوم وحقوق الملكية' => $rows[4]['amount'],
                'فرق التوازن' => $rows[5]['amount'],
            ],
            default => [],
        };
    }

    /** @return array<string, string> */
    private function operationalSummary(string $slug, Builder $query): array
    {
        $fields = self::METRIC_FIELDS[$slug] ?? [];
        if ($fields === []) {
            return [];
        }
        $expressions = [];
        foreach (array_keys($fields) as $index => $column) {
            $expressions[] = 'SUM(report_rows.'.$column.') metric_'.$index;
            $expressions[] = 'COUNT(report_rows.'.$column.') present_'.$index;
        }
        $expressions[] = 'COUNT(*) rows_count';
        $totals = DB::query()->fromSub($query, 'report_rows')->selectRaw(implode(', ', $expressions))->first();
        $summary = [];
        foreach ($fields as $index => $label) {
            $position = array_search($index, array_keys($fields), true);
            $summary[$label] = (int) $totals->rows_count > (int) $totals->{'present_'.$position}
                ? 'غير مكتمل'
                : bcadd((string) ($totals->{'metric_'.$position} ?? '0'), '0', 4);
        }

        return $summary;
    }

    /** @param Collection<int, mixed> $rows */
    private function paginate(Collection $rows): LengthAwarePaginator
    {
        $page = Paginator::resolveCurrentPage();

        return new Paginator($rows->forPage($page, 25)->values(), $rows->count(), 25, $page);
    }
}

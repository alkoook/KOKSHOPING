<?php

namespace App\Livewire\Admin\Reports;

use App\Enums\DocumentStatus;
use App\Models\Expense;
use App\Models\Payment;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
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
    }

    public function render(): View
    {
        $validated = validator(
            ['from' => $this->dateFrom, 'to' => $this->dateTo, 'currency' => $this->currency],
            ['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'], 'currency' => ['required', 'string', 'size:3']],
        )->validate();
        $from = CarbonImmutable::parse($validated['from'])->startOfDay();
        $to = CarbonImmutable::parse($validated['to'])->endOfDay();
        $currency = strtoupper($validated['currency']);

        $sales = SalesInvoice::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('COALESCE(SUM(grand_total), 0) revenue, COALESCE(SUM(cost_total), 0) cost, COALESCE(SUM(profit_total), 0) gross_profit, COALESCE(SUM(paid_total), 0) collected, COALESCE(SUM(refunded_total), 0) refunded, COUNT(*) documents')->firstOrFail();
        $purchases = PurchaseInvoice::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('COALESCE(SUM(grand_total), 0) total, COALESCE(SUM(paid_total), 0) paid, COUNT(*) documents')->firstOrFail();
        $expenses = (string) Expense::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])->sum('amount');

        $dailySales = SalesInvoice::query()->where('status', DocumentStatus::Posted)->where('currency', $currency)->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('invoice_date')->selectRaw('invoice_date, SUM(grand_total) total, SUM(profit_total) profit, COUNT(*) documents')->orderBy('invoice_date')->limit(366)->get();
        $paymentSummary = Payment::query()->where('currency', $currency)->where('status', 'completed')->whereBetween('paid_at', [$from, $to])
            ->groupBy('direction', 'method')->selectRaw('direction, method, SUM(amount) total, COUNT(*) transactions')->orderBy('direction')->orderBy('method')->get();
        $topCustomers = DB::table('sales_invoices as invoices')->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)->whereBetween('invoices.invoice_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('invoices.customer_id', 'customers.name')->selectRaw("COALESCE(customers.name, 'Direct sale') customer_name, SUM(invoices.grand_total) total, COUNT(*) documents")->orderByDesc('total')->limit(10)->get();
        $topSuppliers = DB::table('purchase_invoices as invoices')->join('suppliers', 'suppliers.id', '=', 'invoices.supplier_id')
            ->where('invoices.status', DocumentStatus::Posted->value)->where('invoices.currency', $currency)->whereBetween('invoices.invoice_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('invoices.supplier_id', 'suppliers.name')->selectRaw('suppliers.name supplier_name, SUM(invoices.grand_total) total, COUNT(*) documents')->orderByDesc('total')->limit(10)->get();
        $stock = DB::table('inventory_levels as levels')->join('product_variants as variants', 'variants.id', '=', 'levels.product_variant_id')->join('products', 'products.id', '=', 'variants.product_id')
            ->selectRaw('COALESCE(SUM(levels.quantity), 0) units, COALESCE(SUM(levels.quantity * COALESCE(variants.cost, products.cost)), 0) value, SUM(CASE WHEN levels.quantity <= levels.reorder_point THEN 1 ELSE 0 END) low_levels')->first();
        $movements = StockMovement::query()->with(['variant.product:id,name', 'warehouse:id,name', 'creator:id,name'])
            ->whereBetween('occurred_at', [$from, $to])->when($this->movementType !== '', fn ($query) => $query->where('type', $this->movementType))
            ->latest('occurred_at')->latest('id')->paginate(20);

        return view('livewire.admin.reports.index', compact('sales', 'purchases', 'expenses', 'dailySales', 'paymentSummary', 'topCustomers', 'topSuppliers', 'stock', 'movements'))
            ->layout('layouts.app', ['title' => 'التقارير']);
    }
}

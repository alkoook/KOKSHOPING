<?php

namespace App\Livewire\Admin;

use App\Enums\DocumentStatus;
use App\Models\Expense;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class Dashboard extends Component
{
    public string $dateFrom;

    public string $dateTo;

    public string $currency = 'USD';

    public function mount(): void
    {
        $this->dateFrom = now()->subDays(29)->toDateString();
        $this->dateTo = now()->toDateString();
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
            ->whereBetween('invoices.invoice_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('items.product_name')
            ->selectRaw('items.product_name, SUM(items.quantity) as units, SUM(items.line_total) as revenue')
            ->orderByDesc('revenue')
            ->limit(6)
            ->get();

        return view('livewire.admin.dashboard', compact('current', 'previous', 'lowStock', 'recentOrders', 'recentSales', 'topProducts'))
            ->layout('layouts.app', ['title' => 'لوحة القيادة']);
    }

    /** @return array<string, string|int> */
    private function periodSummary(CarbonImmutable $from, CarbonImmutable $to, string $currency): array
    {
        $sales = SalesInvoice::query()
            ->where('status', DocumentStatus::Posted->value)
            ->where('currency', $currency)
            ->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('COALESCE(SUM(grand_total), 0) sales, COALESCE(SUM(profit_total), 0) profit, COUNT(*) documents')
            ->first();
        $purchases = PurchaseInvoice::query()->where('status', DocumentStatus::Posted->value)->where('currency', $currency)->whereBetween('invoice_date', [$from->toDateString(), $to->toDateString()])->sum('grand_total');
        $expenses = Expense::query()->where('status', DocumentStatus::Posted->value)->where('currency', $currency)->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])->sum('amount');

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

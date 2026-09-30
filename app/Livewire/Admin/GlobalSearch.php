<?php

namespace App\Livewire\Admin;

use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesInvoice;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class GlobalSearch extends Component
{
    public string $query = '';

    public function render(): View
    {
        $term = trim($this->query);
        $products = collect();
        $customers = collect();
        $invoices = collect();

        if (mb_strlen($term) >= 2) {
            if (auth()->user()->can('catalog.view')) {
                $products = Product::query()->where(fn ($query) => $query->where('name', 'like', $term.'%')->orWhere('sku_base', 'like', $term.'%'))->orderBy('name')->limit(5)->get(['id', 'name', 'sku_base']);
            }

            if (auth()->user()->can('customers.manage')) {
                $customers = Customer::query()->where(fn ($query) => $query->where('name', 'like', $term.'%')->orWhere('phone', 'like', $term.'%'))->orderBy('name')->limit(5)->get(['id', 'name', 'phone']);
            }

            if (auth()->user()->can('sales.view')) {
                $invoices = SalesInvoice::query()->where('invoice_number', 'like', $term.'%')->latest('id')->limit(5)->get(['id', 'invoice_number', 'grand_total', 'currency']);
            }
        }

        return view('livewire.admin.global-search', compact('term', 'products', 'customers', 'invoices'));
    }
}

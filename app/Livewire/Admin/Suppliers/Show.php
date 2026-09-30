<?php

namespace App\Livewire\Admin\Suppliers;

use App\Enums\DocumentStatus;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Show extends Component
{
    use WithPagination;

    public int $supplierId;

    public function mount(Supplier $supplier): void
    {
        $this->supplierId = $supplier->id;
    }

    public function render(): View
    {
        $supplier = Supplier::query()->findOrFail($this->supplierId);
        $financial = PurchaseInvoice::query()->whereBelongsTo($supplier)->where('status', DocumentStatus::Posted)
            ->selectRaw('COALESCE(SUM(grand_total), 0) purchases, COALESCE(SUM(paid_total), 0) paid, COUNT(*) documents')->firstOrFail();
        $invoices = PurchaseInvoice::query()->whereBelongsTo($supplier)->with('warehouse:id,name')->latest('invoice_date')->paginate(15);

        return view('livewire.admin.suppliers.show', compact('supplier', 'financial', 'invoices'))
            ->layout('layouts.app', ['title' => $supplier->name]);
    }
}

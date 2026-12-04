<?php

namespace App\Livewire\Admin\Suppliers;

use App\Models\OpenItem;
use App\Models\PurchaseInvoice;
use App\Models\SettlementPayment;
use App\Models\Supplier;
use App\Services\PartyAccountSummaryService;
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
        $balances = app(PartyAccountSummaryService::class)->summarize($supplier);
        $openItems = OpenItem::query()->where('party_type', $supplier->getMorphClass())->where('party_id', $supplier->id)
            ->whereNotIn('status', ['draft', 'cancelled'])->latest('recognized_on')->limit(15)->get();
        $settlements = SettlementPayment::query()->where('party_type', $supplier->getMorphClass())->where('party_id', $supplier->id)
            ->whereIn('status', ['posted', 'partially_applied', 'applied'])->latest('paid_on')->limit(15)->get();
        $invoices = PurchaseInvoice::query()->whereBelongsTo($supplier)->with('warehouse:id,name')->latest('invoice_date')->paginate(15);

        return view('livewire.admin.suppliers.show', compact('supplier', 'balances', 'openItems', 'settlements', 'invoices'))
            ->layout('layouts.app', ['title' => $supplier->name]);
    }
}

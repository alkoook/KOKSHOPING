<?php

namespace App\Livewire\Admin\SalesInvoices;

use App\Enums\DocumentStatus;
use App\Models\SalesInvoice;
use App\Services\SalesInvoiceService;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $status = '';

    public function post(int $invoiceId, SalesInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);
        $service->post(SalesInvoice::query()->findOrFail($invoiceId), auth()->user());
        session()->flash('success', 'تم اعتماد فاتورة البيع وتحديث المخزون.');
    }

    public function render(): View
    {
        $invoices = SalesInvoice::query()->with(['customer:id,name', 'warehouse:id,name'])->withCount('items')
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('invoice_number', 'like', '%'.$this->search.'%')->orWhereHas('customer', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%'))))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->latest('invoice_date')->latest('id')->paginate(20);

        return view('livewire.admin.sales-invoices.index', ['invoices' => $invoices, 'statuses' => DocumentStatus::cases()])->layout('layouts.app', ['title' => 'المبيعات']);
    }
}

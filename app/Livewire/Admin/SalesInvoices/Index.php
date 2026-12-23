<?php

namespace App\Livewire\Admin\SalesInvoices;

use App\Enums\DocumentStatus;
use App\Models\SalesInvoice;
use App\Services\SalesInvoiceService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $status = '';

    public bool $showArchived = false;

    public function delete(int $invoiceId, SalesInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);

        try {
            $service->delete(SalesInvoice::query()->findOrFail($invoiceId), auth()->user());
            $message = 'تم حذف فاتورة البيع نهائياً.';
            session()->flash('success', $message);
            $this->dispatch('kok-toast', type: 'success', message: $message);
        } catch (DomainException $exception) {
            $message = UserFacingMessage::fromException($exception);
            $this->addError('invoiceAction', $message);
            $this->dispatch('kok-toast', type: 'error', message: $message);
        }
    }

    public function archive(int $invoiceId, SalesInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('sales.create'), 403);

        try {
            $service->archive(SalesInvoice::query()->findOrFail($invoiceId), auth()->user());
            $message = 'تمت أرشفة فاتورة البيع دون المساس بقيودها.';
            session()->flash('success', $message);
            $this->dispatch('kok-toast', type: 'success', message: $message);
        } catch (DomainException $exception) {
            $message = UserFacingMessage::fromException($exception);
            $this->addError('invoiceAction', $message);
            $this->dispatch('kok-toast', type: 'error', message: $message);
        }
    }

    public function render(): View
    {
        $invoices = SalesInvoice::query()->with(['customer:id,name', 'warehouse:id,name'])->withCount('items')
            ->when(! $this->showArchived, fn ($query) => $query->whereNull('archived_at'))
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('invoice_number', 'like', '%'.$this->search.'%')->orWhereHas('customer', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%'))))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->latest('invoice_date')->latest('id')->paginate(20);

        return view('livewire.admin.sales-invoices.index', ['invoices' => $invoices, 'statuses' => DocumentStatus::cases()])->layout('layouts.app', ['title' => 'المبيعات']);
    }
}

<?php

namespace App\Livewire\Admin\PurchaseInvoices;

use App\Enums\DocumentStatus;
use App\Models\PurchaseInvoice;
use App\Services\PurchaseInvoiceService;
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

    public function post(int $invoiceId, PurchaseInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);
        try {
            $service->post(PurchaseInvoice::query()->findOrFail($invoiceId), auth()->user());
            session()->flash('success', 'تم اعتماد فاتورة الشراء وتحديث المخزون.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم اعتماد فاتورة الشراء وتحديث المخزون.');
        } catch (DomainException $exception) {
            $message = UserFacingMessage::fromException($exception);
            $this->addError('invoiceAction', $message);
            $this->dispatch('kok-toast', type: 'error', message: $message);
        }
    }

    public function delete(int $invoiceId, PurchaseInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);

        try {
            $service->delete(PurchaseInvoice::query()->findOrFail($invoiceId), auth()->user());
            $message = 'تم حذف فاتورة الشراء نهائياً.';
            session()->flash('success', $message);
            $this->dispatch('kok-toast', type: 'success', message: $message);
        } catch (DomainException $exception) {
            $message = UserFacingMessage::fromException($exception);
            $this->addError('invoiceAction', $message);
            $this->dispatch('kok-toast', type: 'error', message: $message);
        }
    }

    public function archive(int $invoiceId, PurchaseInvoiceService $service): void
    {
        abort_unless(auth()->user()->can('purchases.create'), 403);

        try {
            $service->archive(PurchaseInvoice::query()->findOrFail($invoiceId), auth()->user());
            $message = 'تمت أرشفة فاتورة الشراء دون المساس بقيودها.';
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
        $invoices = PurchaseInvoice::query()->with(['supplier:id,name', 'warehouse:id,name'])->withCount('items')
            ->when(! $this->showArchived, fn ($query) => $query->whereNull('archived_at'))
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('invoice_number', 'like', '%'.$this->search.'%')->orWhere('supplier_invoice_number', 'like', '%'.$this->search.'%')->orWhereHas('supplier', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%'))))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->latest('invoice_date')->latest('id')->paginate(20);

        return view('livewire.admin.purchase-invoices.index', ['invoices' => $invoices, 'statuses' => DocumentStatus::cases()])->layout('layouts.app', ['title' => 'المشتريات']);
    }
}

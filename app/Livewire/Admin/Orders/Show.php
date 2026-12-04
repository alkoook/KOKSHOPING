<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\PaymentAttemptStatus;
use App\Models\Currency;
use App\Models\Order;
use App\Models\Supplier;
use App\Services\StorefrontPaymentService;
use App\Services\SupplierFulfillmentService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Component;
use Livewire\WithFileUploads;

class Show extends Component
{
    use WithFileUploads;

    public Order $order;

    public string $rejectionReason = '';

    /** @var array<int, array<string, mixed>> */
    public array $procurementInputs = [];

    public function verifyPayment(int $attemptId, StorefrontPaymentService $payments): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $attempt = $this->order->paymentAttempts()->findOrFail($attemptId);

        try {
            $payments->verify($attempt, auth()->user());
            $this->order->refresh();
            session()->flash('success', 'تم تأكيد دفعة Sham Cash.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تأكيد دفعة Sham Cash.');
        } catch (DomainException $exception) {
            $this->addError('payment', $exception->getMessage());
        }
    }

    public function rejectPayment(int $attemptId, StorefrontPaymentService $payments): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $validated = $this->validate(['rejectionReason' => ['required', 'string', 'min:4', 'max:500']]);
        $attempt = $this->order->paymentAttempts()->findOrFail($attemptId);

        try {
            $payments->reject($attempt, auth()->user(), $validated['rejectionReason']);
            $this->order->refresh();
            $this->reset('rejectionReason');
            session()->flash('success', 'تم رفض مرجع الدفع وتحديث حالة الطلب.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم رفض مرجع الدفع وتحديث حالة الطلب.');
        } catch (DomainException $exception) {
            $this->addError('payment', $exception->getMessage());
        }
    }

    public function recordSupplierProcurement(int $itemId, SupplierFulfillmentService $fulfillment): void
    {
        abort_unless(auth()->user()->can('supplier_procurements.manage'), 403);
        $item = $this->order->items()->with('variant.product')->findOrFail($itemId);
        $key = 'procurementInputs.'.$itemId;
        $validated = $this->validate([
            $key.'.idempotency_key' => ['required', 'uuid'],
            $key.'.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            $key.'.unit_cost' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            $key.'.currency' => ['required', 'string', 'size:3', 'exists:currencies,code'],
            $key.'.denomination' => ['nullable', 'in:old,new'],
            $key.'.supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            $key.'.purchased_at' => ['required', 'date'],
            $key.'.reference' => ['nullable', 'string', 'max:255'],
            $key.'.notes' => ['nullable', 'string', 'max:2000'],
            $key.'.receipt' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        $data = $validated['procurementInputs'][$itemId];
        $receiptPath = null;

        if (($data['receipt'] ?? null) !== null) {
            $receiptPath = $data['receipt']->store('supplier-receipts', 'local');
        }

        try {
            $procurement = $fulfillment->recordProcurement($item, [
                'idempotency_key' => $data['idempotency_key'],
                'quantity' => (string) $data['quantity'],
                'unit_cost' => (string) $data['unit_cost'],
                'currency' => $data['currency'],
                'denomination' => $data['denomination'] ?? null,
                'supplier_id' => isset($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                'purchased_at' => $data['purchased_at'],
                'reference' => $data['reference'] ?? null,
                'receipt_path' => $receiptPath,
                'notes' => $data['notes'] ?? null,
            ], auth()->user());
            if ($receiptPath !== null && $procurement->private_receipt_path !== $receiptPath) {
                Storage::disk('local')->delete($receiptPath);
            }
            unset($this->procurementInputs[$itemId]['receipt']);
            $this->procurementInputs[$itemId]['idempotency_key'] = (string) Str::uuid();
            session()->flash('success', 'تم تسجيل الشراء الفعلي لهذا البند دون إضافة مخزون مملوك.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تسجيل الشراء الفعلي لهذا البند دون إضافة مخزون مملوك.');
            $this->order->refresh();
        } catch (DomainException $exception) {
            if ($receiptPath !== null) {
                Storage::disk('local')->delete($receiptPath);
            }

            $this->addError('procurement', $exception->getMessage());
        }
    }

    public function render(): View
    {
        $this->order->load([
            'customer',
            'warehouse',
            'items.variant.options.attribute',
            'items.variant.product',
            'items.supplierReservation.availability.supplier',
            'items.supplierReservation.availability.verifier',
            'items.supplierProcurements.supplier',
            'items.supplierProcurements.recorder',
            'paymentAttempts.verifier',
            'payments.creator',
            'statusHistory.actor',
        ]);

        foreach ($this->order->items as $item) {
            $this->procurementInputs[$item->id]['idempotency_key'] ??= (string) Str::uuid();
        }

        return view('livewire.admin.orders.show', [
            'pendingPaymentAttempts' => $this->order->paymentAttempts->where('status', PaymentAttemptStatus::PendingVerification),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name']),
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
        ])->layout('layouts.app', ['title' => $this->order->order_number]);
    }
}

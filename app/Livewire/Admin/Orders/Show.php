<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\PaymentAttemptStatus;
use App\Models\Order;
use App\Services\StorefrontPaymentService;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class Show extends Component
{
    public Order $order;

    public string $rejectionReason = '';

    public function verifyPayment(int $attemptId, StorefrontPaymentService $payments): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        $attempt = $this->order->paymentAttempts()->findOrFail($attemptId);

        try {
            $payments->verify($attempt, auth()->user());
            $this->order->refresh();
            session()->flash('success', 'تم تأكيد دفعة Sham Cash.');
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
        } catch (DomainException $exception) {
            $this->addError('payment', $exception->getMessage());
        }
    }

    public function render(): View
    {
        $this->order->load([
            'customer',
            'warehouse',
            'items.variant.options.attribute',
            'paymentAttempts.verifier',
            'payments.creator',
            'statusHistory.actor',
        ]);

        return view('livewire.admin.orders.show', [
            'pendingPaymentAttempts' => $this->order->paymentAttempts->where('status', PaymentAttemptStatus::PendingVerification),
        ])->layout('layouts.app', ['title' => $this->order->order_number]);
    }
}

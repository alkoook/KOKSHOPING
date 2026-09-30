<?php

namespace App\Services;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class StorefrontPaymentService
{
    public function __construct(
        private DocumentNumberService $numbers,
        private AuditService $audit,
    ) {}

    public function createPendingShamCash(Order $order, string $reference, string $idempotencyKey): PaymentAttempt
    {
        return PaymentAttempt::query()->firstOrCreate(
            ['idempotency_key' => $idempotencyKey],
            [
                'order_id' => $order->id,
                'method' => PaymentMethod::ShamCash,
                'status' => PaymentAttemptStatus::PendingVerification,
                'currency' => $order->currency,
                'amount' => $order->grand_total,
                'reference' => $reference,
            ],
        );
    }

    public function verify(PaymentAttempt $attempt, User $actor): Payment
    {
        return DB::transaction(function () use ($attempt, $actor): Payment {
            $lockedAttempt = PaymentAttempt::query()->with('order')->lockForUpdate()->findOrFail($attempt->id);
            $payment = Payment::query()->where('idempotency_key', $lockedAttempt->idempotency_key)->first();

            if ($payment !== null) {
                return $payment;
            }

            if ($lockedAttempt->status !== PaymentAttemptStatus::PendingVerification) {
                throw new DomainException('Only pending payment attempts can be verified.');
            }

            $order = Order::query()->lockForUpdate()->findOrFail($lockedAttempt->order_id);
            $payment = $order->payments()->create([
                'payment_number' => $this->numbers->next('payment', 'PAY'),
                'direction' => 'incoming',
                'method' => $lockedAttempt->method,
                'status' => PaymentStatus::Completed,
                'currency' => $lockedAttempt->currency,
                'amount' => $lockedAttempt->amount,
                'reference' => $lockedAttempt->reference,
                'idempotency_key' => $lockedAttempt->idempotency_key,
                'paid_at' => now(),
                'created_by' => $actor->id,
                'notes' => 'Sham Cash payment verified for storefront order.',
            ]);

            $lockedAttempt->update([
                'status' => PaymentAttemptStatus::Verified,
                'verified_by' => $actor->id,
                'verified_at' => now(),
            ]);
            $order->update(['payment_status' => PaymentStatus::Paid]);
            $this->audit->record('storefront.payment_verified', $payment, $actor, newValues: [
                'order_id' => $order->id,
                'amount' => $payment->amount,
                'method' => $payment->method->value,
                'reference' => $payment->reference,
            ], request: request());

            return $payment;
        }, attempts: 3);
    }

    public function reject(PaymentAttempt $attempt, User $actor, string $reason): PaymentAttempt
    {
        return DB::transaction(function () use ($attempt, $actor, $reason): PaymentAttempt {
            $lockedAttempt = PaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            if ($lockedAttempt->status === PaymentAttemptStatus::Rejected) {
                return $lockedAttempt;
            }

            if ($lockedAttempt->status !== PaymentAttemptStatus::PendingVerification) {
                throw new DomainException('Only pending payment attempts can be rejected.');
            }

            $lockedAttempt->update([
                'status' => PaymentAttemptStatus::Rejected,
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'rejection_reason' => $reason,
            ]);
            $lockedAttempt->order()->update(['payment_status' => PaymentStatus::Unpaid]);
            $this->audit->record('storefront.payment_rejected', $lockedAttempt, $actor, newValues: [
                'order_id' => $lockedAttempt->order_id,
                'reason' => $reason,
            ], request: request());

            return $lockedAttempt->refresh();
        }, attempts: 3);
    }
}

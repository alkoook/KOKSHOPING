<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class PaymentService
{
    public function __construct(private DocumentNumberService $numbers, private AuditService $audit) {}

    public function register(
        SalesInvoice|PurchaseInvoice $invoice,
        string $amount,
        PaymentMethod $method,
        User $actor,
        string $paidAt,
        ?string $reference = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): Payment {
        return DB::transaction(function () use ($invoice, $amount, $method, $actor, $paidAt, $reference, $notes, $idempotencyKey): Payment {
            if ($idempotencyKey !== null) {
                $existing = Payment::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $lockedInvoice = $invoice->newQuery()->lockForUpdate()->findOrFail($invoice->getKey());

            if ($lockedInvoice->status !== DocumentStatus::Posted) {
                throw new DomainException('Payments can only be recorded against posted invoices.');
            }

            if (bccomp($amount, '0', 4) <= 0) {
                throw new DomainException('Payment amount must be greater than zero.');
            }

            $outstanding = bcsub($lockedInvoice->grand_total, $lockedInvoice->paid_total, 4);

            if (bccomp($amount, $outstanding, 4) > 0) {
                throw new DomainException('Payment amount exceeds the invoice outstanding balance.');
            }

            $newPaidTotal = bcadd($lockedInvoice->paid_total, $amount, 4);
            $paymentStatus = bccomp($newPaidTotal, $lockedInvoice->grand_total, 4) === 0
                ? PaymentStatus::Paid
                : PaymentStatus::PartiallyPaid;

            $payment = $lockedInvoice->payments()->create([
                'payment_number' => $this->numbers->next('payment', 'PAY'),
                'direction' => $lockedInvoice instanceof SalesInvoice ? 'incoming' : 'outgoing',
                'method' => $method,
                'status' => PaymentStatus::Completed,
                'currency' => $lockedInvoice->currency,
                'amount' => $amount,
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'paid_at' => $paidAt,
                'created_by' => $actor->id,
                'notes' => $notes,
            ]);

            $lockedInvoice->update(['paid_total' => $newPaidTotal, 'payment_status' => $paymentStatus]);
            $this->audit->record('payment.recorded', $payment, $actor, newValues: $payment->only(['payment_number', 'direction', 'method', 'currency', 'amount', 'payable_type', 'payable_id']), request: request());

            return $payment;
        }, attempts: 3);
    }

    public function refundSale(
        SalesInvoice $invoice,
        string $amount,
        PaymentMethod $method,
        User $actor,
        string $paidAt,
        ?string $reference = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): Payment {
        return DB::transaction(function () use ($invoice, $amount, $method, $actor, $paidAt, $reference, $notes, $idempotencyKey): Payment {
            if ($idempotencyKey !== null) {
                $existing = Payment::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $lockedInvoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status !== DocumentStatus::Posted || bccomp($amount, '0', 4) <= 0) {
                throw new DomainException('A positive refund can only be recorded against a posted sales invoice.');
            }

            $refundable = bcsub($lockedInvoice->paid_total, $lockedInvoice->refunded_total, 4);

            if (bccomp($amount, $refundable, 4) > 0) {
                throw new DomainException('Refund amount exceeds net payments received.');
            }

            $newRefundedTotal = bcadd($lockedInvoice->refunded_total, $amount, 4);
            $payment = $lockedInvoice->payments()->create([
                'payment_number' => $this->numbers->next('refund', 'REF'),
                'direction' => 'outgoing',
                'method' => $method,
                'status' => PaymentStatus::Completed,
                'currency' => $lockedInvoice->currency,
                'amount' => $amount,
                'reference' => $reference,
                'idempotency_key' => $idempotencyKey,
                'paid_at' => $paidAt,
                'created_by' => $actor->id,
                'notes' => $notes,
            ]);
            $lockedInvoice->update([
                'refunded_total' => $newRefundedTotal,
                'payment_status' => bccomp($newRefundedTotal, $lockedInvoice->paid_total, 4) === 0
                    ? PaymentStatus::Refunded
                    : PaymentStatus::PartiallyRefunded,
            ]);
            $this->audit->record('sales_invoice.refunded', $payment, $actor, newValues: $payment->only(['payment_number', 'currency', 'amount', 'payable_id']), request: request());

            return $payment;
        }, attempts: 3);
    }
}

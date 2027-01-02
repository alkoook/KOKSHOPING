<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Models\AccountingConfiguration;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\SettlementPayment;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class StorefrontAdvanceRefundService
{
    public function __construct(
        private AccountingControlAccountService $controls,
        private TreasuryService $treasury,
        private DocumentNumberService $numbers,
        private AuditService $audit,
    ) {}

    public function confirmExternalRefund(Order $order, User $actor, string $externalReference, bool $externalTransferConfirmed): Payment
    {
        if (! $actor->can('orders.update') || ! $actor->can('accounting.payments.manage') || ! $actor->can('accounting.treasury.manage')) {
            throw new DomainException('ليس لديك صلاحية اعتماد رد مقدم الدفع من الخزينة.');
        }

        if (! $externalTransferConfirmed || mb_strlen(trim($externalReference)) < 4) {
            throw new DomainException('يجب تأكيد تنفيذ التحويل الخارجي وإدخال مرجعه قبل تسجيل الاسترداد.');
        }

        return DB::transaction(function () use ($order, $actor, $externalReference): Payment {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $refundKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, 'storefront-advance-refund:'.$lockedOrder->id)->toString();
            $existing = Payment::query()->where('idempotency_key', $refundKey)->lockForUpdate()->first();

            if ($existing !== null) {
                if ($existing->reference !== trim($externalReference) || $lockedOrder->payment_status !== PaymentStatus::Refunded) {
                    throw new DomainException('يوجد استرداد سابق بمرجع مختلف أو حالة غير متسقة.');
                }

                return $existing;
            }

            if ($lockedOrder->status !== OrderStatus::Cancelled || $lockedOrder->payment_method !== PaymentMethod::ShamCash || $lockedOrder->salesInvoice()->exists()) {
                throw new DomainException('رد المقدم متاح فقط لطلب Sham Cash ملغى دون فاتورة معترف بها.');
            }

            $attempt = PaymentAttempt::query()->where('order_id', $lockedOrder->id)->where('status', PaymentAttemptStatus::Verified)->lockForUpdate()->first();
            $originalPayment = $attempt === null ? null : Payment::query()->where('idempotency_key', $attempt->idempotency_key)->lockForUpdate()->first();
            $settlement = $originalPayment?->settlement_payment_id === null ? null : SettlementPayment::query()->lockForUpdate()->find($originalPayment->settlement_payment_id);

            if ($attempt === null || $settlement === null || $settlement->status !== 'posted' || $settlement->allocations()->exists()
                || bccomp((string) $settlement->unapplied_amount, (string) $settlement->normalized_amount, 4) !== 0
                || $settlement->currency_code !== $lockedOrder->currency) {
                throw new DomainException('دفعة Sham Cash ليست مقدماً محققاً وغير مخصص بالكامل؛ أوقف الاسترداد للمطابقة.');
            }

            $functionalCurrency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
            if ($settlement->currency_code !== $functionalCurrency) {
                throw new DomainException('رد مقدم بعملة غير وظيفية يتطلب معالجة فرق صرف معتمدة قبل التسجيل.');
            }

            $payment = $lockedOrder->payments()->create([
                'payment_number' => $this->numbers->next('payment', 'PAY'),
                'direction' => 'outgoing', 'method' => PaymentMethod::ShamCash,
                'status' => PaymentStatus::Completed, 'currency' => $settlement->currency_code,
                'amount' => $attempt->amount, 'reference' => trim($externalReference),
                'refunded_settlement_payment_id' => $settlement->id,
                'idempotency_key' => $refundKey, 'paid_at' => now(),
                'created_by' => $actor->id, 'notes' => 'استرداد مقدم بعد تأكيد التحويل الخارجي للطلب '.$lockedOrder->order_number,
            ]);
            $movement = $this->treasury->withdraw(
                $settlement->treasuryAccount,
                (string) $attempt->amount,
                today()->toDateString(),
                $this->controls->account(ControlAccountPurpose::CustomerAdvances),
                $actor,
                $refundKey,
                $settlement->currency_code === 'SYP' ? SypDenomination::New : null,
                'استرداد مقدم طلب '.$lockedOrder->order_number.'؛ مرجع التحويل '.$externalReference,
                $payment,
            );
            $settlement->update(['status' => 'refunded', 'unapplied_amount' => '0.0000', 'unapplied_functional_amount' => '0.0000']);
            $lockedOrder->update(['payment_status' => PaymentStatus::Refunded]);
            $this->audit->record('storefront.advance_refunded_after_external_transfer', $payment, $actor, newValues: [
                'order_id' => $lockedOrder->id, 'treasury_movement_id' => $movement->id,
                'external_reference' => trim($externalReference),
            ], request: request());

            return $payment;
        }, attempts: 3);
    }
}

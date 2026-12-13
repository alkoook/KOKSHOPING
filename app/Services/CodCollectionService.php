<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\FundOwnership;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\ShippingMethod;
use App\Models\TreasuryAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class CodCollectionService
{
    public function __construct(private PaymentService $payments, private AuditService $audit, private CurrencyConversionService $conversion, private OrderService $orders) {}

    public function deliverAndCollectForStore(Order $order, TreasuryAccount $storeAccount, string $amount, User $actor, string $idempotencyKey, ?SypDenomination $denomination = null): Payment
    {
        return DB::transaction(function () use ($order, $storeAccount, $amount, $actor, $idempotencyKey, $denomination): Payment {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->status === OrderStatus::Shipped) {
                if ($lockedOrder->deliveryAssignment()->whereNotNull('active_order_id')->exists()) {
                    throw new DomainException('اعتمد نتيجة التوصيل المسجلة للمندوب أولاً، ثم أكّد قبض المتجر.');
                }

                if (! $actor->can('sales.create')) {
                    throw new DomainException('يلزم تصريح ترحيل البيع لتأكيد التسليم والتحصيل معاً.');
                }

                $lockedOrder = $this->orders->transition($lockedOrder, OrderStatus::Delivered, $actor);
            }

            return $this->collectForStore($lockedOrder, $storeAccount, $amount, $actor, $idempotencyKey, $denomination);
        }, attempts: 3);
    }

    public function collectForStore(Order $order, TreasuryAccount $storeAccount, string $amount, User $actor, string $idempotencyKey, ?SypDenomination $denomination = null): Payment
    {
        if (! $actor->can('orders.update') || (! $actor->can('sales.create') && ! $actor->can('accounting.payments.manage'))) {
            throw new DomainException('لا تملك صلاحية تسجيل قبض هذا الطلب.');
        }

        if (! Str::isUuid($idempotencyKey)) {
            throw new DomainException('معرّف عملية القبض غير صالح.');
        }

        return DB::transaction(function () use ($order, $storeAccount, $amount, $actor, $idempotencyKey, $denomination): Payment {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $invoice = SalesInvoice::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->first();
            $account = TreasuryAccount::query()->lockForUpdate()->findOrFail($storeAccount->id);

            if ($lockedOrder->status !== OrderStatus::Delivered || $lockedOrder->payment_method !== PaymentMethod::CashOnDelivery
                || $invoice?->status !== DocumentStatus::Posted || ! $account->is_active
                || $account->type !== TreasuryAccountType::Cashbox || $account->fund_ownership !== FundOwnership::Platform
                || $account->currency_code !== $lockedOrder->currency) {
                throw new DomainException('يتطلب القبض طلباً مسلّماً وفاتورة مرحّلة وصندوق متجر نشطاً بعملة الطلب.');
            }

            $existing = Payment::query()->where('idempotency_key', $idempotencyKey)->first();
            $paidAt = $existing?->paid_at?->toDateTimeString() ?? now()->toDateTimeString();
            $payment = $this->payments->registerInvoicePayment(
                $invoice,
                $account,
                $amount,
                PaymentMethod::CashOnDelivery,
                $actor,
                $paidAt,
                $idempotencyKey,
                $denomination,
                null,
                'قبض فعلي في صندوق المتجر للطلب '.$lockedOrder->order_number,
            );

            $invoice->refresh();
            $lockedOrder->update(['payment_status' => $invoice->payment_status]);
            if ($existing === null) {
                $this->audit->record('order.cod_collected_in_store', $lockedOrder, $actor, newValues: [
                    'payment_id' => $payment->id,
                    'treasury_account_id' => $account->id,
                    'amount' => $amount,
                    'denomination' => $denomination?->value,
                ], request: request());
            }

            return $payment;
        }, attempts: 3);
    }

    public function collectForAssignedCourier(Order $order, User $actor, ?string $externalReference = null): Payment
    {
        if ($order->shipping_method_id !== null && ShippingMethod::query()->whereKey($order->shipping_method_id)->whereNotNull('delivery_company_id')->exists()) {
            throw new DomainException('تحصيل شركة التوصيل المسجلة يُنقل إلى ذمتها؛ لا تستخدم خزينة عهدة مندوب لهذا الطلب.');
        }
        $assignment = $order->deliveryAssignment()->with('courier')->first();
        if ($assignment?->status !== 'confirmed' || ! $assignment->courier?->is_active) {
            throw new DomainException('لا يوجد تسليم مؤكد لمندوب نشط؛ راجع تكليف الطلب قبل اعتماد التحصيل.');
        }

        $account = $assignment->courier->treasuryAccounts()->wherePivot('currency_code', $order->currency)->first();
        if ($account === null) {
            throw new DomainException('عهدة المندوب بعملة الطلب غير مهيأة؛ راجع بيانات المندوب.');
        }

        $reference = trim($externalReference ?? '') ?: 'DLV-'.$assignment->id;

        return $this->collect($order, $account, $actor, $reference);
    }

    public function collect(Order $order, TreasuryAccount $courierAccount, User $actor, string $receiptReference, ?SypDenomination $denomination = null, ?string $cashAmount = null): Payment
    {
        if ($order->shipping_method_id !== null && ShippingMethod::query()->whereKey($order->shipping_method_id)->whereNotNull('delivery_company_id')->exists()) {
            throw new DomainException('تحصيل شركة التوصيل المسجلة يُنقل إلى ذمتها؛ لا تستخدم خزينة عهدة مندوب لهذا الطلب.');
        }
        if (! $actor->can('orders.update') || (! $actor->can('sales.create') && ! $actor->can('accounting.payments.manage'))) {
            throw new DomainException('ليس لديك صلاحية اعتماد تحصيل الدفع عند التسليم.');
        }

        if (mb_strlen(trim($receiptReference)) < 4) {
            throw new DomainException('يلزم مرجع تحصيل موثق من المندوب.');
        }

        return DB::transaction(function () use ($order, $courierAccount, $actor, $receiptReference, $denomination, $cashAmount): Payment {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $invoice = SalesInvoice::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->first();
            $account = TreasuryAccount::query()->lockForUpdate()->findOrFail($courierAccount->id);

            if ($lockedOrder->status !== OrderStatus::Delivered
                || $lockedOrder->payment_method !== PaymentMethod::CashOnDelivery
                || $invoice?->status !== DocumentStatus::Posted
                || $account->type !== TreasuryAccountType::Courier
                || ! $account->is_active
                || $account->currency_code !== $invoice->currency) {
                throw new DomainException('يلزم طلب مسلّم وفاتورة مرحّلة وحساب عهدة مندوب نشط بالعملة نفسها.');
            }

            $assignment = $lockedOrder->deliveryAssignment;
            if ($assignment !== null && ($assignment->courier_id === null
                || ! DB::table('courier_treasury_accounts')->where('courier_id', $assignment->courier_id)->where('treasury_account_id', $account->id)->exists())) {
                throw new DomainException('حساب العهدة لا يخص المندوب المكلف بهذا الطلب.');
            }

            $paymentKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, 'cod-collection:'.$lockedOrder->id)->toString();
            $existing = Payment::query()->where('idempotency_key', $paymentKey)->first();

            if ($existing !== null) {
                if ($existing->reference !== trim($receiptReference) || $existing->settlementPayment?->treasury_account_id !== $account->id
                    || ($cashAmount !== null && bccomp((string) $existing->amount, $cashAmount, 4) !== 0)
                    || ($denomination !== null && $existing->settlementPayment?->syp_denomination !== $denomination)) {
                    throw new DomainException('سُجل تحصيل سابق لهذا الطلب بمرجع أو عهدة مختلفين.');
                }

                return $existing;
            }

            $due = bcsub((string) $invoice->grand_total, (string) $invoice->paid_total, 4);
            $paymentDenomination = $invoice->currency === 'SYP' ? ($denomination ?? SypDenomination::New) : null;
            $originalCash = $cashAmount ?? ($paymentDenomination === SypDenomination::Old ? bcmul($due, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4) : $due);
            $normalizedCash = $paymentDenomination === null ? $this->conversion->amount($originalCash) : $this->conversion->normalizeSyp($originalCash, $paymentDenomination);
            if (bccomp($normalizedCash, $due, 4) !== 0 || bccomp($due, '0', 4) <= 0) {
                throw new DomainException('المبلغ النقدي لا يطابق رصيد الفاتورة المطلوب تحصيله.');
            }

            $payment = $this->payments->registerInvoicePayment(
                $invoice,
                $account,
                $originalCash,
                PaymentMethod::CashOnDelivery,
                $actor,
                now()->toDateTimeString(),
                $paymentKey,
                $paymentDenomination,
                trim($receiptReference),
                'تحصيل مندوب محفوظ في عهدته حتى التسوية الفعلية للطلب '.$lockedOrder->order_number,
            );

            $lockedOrder->update(['payment_status' => PaymentStatus::Paid]);
            $this->audit->record('order.cod_collected_in_courier_custody', $lockedOrder, $actor, newValues: [
                'payment_id' => $payment->id,
                'courier_treasury_account_id' => $account->id,
                'amount' => $originalCash,
                'denomination' => $paymentDenomination?->value,
            ], request: request());

            return $payment;
        }, attempts: 3);
    }
}

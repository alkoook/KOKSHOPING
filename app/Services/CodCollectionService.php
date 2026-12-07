<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Models\TreasuryAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class CodCollectionService
{
    public function __construct(private PaymentService $payments, private AuditService $audit) {}

    public function collect(Order $order, TreasuryAccount $courierAccount, User $actor, string $receiptReference): Payment
    {
        if (! $actor->can('orders.update') || (! $actor->can('sales.create') && ! $actor->can('accounting.payments.manage'))) {
            throw new DomainException('ليس لديك صلاحية اعتماد تحصيل الدفع عند التسليم.');
        }

        if (mb_strlen(trim($receiptReference)) < 4) {
            throw new DomainException('يلزم مرجع تحصيل موثق من المندوب.');
        }

        return DB::transaction(function () use ($order, $courierAccount, $actor, $receiptReference): Payment {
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

            $paymentKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, 'cod-collection:'.$lockedOrder->id)->toString();
            $existing = Payment::query()->where('idempotency_key', $paymentKey)->first();

            if ($existing !== null) {
                if ($existing->reference !== trim($receiptReference) || $existing->settlementPayment?->treasury_account_id !== $account->id) {
                    throw new DomainException('سُجل تحصيل سابق لهذا الطلب بمرجع أو عهدة مختلفين.');
                }

                return $existing;
            }

            $due = bcsub((string) $invoice->grand_total, (string) $invoice->paid_total, 4);
            if (bccomp($due, '0', 4) <= 0) {
                throw new DomainException('الفاتورة مسددة بالفعل؛ لا يجوز تحصيلها مرة ثانية.');
            }

            $payment = $this->payments->registerInvoicePayment(
                $invoice,
                $account,
                $due,
                PaymentMethod::CashOnDelivery,
                $actor,
                now()->toDateTimeString(),
                $paymentKey,
                $invoice->currency === 'SYP' ? SypDenomination::New : null,
                trim($receiptReference),
                'تحصيل مندوب محفوظ في عهدته حتى التسوية الفعلية للطلب '.$lockedOrder->order_number,
            );

            $lockedOrder->update(['payment_status' => PaymentStatus::Paid]);
            $this->audit->record('order.cod_collected_in_courier_custody', $lockedOrder, $actor, newValues: [
                'payment_id' => $payment->id,
                'courier_treasury_account_id' => $account->id,
                'amount' => $due,
            ], request: request());

            return $payment;
        }, attempts: 3);
    }
}

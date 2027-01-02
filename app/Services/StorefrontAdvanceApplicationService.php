<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\SypDenomination;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Models\StockMovement;
use App\Models\User;
use DomainException;
use Ramsey\Uuid\Uuid;

class StorefrontAdvanceApplicationService
{
    public function __construct(private PaymentService $payments) {}

    public function assertSafeOrderLink(SalesInvoice $invoice): void
    {
        if ($invoice->order_id === null) {
            return;
        }

        $order = Order::query()->lockForUpdate()->findOrFail($invoice->order_id);

        if ($order->customer_id !== $invoice->customer_id || strtoupper($order->currency) !== strtoupper($invoice->currency)) {
            throw new DomainException('لا يمكن ربط فاتورة بطلب لعميل أو عملة مختلفة.');
        }

        if (strtoupper($invoice->currency) === 'SYP' && $invoice->syp_denomination !== SypDenomination::New) {
            throw new DomainException('لا يمكن تخصيص دفعة المتجر بالليرة الجديدة إلى فاتورة بتسمية ليرة مختلفة.');
        }

        if ($order->items()->exists()) {
            if ($order->status !== OrderStatus::Delivered
                || $order->source_warehouse_id !== $invoice->warehouse_id
                || bccomp((string) $order->grand_total, (string) $invoice->grand_total, 4) !== 0
                || bccomp((string) $order->subtotal, (string) $invoice->subtotal, 4) !== 0
                || bccomp((string) $order->discount_total, (string) $invoice->discount_total, 4) !== 0
                || bccomp((string) $order->tax_total, (string) $invoice->tax_total, 4) !== 0
                || bccomp((string) $order->shipping_total, (string) $invoice->shipping_total, 4) !== 0) {
                throw new DomainException('بيانات الفاتورة لا تطابق الطلب المسلّم؛ أوقف التحويل.');
            }

            if (StockMovement::query()->where('reference_type', $order->getMorphClass())->where('reference_id', $order->id)->exists()) {
                throw new DomainException('للطلب خصم مخزون تاريخي؛ يلزم تسوية موثقة قبل تحويله لمنع الخصم مرتين.');
            }

            $orderItems = $order->items()->orderBy('product_variant_id')->get();
            $invoiceItems = $invoice->items()->orderBy('product_variant_id')->get();
            if ($orderItems->count() !== $invoiceItems->count()) {
                throw new DomainException('عدد بنود الطلب والفاتورة غير متطابق.');
            }

            foreach ($orderItems as $index => $orderItem) {
                $invoiceItem = $invoiceItems[$index];
                if ($orderItem->product_variant_id !== $invoiceItem->product_variant_id
                    || bccomp((string) $orderItem->quantity, (string) $invoiceItem->quantity, 4) !== 0
                    || bccomp((string) $orderItem->unit_price, (string) $invoiceItem->unit_price, 4) !== 0
                    || bccomp((string) $orderItem->discount_total, (string) $invoiceItem->discount_total, 4) !== 0
                    || bccomp((string) $orderItem->line_total, (string) $invoiceItem->line_total, 4) !== 0) {
                    throw new DomainException('بنود الفاتورة لا تطابق لقطة الطلب الأصلية.');
                }
            }
        }
    }

    public function apply(SalesInvoice $invoice, User $actor, ?string $allocatedOn = null): void
    {
        if ($invoice->order_id === null) {
            return;
        }

        $openItem = OpenItem::query()
            ->where('source_type', $invoice->getMorphClass())
            ->where('source_id', $invoice->id)
            ->lockForUpdate()
            ->firstOrFail();

        $attempts = PaymentAttempt::query()
            ->where('order_id', $invoice->order_id)
            ->where('status', PaymentAttemptStatus::Verified)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($attempts as $attempt) {
            $openItem->refresh();

            if (bccomp((string) $openItem->outstanding_amount, '0', 4) <= 0) {
                break;
            }

            $operationalPayment = Payment::query()
                ->where('idempotency_key', $attempt->idempotency_key)
                ->lockForUpdate()
                ->first();

            if ($operationalPayment === null || $operationalPayment->settlement_payment_id === null) {
                throw new DomainException('دفعة الطلب المؤكدة غير مكتملة محاسبياً؛ أوقف تخصيص المقدّم.');
            }

            $settlement = SettlementPayment::query()->lockForUpdate()->findOrFail($operationalPayment->settlement_payment_id);

            if ($settlement->currency_code !== strtoupper($invoice->currency)
                || $settlement->party_type !== $invoice->customer->getMorphClass()
                || (string) $settlement->party_id !== (string) $invoice->customer_id) {
                throw new DomainException('لا تتطابق دفعة الطلب مع عميل الفاتورة وعملتها.');
            }

            if (bccomp((string) $settlement->unapplied_amount, '0', 4) <= 0) {
                continue;
            }

            $amount = bccomp((string) $settlement->unapplied_amount, (string) $openItem->outstanding_amount, 4) <= 0
                ? (string) $settlement->unapplied_amount
                : (string) $openItem->outstanding_amount;
            $allocationKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, "storefront-advance:{$attempt->id}:invoice:{$invoice->id}")->toString();

            $this->payments->allocateAdvance($settlement, [[
                'open_item' => $openItem,
                'payment_amount' => $amount,
                'document_amount' => $amount,
                'idempotency_key' => $allocationKey,
            ]], $allocatedOn ?? now()->toDateString(), $actor);
        }
    }
}

<?php

namespace App\Services;

use App\Enums\FulfillmentMode;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\StockMovement;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class OrderService
{
    public function __construct(
        private InventoryService $inventory,
        private SupplierFulfillmentService $supplierFulfillment,
        private AdminNotificationService $notifications,
        private InvoiceCreationService $invoices,
        private SalesInvoiceService $sales,
        private InventoryValuationService $valuation,
        private OrderDeliveryCollectionService $collection,
    ) {}

    public function transition(Order $order, OrderStatus $status, User $actor, ?string $notes = null): Order
    {
        if (! $actor->is_active || ! $actor->can('orders.update')) {
            throw new DomainException('لا تملك صلاحية تعديل مرحلة الطلب.');
        }

        return DB::transaction(function () use ($order, $status, $actor, $notes): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $previousStatus = $lockedOrder->status;

            if ($status === OrderStatus::Delivered && ! $actor->can('sales.create')) {
                throw new DomainException('تسليم الطلب يتطلب صلاحية اعتماد فاتورة البيع والتحصيل.');
            }
            if ($status === OrderStatus::Delivered && $previousStatus === OrderStatus::Delivered) {
                $invoice = $lockedOrder->salesInvoice()->lockForUpdate()->first();
                if ($invoice === null || $lockedOrder->payment_status !== PaymentStatus::Paid) {
                    throw new DomainException('راجع الطلب المسلّم سابقاً من إجراء التسوية التاريخية.');
                }
                $this->collection->assertSettled($lockedOrder, $invoice);

                return $lockedOrder;
            }

            if (! $previousStatus->canTransitionTo($status)) {
                throw new DomainException('لا يمكن نقل الطلب من مرحلته الحالية إلى المرحلة المطلوبة.');
            }

            $lockedOrder->load(['items.variant.product', 'warehouse']);
            if (in_array($status, [OrderStatus::Shipped, OrderStatus::Delivered], true)) {
                $this->supplierFulfillment->assertReadyForDispatch($lockedOrder);
            }
            if ($status === OrderStatus::Cancelled && $lockedOrder->items()->whereHas('supplierProcurements')->exists()) {
                throw new DomainException('لا يمكن إلغاء طلب سُجّل له شراء من المورد قبل تسوية البضاعة والتكلفة مع المورد؛ لا يُعاد المخزون أو يُنشأ رد مالي تلقائياً.');
            }
            $this->applyInventoryTransition($lockedOrder, $previousStatus, $status, $actor);

            $timestamps = match ($status) {
                OrderStatus::Confirmed => ['confirmed_at' => now()],
                OrderStatus::Delivered => ['fulfilled_at' => now()],
                OrderStatus::Cancelled => ['cancelled_at' => now()],
                default => [],
            };

            $lockedOrder->update(['status' => $status, ...$timestamps]);

            if ($status === OrderStatus::Delivered && ! $lockedOrder->items()->exists()) {
                throw new DomainException('لا يمكن تسليم طلب متجر بلا بنود وفاتورة مالية.');
            }

            if ($status === OrderStatus::Delivered) {
                $invoice = $this->invoices->createFromDeliveredOrder($lockedOrder, $actor);
                $invoice = $this->sales->post($invoice, $actor, true);
                $this->collection->collect($lockedOrder, $invoice, $actor);
            }

            $lockedOrder->statusHistory()->create([
                'from_status' => $previousStatus,
                'to_status' => $status,
                'changed_by' => $actor->id,
                'notes' => $notes,
            ]);

            $this->notifications->publish("order.status:{$lockedOrder->id}:{$status->value}", 'general', 'تحديث حالة طلب', "الطلب {$lockedOrder->order_number}: {$status->label()}", 'admin.orders.show', $lockedOrder->id, 'order_status');

            return $lockedOrder->refresh();
        }, attempts: 3);
    }

    public function confirmFailedShipmentReceipt(Order $order, User $actor, string $inspection, string $notes): Order
    {
        if (! $actor->can('orders.update')) {
            throw new DomainException('ليس لديك صلاحية اعتماد استلام الشحنة المرتجعة.');
        }

        if (! in_array($inspection, ['sellable', 'damaged'], true) || mb_strlen(trim($notes)) < 10) {
            throw new DomainException('يلزم إثبات الاستلام وفحص البضاعة وتوثيق النتيجة بعشرة أحرف على الأقل.');
        }
        if ($inspection === 'damaged' && (! $actor->can('inventory.adjust') || ! $actor->can('accounting.control-accounts.post'))) {
            throw new DomainException('شطب بضاعة تالفة يتطلب صلاحيات تعديل المخزون والترحيل الرقابي.');
        }

        return DB::transaction(function () use ($order, $actor, $inspection, $notes): Order {
            $lockedOrder = Order::query()->with(['items.variant.product', 'warehouse'])->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status !== OrderStatus::FailedDelivery) {
                throw new DomainException('لا يمكن اعتماد استلام شحنة لم تُسجل حالة فشل تسليمها.');
            }

            if ($inspection === 'sellable') {
                $this->applyInventoryTransition($lockedOrder, OrderStatus::FailedDelivery, OrderStatus::Cancelled, $actor);
            } else {
                if ($lockedOrder->warehouse === null || $lockedOrder->items->contains(fn ($item): bool => $item->variant?->product?->fulfillment_mode === FulfillmentMode::SupplierSourced)) {
                    throw new DomainException('يلزم تحديد ملكية البضاعة الموردة ومصدر المخزون قبل شطب هذا الطرد.');
                }
                foreach ($lockedOrder->items as $item) {
                    $variant = $item->variant;
                    if ($variant === null || ! $variant->track_inventory || ! $variant->product->track_inventory) {
                        throw new DomainException('يتطلب شطب الطرد ربط كل بند بمخزون مملوك وقابل للتقييم.');
                    }
                    if (StockMovement::query()->where('reference_type', $lockedOrder->getMorphClass())->where('reference_id', $lockedOrder->id)->exists()) {
                        throw new DomainException('للطلب حركة مخزون تاريخية؛ راجعها قبل شطب الطرد لمنع العكس المزدوج.');
                    }
                    $this->inventory->releaseReservation($variant, $lockedOrder->warehouse, (string) $item->quantity);
                    $this->valuation->writeOff($variant, $lockedOrder->warehouse, (string) $item->quantity, InventoryMovementType::Damage,
                        'تلف طرد الطلب '.$lockedOrder->order_number.': '.trim($notes), $actor,
                        Uuid::uuid5(Uuid::NAMESPACE_DNS, "failed-parcel-damage:{$lockedOrder->id}:{$item->id}")->toString());
                }
            }
            $lockedOrder->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);
            $lockedOrder->statusHistory()->create([
                'from_status' => OrderStatus::FailedDelivery,
                'to_status' => OrderStatus::Cancelled,
                'changed_by' => $actor->id,
                'notes' => 'استلام وفحص: '.($inspection === 'sellable' ? 'صالح للبيع' : 'تالف ومشطوب').'. '.trim($notes),
            ]);

            return $lockedOrder->refresh();
        }, attempts: 3);
    }

    private function applyInventoryTransition(Order $order, OrderStatus $from, OrderStatus $to, User $actor): void
    {
        if ($to === OrderStatus::Cancelled) {
            $this->supplierFulfillment->releaseOrderReservations($order, $actor);
        }

        if ($order->warehouse === null) {
            return;
        }

        foreach ($order->items as $item) {
            $variant = $item->variant;

            if ($variant?->product?->fulfillment_mode === FulfillmentMode::SupplierSourced) {
                continue;
            }

            if ($variant === null || ! $variant->track_inventory || ! $variant->product->track_inventory) {
                continue;
            }

            if ($to === OrderStatus::Cancelled && in_array($from, [OrderStatus::Pending, OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::FailedDelivery], true)) {
                if (StockMovement::query()->where('reference_type', $order->getMorphClass())->where('reference_id', $order->id)->exists()) {
                    throw new DomainException('للطلب حركة مخزون تاريخية؛ راجعها قبل إلغاء الحجز لمنع عكس مزدوج.');
                }

                $this->inventory->releaseReservation($variant, $order->warehouse, (string) $item->quantity);
            }
        }
    }
}

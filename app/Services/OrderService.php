<?php

namespace App\Services;

use App\Enums\FulfillmentMode;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\StockMovement;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function __construct(
        private InventoryService $inventory,
        private SupplierFulfillmentService $supplierFulfillment,
        private AdminNotificationService $notifications,
        private InvoiceCreationService $invoices,
        private SalesInvoiceService $sales,
    ) {}

    public function transition(Order $order, OrderStatus $status, User $actor, ?string $notes = null): Order
    {
        return DB::transaction(function () use ($order, $status, $actor, $notes): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $previousStatus = $lockedOrder->status;

            if (! $previousStatus->canTransitionTo($status)) {
                throw new DomainException("Order cannot transition from {$previousStatus->value} to {$status->value}.");
            }

            $lockedOrder->load(['items.variant.product', 'warehouse']);
            if (in_array($status, [OrderStatus::Shipped, OrderStatus::Delivered], true)) {
                $this->supplierFulfillment->assertReadyForDispatch($lockedOrder);
            }
            $this->applyInventoryTransition($lockedOrder, $previousStatus, $status, $actor);

            $timestamps = match ($status) {
                OrderStatus::Confirmed => ['confirmed_at' => now()],
                OrderStatus::Delivered => ['fulfilled_at' => now()],
                OrderStatus::Cancelled => ['cancelled_at' => now()],
                default => [],
            };

            $lockedOrder->update(['status' => $status, ...$timestamps]);

            if ($status === OrderStatus::Delivered && $lockedOrder->channel === 'storefront' && ! $lockedOrder->items()->exists()) {
                throw new DomainException('لا يمكن تسليم طلب متجر بلا بنود وفاتورة مالية.');
            }

            if ($status === OrderStatus::Delivered && $lockedOrder->channel === 'storefront' && $lockedOrder->items()->exists()) {
                if (! $actor->can('sales.create')) {
                    throw new DomainException('تسليم الطلب يتطلب صلاحية إنشاء فاتورة البيع.');
                }

                $invoice = $this->invoices->createFromDeliveredOrder($lockedOrder, $actor);
                $this->sales->post($invoice, $actor, true);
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

        if ($inspection !== 'sellable' || mb_strlen(trim($notes)) < 10) {
            throw new DomainException('يلزم إثبات استلام الشحنة وفحصها مع وصف من 10 أحرف على الأقل. لا يُتاح تحرير مخزون تالف أو معزول قبل تسجيل معالجة تقييمه.');
        }

        return DB::transaction(function () use ($order, $actor, $notes): Order {
            $lockedOrder = Order::query()->with(['items.variant.product', 'warehouse'])->lockForUpdate()->findOrFail($order->id);

            if ($lockedOrder->status !== OrderStatus::FailedDelivery) {
                throw new DomainException('لا يمكن اعتماد استلام شحنة لم تُسجل حالة فشل تسليمها.');
            }

            $this->applyInventoryTransition($lockedOrder, OrderStatus::FailedDelivery, OrderStatus::Cancelled, $actor);
            $lockedOrder->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);
            $lockedOrder->statusHistory()->create([
                'from_status' => OrderStatus::FailedDelivery,
                'to_status' => OrderStatus::Cancelled,
                'changed_by' => $actor->id,
                'notes' => 'استلام وفحص: صالح للبيع. '.trim($notes),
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

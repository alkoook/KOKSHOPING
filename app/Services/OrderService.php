<?php

namespace App\Services;

use App\Enums\FulfillmentMode;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class OrderService
{
    public function __construct(private InventoryService $inventory, private SupplierFulfillmentService $supplierFulfillment, private AdminNotificationService $notifications) {}

    public function transition(Order $order, OrderStatus $status, User $actor, ?string $notes = null): Order
    {
        return DB::transaction(function () use ($order, $status, $actor, $notes): Order {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $previousStatus = $lockedOrder->status;

            if (! $previousStatus->canTransitionTo($status)) {
                throw new DomainException("Order cannot transition from {$previousStatus->value} to {$status->value}.");
            }

            $lockedOrder->load(['items.variant.product', 'warehouse']);
            $this->applyInventoryTransition($lockedOrder, $previousStatus, $status, $actor);

            $timestamps = match ($status) {
                OrderStatus::Confirmed => ['confirmed_at' => now()],
                OrderStatus::Delivered => ['fulfilled_at' => now()],
                OrderStatus::Cancelled => ['cancelled_at' => now()],
                default => [],
            };

            $lockedOrder->update(['status' => $status, ...$timestamps]);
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

            if ($to === OrderStatus::Confirmed) {
                $key = Uuid::uuid5(Uuid::NAMESPACE_DNS, "storefront-order:{$order->id}:variant:{$variant->id}:sale")->toString();
                $this->inventory->commitReservation($variant, $order->warehouse, $item->quantity, $order, $actor, $key);
            }

            if ($to === OrderStatus::Cancelled && $from === OrderStatus::Pending) {
                $this->inventory->releaseReservation($variant, $order->warehouse, $item->quantity);
            }

            if ($to === OrderStatus::Cancelled && in_array($from, [OrderStatus::Confirmed, OrderStatus::Processing], true)) {
                $key = Uuid::uuid5(Uuid::NAMESPACE_DNS, "storefront-order:{$order->id}:variant:{$variant->id}:cancel")->toString();
                $this->inventory->adjust(
                    $variant,
                    $order->warehouse,
                    $item->quantity,
                    InventoryMovementType::SaleReturn,
                    $order,
                    $actor,
                    'Restored inventory after storefront order cancellation.',
                    $key,
                );
            }
        }
    }
}

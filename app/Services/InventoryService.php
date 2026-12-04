<?php

namespace App\Services;

use App\Enums\InventoryMovementType;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class InventoryService
{
    public function __construct(private AuditService $audit, private AdminNotificationService $notifications) {}

    public function adjust(
        ProductVariant $variant,
        Warehouse $warehouse,
        string $quantityChange,
        InventoryMovementType $type,
        ?Model $reference = null,
        ?User $actor = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): StockMovement {
        return DB::transaction(function () use ($variant, $warehouse, $quantityChange, $type, $reference, $actor, $notes, $idempotencyKey): StockMovement {
            if ($idempotencyKey !== null) {
                $existing = StockMovement::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            InventoryLevel::query()->insertOrIgnore([
                'warehouse_id' => $warehouse->id,
                'product_variant_id' => $variant->id,
                'quantity' => 0,
                'reserved_quantity' => 0,
                'reorder_point' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $level = InventoryLevel::query()
                ->whereBelongsTo($warehouse)
                ->whereBelongsTo($variant, 'variant')
                ->lockForUpdate()
                ->firstOrFail();

            $quantityBefore = $level->quantity;
            $quantityAfter = bcadd($quantityBefore, $quantityChange, 4);

            if ($variant->track_inventory && bccomp($quantityAfter, '0', 4) < 0) {
                throw new DomainException("Insufficient inventory for SKU {$variant->sku}.");
            }

            $level->update(['quantity' => $quantityAfter]);

            if (bccomp($level->reorder_point, '0', 4) > 0 && bccomp($quantityBefore, $level->reorder_point, 4) > 0 && bccomp($quantityAfter, $level->reorder_point, 4) <= 0) {
                $this->notifications->publish("inventory.low:{$warehouse->id}:{$variant->id}:{$idempotencyKey}", 'general', 'تنبيه نقص مخزون', "الصنف {$variant->sku} وصل إلى حد إعادة الطلب في {$warehouse->name}", null, null, 'low_stock');
            }

            $movement = StockMovement::query()->create([
                'warehouse_id' => $warehouse->id,
                'product_variant_id' => $variant->id,
                'type' => $type,
                'quantity_change' => $quantityChange,
                'quantity_before' => $quantityBefore,
                'quantity_after' => $quantityAfter,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'idempotency_key' => $idempotencyKey,
                'created_by' => $actor?->id,
                'notes' => $notes,
                'occurred_at' => now(),
            ]);

            if ($type === InventoryMovementType::Adjustment || $type === InventoryMovementType::Damage || $type === InventoryMovementType::Loss) {
                $this->audit->record('inventory.adjusted', $movement, $actor, oldValues: ['quantity' => $quantityBefore], newValues: ['quantity' => $quantityAfter], context: ['type' => $type->value, 'notes' => $notes], request: request());
            }

            return $movement;
        }, attempts: 3);
    }

    public function reserve(ProductVariant $variant, Warehouse $warehouse, string $quantity): InventoryLevel
    {
        return DB::transaction(function () use ($variant, $warehouse, $quantity): InventoryLevel {
            $level = InventoryLevel::query()
                ->whereBelongsTo($warehouse)
                ->whereBelongsTo($variant, 'variant')
                ->lockForUpdate()
                ->firstOrFail();

            $reservedAfter = bcadd($level->reserved_quantity, $quantity, 4);

            if (bccomp($reservedAfter, $level->quantity, 4) > 0) {
                throw new DomainException("Insufficient available inventory for SKU {$variant->sku}.");
            }

            $level->update(['reserved_quantity' => $reservedAfter]);

            return $level->refresh();
        }, attempts: 3);
    }

    public function releaseReservation(ProductVariant $variant, Warehouse $warehouse, string $quantity): InventoryLevel
    {
        return DB::transaction(function () use ($variant, $warehouse, $quantity): InventoryLevel {
            $level = InventoryLevel::query()
                ->whereBelongsTo($warehouse)
                ->whereBelongsTo($variant, 'variant')
                ->lockForUpdate()
                ->firstOrFail();
            $reservedAfter = bcsub($level->reserved_quantity, $quantity, 4);

            if (bccomp($reservedAfter, '0', 4) < 0) {
                throw new DomainException("Reservation release exceeds reserved inventory for SKU {$variant->sku}.");
            }

            $level->update(['reserved_quantity' => $reservedAfter]);

            return $level->refresh();
        }, attempts: 3);
    }

    public function commitReservation(
        ProductVariant $variant,
        Warehouse $warehouse,
        string $quantity,
        Model $reference,
        ?User $actor,
        string $idempotencyKey,
    ): StockMovement {
        return DB::transaction(function () use ($variant, $warehouse, $quantity, $reference, $actor, $idempotencyKey): StockMovement {
            $existing = StockMovement::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                return $existing;
            }

            $level = InventoryLevel::query()
                ->whereBelongsTo($warehouse)
                ->whereBelongsTo($variant, 'variant')
                ->lockForUpdate()
                ->firstOrFail();
            $quantityAfter = bcsub($level->quantity, $quantity, 4);
            $reservedAfter = bcsub($level->reserved_quantity, $quantity, 4);

            if (bccomp($quantityAfter, '0', 4) < 0 || bccomp($reservedAfter, '0', 4) < 0) {
                throw new DomainException("Reserved inventory is no longer available for SKU {$variant->sku}.");
            }

            $quantityBefore = $level->quantity;
            $level->update(['quantity' => $quantityAfter, 'reserved_quantity' => $reservedAfter]);

            if (bccomp($level->reorder_point, '0', 4) > 0 && bccomp($quantityBefore, $level->reorder_point, 4) > 0 && bccomp($quantityAfter, $level->reorder_point, 4) <= 0) {
                $this->notifications->publish("inventory.low:{$warehouse->id}:{$variant->id}:{$idempotencyKey}", 'general', 'تنبيه نقص مخزون', "الصنف {$variant->sku} وصل إلى حد إعادة الطلب في {$warehouse->name}", null, null, 'low_stock');
            }

            return StockMovement::query()->create([
                'warehouse_id' => $warehouse->id,
                'product_variant_id' => $variant->id,
                'type' => InventoryMovementType::Sale,
                'quantity_change' => bcmul($quantity, '-1', 4),
                'quantity_before' => $quantityBefore,
                'quantity_after' => $quantityAfter,
                'reference_type' => $reference->getMorphClass(),
                'reference_id' => $reference->getKey(),
                'idempotency_key' => $idempotencyKey,
                'created_by' => $actor?->id,
                'notes' => 'Committed storefront order reservation.',
                'occurred_at' => now(),
            ]);
        }, attempts: 3);
    }

    /** @return array{out: StockMovement, in: StockMovement} */
    public function transfer(ProductVariant $variant, Warehouse $source, Warehouse $destination, string $quantity, User $actor, string $notes, string $idempotencyKey): array
    {
        if ($source->is($destination)) {
            throw new DomainException('Source and destination warehouses must be different.');
        }

        if (bccomp($quantity, '0', 4) <= 0) {
            throw new DomainException('Transfer quantity must be greater than zero.');
        }

        $outKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, $idempotencyKey.':out')->toString();
        $inKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, $idempotencyKey.':in')->toString();

        return DB::transaction(function () use ($variant, $source, $destination, $quantity, $actor, $notes, $outKey, $inKey): array {
            $existing = StockMovement::query()->whereIn('idempotency_key', [$outKey, $inKey])->get()->keyBy(fn (StockMovement $movement): string => $movement->type->value);

            if ($existing->has(InventoryMovementType::TransferOut->value) && $existing->has(InventoryMovementType::TransferIn->value)) {
                return ['out' => $existing->get(InventoryMovementType::TransferOut->value), 'in' => $existing->get(InventoryMovementType::TransferIn->value)];
            }

            $now = now();
            foreach ([$source->id, $destination->id] as $warehouseId) {
                InventoryLevel::query()->insertOrIgnore([
                    'warehouse_id' => $warehouseId, 'product_variant_id' => $variant->id, 'quantity' => 0,
                    'reserved_quantity' => 0, 'reorder_point' => 0, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $levels = InventoryLevel::query()->where('product_variant_id', $variant->id)
                ->whereIn('warehouse_id', [$source->id, $destination->id])->orderBy('warehouse_id')->lockForUpdate()->get()->keyBy('warehouse_id');
            $sourceLevel = $levels->get($source->id);
            $destinationLevel = $levels->get($destination->id);
            $sourceAfter = bcsub($sourceLevel->quantity, $quantity, 4);

            if ($variant->track_inventory && bccomp($sourceAfter, '0', 4) < 0) {
                throw new DomainException("Insufficient inventory for SKU {$variant->sku}.");
            }

            $destinationAfter = bcadd($destinationLevel->quantity, $quantity, 4);
            $sourceBefore = $sourceLevel->quantity;
            $destinationBefore = $destinationLevel->quantity;
            $sourceLevel->update(['quantity' => $sourceAfter]);
            $destinationLevel->update(['quantity' => $destinationAfter]);
            $out = StockMovement::query()->create([
                'warehouse_id' => $source->id, 'product_variant_id' => $variant->id, 'type' => InventoryMovementType::TransferOut,
                'quantity_change' => bcmul($quantity, '-1', 4), 'quantity_before' => $sourceBefore, 'quantity_after' => $sourceAfter,
                'idempotency_key' => $outKey, 'created_by' => $actor->id, 'notes' => $notes, 'occurred_at' => $now,
            ]);
            $in = StockMovement::query()->create([
                'warehouse_id' => $destination->id, 'product_variant_id' => $variant->id, 'type' => InventoryMovementType::TransferIn,
                'quantity_change' => $quantity, 'quantity_before' => $destinationBefore, 'quantity_after' => $destinationAfter,
                'idempotency_key' => $inKey, 'created_by' => $actor->id, 'notes' => $notes, 'occurred_at' => $now,
            ]);
            $this->audit->record('inventory.transferred', $out, $actor, oldValues: ['source' => $sourceBefore, 'destination' => $destinationBefore], newValues: ['source' => $sourceAfter, 'destination' => $destinationAfter], context: ['destination_warehouse_id' => $destination->id, 'quantity' => $quantity], request: request());

            return ['out' => $out, 'in' => $in];
        }, attempts: 3);
    }
}

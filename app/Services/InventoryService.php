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
    public function __construct(private AuditService $audit, private AdminNotificationService $notifications, private CurrencyConversionService $conversion, private InventoryLayerService $layers) {}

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
            $variant = ProductVariant::query()->lockForUpdate()->findOrFail($variant->id);
            if ($idempotencyKey !== null) {
                $existing = StockMovement::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($existing !== null) {
                    if ($existing->warehouse_id !== $warehouse->id || $existing->product_variant_id !== $variant->id
                        || $existing->type !== $type || bccomp((string) $existing->quantity_change, $quantityChange, 4) !== 0
                        || $existing->reference_type !== $reference?->getMorphClass()
                        || (string) ($existing->reference_id ?? '') !== (string) ($reference?->getKey() ?? '')
                        || ($notes !== null && $existing->notes !== $notes)) {
                        throw new DomainException('مفتاح حركة المخزون مستخدم لمعطيات مختلفة.');
                    }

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

            if (in_array($type, [InventoryMovementType::Adjustment, InventoryMovementType::Damage, InventoryMovementType::Loss], true)
                && $level->valuation_quantity !== null) {
                throw new DomainException('تسوية مخزون مقوّم تتطلب قيد فرق قيمة معتمداً؛ أوقف الحركة حتى اعتماد المسار المحاسبي.');
            }

            if (bccomp($quantityChange, '0', 4) < 0 && bccomp($quantityAfter, (string) $level->reserved_quantity, 4) < 0) {
                throw new DomainException('الكمية المتاحة لا تكفي؛ لا يمكن استهلاك مخزون محجوز لطلبات أخرى.');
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
        if (bccomp($quantity, '0', 4) <= 0) {
            throw new DomainException('يجب أن تكون كمية الحجز أكبر من صفر.');
        }

        return DB::transaction(function () use ($variant, $warehouse, $quantity): InventoryLevel {
            $variant = ProductVariant::query()->lockForUpdate()->findOrFail($variant->id);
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
        if (bccomp($quantity, '0', 4) <= 0) {
            throw new DomainException('يجب أن تكون كمية فك الحجز أكبر من صفر.');
        }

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
        if (bccomp($quantity, '0', 4) <= 0) {
            throw new DomainException('يجب أن تكون كمية تنفيذ الحجز أكبر من صفر.');
        }

        return DB::transaction(function () use ($variant, $warehouse, $quantity, $reference, $actor, $idempotencyKey): StockMovement {
            $existing = StockMovement::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if ($existing->warehouse_id !== $warehouse->id || $existing->product_variant_id !== $variant->id
                    || $existing->reference_type !== $reference->getMorphClass() || $existing->reference_id !== $reference->getKey()
                    || $existing->type !== InventoryMovementType::Sale || bccomp((string) $existing->quantity_change, bcmul($quantity, '-1', 4), 4) !== 0) {
                    throw new DomainException('مفتاح تنفيذ الحجز مستخدم لعملية مختلفة.');
                }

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

            if (bccomp($sourceAfter, (string) $sourceLevel->reserved_quantity, 4) < 0) {
                throw new DomainException('لا يمكن نقل مخزون محجوز لطلبات قائمة.');
            }

            $destinationAfter = bcadd($destinationLevel->quantity, $quantity, 4);
            $sourceBefore = $sourceLevel->quantity;
            $destinationBefore = $destinationLevel->quantity;
            $transferValue = null;
            $sourceValueBefore = null;
            $destinationValueBefore = null;
            $sourceUpdate = ['quantity' => $sourceAfter];
            $destinationUpdate = ['quantity' => $destinationAfter];

            if ($sourceLevel->valuation_quantity !== null) {
                if ($sourceLevel->valuation_value === null || $sourceLevel->valuation_currency_code === null
                    || bccomp((string) $sourceLevel->valuation_value, '0', 4) < 0
                    || bccomp((string) $sourceLevel->valuation_quantity, (string) $sourceBefore, 4) !== 0
                    || ($destinationLevel->valuation_quantity === null && bccomp((string) $destinationBefore, '0', 4) !== 0)
                    || ($destinationLevel->valuation_quantity === null && $destinationLevel->valuation_value !== null)
                    || ($destinationLevel->valuation_quantity !== null
                        && ($destinationLevel->valuation_value === null
                            || bccomp((string) $destinationLevel->valuation_quantity, (string) $destinationBefore, 4) !== 0
                            || $destinationLevel->valuation_currency_code !== $sourceLevel->valuation_currency_code))) {
                    throw new DomainException('رصيد المصدر أو الوجهة غير مقوّم بما يسمح بنقل التكلفة بأمان.');
                }

                $sourceValueBefore = (string) $sourceLevel->valuation_value;
                $destinationValueBefore = (string) ($destinationLevel->valuation_value ?? '0.0000');
                $transferValue = $this->layers->quoteTransfer($source, $variant, $quantity);
                $sourceUpdate += ['valuation_quantity' => $sourceAfter, 'valuation_value' => bcsub($sourceValueBefore, $transferValue, 4)];
                $destinationUpdate += [
                    'valuation_quantity' => $destinationAfter,
                    'valuation_value' => bcadd($destinationValueBefore, $transferValue, 4),
                    'valuation_currency_code' => $sourceLevel->valuation_currency_code,
                ];
            } elseif ($destinationLevel->valuation_quantity !== null) {
                throw new DomainException('لا يمكن خلط مخزون غير مقوّم برصيد مقوّم في الوجهة.');
            }

            $sourceLevel->update($sourceUpdate);
            $destinationLevel->update($destinationUpdate);
            $out = StockMovement::query()->create([
                'warehouse_id' => $source->id, 'product_variant_id' => $variant->id, 'type' => InventoryMovementType::TransferOut,
                'quantity_change' => bcmul($quantity, '-1', 4), 'quantity_before' => $sourceBefore, 'quantity_after' => $sourceAfter,
                'idempotency_key' => $outKey, 'created_by' => $actor->id, 'notes' => $notes, 'occurred_at' => $now,
                'functional_value_change' => $transferValue === null ? null : bcmul($transferValue, '-1', 4),
                'functional_value_before' => $sourceValueBefore,
                'functional_value_after' => $sourceUpdate['valuation_value'] ?? null,
                'unit_cost_snapshot' => $transferValue === null ? null : bcdiv($transferValue, $quantity, 12),
                'valuation_currency_code' => $transferValue === null ? null : $sourceLevel->valuation_currency_code,
            ]);
            $in = StockMovement::query()->create([
                'warehouse_id' => $destination->id, 'product_variant_id' => $variant->id, 'type' => InventoryMovementType::TransferIn,
                'quantity_change' => $quantity, 'quantity_before' => $destinationBefore, 'quantity_after' => $destinationAfter,
                'idempotency_key' => $inKey, 'created_by' => $actor->id, 'notes' => $notes, 'occurred_at' => $now,
                'functional_value_change' => $transferValue,
                'functional_value_before' => $destinationValueBefore,
                'functional_value_after' => $destinationUpdate['valuation_value'] ?? null,
                'unit_cost_snapshot' => $transferValue === null ? null : bcdiv($transferValue, $quantity, 12),
                'valuation_currency_code' => $transferValue === null ? null : $sourceLevel->valuation_currency_code,
            ]);
            if ($transferValue !== null) {
                $this->layers->transfer($out, $in, $transferValue);
            }
            $this->audit->record('inventory.transferred', $out, $actor, oldValues: ['source' => $sourceBefore, 'destination' => $destinationBefore], newValues: ['source' => $sourceAfter, 'destination' => $destinationAfter], context: ['destination_warehouse_id' => $destination->id, 'quantity' => $quantity], request: request());

            return ['out' => $out, 'in' => $in];
        }, attempts: 3);
    }
}

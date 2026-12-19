<?php

namespace App\Services;

use App\Models\InventoryCostLayer;
use App\Models\InventoryLayerAllocation;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoiceItem;
use App\Models\StockMovement;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Support\Collection;

class InventoryLayerService
{
    public function __construct(private CurrencyConversionService $conversion) {}

    /** @param array{exchange_rate_id?: ?int, exchange_rate_snapshot?: ?string, currency?: string, unit_cost?: string, syp_denomination?: ?string} $historical */
    public function receive(StockMovement $movement, string $value, string $functionalCurrency, ?PurchaseInvoiceItem $purchaseItem = null, array $historical = []): InventoryCostLayer
    {
        $existing = InventoryCostLayer::query()->where('source_movement_id', $movement->id)->lockForUpdate()->first();
        if ($existing !== null) {
            if (bccomp($existing->original_quantity, (string) $movement->quantity_change, 4) !== 0
                || bccomp($existing->original_functional_value, $value, 4) !== 0) {
                throw new DomainException('طبقة تكلفة الاستلام موجودة بقيمة مختلفة؛ راجع حركة المخزون.');
            }

            return $existing;
        }

        $quantity = (string) $movement->quantity_change;
        if (bccomp($quantity, '0', 4) <= 0 || bccomp($value, '0', 4) <= 0) {
            throw new DomainException('يلزم استلام موجب بكمية وتكلفة مثبتتين لإنشاء طبقة FIFO.');
        }

        return InventoryCostLayer::query()->create([
            'warehouse_id' => $movement->warehouse_id,
            'product_variant_id' => $movement->product_variant_id,
            'source_movement_id' => $movement->id,
            'purchase_invoice_item_id' => $purchaseItem?->id,
            'original_quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'original_functional_value' => $value,
            'remaining_functional_value' => $value,
            'original_unit_cost' => $purchaseItem?->unit_cost ?? $historical['unit_cost'] ?? bcdiv($value, $quantity, 4),
            'transaction_currency_code' => $purchaseItem?->invoice->currency ?? $historical['currency'] ?? $functionalCurrency,
            'functional_currency_code' => $functionalCurrency,
            'syp_denomination' => $purchaseItem?->invoice->syp_denomination?->value ?? $historical['syp_denomination'] ?? null,
            'exchange_rate_id' => $historical['exchange_rate_id'] ?? null,
            'exchange_rate_snapshot' => $historical['exchange_rate_snapshot'] ?? null,
            'received_at' => $movement->occurred_at,
        ]);
    }

    /** @return array{cost:string,allocations:Collection<int, InventoryLayerAllocation>} */
    public function consume(StockMovement $movement): array
    {
        $quantity = bcmul((string) $movement->quantity_change, '-1', 4);
        if (bccomp($quantity, '0', 4) <= 0) {
            throw new DomainException('حركة الاستهلاك تتطلب كمية خارجة موجبة.');
        }

        $existing = InventoryLayerAllocation::query()->where('stock_movement_id', $movement->id)->get();
        if ($existing->isNotEmpty()) {
            $existingQuantity = $existing->reduce(fn (string $sum, InventoryLayerAllocation $allocation): string => bcadd($sum, $allocation->quantity, 4), '0.0000');
            if (bccomp($existingQuantity, $quantity, 4) !== 0) {
                throw new DomainException('تخصيص طبقات الحركة غير مكتمل؛ أوقف الترحيل للمطابقة.');
            }

            return ['cost' => $existing->reduce(fn (string $sum, InventoryLayerAllocation $allocation): string => bcadd($sum, $allocation->functional_value, 4), '0.0000'), 'allocations' => $existing];
        }

        $remaining = $quantity;
        $total = '0.0000';
        $allocations = collect();
        $layers = InventoryCostLayer::query()->where('warehouse_id', $movement->warehouse_id)
            ->where('product_variant_id', $movement->product_variant_id)->where('remaining_quantity', '>', 0)
            ->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();

        foreach ($layers as $layer) {
            if (bccomp($remaining, '0', 4) === 0) {
                break;
            }
            $take = bccomp($remaining, $layer->remaining_quantity, 4) >= 0 ? $layer->remaining_quantity : $remaining;
            $cost = bccomp($take, $layer->remaining_quantity, 4) === 0
                ? $layer->remaining_functional_value
                : $this->conversion->proportion($take, $layer->remaining_quantity, $layer->remaining_functional_value);
            $layer->update([
                'remaining_quantity' => bcsub($layer->remaining_quantity, $take, 4),
                'remaining_functional_value' => bcsub($layer->remaining_functional_value, $cost, 4),
            ]);
            $allocations->push(InventoryLayerAllocation::query()->create([
                'stock_movement_id' => $movement->id,
                'inventory_cost_layer_id' => $layer->id,
                'quantity' => $take,
                'functional_value' => $cost,
            ]));
            $remaining = bcsub($remaining, $take, 4);
            $total = bcadd($total, $cost, 4);
        }

        if (bccomp($remaining, '0', 4) !== 0) {
            throw new DomainException('طبقات FIFO المتاحة لا تغطي الكمية؛ راجع الاستلام أو الرصيد الافتتاحي قبل البيع.');
        }

        return ['cost' => $total, 'allocations' => $allocations];
    }

    public function restoreSale(StockMovement $sale, StockMovement $return, string $functionalCost): void
    {
        if (InventoryCostLayer::query()->where('source_movement_id', $return->id)->exists()) {
            return;
        }

        $allocations = InventoryLayerAllocation::query()->where('stock_movement_id', $sale->id)->with('layer')
            ->orderBy('id')->lockForUpdate()->get();
        $soldQuantity = $allocations->reduce(fn (string $sum, InventoryLayerAllocation $allocation): string => bcadd($sum, $allocation->quantity, 4), '0.0000');
        $returnQuantity = (string) $return->quantity_change;
        if ($allocations->isEmpty() || bccomp($returnQuantity, $soldQuantity, 4) > 0) {
            throw new DomainException('تخصيصات تكلفة البيع الأصلية غير مكتملة؛ لا يمكن تقييم المرتجع.');
        }

        $remainingQuantity = $returnQuantity;
        $remainingValue = $functionalCost;
        $soldValue = bcmul((string) $sale->functional_value_change, '-1', 4);
        foreach ($allocations->values() as $index => $allocation) {
            $partQuantity = $index === $allocations->count() - 1
                ? $remainingQuantity
                : $this->conversion->proportion($allocation->quantity, $soldQuantity, $returnQuantity);
            $partValue = $index === $allocations->count() - 1
                ? $remainingValue
                : $this->conversion->proportion($allocation->functional_value, $soldValue, $functionalCost);
            if (bccomp($partQuantity, '0', 4) <= 0) {
                continue;
            }
            $source = $allocation->layer;
            InventoryCostLayer::query()->create([
                'warehouse_id' => $return->warehouse_id,
                'product_variant_id' => $return->product_variant_id,
                'source_movement_id' => $return->id,
                'purchase_invoice_item_id' => $source->purchase_invoice_item_id,
                'parent_layer_id' => $source->id,
                'original_quantity' => $partQuantity,
                'remaining_quantity' => $partQuantity,
                'original_functional_value' => $partValue,
                'remaining_functional_value' => $partValue,
                'original_unit_cost' => $source->original_unit_cost,
                'transaction_currency_code' => $source->transaction_currency_code,
                'functional_currency_code' => $source->functional_currency_code,
                'syp_denomination' => $source->syp_denomination,
                'exchange_rate_id' => $source->exchange_rate_id,
                'exchange_rate_snapshot' => $source->exchange_rate_snapshot,
                'received_at' => $return->occurred_at,
            ]);
            $remainingQuantity = bcsub($remainingQuantity, $partQuantity, 4);
            $remainingValue = bcsub($remainingValue, $partValue, 4);
        }
    }

    public function quoteTransfer(Warehouse $warehouse, ProductVariant $variant, string $quantity): string
    {
        $remaining = $quantity;
        $total = '0.0000';
        $layers = InventoryCostLayer::query()->where('warehouse_id', $warehouse->id)
            ->where('product_variant_id', $variant->id)->where('remaining_quantity', '>', 0)
            ->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($layers as $layer) {
            if (bccomp($remaining, '0', 4) === 0) {
                break;
            }
            $take = bccomp($remaining, $layer->remaining_quantity, 4) >= 0 ? $layer->remaining_quantity : $remaining;
            $value = bccomp($take, $layer->remaining_quantity, 4) === 0
                ? $layer->remaining_functional_value
                : $this->conversion->proportion($take, $layer->remaining_quantity, $layer->remaining_functional_value);
            $total = bcadd($total, $value, 4);
            $remaining = bcsub($remaining, $take, 4);
        }
        if (bccomp($remaining, '0', 4) !== 0) {
            throw new DomainException('طبقات FIFO المتاحة لا تغطي كمية النقل؛ طابق المخزون قبل التحويل.');
        }

        return $total;
    }

    public function transfer(StockMovement $out, StockMovement $in, string $expectedCost): void
    {
        $result = $this->consume($out);
        if (bccomp($result['cost'], $expectedCost, 4) !== 0) {
            throw new DomainException('تكلفة طبقات النقل تغيرت قبل إتمام التحويل؛ أعد المحاولة.');
        }
        foreach ($result['allocations'] as $allocation) {
            $source = InventoryCostLayer::query()->findOrFail($allocation->inventory_cost_layer_id);
            InventoryCostLayer::query()->create([
                'warehouse_id' => $in->warehouse_id,
                'product_variant_id' => $in->product_variant_id,
                'source_movement_id' => $in->id,
                'purchase_invoice_item_id' => $source->purchase_invoice_item_id,
                'parent_layer_id' => $source->id,
                'original_quantity' => $allocation->quantity,
                'remaining_quantity' => $allocation->quantity,
                'original_functional_value' => $allocation->functional_value,
                'remaining_functional_value' => $allocation->functional_value,
                'original_unit_cost' => $source->original_unit_cost,
                'transaction_currency_code' => $source->transaction_currency_code,
                'functional_currency_code' => $source->functional_currency_code,
                'syp_denomination' => $source->syp_denomination,
                'exchange_rate_id' => $source->exchange_rate_id,
                'exchange_rate_snapshot' => $source->exchange_rate_snapshot,
                'received_at' => $in->occurred_at,
            ]);
        }
    }
}

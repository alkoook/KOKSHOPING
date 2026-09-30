<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\InventoryMovementType;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class SalesInvoiceService
{
    public function __construct(private InventoryService $inventory, private AuditService $audit) {}

    public function post(SalesInvoice $invoice, User $actor): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $actor): SalesInvoice {
            $lockedInvoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status !== DocumentStatus::Draft) {
                throw new DomainException('Only draft sales invoices can be posted.');
            }

            $items = $lockedInvoice->items()->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw new DomainException('A sales invoice must contain at least one item.');
            }

            $variants = ProductVariant::query()
                ->with('product')
                ->whereIn('id', $items->pluck('product_variant_id')->filter())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $costTotal = '0.0000';
            $profitTotal = '0.0000';

            foreach ($items as $item) {
                $variant = $variants->get($item->product_variant_id);

                if ($variant === null) {
                    throw new DomainException("The variant for {$item->product_name} is unavailable.");
                }

                $unitCost = $variant->effectiveCost();
                $lineCost = bcmul($unitCost, $item->quantity, 4);
                $lineProfit = bcsub($item->line_total, $lineCost, 4);

                $item->update([
                    'unit_cost_snapshot' => $unitCost,
                    'line_cost' => $lineCost,
                    'line_profit' => $lineProfit,
                ]);

                if ($variant->track_inventory && $variant->product->track_inventory) {
                    $this->inventory->adjust(
                        $variant,
                        $lockedInvoice->warehouse,
                        bcmul($item->quantity, '-1', 4),
                        InventoryMovementType::Sale,
                        $lockedInvoice,
                        $actor,
                    );
                }

                $costTotal = bcadd($costTotal, $lineCost, 4);
                $profitTotal = bcadd($profitTotal, $lineProfit, 4);
            }

            $lockedInvoice->update([
                'status' => DocumentStatus::Posted,
                'cost_total' => $costTotal,
                'profit_total' => $profitTotal,
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            $this->audit->record('sales_invoice.posted', $lockedInvoice, $actor, newValues: ['cost_total' => $costTotal, 'profit_total' => $profitTotal, 'grand_total' => $lockedInvoice->grand_total], request: request());

            return $lockedInvoice->refresh()->load(['items', 'customer', 'warehouse']);
        }, attempts: 3);
    }

    public function cancel(SalesInvoice $invoice, User $actor, string $reason): SalesInvoice
    {
        return DB::transaction(function () use ($invoice, $actor, $reason): SalesInvoice {
            $lockedInvoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status === DocumentStatus::Cancelled) {
                throw new DomainException('The sales invoice is already cancelled.');
            }

            if ($lockedInvoice->payments()->where('status', 'completed')->exists() || $lockedInvoice->returns()->where('status', DocumentStatus::Posted->value)->exists()) {
                throw new DomainException('An invoice with payments or posted returns cannot be cancelled. Reverse those records first.');
            }

            if ($lockedInvoice->status === DocumentStatus::Posted) {
                $items = $lockedInvoice->items()->with('variant.product')->lockForUpdate()->get();

                foreach ($items as $item) {
                    if ($item->variant?->track_inventory && $item->variant->product->track_inventory) {
                        $this->inventory->adjust(
                            $item->variant,
                            $lockedInvoice->warehouse,
                            $item->quantity,
                            InventoryMovementType::SaleReturn,
                            $lockedInvoice,
                            $actor,
                            'Invoice cancellation: '.$reason,
                            Uuid::uuid5(Uuid::NAMESPACE_DNS, "sales-cancel:{$lockedInvoice->id}:{$item->id}")->toString(),
                        );
                    }
                }
            }

            $oldStatus = $lockedInvoice->status->value;
            $lockedInvoice->update(['status' => DocumentStatus::Cancelled, 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancellation_reason' => $reason]);
            $this->audit->record('sales_invoice.cancelled', $lockedInvoice, $actor, oldValues: ['status' => $oldStatus], newValues: ['status' => DocumentStatus::Cancelled->value, 'reason' => $reason], request: request());

            return $lockedInvoice->refresh();
        }, attempts: 3);
    }
}

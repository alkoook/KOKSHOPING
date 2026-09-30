<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\InventoryMovementType;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class PurchaseInvoiceService
{
    public function __construct(private InventoryService $inventory, private AuditService $audit) {}

    public function post(PurchaseInvoice $invoice, User $actor): PurchaseInvoice
    {
        return DB::transaction(function () use ($invoice, $actor): PurchaseInvoice {
            $lockedInvoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status !== DocumentStatus::Draft) {
                throw new DomainException('Only draft purchase invoices can be posted.');
            }

            $items = $lockedInvoice->items()->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw new DomainException('A purchase invoice must contain at least one item.');
            }

            $variants = ProductVariant::query()
                ->with('product')
                ->whereIn('id', $items->pluck('product_variant_id'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                $variant = $variants->get($item->product_variant_id);

                if ($variant === null) {
                    throw new DomainException("The variant for {$item->product_name} is unavailable.");
                }

                $variant->update(['cost' => $item->unit_cost]);

                if ($variant->track_inventory && $variant->product->track_inventory) {
                    $this->inventory->adjust(
                        $variant,
                        $lockedInvoice->warehouse,
                        $item->quantity,
                        InventoryMovementType::Purchase,
                        $lockedInvoice,
                        $actor,
                    );
                }
            }

            $lockedInvoice->update([
                'status' => DocumentStatus::Posted,
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            $this->audit->record('purchase_invoice.posted', $lockedInvoice, $actor, newValues: ['grand_total' => $lockedInvoice->grand_total], request: request());

            return $lockedInvoice->refresh()->load(['items', 'supplier', 'warehouse']);
        }, attempts: 3);
    }

    public function cancel(PurchaseInvoice $invoice, User $actor, string $reason): PurchaseInvoice
    {
        return DB::transaction(function () use ($invoice, $actor, $reason): PurchaseInvoice {
            $lockedInvoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status === DocumentStatus::Cancelled) {
                throw new DomainException('The purchase invoice is already cancelled.');
            }

            if ($lockedInvoice->payments()->where('status', 'completed')->exists() || $lockedInvoice->returns()->where('status', DocumentStatus::Posted->value)->exists()) {
                throw new DomainException('An invoice with payments or posted returns cannot be cancelled. Reverse those records first.');
            }

            if ($lockedInvoice->status === DocumentStatus::Posted) {
                $items = $lockedInvoice->items()->with('variant.product')->lockForUpdate()->get();

                foreach ($items as $item) {
                    if ($item->variant->track_inventory && $item->variant->product->track_inventory) {
                        $this->inventory->adjust(
                            $item->variant,
                            $lockedInvoice->warehouse,
                            bcmul($item->quantity, '-1', 4),
                            InventoryMovementType::PurchaseReturn,
                            $lockedInvoice,
                            $actor,
                            'Invoice cancellation: '.$reason,
                            Uuid::uuid5(Uuid::NAMESPACE_DNS, "purchase-cancel:{$lockedInvoice->id}:{$item->id}")->toString(),
                        );
                    }
                }
            }

            $oldStatus = $lockedInvoice->status->value;
            $lockedInvoice->update(['status' => DocumentStatus::Cancelled, 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancellation_reason' => $reason]);
            $this->audit->record('purchase_invoice.cancelled', $lockedInvoice, $actor, oldValues: ['status' => $oldStatus], newValues: ['status' => DocumentStatus::Cancelled->value, 'reason' => $reason], request: request());

            return $lockedInvoice->refresh();
        }, attempts: 3);
    }
}

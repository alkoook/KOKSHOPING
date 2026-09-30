<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\InventoryMovementType;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesReturn;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class ReturnService
{
    public function __construct(
        private InventoryService $inventory,
        private DocumentNumberService $numbers,
        private AuditService $audit,
    ) {}

    /** @param array<int, string> $quantities keyed by sales invoice item id */
    public function postSaleReturn(SalesInvoice $invoice, array $quantities, User $actor, string $reason, string $requestKey): SalesReturn
    {
        return DB::transaction(function () use ($invoice, $quantities, $actor, $reason, $requestKey): SalesReturn {
            $existing = SalesReturn::query()->where('request_key', $requestKey)->first();

            if ($existing !== null) {
                return $existing;
            }

            $lockedInvoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status !== DocumentStatus::Posted) {
                throw new DomainException('Only posted sales invoices can be returned.');
            }

            $items = SalesInvoiceItem::query()->whereBelongsTo($lockedInvoice, 'invoice')->lockForUpdate()->get()->keyBy('id');
            $return = SalesReturn::query()->create([
                'return_number' => $this->numbers->next('sales_return', 'SR'),
                'sales_invoice_id' => $lockedInvoice->id,
                'warehouse_id' => $lockedInvoice->warehouse_id,
                'return_date' => today(),
                'status' => DocumentStatus::Draft,
                'request_key' => $requestKey,
                'reason' => $reason,
                'created_by' => $actor->id,
            ]);
            $total = '0.0000';
            $lineCount = 0;

            foreach ($quantities as $itemId => $quantity) {
                if (bccomp($quantity, '0', 4) <= 0) {
                    continue;
                }

                $item = $items->get((int) $itemId);

                if ($item === null || $item->product_variant_id === null) {
                    throw new DomainException('A selected sales item is unavailable for return.');
                }

                $previouslyReturned = (string) DB::table('sales_return_items')
                    ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
                    ->where('sales_return_items.sales_invoice_item_id', $item->id)
                    ->where('sales_returns.status', DocumentStatus::Posted->value)
                    ->sum('sales_return_items.quantity');
                $remaining = bcsub($item->quantity, $previouslyReturned, 4);

                if (bccomp($quantity, $remaining, 4) > 0) {
                    throw new DomainException("Return quantity exceeds the remaining quantity for {$item->product_name}.");
                }

                $effectiveUnitPrice = bcdiv($item->line_total, $item->quantity, 4);
                $lineTotal = bcmul($effectiveUnitPrice, $quantity, 4);
                $lineCost = bcmul($item->unit_cost_snapshot, $quantity, 4);
                $return->items()->create([
                    'sales_invoice_item_id' => $item->id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $quantity,
                    'unit_price' => $effectiveUnitPrice,
                    'line_total' => $lineTotal,
                    'unit_cost_snapshot' => $item->unit_cost_snapshot,
                    'line_cost' => $lineCost,
                ]);
                $this->inventory->adjust($item->variant, $lockedInvoice->warehouse, $quantity, InventoryMovementType::SaleReturn, $return, $actor, $reason, "sales-return:{$requestKey}:{$item->id}");
                $total = bcadd($total, $lineTotal, 4);
                $lineCount++;
            }

            if ($lineCount === 0) {
                throw new DomainException('A return requires at least one positive quantity.');
            }

            $return->update(['status' => DocumentStatus::Posted, 'total' => $total, 'refund_total' => '0.0000', 'posted_by' => $actor->id, 'posted_at' => now()]);
            $this->audit->record('sales_return.posted', $return, $actor, newValues: ['total' => $total, 'invoice_id' => $lockedInvoice->id], request: request());

            return $return->refresh()->load('items');
        }, attempts: 3);
    }

    /** @param array<int, string> $quantities keyed by purchase invoice item id */
    public function postPurchaseReturn(PurchaseInvoice $invoice, array $quantities, User $actor, string $reason, string $requestKey): PurchaseReturn
    {
        return DB::transaction(function () use ($invoice, $quantities, $actor, $reason, $requestKey): PurchaseReturn {
            $existing = PurchaseReturn::query()->where('request_key', $requestKey)->first();

            if ($existing !== null) {
                return $existing;
            }

            $lockedInvoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status !== DocumentStatus::Posted) {
                throw new DomainException('Only posted purchase invoices can be returned.');
            }

            $items = PurchaseInvoiceItem::query()->whereBelongsTo($lockedInvoice, 'invoice')->lockForUpdate()->get()->keyBy('id');
            $return = PurchaseReturn::query()->create([
                'return_number' => $this->numbers->next('purchase_return', 'PR'),
                'purchase_invoice_id' => $lockedInvoice->id,
                'warehouse_id' => $lockedInvoice->warehouse_id,
                'return_date' => today(),
                'status' => DocumentStatus::Draft,
                'request_key' => $requestKey,
                'reason' => $reason,
                'created_by' => $actor->id,
            ]);
            $total = '0.0000';
            $lineCount = 0;

            foreach ($quantities as $itemId => $quantity) {
                if (bccomp($quantity, '0', 4) <= 0) {
                    continue;
                }

                $item = $items->get((int) $itemId);

                if ($item === null) {
                    throw new DomainException('A selected purchase item is unavailable for return.');
                }

                $previouslyReturned = (string) DB::table('purchase_return_items')
                    ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
                    ->where('purchase_return_items.purchase_invoice_item_id', $item->id)
                    ->where('purchase_returns.status', DocumentStatus::Posted->value)
                    ->sum('purchase_return_items.quantity');
                $remaining = bcsub($item->quantity, $previouslyReturned, 4);

                if (bccomp($quantity, $remaining, 4) > 0) {
                    throw new DomainException("Return quantity exceeds the remaining quantity for {$item->product_name}.");
                }

                $lineTotal = bcmul($item->unit_cost, $quantity, 4);
                $return->items()->create([
                    'purchase_invoice_item_id' => $item->id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $quantity,
                    'unit_cost' => $item->unit_cost,
                    'line_total' => $lineTotal,
                ]);
                $this->inventory->adjust($item->variant, $lockedInvoice->warehouse, bcmul($quantity, '-1', 4), InventoryMovementType::PurchaseReturn, $return, $actor, $reason, "purchase-return:{$requestKey}:{$item->id}");
                $total = bcadd($total, $lineTotal, 4);
                $lineCount++;
            }

            if ($lineCount === 0) {
                throw new DomainException('A return requires at least one positive quantity.');
            }

            $return->update(['status' => DocumentStatus::Posted, 'total' => $total, 'posted_by' => $actor->id, 'posted_at' => now()]);
            $this->audit->record('purchase_return.posted', $return, $actor, newValues: ['total' => $total, 'invoice_id' => $lockedInvoice->id], request: request());

            return $return->refresh()->load('items');
        }, attempts: 3);
    }
}

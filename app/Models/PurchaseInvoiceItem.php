<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['purchase_invoice_id', 'product_variant_id', 'product_name', 'sku', 'quantity', 'unit_cost', 'discount_total', 'tax_total', 'line_total'])]
class PurchaseInvoiceItem extends Model
{
    protected static function booted(): void
    {
        static::saving(function (self $item): void {
            $invoiceIds = [$item->exists ? $item->getRawOriginal('purchase_invoice_id') : $item->purchase_invoice_id];

            if ($item->isDirty('purchase_invoice_id')) {
                $invoiceIds[] = $item->purchase_invoice_id;
            }

            foreach (array_unique($invoiceIds) as $invoiceId) {
                if (PurchaseInvoice::query()->find($invoiceId)?->status !== DocumentStatus::Draft) {
                    throw new DomainException('Purchase invoice lines are immutable after the invoice is posted.');
                }
            }
        });

        static::deleting(function (self $item): void {
            if (PurchaseInvoice::query()->find($item->purchase_invoice_id)?->status !== DocumentStatus::Draft) {
                throw new DomainException('Posted purchase invoice lines cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_cost' => 'decimal:4', 'discount_total' => 'decimal:4', 'tax_total' => 'decimal:4', 'line_total' => 'decimal:4'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['purchase_invoice_id', 'product_variant_id', 'product_name', 'sku', 'quantity', 'unit_cost', 'discount_total', 'tax_total', 'line_total'])]
class PurchaseInvoiceItem extends Model
{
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

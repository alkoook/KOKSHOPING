<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['sales_invoice_id', 'product_variant_id', 'promotion_id', 'bundle_id', 'bundle_quantity', 'product_name', 'sku', 'quantity', 'unit_price', 'original_unit_price', 'effective_unit_price', 'discount_total', 'tax_total', 'line_total', 'unit_cost_snapshot', 'line_cost', 'line_profit', 'attributes_snapshot'])]
class SalesInvoiceItem extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'original_unit_price' => 'decimal:4', 'effective_unit_price' => 'decimal:4', 'discount_total' => 'decimal:4',
            'tax_total' => 'decimal:4', 'line_total' => 'decimal:4', 'unit_cost_snapshot' => 'decimal:4',
            'line_cost' => 'decimal:4', 'line_profit' => 'decimal:4', 'bundle_quantity' => 'decimal:4', 'attributes_snapshot' => 'array',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class);
    }
}

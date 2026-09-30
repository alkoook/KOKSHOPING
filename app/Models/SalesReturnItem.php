<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['sales_return_id', 'sales_invoice_item_id', 'product_variant_id', 'quantity', 'unit_price', 'line_total', 'unit_cost_snapshot', 'line_cost'])]
class SalesReturnItem extends Model
{
    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'line_total' => 'decimal:4', 'unit_cost_snapshot' => 'decimal:4', 'line_cost' => 'decimal:4'];
    }

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(SalesInvoiceItem::class, 'sales_invoice_item_id');
    }
}

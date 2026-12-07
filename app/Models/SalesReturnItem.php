<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['sales_return_id', 'sales_invoice_item_id', 'product_variant_id', 'quantity', 'unit_price', 'line_total', 'tax_total', 'unit_cost_snapshot', 'line_cost', 'functional_cost', 'disposition'])]
class SalesReturnItem extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->salesReturn?->status === DocumentStatus::Posted) {
                throw new DomainException('بند الإشعار الدائن المرحل غير قابل للتعديل.');
            }
        });
        static::deleting(fn () => throw new DomainException('لا يمكن حذف بند مرتجع بيع معتمد.'));
    }

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'line_total' => 'decimal:4', 'tax_total' => 'decimal:4', 'unit_cost_snapshot' => 'decimal:4', 'line_cost' => 'decimal:4', 'functional_cost' => 'decimal:4'];
    }

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(SalesInvoiceItem::class, 'sales_invoice_item_id');
    }

    public function inspections(): HasMany
    {
        return $this->hasMany(InventoryInspection::class);
    }
}

<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['purchase_return_id', 'purchase_invoice_item_id', 'product_variant_id', 'quantity', 'unit_cost', 'line_total', 'functional_cost'])]
class PurchaseReturnItem extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->purchaseReturn?->status === DocumentStatus::Posted) {
                throw new DomainException('بند الإشعار المدين المرحل غير قابل للتعديل.');
            }
        });
        static::deleting(fn () => throw new DomainException('لا يمكن حذف بند مرتجع شراء معتمد.'));
    }

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_cost' => 'decimal:4', 'line_total' => 'decimal:4', 'functional_cost' => 'decimal:4'];
    }

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class);
    }
}

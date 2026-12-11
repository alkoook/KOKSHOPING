<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['product_variant_id', 'supplier_id', 'status', 'confirmed_quantity', 'reserved_quantity', 'estimated_unit_cost', 'estimated_currency', 'verified_by', 'verified_at', 'expires_at', 'supplier_reference', 'verification_note'])]
class SupplierAvailability extends Model
{
    protected function casts(): array
    {
        return [
            'confirmed_quantity' => 'decimal:4',
            'reserved_quantity' => 'decimal:4',
            'estimated_unit_cost' => 'decimal:4',
            'verified_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function remainingQuantity(): string
    {
        return bcsub($this->confirmed_quantity, $this->reserved_quantity, 4);
    }

    public function effectiveStatus(): string
    {
        if ($this->status !== 'available') {
            return $this->status;
        }

        if ($this->expires_at === null || $this->expires_at->isPast()) {
            return 'expired';
        }

        return bccomp($this->remainingQuantity(), '0', 4) <= 0 ? 'exhausted' : 'available';
    }

    public function effectiveStatusLabel(): string
    {
        return match ($this->effectiveStatus()) {
            'available' => 'متاح من المورد',
            'unavailable' => 'غير متاح',
            'expired' => 'انتهت صلاحية التوفر',
            'exhausted' => 'الكمية المؤكدة محجوزة بالكامل',
            default => 'بحاجة إلى مراجعة',
        };
    }
}

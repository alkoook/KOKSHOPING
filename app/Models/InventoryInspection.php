<?php

namespace App\Models;

use Database\Factories\InventoryInspectionFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['sales_return_item_id', 'outcome', 'quantity', 'functional_cost', 'reason', 'request_key', 'stock_movement_id', 'journal_entry_id', 'created_by', 'inspected_on', 'status'])]
class InventoryInspection extends Model
{
    /** @use HasFactory<InventoryInspectionFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $inspection): void {
            if ($inspection->getRawOriginal('status') === 'posted') {
                throw new DomainException('نتيجة فحص المرتجع المرحلة غير قابلة للتعديل.');
            }
        });
        static::deleting(fn () => throw new DomainException('لا يمكن حذف نتيجة فحص مرتجع محفوظة.'));
    }

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'functional_cost' => 'decimal:4', 'inspected_on' => 'date'];
    }

    public function returnItem(): BelongsTo
    {
        return $this->belongsTo(SalesReturnItem::class, 'sales_return_item_id');
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}

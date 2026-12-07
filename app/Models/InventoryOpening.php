<?php

namespace App\Models;

use Database\Factories\InventoryOpeningFactory;
use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryOpening extends Model
{
    /** @use HasFactory<InventoryOpeningFactory> */
    use HasFactory;

    protected $fillable = ['inventory_level_id', 'opening_date', 'verified_quantity', 'functional_value', 'functional_currency_code', 'counterpart_account_id', 'journal_entry_id', 'approved_by', 'idempotency_key', 'verification_note'];

    protected static function booted(): void
    {
        static::updating(function (self $opening): void {
            if ($opening->getRawOriginal('journal_entry_id') !== null) {
                throw new DomainException('لا يمكن تعديل افتتاح مخزون مرحّل؛ استخدم مستند تصحيح.');
            }
        });
        static::deleting(fn () => throw new DomainException('لا يمكن حذف مستند افتتاح مخزون.'));
    }

    protected function casts(): array
    {
        return ['opening_date' => 'date', 'verified_quantity' => 'decimal:4', 'functional_value' => 'decimal:4'];
    }

    public function inventoryLevel(): BelongsTo
    {
        return $this->belongsTo(InventoryLevel::class);
    }

    public function counterpartAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'counterpart_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}

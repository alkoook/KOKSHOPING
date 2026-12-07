<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use Database\Factories\ExpenseFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['expense_number', 'expense_category_id', 'expense_date', 'currency', 'amount', 'payment_method', 'status', 'description', 'notes', 'created_by', 'request_key', 'syp_denomination', 'treasury_movement_id', 'journal_entry_id', 'posted_by', 'posted_at', 'supplier_id', 'open_item_id'])]
class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $expense): void {
            if ($expense->getRawOriginal('status') === DocumentStatus::Posted->value) {
                throw new DomainException('لا يمكن تعديل مصروف مرحّل؛ استخدم مستند تصحيح مالي.');
            }
        });

        static::deleting(function (self $expense): void {
            if ($expense->status === DocumentStatus::Posted) {
                throw new DomainException('لا يمكن حذف مصروف مرحّل؛ استخدم مستند تصحيح مالي.');
            }
        });
    }

    protected function casts(): array
    {
        return ['expense_date' => 'date', 'amount' => 'decimal:4', 'payment_method' => PaymentMethod::class, 'status' => DocumentStatus::class, 'syp_denomination' => SypDenomination::class, 'posted_at' => 'datetime'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(ExpenseAttachment::class);
    }

    public function treasuryMovement(): BelongsTo
    {
        return $this->belongsTo(TreasuryMovement::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function openItem(): BelongsTo
    {
        return $this->belongsTo(OpenItem::class);
    }
}

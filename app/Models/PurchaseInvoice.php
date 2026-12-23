<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use Database\Factories\PurchaseInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

#[Fillable(['invoice_number', 'supplier_invoice_number', 'supplier_id', 'warehouse_id', 'invoice_date', 'due_date', 'status', 'payment_status', 'currency', 'syp_denomination', 'subtotal', 'discount_total', 'tax_total', 'shipping_total', 'grand_total', 'paid_total', 'notes', 'created_by', 'posted_by', 'cancelled_by', 'posted_at', 'cancelled_at', 'cancellation_reason', 'archived_at', 'archived_by', 'presentation_snapshot', 'posting_cost_snapshot'])]
class PurchaseInvoice extends Model
{
    /** @use HasFactory<PurchaseInvoiceFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $invoice): void {
            if ($invoice->getRawOriginal('status') !== DocumentStatus::Draft->value && $invoice->isDirty('presentation_snapshot')) {
                throw new LogicException('The presentation snapshot of a posted purchase invoice is immutable.');
            }

            if ($invoice->getRawOriginal('status') !== DocumentStatus::Draft->value && $invoice->isDirty('posting_cost_snapshot')) {
                throw new LogicException('The operational cost snapshot of a posted purchase invoice is immutable.');
            }

            if ($invoice->getRawOriginal('status') !== DocumentStatus::Draft->value
                && array_intersect(array_keys($invoice->getDirty()), ['invoice_number', 'supplier_invoice_number', 'supplier_id', 'warehouse_id', 'invoice_date', 'due_date', 'currency', 'syp_denomination', 'subtotal', 'discount_total', 'tax_total', 'shipping_total', 'grand_total']) !== []) {
                throw new LogicException('Posted purchase invoice amounts and supplier details are immutable.');
            }
        });

        static::deleting(function (self $invoice): void {
            if ($invoice->status === DocumentStatus::Posted || $invoice->posted_at !== null) {
                throw new LogicException('Posted purchase invoices cannot be deleted; archive them instead.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date', 'due_date' => 'date', 'status' => DocumentStatus::class,
            'payment_status' => PaymentStatus::class, 'subtotal' => 'decimal:4', 'discount_total' => 'decimal:4',
            'syp_denomination' => SypDenomination::class,
            'tax_total' => 'decimal:4', 'shipping_total' => 'decimal:4', 'grand_total' => 'decimal:4',
            'paid_total' => 'decimal:4', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime',
            'archived_at' => 'datetime', 'presentation_snapshot' => 'array', 'posting_cost_snapshot' => 'array',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseInvoiceItem::class);
    }

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class);
    }
}

<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\PaymentStatus;
use Database\Factories\PurchaseInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable(['invoice_number', 'supplier_invoice_number', 'supplier_id', 'warehouse_id', 'invoice_date', 'due_date', 'status', 'payment_status', 'currency', 'subtotal', 'discount_total', 'tax_total', 'shipping_total', 'grand_total', 'paid_total', 'notes', 'created_by', 'posted_by', 'cancelled_by', 'posted_at', 'cancelled_at', 'cancellation_reason'])]
class PurchaseInvoice extends Model
{
    /** @use HasFactory<PurchaseInvoiceFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date', 'due_date' => 'date', 'status' => DocumentStatus::class,
            'payment_status' => PaymentStatus::class, 'subtotal' => 'decimal:4', 'discount_total' => 'decimal:4',
            'tax_total' => 'decimal:4', 'shipping_total' => 'decimal:4', 'grand_total' => 'decimal:4',
            'paid_total' => 'decimal:4', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime',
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

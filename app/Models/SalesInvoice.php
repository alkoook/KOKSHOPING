<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\PaymentStatus;
use Database\Factories\SalesInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable(['invoice_number', 'order_id', 'customer_id', 'warehouse_id', 'invoice_date', 'due_date', 'status', 'payment_status', 'currency', 'subtotal', 'discount_total', 'tax_total', 'shipping_total', 'grand_total', 'paid_total', 'refunded_total', 'cost_total', 'profit_total', 'notes', 'created_by', 'posted_by', 'cancelled_by', 'posted_at', 'cancelled_at', 'cancellation_reason'])]
class SalesInvoice extends Model
{
    /** @use HasFactory<SalesInvoiceFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date', 'due_date' => 'date', 'status' => DocumentStatus::class,
            'payment_status' => PaymentStatus::class, 'subtotal' => 'decimal:4', 'discount_total' => 'decimal:4',
            'tax_total' => 'decimal:4', 'shipping_total' => 'decimal:4', 'grand_total' => 'decimal:4',
            'paid_total' => 'decimal:4', 'refunded_total' => 'decimal:4', 'cost_total' => 'decimal:4',
            'profit_total' => 'decimal:4', 'posted_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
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
        return $this->hasMany(SalesInvoiceItem::class);
    }

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable');
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SalesReturn::class);
    }
}

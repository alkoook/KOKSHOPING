<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable(['order_number', 'tracking_token', 'customer_id', 'source_warehouse_id', 'shipping_method_id', 'shipping_area_id', 'shipping_method_name', 'customer_name', 'customer_phone', 'customer_alternative_phone', 'customer_email', 'shipping_address', 'shipping_region', 'shipping_city', 'shipping_area', 'shipping_landmark', 'status', 'payment_status', 'payment_method', 'channel', 'order_source', 'internal_notes', 'manual_discount_reason', 'manual_discount_by', 'shipping_override_reason', 'currency', 'subtotal', 'discount_total', 'tax_total', 'shipping_total', 'grand_total', 'notes', 'idempotency_key', 'created_by', 'confirmed_at', 'fulfilled_at', 'cancelled_at'])]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'payment_status' => PaymentStatus::class,
            'payment_method' => PaymentMethod::class,
            'subtotal' => 'decimal:4',
            'discount_total' => 'decimal:4',
            'tax_total' => 'decimal:4',
            'shipping_total' => 'decimal:4',
            'grand_total' => 'decimal:4',
            'confirmed_at' => 'datetime',
            'fulfilled_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    public function shippingArea(): BelongsTo
    {
        return $this->belongsTo(ShippingArea::class, 'shipping_area_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->latest('created_at');
    }

    public function salesInvoice(): HasOne
    {
        return $this->hasOne(SalesInvoice::class);
    }

    public function paymentAttempts(): HasMany
    {
        return $this->hasMany(PaymentAttempt::class);
    }

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable');
    }

    public function deliveryAssignment(): HasOne
    {
        return $this->hasOne(DeliveryAssignment::class, 'active_order_id');
    }

    public function sourceLabel(): string
    {
        return match ($this->order_source) {
            'storefront' => 'المتجر الإلكتروني',
            'facebook' => 'فيسبوك',
            'instagram' => 'إنستغرام',
            'whatsapp' => 'واتساب',
            'phone' => 'اتصال هاتفي',
            'direct' => 'طلب مباشر',
            'other' => 'أخرى',
            default => 'غير محدد',
        };
    }
}

<?php

namespace App\Models;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use Database\Factories\PaymentAttemptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['order_id', 'method', 'status', 'currency', 'amount', 'reference', 'idempotency_key', 'verified_by', 'verified_at', 'rejection_reason'])]
class PaymentAttempt extends Model
{
    /** @use HasFactory<PaymentAttemptFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::updating(function (self $attempt): void {
            if ($attempt->getRawOriginal('status') === PaymentAttemptStatus::Verified->value && $attempt->isDirty()) {
                throw new \DomainException('لا يمكن تعديل بيانات تحويل معتمد؛ استخدم مسار التصحيح المالي الموثق.');
            }
        });
        static::deleting(function (self $attempt): void {
            if ($attempt->status === PaymentAttemptStatus::Verified) {
                throw new \DomainException('لا يمكن حذف تحويل معتمد.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'method' => PaymentMethod::class,
            'status' => PaymentAttemptStatus::class,
            'amount' => 'decimal:4',
            'verified_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function externalReferenceClaim(): HasOne
    {
        return $this->hasOne(VerifiedExternalPaymentReference::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}

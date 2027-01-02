<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['payable_type', 'payable_id', 'payment_number', 'direction', 'method', 'status', 'currency', 'amount', 'reference', 'idempotency_key', 'settlement_payment_id', 'refunded_settlement_payment_id', 'paid_at', 'created_by', 'notes'])]
class Payment extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            if ($payment->getRawOriginal('settlement_payment_id') === null && $payment->getRawOriginal('refunded_settlement_payment_id') === null) {
                return;
            }

            $allowed = ['status', 'updated_at'];

            if (array_diff(array_keys($payment->getDirty()), $allowed) !== []) {
                throw new DomainException('Integrated operational payment history is immutable.');
            }
        });

        static::deleting(function (self $payment): void {
            if ($payment->settlement_payment_id !== null || $payment->refunded_settlement_payment_id !== null) {
                throw new DomainException('Integrated operational payments cannot be deleted.');
            }
        });
    }

    protected function casts(): array
    {
        return ['method' => PaymentMethod::class, 'status' => PaymentStatus::class, 'amount' => 'decimal:4', 'paid_at' => 'datetime'];
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function settlementPayment(): BelongsTo
    {
        return $this->belongsTo(SettlementPayment::class);
    }
}

<?php

namespace App\Models;

use App\Enums\MerchantSubscriptionStatus;
use Database\Factories\MerchantSubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['merchant_id', 'merchant_plan_id', 'previous_subscription_id', 'starts_on', 'ends_on', 'grace_ends_on', 'status', 'plan_name_snapshot', 'price_snapshot', 'currency_code_snapshot', 'syp_denomination_snapshot', 'duration_days_snapshot', 'listing_capacity_snapshot', 'promotional_visibility_snapshot', 'promotional_entitlements_snapshot', 'activation_basis', 'activation_note', 'activated_at', 'activated_by', 'suspended_at', 'suspended_by', 'suspension_reason', 'cancelled_at', 'cancelled_by', 'cancellation_reason', 'created_by'])]
class MerchantSubscription extends Model
{
    /** @use HasFactory<MerchantSubscriptionFactory> */
    use HasFactory;

    /** @var list<string> */
    private const SNAPSHOT_FIELDS = [
        'merchant_id', 'merchant_plan_id', 'previous_subscription_id', 'starts_on', 'ends_on', 'grace_ends_on',
        'plan_name_snapshot', 'price_snapshot', 'currency_code_snapshot', 'syp_denomination_snapshot',
        'duration_days_snapshot', 'listing_capacity_snapshot', 'promotional_visibility_snapshot',
        'promotional_entitlements_snapshot', 'created_by',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $subscription): void {
            throw_if($subscription->isDirty(self::SNAPSHOT_FIELDS), \DomainException::class, 'Merchant subscription snapshots are immutable.');
        });

        static::deleting(function (): never {
            throw new \DomainException('Merchant subscription history cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'grace_ends_on' => 'date', 'status' => MerchantSubscriptionStatus::class, 'price_snapshot' => 'decimal:4', 'promotional_visibility_snapshot' => 'boolean', 'promotional_entitlements_snapshot' => 'array', 'activated_at' => 'datetime', 'suspended_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MerchantPlan::class, 'merchant_plan_id');
    }

    public function previousSubscription(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_subscription_id');
    }
}

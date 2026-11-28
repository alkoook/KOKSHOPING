<?php

namespace App\Models;

use App\Enums\MerchantPlanStatus;
use App\Enums\SypDenomination;
use Database\Factories\MerchantPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'description', 'price', 'currency_code', 'syp_denomination', 'duration_days', 'max_published_listings', 'sort_order', 'has_promotional_visibility', 'promotional_entitlements', 'status', 'archived_at', 'archived_by', 'created_by', 'updated_by'])]
class MerchantPlan extends Model
{
    /** @use HasFactory<MerchantPlanFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['price' => 'decimal:4', 'syp_denomination' => SypDenomination::class, 'has_promotional_visibility' => 'boolean', 'promotional_entitlements' => 'array', 'status' => MerchantPlanStatus::class, 'archived_at' => 'datetime'];
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency_code', 'code');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(MerchantSubscription::class);
    }
}

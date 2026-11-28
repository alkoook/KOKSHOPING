<?php

namespace App\Models;

use App\Enums\MerchantStatus;
use Database\Factories\MerchantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['business_name', 'slug', 'business_category', 'description', 'logo_path', 'cover_path', 'governorate', 'city_area', 'address', 'phone', 'whatsapp', 'business_hours', 'status', 'suspended_at', 'suspended_by', 'suspension_reason', 'archived_at', 'archived_by', 'created_by', 'updated_by'])]
class Merchant extends Model
{
    /** @use HasFactory<MerchantFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['status' => MerchantStatus::class, 'suspended_at' => 'datetime', 'archived_at' => 'datetime'];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(MerchantSubscription::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

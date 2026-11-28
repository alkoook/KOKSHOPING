<?php

namespace Database\Factories;

use App\Models\Merchant;
use App\Models\MerchantPlan;
use App\Models\MerchantSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MerchantSubscription>
 */
class MerchantSubscriptionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'merchant_id' => Merchant::factory(),
            'merchant_plan_id' => MerchantPlan::factory(),
            'starts_on' => now()->startOfDay(),
            'ends_on' => now()->addDays(29)->startOfDay(),
            'status' => 'active',
            'plan_name_snapshot' => 'خطة اختبار',
            'price_snapshot' => '25.0000',
            'currency_code_snapshot' => 'USD',
            'duration_days_snapshot' => 30,
            'listing_capacity_snapshot' => 10,
        ];
    }
}

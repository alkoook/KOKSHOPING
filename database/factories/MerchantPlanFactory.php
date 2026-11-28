<?php

namespace Database\Factories;

use App\Models\MerchantPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MerchantPlan>
 */
class MerchantPlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->words(2, true),
            'description' => fake()->sentence(),
            'price' => '25.0000',
            'currency_code' => 'USD',
            'duration_days' => 30,
            'max_published_listings' => 10,
            'sort_order' => 0,
            'has_promotional_visibility' => false,
            'status' => 'active',
        ];
    }
}

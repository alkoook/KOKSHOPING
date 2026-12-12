<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Promotion>
 */
class PromotionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => fake()->words(3, true),
            'scope' => 'product',
            'product_id' => Product::factory(),
            'discount_type' => 'percentage',
            'value' => '10.0000',
            'minimum_quantity' => 1,
            'is_active' => true,
            'created_by' => User::factory(),
        ];
    }
}

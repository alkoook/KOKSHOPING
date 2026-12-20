<?php

namespace Database\Factories;

use App\Models\Bundle;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Bundle>
 */
class BundleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'price_usd' => '10.0000',
            'price_syp' => '0.0000',
            'is_active' => true,
            'created_by' => User::factory(),
        ];
    }
}

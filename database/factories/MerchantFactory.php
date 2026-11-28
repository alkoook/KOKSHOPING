<?php

namespace Database\Factories;

use App\Models\Merchant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Merchant>
 */
class MerchantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->company();

        return [
            'business_name' => $name,
            'slug' => fake()->unique()->slug(),
            'business_category' => fake()->randomElement(['تجزئة', 'مطاعم', 'خدمات']),
            'description' => fake()->sentence(),
            'governorate' => 'دمشق',
            'city_area' => fake()->streetName(),
            'phone' => fake()->numerify('+9639########'),
            'status' => 'active',
        ];
    }
}

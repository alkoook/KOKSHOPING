<?php

namespace Database\Factories;

use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['code' => strtoupper(fake()->unique()->bothify('SUP-#####')), 'name' => fake()->company(), 'contact_person' => fake()->name(), 'phone' => fake()->unique()->phoneNumber(), 'email' => fake()->unique()->companyEmail(), 'status' => 'active'];
    }
}

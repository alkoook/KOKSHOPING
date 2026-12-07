<?php

namespace Database\Factories;

use App\Models\InventoryInspection;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<InventoryInspection>
 */
class InventoryInspectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'outcome' => 'write_off',
            'quantity' => '1.0000',
            'functional_cost' => '1.0000',
            'reason' => fake()->sentence(),
            'request_key' => (string) Str::uuid(),
            'created_by' => User::factory(),
            'inspected_on' => today()->toDateString(),
            'status' => 'draft',
        ];
    }
}

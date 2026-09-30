<?php

namespace Database\Factories;

use App\Enums\DocumentStatus;
use App\Enums\PaymentMethod;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Expense>
 */
class ExpenseFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'expense_number' => 'EXP-'.fake()->unique()->numerify('########'),
            'expense_category_id' => ExpenseCategory::factory(),
            'expense_date' => today(),
            'currency' => 'USD',
            'amount' => '25.0000',
            'payment_method' => PaymentMethod::Cash,
            'status' => DocumentStatus::Posted,
            'description' => fake()->sentence(4),
            'created_by' => User::factory(),
        ];
    }
}

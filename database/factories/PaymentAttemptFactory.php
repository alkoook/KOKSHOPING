<?php

namespace Database\Factories;

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Models\Order;
use App\Models\PaymentAttempt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PaymentAttempt>
 */
class PaymentAttemptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'method' => PaymentMethod::ShamCash,
            'status' => PaymentAttemptStatus::PendingVerification,
            'currency' => 'USD',
            'amount' => '20.0000',
            'reference' => fake()->numerify('SC-########'),
            'idempotency_key' => (string) Str::uuid(),
        ];
    }
}

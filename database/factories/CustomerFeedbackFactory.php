<?php

namespace Database\Factories;

use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Models\CustomerFeedback;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerFeedback>
 */
class CustomerFeedbackFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $message = fake()->sentence();

        return [
            'name' => fake()->optional(0.8)->name(),
            'phone' => fake()->optional(0.6)->phoneNumber(),
            'type' => fake()->randomElement(FeedbackType::cases())->value,
            'message' => $message,
            'status' => FeedbackStatus::New->value,
            'is_approved' => false,
            'publication_consent' => false,
            'content_hash' => hash('sha256', 'factory:'.fake()->unique()->uuid()),
            'ip_address' => fake()->ipv4(),
        ];
    }
}

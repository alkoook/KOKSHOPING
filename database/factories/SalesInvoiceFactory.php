<?php

namespace Database\Factories;

use App\Enums\DocumentStatus;
use App\Enums\PaymentStatus;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesInvoice>
 */
class SalesInvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_number' => 'SI-'.now()->format('Y').'-'.fake()->unique()->numerify('######'),
            'warehouse_id' => Warehouse::factory(),
            'invoice_date' => today(),
            'status' => DocumentStatus::Draft,
            'payment_status' => PaymentStatus::Unpaid,
            'currency' => 'USD',
            'created_by' => User::factory(),
        ];
    }
}

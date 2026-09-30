<?php

namespace Database\Factories;

use App\Enums\DocumentStatus;
use App\Enums\PaymentStatus;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseInvoice>
 */
class PurchaseInvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_number' => 'PI-'.now()->format('Y').'-'.fake()->unique()->numerify('######'),
            'supplier_id' => Supplier::factory(),
            'warehouse_id' => Warehouse::factory(),
            'invoice_date' => today(),
            'status' => DocumentStatus::Draft,
            'payment_status' => PaymentStatus::Unpaid,
            'currency' => 'USD',
            'created_by' => User::factory(),
        ];
    }
}

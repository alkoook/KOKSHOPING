<?php

namespace Database\Factories;

use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\InventoryLevel;
use App\Models\InventoryOpening;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<InventoryOpening>
 */
class InventoryOpeningFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'inventory_level_id' => fn (): int => InventoryLevel::query()->create([
                'warehouse_id' => Warehouse::factory()->create()->id,
                'product_variant_id' => ProductVariant::factory()->create()->id,
                'quantity' => '1.0000',
            ])->id,
            'opening_date' => today(),
            'verified_quantity' => '1.0000',
            'functional_value' => '1.0000',
            'functional_currency_code' => 'USD',
            'counterpart_account_id' => fn (): int => Account::query()->create([
                'code' => 'OPEN-'.Str::upper(Str::random(10)),
                'name' => 'Test opening equity',
                'type' => AccountType::Equity,
                'normal_balance' => NormalBalance::Credit,
                'is_active' => true,
                'allows_posting' => true,
                'is_control_account' => false,
            ])->id,
            'approved_by' => User::factory(),
            'idempotency_key' => (string) Str::uuid(),
            'verification_note' => 'Verified test opening quantity and cost.',
        ];
    }
}

<?php

namespace Database\Factories;

use App\Enums\AccountType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AccountingAccountMapping>
 */
class AccountingAccountMappingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $purpose = FinancialAccountPurpose::ProductSalesRevenue;

        return [
            'purpose' => $purpose,
            'account_id' => Account::query()->create([
                'code' => 'TEST-'.Str::upper(Str::random(12)),
                'name' => 'Test product sales revenue',
                'type' => AccountType::Revenue,
                'normal_balance' => NormalBalance::Credit,
                'is_active' => true,
                'allows_posting' => true,
                'is_control_account' => false,
            ])->id,
            'configured_by' => User::factory(),
        ];
    }
}

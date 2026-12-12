<?php

use App\Enums\AccountType;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\TreasuryAccountType;
use App\Livewire\Admin\Dashboard;
use App\Models\Account;
use App\Models\User;
use App\Services\TreasuryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Str;
use Tests\Support\PaymentIntegrationTestContext;

test('merchant dashboard excludes courier custody from available store cash', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Super Admin');
    $cash = PaymentIntegrationTestContext::configure($admin);
    $custodyLedger = Account::query()->create([
        'code' => 'DASH-COURIER', 'name' => 'عهدة اختبار اللوحة', 'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'is_control_account' => true, 'allows_posting' => false,
    ]);
    $treasury = app(TreasuryService::class);
    $custody = $treasury->createAccount('عهدة مندوب الاختبار', TreasuryAccountType::Courier,
        FundOwnership::Platform, 'USD', $custodyLedger, $admin);
    $treasury->deposit($cash['usd_cash'], '100.0000', today()->toDateString(), $cash['capital'], $admin, (string) Str::uuid());
    $treasury->transfer($cash['usd_cash'], $custody, '25.0000', today()->toDateString(), $admin, (string) Str::uuid());

    $this->actingAs($admin);
    $dashboard = new Dashboard;
    $dashboard->mount();
    $overview = $dashboard->render()->getData()['merchantOverview'];

    expect(bccomp((string) $overview['availableBalances']->firstWhere('currency_code', 'USD')->original, '75.0000', 4))->toBe(0)
        ->and(bccomp((string) $overview['courierBalances']->firstWhere('currency_code', 'USD')->original, '25.0000', 4))->toBe(0)
        ->and($overview['functionalCurrency'])->toBe('USD')
        ->and($overview['income']['net_income'])->toBe('0.0000');
});

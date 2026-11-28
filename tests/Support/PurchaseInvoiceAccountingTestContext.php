<?php

namespace Tests\Support;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\FinancialPeriod;
use App\Models\User;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingControlAccountService;
use Spatie\Permission\Models\Permission;

final class PurchaseInvoiceAccountingTestContext
{
    /** @return array{inventory:Account,payables:Account} */
    public static function configure(User $actor, string $functionalCurrency = 'USD'): array
    {
        $permissions = [
            'purchases.create',
            'accounting.configuration.manage',
            'accounting.treasury.configure',
            'accounting.exchange-rates.manage',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $actor->givePermissionTo($permissions);
        FinancialPeriod::query()->firstOrCreate(['name' => 'Sales accounting test FY'], [
            'starts_on' => '2020-01-01',
            'ends_on' => '2035-12-31',
            'status' => FinancialPeriodStatus::Open,
        ]);

        $configuration = app(AccountingConfigurationService::class);
        $configuration->setFunctionalCurrency($functionalCurrency, $actor);
        $configuration->activate($actor);

        $inventory = self::account('T-1300', AccountType::Asset, NormalBalance::Debit);
        $payables = self::account('T-2100', AccountType::Liability, NormalBalance::Credit);
        $controls = app(AccountingControlAccountService::class);
        $controls->configure(ControlAccountPurpose::InventoryAsset, $inventory, $actor);
        $controls->configure(ControlAccountPurpose::Payables, $payables, $actor);

        return ['inventory' => $inventory, 'payables' => $payables];
    }

    private static function account(string $code, AccountType $type, NormalBalance $normalBalance): Account
    {
        return Account::query()->create([
            'code' => $code,
            'name' => 'Test '.$code,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'is_active' => true,
            'allows_posting' => false,
            'is_control_account' => true,
        ]);
    }
}

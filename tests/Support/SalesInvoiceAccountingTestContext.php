<?php

namespace Tests\Support;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\FinancialPeriod;
use App\Models\User;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingControlAccountService;
use Spatie\Permission\Models\Permission;

final class SalesInvoiceAccountingTestContext
{
    /** @return array{receivables:Account,revenue:Account,shipping:Account,inventory:Account,cogs:Account} */
    public static function configure(User $actor, bool $shipping = false): array
    {
        $permissions = [
            'sales.create',
            'accounting.configuration.manage',
            'accounting.accounts.manage',
            'accounting.treasury.configure',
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
        $configuration->setFunctionalCurrency('USD', $actor);
        $configuration->activate($actor);

        $receivables = self::account('T-1200', AccountType::Asset, NormalBalance::Debit, true);
        $inventory = self::account('T-1300', AccountType::Asset, NormalBalance::Debit, true);
        $cogs = self::account('T-5100', AccountType::Expense, NormalBalance::Debit);
        $revenue = self::account('T-4100', AccountType::Revenue, NormalBalance::Credit);
        $shippingRevenue = self::account('T-4200', AccountType::Revenue, NormalBalance::Credit);
        app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::Receivables, $receivables, $actor);
        app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::InventoryAsset, $inventory, $actor);
        $mappings = app(AccountingAccountMappingService::class);
        $mappings->configure(FinancialAccountPurpose::ProductSalesRevenue->value, $revenue->id, $actor);
        $mappings->configure(FinancialAccountPurpose::CostOfGoodsSold->value, $cogs->id, $actor);

        if ($shipping) {
            $mappings->configure(FinancialAccountPurpose::ShippingRevenue->value, $shippingRevenue->id, $actor);
        }

        return ['receivables' => $receivables, 'revenue' => $revenue, 'shipping' => $shippingRevenue, 'inventory' => $inventory, 'cogs' => $cogs];
    }

    private static function account(string $code, AccountType $type, NormalBalance $normalBalance, bool $control = false): Account
    {
        return Account::query()->firstOrCreate(['code' => $code], [
            'name' => 'Test '.$code,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'is_active' => true,
            'allows_posting' => ! $control,
            'is_control_account' => $control,
        ]);
    }
}

<?php

namespace Tests\Support;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\AccountingControlAccountService;
use App\Services\TreasuryService;
use Spatie\Permission\Models\Permission;

final class PaymentIntegrationTestContext
{
    /** @return array{usd_cash:TreasuryAccount,syp_cash:TreasuryAccount,capital:Account} */
    public static function configure(User $actor): array
    {
        SalesInvoiceAccountingTestContext::configure($actor);
        PurchaseInvoiceAccountingTestContext::configure($actor);

        $permissions = [
            'sales.create',
            'purchases.create',
            'accounting.payments.manage',
            'accounting.treasury.configure',
            'accounting.treasury.manage',
            'accounting.exchange-rates.manage',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $actor->givePermissionTo($permissions);
        $accounts = [
            'usd_cash' => self::account('P-1100', AccountType::Asset, NormalBalance::Debit, true),
            'syp_cash' => self::account('P-1110', AccountType::Asset, NormalBalance::Debit, true),
            'customer_advances' => self::account('P-2200', AccountType::Liability, NormalBalance::Credit, true),
            'supplier_advances' => self::account('P-1300', AccountType::Asset, NormalBalance::Debit, true),
            'fx_gain' => self::account('P-4200', AccountType::Revenue, NormalBalance::Credit, true),
            'fx_loss' => self::account('P-5200', AccountType::Expense, NormalBalance::Debit, true),
            'capital' => self::account('P-3100', AccountType::Equity, NormalBalance::Credit),
        ];
        $controls = app(AccountingControlAccountService::class);
        $controls->configure(ControlAccountPurpose::CustomerAdvances, $accounts['customer_advances'], $actor);
        $controls->configure(ControlAccountPurpose::SupplierAdvances, $accounts['supplier_advances'], $actor);
        $controls->configure(ControlAccountPurpose::RealizedFxGain, $accounts['fx_gain'], $actor);
        $controls->configure(ControlAccountPurpose::RealizedFxLoss, $accounts['fx_loss'], $actor);
        $treasury = app(TreasuryService::class);

        return [
            'usd_cash' => $treasury->createAccount('Payment test USD cash', TreasuryAccountType::Cashbox, FundOwnership::Platform, 'USD', $accounts['usd_cash'], $actor),
            'syp_cash' => $treasury->createAccount('Payment test SYP cash', TreasuryAccountType::Cashbox, FundOwnership::Platform, 'SYP', $accounts['syp_cash'], $actor),
            'capital' => $accounts['capital'],
        ];
    }

    private static function account(string $code, AccountType $type, NormalBalance $normalBalance, bool $control = false): Account
    {
        return Account::query()->create([
            'code' => $code,
            'name' => 'Payment test '.$code,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'is_active' => true,
            'allows_posting' => ! $control,
            'is_control_account' => $control,
        ]);
    }
}

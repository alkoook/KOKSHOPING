<?php

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\Currency;
use App\Models\FinancialPeriod;
use App\Models\User;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingControlAccountService;
use App\Services\AuditService;
use App\Services\StorefrontSettings;
use App\Services\TreasuryService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/**
 * Local-development bootstrap for the accounting layer.
 *
 * Creates a financial period, a minimal chart of accounts, the control-account
 * mappings, two ShamCash treasury accounts (USD and SYP) and points the storefront
 * ShamCash settings at them. Run once on an EMPTY accounting setup:
 *
 *   php artisan db:seed --class=AccountingBootstrapSeeder
 *
 * It does nothing if any account already exists. Review the chart of accounts with
 * an accountant before real use.
 */
class AccountingBootstrapSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('The sample accounting bootstrap is restricted to local and testing environments. Configure production accounts explicitly.');
        }

        if (Account::query()->exists()) {
            $this->command?->warn('Accounts already exist. Nothing was changed.');

            return;
        }

        $actor = User::query()->orderBy('id')->first();

        if ($actor === null) {
            $this->command?->error('No users found. Seed the admin user first.');

            return;
        }

        foreach (['USD', 'SYP'] as $code) {
            if (! Currency::query()->whereKey($code)->where('is_active', true)->exists()) {
                $this->command?->error("Currency {$code} is missing or inactive. Nothing was changed.");

                return;
            }
        }

        $permissions = [
            'sales.create',
            'purchases.create',
            'accounting.configuration.manage',
            'accounting.accounts.manage',
            'accounting.payments.manage',
            'accounting.treasury.configure',
            'accounting.treasury.manage',
            'accounting.exchange-rates.manage',
        ];

        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $actor->givePermissionTo($permissions);

        DB::transaction(function () use ($actor): void {
            foreach ([
                ['name' => 'السنة المالية 2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31'],
                ['name' => 'السنة المالية 2027', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31'],
            ] as $period) {
                FinancialPeriod::query()->firstOrCreate(['name' => $period['name']], [
                    'starts_on' => $period['starts_on'],
                    'ends_on' => $period['ends_on'],
                    'status' => FinancialPeriodStatus::Open,
                ]);
            }

            $configuration = app(AccountingConfigurationService::class);
            $configuration->setFunctionalCurrency('USD', $actor);
            $configuration->activate($actor);

            $cashUsd = $this->account('1110', 'صندوق شام كاش - دولار', AccountType::Asset, NormalBalance::Debit, true);
            $cashSyp = $this->account('1120', 'صندوق شام كاش - ليرة', AccountType::Asset, NormalBalance::Debit, true);
            $receivables = $this->account('1200', 'ذمم العملاء', AccountType::Asset, NormalBalance::Debit, true);
            $supplierAdvances = $this->account('1300', 'دفعات مقدمة للموردين', AccountType::Asset, NormalBalance::Debit, true);
            $payables = $this->account('2100', 'ذمم الموردين', AccountType::Liability, NormalBalance::Credit, true);
            $customerAdvances = $this->account('2200', 'دفعات مقدمة من العملاء', AccountType::Liability, NormalBalance::Credit, true);
            $capital = $this->account('3100', 'رأس المال', AccountType::Equity, NormalBalance::Credit);
            $salesRevenue = $this->account('4100', 'إيرادات المبيعات', AccountType::Revenue, NormalBalance::Credit);
            $shippingRevenue = $this->account('4200', 'إيرادات الشحن', AccountType::Revenue, NormalBalance::Credit);
            $fxGain = $this->account('4900', 'أرباح فروقات العملة المحققة', AccountType::Revenue, NormalBalance::Credit, true);
            $fxLoss = $this->account('5900', 'خسائر فروقات العملة المحققة', AccountType::Expense, NormalBalance::Debit, true);

            $controls = app(AccountingControlAccountService::class);
            $controls->configure(ControlAccountPurpose::Receivables, $receivables, $actor);
            $controls->configure(ControlAccountPurpose::Payables, $payables, $actor);
            $controls->configure(ControlAccountPurpose::CustomerAdvances, $customerAdvances, $actor);
            $controls->configure(ControlAccountPurpose::SupplierAdvances, $supplierAdvances, $actor);
            $controls->configure(ControlAccountPurpose::RealizedFxGain, $fxGain, $actor);
            $controls->configure(ControlAccountPurpose::RealizedFxLoss, $fxLoss, $actor);

            $mappings = app(AccountingAccountMappingService::class);
            $mappings->configure(FinancialAccountPurpose::ProductSalesRevenue->value, $salesRevenue->id, $actor);
            $mappings->configure(FinancialAccountPurpose::ShippingRevenue->value, $shippingRevenue->id, $actor);

            $treasury = app(TreasuryService::class);
            $usd = $treasury->createAccount('شام كاش - دولار', TreasuryAccountType::Cashbox, FundOwnership::Platform, 'USD', $cashUsd, $actor);
            $syp = $treasury->createAccount('شام كاش - ليرة', TreasuryAccountType::Cashbox, FundOwnership::Platform, 'SYP', $cashSyp, $actor);

            app(StorefrontSettings::class)->update([
                'storefront.sham_cash_treasury_account_id_usd' => (string) $usd->id,
                'storefront.sham_cash_treasury_account_id_syp' => (string) $syp->id,
                'storefront.customer_advances_account_id' => (string) $customerAdvances->id,
            ], app(AuditService::class), $actor);

            // Kept only so the account list below documents what exists.
            unset($capital);
        });

        $this->command?->info('Accounting bootstrap done: periods, accounts, control accounts, ShamCash treasuries and storefront settings.');
    }

    private function account(string $code, string $name, AccountType $type, NormalBalance $normalBalance, bool $control = false): Account
    {
        return Account::query()->create([
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'is_active' => true,
            'allows_posting' => ! $control,
            'is_control_account' => $control,
        ]);
    }
}

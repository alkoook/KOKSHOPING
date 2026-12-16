<?php

namespace Database\Seeders;

use App\Enums\FinancialPeriodStatus;
use App\Enums\TreasuryAccountType;
use App\Models\AccountingConfiguration;
use App\Models\FinancialPeriod;
use App\Models\User;
use App\Services\AccountingConfigurationService;
use App\Services\CommercialInitializationService;
use App\Services\FinancialPeriodService;
use App\Services\StorefrontTreasurySetupService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('لا تشغّل DatabaseSeeder في الإنتاج. استخدم أوامر التهيئة الإنتاجية المخصصة بعد أخذ نسخة احتياطية.');
        }

        $this->call([
            RolePermissionSeeder::class,
            StoreSettingsSeeder::class,
            AdminUserSeeder::class,
        ]);

        $actor = User::query()->where('email', config('kokshoping.admin.email'))->firstOrFail();
        DB::transaction(function () use ($actor): void {
            app(CommercialInitializationService::class)->initialize($actor);

            $configuration = AccountingConfiguration::query()->where('singleton_key', 1)->first();
            if ($configuration !== null && $configuration->functional_currency_code !== 'USD') {
                throw new \DomainException('لا يمكن تغيير العملة الوظيفية الحالية تلقائياً أثناء التهيئة المحلية.');
            }

            $accounting = app(AccountingConfigurationService::class);
            $accounting->setFunctionalCurrency('USD', $actor);
            $accounting->activate($actor);

            $year = today()->year;
            $startsOn = $year.'-01-01';
            $endsOn = $year.'-12-31';
            $period = FinancialPeriod::query()
                ->whereDate('starts_on', '<=', $startsOn)
                ->whereDate('ends_on', '>=', $endsOn)
                ->first();

            if ($period === null) {
                app(FinancialPeriodService::class)->create('السنة المالية '.$year, $startsOn, $endsOn, $actor);
            } elseif ($period->status !== FinancialPeriodStatus::Open) {
                throw new \DomainException('الفترة المالية للسنة الحالية ليست مفتوحة؛ لن تعيد التهيئة فتحها تلقائياً.');
            }

            $treasuries = app(StorefrontTreasurySetupService::class);
            foreach (['USD', 'SYP'] as $currency) {
                $treasuries->enable($currency, TreasuryAccountType::Cashbox, $actor);
                $treasuries->enable($currency, TreasuryAccountType::Wallet, $actor);
            }
        }, attempts: 3);
    }
}

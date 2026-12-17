<?php

namespace App\Console\Commands;

use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\TreasuryAccountType;
use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\FinancialPeriod;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingConfigurationService;
use App\Services\AuditService;
use App\Services\CommercialInitializationService;
use App\Services\FinancialPeriodService;
use App\Services\StorefrontTreasurySetupService;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('production:initialize-accounting {--actor= : بريد المدير الأعلى الذي يوافق على التهيئة} {--dry-run : فحص للقراءة فقط} {--confirm : تأكيد إنشاء العناصر الناقصة} {--activate-usd : طلب تفعيل USD عملة وظيفية} {--approve-usd : إقرار مستقل للعملة الوظيفية USD} {--approve-period= : إقرار إنشاء أو إعادة استخدام الفترة المالية للسنة المحددة}')]
#[Description('فحص أو تهيئة الحسابات الإنتاجية دون أرصدة افتتاحية أو أسعار صرف مفترضة')]
class InitializeProductionAccounting extends Command
{
    public function handle(CommercialInitializationService $initializer, AccountingConfigurationService $configurationService, FinancialPeriodService $periods, StorefrontTreasurySetupService $treasuries, AccountingAccountMappingService $mappings, AuditService $audit): int
    {
        if (! app()->isProduction()) {
            $this->error('هذا الأمر مخصص لبيئة الإنتاج فقط.');

            return self::FAILURE;
        }

        $email = trim((string) $this->option('actor'));
        $actor = User::query()->where('email', $email)->where('is_active', true)->first();
        if ($email === '' || $actor === null || ! $actor->hasRole('Super Admin')) {
            $this->error('حدّد مديراً أعلى نشطاً موجوداً عبر --actor دون تغيير صلاحيات أي مستخدم.');

            return self::FAILURE;
        }

        foreach (['accounting.configuration.manage', 'accounting.accounts.manage', 'accounting.treasury.configure'] as $permission) {
            if (! $actor->can($permission)) {
                $this->error('تنقص المدير صلاحية التهيئة: '.$permission);

                return self::FAILURE;
            }
        }

        $configuration = AccountingConfiguration::query()->where('singleton_key', 1)->first();
        $this->line('العملة الوظيفية الحالية: '.($configuration?->functional_currency_code ?? 'غير محددة'));
        $this->line('التفعيل الحالي: '.($configuration?->activated_at ? 'نعم' : 'لا'));
        if ($this->option('dry-run')) {
            $this->info('فحص فقط: لم تُنشأ حسابات أو فترات أو خزائن أو قيود. راجع دليل الحسابات والربط قبل التنفيذ.');

            return self::SUCCESS;
        }

        if (! $this->option('confirm')) {
            $this->error('التهيئة تتطلب --confirm بعد مراجعة نتائج --dry-run وأخذ نسخة احتياطية.');

            return self::FAILURE;
        }

        $activateUsd = (bool) $this->option('activate-usd');
        $year = today()->year;
        if (! $activateUsd || ! $this->option('approve-usd')) {
            $this->error('تفعيل USD يتطلب إقراراً مستقلاً عبر --approve-usd.');

            return self::FAILURE;
        }

        if ((string) $this->option('approve-period') !== (string) $year) {
            $this->error('اعتماد الفترة المالية يتطلب --approve-period='.$year.' صراحةً.');

            return self::FAILURE;
        }

        if ($activateUsd && $configuration !== null && $configuration->functional_currency_code !== 'USD') {
            $this->error('العملة الوظيفية الحالية ليست USD؛ لن تُغيّر تلقائياً.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($initializer, $configurationService, $periods, $treasuries, $mappings, $audit, $actor, $year): void {
                $initializer->initialize($actor);

                $configuration = AccountingConfiguration::query()->where('singleton_key', 1)->lockForUpdate()->first();
                if ($configuration !== null && $configuration->functional_currency_code !== 'USD') {
                    throw new DomainException('العملة الوظيفية القائمة ليست USD؛ راجع الإعداد قبل إعادة التهيئة.');
                }
                if (! Currency::query()->whereKey('USD')->where('is_active', true)->exists()) {
                    throw new DomainException('العملة USD غير مهيأة أو غير نشطة.');
                }
                if ($configuration === null) {
                    $configurationService->setFunctionalCurrency('USD', $actor);
                }
                $configurationService->activate($actor);

                $startsOn = $year.'-01-01';
                $endsOn = $year.'-12-31';
                $period = FinancialPeriod::query()->whereDate('starts_on', '<=', $startsOn)
                    ->whereDate('ends_on', '>=', $endsOn)->lockForUpdate()->first();
                if ($period === null) {
                    $periods->create('السنة المالية '.$year, $startsOn, $endsOn, $actor);
                } elseif ($period->status !== FinancialPeriodStatus::Open) {
                    throw new DomainException('الفترة المالية القائمة للسنة الحالية ليست مفتوحة؛ لن تُفتح تلقائياً.');
                }

                foreach (['USD', 'SYP'] as $currency) {
                    $treasuries->enable($currency, TreasuryAccountType::Cashbox, $actor);
                    $wallets = TreasuryAccount::query()->where('type', TreasuryAccountType::Wallet)
                        ->where('fund_ownership', FundOwnership::Platform)
                        ->where('currency_code', $currency)->lockForUpdate()->get();
                    if ($wallets->count() > 1) {
                        throw new DomainException('توجد محافظ شام كاش متعددة بعملة '.$currency.'؛ حدّد الربط الصحيح يدوياً قبل التهيئة.');
                    }
                    $treasuries->enable($currency, TreasuryAccountType::Wallet, $actor, $wallets->first()?->id);
                }

                $incomplete = collect($mappings->overview())->filter(fn (array $row): bool => $row['required'] && $row['status'] !== 'valid');
                if ($incomplete->isNotEmpty()) {
                    throw new DomainException('ربط محاسبي مطلوب غير صالح: '.$incomplete->pluck('label')->implode('، '));
                }

                $audit->record('accounting.production_initialization', null, $actor, newValues: [
                    'functional_currency' => 'USD',
                    'period_year' => $year,
                ]);
            }, attempts: 3);
        } catch (DomainException $exception) {
            $this->error('تعارض في التهيئة؛ لم يُعتمد التغيير: '.$exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('تعذرت التهيئة؛ تراجعت المعاملة. راجع السجلات ومطابقة البيانات قبل إعادة المحاولة.');

            return self::FAILURE;
        }

        $this->info('انتهت التهيئة. افحص production:check --strict-finance والربط الفعلي قبل أي عملية مالية.');

        return self::SUCCESS;
    }
}

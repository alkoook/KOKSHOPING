<?php

namespace App\Console\Commands;

use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\User;
use App\Services\AccountingConfigurationService;
use App\Services\AuditService;
use App\Services\CommercialInitializationService;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('production:initialize-accounting {--actor= : بريد المدير الأعلى الذي يوافق على التهيئة} {--dry-run : فحص للقراءة فقط} {--confirm : تأكيد إنشاء العناصر الناقصة} {--activate-usd : طلب تفعيل USD عملة وظيفية} {--approve-usd : إقرار مستقل للعملة الوظيفية USD}')]
#[Description('فحص أو تهيئة الحسابات الإنتاجية دون أرصدة افتتاحية أو أسعار صرف مفترضة')]
class InitializeProductionAccounting extends Command
{
    public function handle(CommercialInitializationService $initializer, AccountingConfigurationService $configurationService, AuditService $audit): int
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
        if ($activateUsd && ! $this->option('approve-usd')) {
            $this->error('تفعيل USD يتطلب إقراراً مستقلاً عبر --approve-usd.');

            return self::FAILURE;
        }

        if ($activateUsd && $configuration !== null && $configuration->functional_currency_code !== 'USD') {
            $this->error('العملة الوظيفية الحالية ليست USD؛ لن تُغيّر تلقائياً.');

            return self::FAILURE;
        }

        if ($activateUsd && ! Currency::query()->whereKey('USD')->where('is_active', true)->exists()) {
            $this->error('العملة USD غير مهيأة أو غير نشطة؛ لن يتم تفعيل المحاسبة.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($initializer, $configurationService, $audit, $actor, $activateUsd): void {
                $initializer->initialize($actor);
                if ($activateUsd) {
                    $configurationService->setFunctionalCurrency('USD', $actor);
                    $configurationService->activate($actor);
                }
                $audit->record('accounting.production_initialization', null, $actor, newValues: [
                    'functional_currency_activation_requested' => $activateUsd,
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

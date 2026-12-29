<?php

namespace App\Console\Commands;

use App\Enums\PaymentMethod;
use App\Models\AccountingConfiguration;
use App\Models\FinancialPeriod;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Services\FinancialReadinessService;
use App\Services\StorefrontPaymentAvailability;
use App\Services\StorefrontSettings;
use App\Services\TelegramService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

#[Signature('production:check {--strict-finance : اعتبار عدم جاهزية العمليات المالية فشلًا}')]
#[Description('فحص إعدادات الإنتاج والأصول والجاهزية المالية دون أي تغيير')]
class CheckProductionReadiness extends Command
{
    public function handle(FinancialReadinessService $readiness, Migrator $migrator, TelegramService $telegram, StorefrontSettings $storefront, StorefrontPaymentAvailability $payments): int
    {
        $failures = [];
        $warnings = [];

        if (! app()->isProduction()) {
            $failures[] = 'APP_ENV يجب أن يكون production.';
        }

        if (PHP_VERSION_ID < 80500) {
            $failures[] = 'يتطلب النشر إصدار PHP 8.5 أو أحدث.';
        }

        foreach (['bcmath', 'curl', 'mbstring', 'openssl', 'pdo_mysql', 'dom', 'fileinfo', 'gd', 'iconv', 'libxml', 'simplexml', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'zlib'] as $extension) {
            if (! extension_loaded($extension)) {
                $failures[] = "امتداد PHP المطلوب غير متاح: {$extension}.";
            }
        }

        if (config('app.debug')) {
            $failures[] = 'عطّل APP_DEBUG.';
        }

        $key = config('app.key');

        if (! is_string($key) || ! str_starts_with($key, 'base64:') || strlen((string) base64_decode(substr($key, 7), true)) !== 32) {
            $failures[] = 'APP_KEY مفقود؛ ولّده مرة واحدة فقط واحفظه.';
        }

        $installationUrls = [
            'branch1' => 'https://kokilo-sy.com',
            'branch2' => 'https://branch2.kokilo-sy.com',
        ];
        $installation = config('kokshoping.installation');
        $expectedUrl = is_string($installation) ? ($installationUrls[$installation] ?? null) : null;
        if ($expectedUrl === null) {
            $failures[] = 'هوية التثبيت غير صالحة؛ اضبط KOKILO_INSTALLATION على branch1 أو branch2.';
        } elseif (config('app.url') !== $expectedUrl) {
            $failures[] = 'اضبط APP_URL='.$expectedUrl.' لهذا التثبيت.';
        }

        if (config('database.default') !== 'mysql') {
            $failures[] = 'استخدم اتصال MySQL/MariaDB في الإنتاج.';
        }

        if (config('queue.default') !== 'database') {
            $failures[] = 'اضبط QUEUE_CONNECTION=database لمعالجة إشعارات Telegram عبر cron.';
        }
        if ((int) config('queue.connections.database.retry_after') <= 100) {
            $failures[] = 'اضبط DB_QUEUE_RETRY_AFTER على قيمة أكبر من مهلة العامل 100 ثانية، مثل 180.';
        }

        if (config('cache.default') !== 'database') {
            $failures[] = 'اضبط CACHE_STORE=database لأقفال الجدولة وTelegram.';
        }

        if (! is_file(public_path('build/manifest.json'))) {
            $failures[] = 'ملف public/build/manifest.json مفقود؛ ابنِ الأصول محليًا وارفع public/build.';
        }

        foreach (['kokilo-logo-purple.png', 'kokilo-logo-ivory.png', 'favicon.ico'] as $brandAsset) {
            if (! is_file(public_path('images/branding/KOKILO-Brand-Assets/'.$brandAsset))) {
                $failures[] = 'أصل العلامة مفقود: '.$brandAsset.'. ارفع مجلد KOKILO-Brand-Assets كاملًا.';
            }
        }

        foreach ([storage_path(), base_path('bootstrap/cache')] as $path) {
            if (! is_writable($path)) {
                $failures[] = "المسار غير قابل للكتابة: {$path}";
            }
        }

        try {
            DB::connection()->getPdo();

            if (Schema::hasTable('migrations')) {
                $pending = array_diff(array_keys($migrator->getMigrationFiles(database_path('migrations'))), $migrator->getRepository()->getRan());

                if ($pending !== []) {
                    $failures[] = 'توجد ترحيلات معلقة؛ راجعها وخذ نسخة احتياطية قبل تنفيذها يدويًا: '.implode(', ', $pending);
                }
            } else {
                $failures[] = 'جدول migrations مفقود؛ أكمل التهيئة اليدوية أولًا.';
            }

            foreach (['users', 'roles', 'jobs', 'failed_jobs', 'cache', 'cache_locks', 'settings', 'accounting_configurations', 'financial_periods', 'background_tasks', 'daily_business_summaries', 'promotions'] as $table) {
                if (! Schema::hasTable($table)) {
                    $failures[] = "الجدول {$table} مفقود؛ راجع الترحيلات المعلقة والنسخة الاحتياطية.";
                }
            }

            if (Schema::hasTable('settings') && Schema::hasTable('treasury_accounts')) {
                $checkoutCurrency = (string) ($storefront->get('currency.default', 'USD') ?: 'USD');
                foreach ([PaymentMethod::ShamCash, PaymentMethod::CashOnDelivery] as $method) {
                    $this->line($method->value.': '.($payments->available($method, $checkoutCurrency) ? 'متاح' : 'غير متاح'));
                }
                if (! $payments->available(PaymentMethod::ShamCash, $checkoutCurrency)
                    && ! $payments->available(PaymentMethod::CashOnDelivery, $checkoutCurrency)) {
                    $warnings[] = 'لا توجد وسيلة دفع مهيأة ومتاحة لعملة المتجر؛ سيتعطل Checkout حتى تهيئة وسيلة واحدة.';
                }
            }

            if (Schema::hasTable('shipping_methods') && Schema::hasTable('shipping_areas')
                && ! ShippingMethod::query()->where('is_active', true)
                    ->whereHas('areas', fn ($query) => $query->where('is_active', true))->exists()) {
                $warnings[] = 'لا توجد طريقة شحن نشطة لها منطقة نشطة؛ سيتعطل Checkout حتى التهيئة.';
            }

            if (Schema::hasTable('settings') && Setting::query()->where('key', 'telegram.enabled')->value('value') === '1') {
                try {
                    if (blank($telegram->token()) || blank($telegram->chatId())) {
                        $failures[] = 'Telegram مفعل لكن بيانات البوت أو وجهة الإرسال غير مكتملة. راجع الإعدادات دون عرض الرمز السري.';
                    }
                } catch (\Throwable) {
                    $failures[] = 'تعذر فك تشفير رمز Telegram؛ تحقق من APP_KEY وإعدادات التكامل دون تغيير المفتاح.';
                }

                if (! $telegram->enabledFor('new_orders')) {
                    $warnings[] = 'إشعارات الطلبات الجديدة عبر Telegram معطلة في إعدادات الأحداث.';
                }
            }

            if (Schema::hasTable('jobs')) {
                $this->line('مهام الطابور المعلقة: '.DB::table('jobs')->count());
            }
            if (Schema::hasTable('jobs')) {
                $lastWorker = Cache::get('background:worker:last_seen');
                if (! $lastWorker || Carbon::parse($lastWorker)->lt(now()->subMinutes(3))) {
                    $warnings[] = 'عامل المهام الخلفية غير نشط خلال آخر 3 دقائق؛ اضبط cron لتشغيل schedule:run كل دقيقة.';
                    if (DB::table('jobs')->exists()) {
                        $failures[] = 'مهام معلقة دون عامل نشط؛ تحقق من cron ثم أعد فحص الجاهزية.';
                    }
                }
            }
            if (Schema::hasTable('failed_jobs')) {
                $failedJobs = DB::table('failed_jobs')->count();
                $this->line('مهام الطابور الفاشلة: '.$failedJobs);
                if ($failedJobs > 0) {
                    $warnings[] = 'راجع queue:failed وأصلح السبب قبل إعادة محاولة المهام الفاشلة.';
                }
            }

            if (Schema::hasTable('accounting_configurations') && Schema::hasTable('financial_periods')) {
                $configuration = AccountingConfiguration::query()->where('singleton_key', 1)->first();
                $currency = $configuration?->functional_currency_code;
                $this->line('العملة الوظيفية: '.($currency ?: 'غير مهيأة'));
                $this->line('تفعيل المحاسبة: '.($configuration?->activated_at ? 'نعم' : 'لا'));
                $this->line('الفترات المالية: '.FinancialPeriod::query()->count());

                foreach (['sales_invoice', 'purchase_invoice', 'storefront_delivery'] as $operation) {
                    $result = $readiness->assess($operation, now()->toDateString(), $currency);
                    $this->line("{$operation}: {$result['status']}");

                    foreach (array_unique([...$result['missing_configuration'], ...$result['business_decisions'], ...$result['next_actions']]) as $action) {
                        $this->warn('  - '.$action);
                    }

                    if ($this->option('strict-finance') && $result['status'] !== 'ready') {
                        $failures[] = "العملية {$operation} غير جاهزة ماليًا.";
                    }
                }
            }
        } catch (\Throwable) {
            $failures[] = 'تعذر التحقق من قاعدة البيانات أو الجاهزية المالية؛ راجع الاتصال والترحيلات.';
        }

        foreach ($failures as $failure) {
            $this->error($failure);
        }

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }

        if ($failures !== []) {
            return self::FAILURE;
        }

        $this->info('فحوص إعدادات الإنتاج الأساسية ناجحة. لا يعني ذلك اعتماد السياسات المالية أو اكتمال النشر.');

        return self::SUCCESS;
    }
}

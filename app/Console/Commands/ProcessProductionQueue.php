<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

#[Signature('production:process-queue')]
#[Description('معالجة دفعة محدودة من مهام قاعدة البيانات داخل عملية PHP واحدة مع منع التداخل')]
class ProcessProductionQueue extends Command
{
    public function handle(): int
    {
        if (! app()->isProduction() || config('queue.default') !== 'database' || config('cache.default') !== 'database') {
            $this->error('يتطلب الأمر بيئة production واتصال queue وقفل cache من نوع database.');

            return self::FAILURE;
        }

        $lock = Cache::lock('production:database-queue-cron', 120);

        if (! $lock->get()) {
            $this->line('عامل الطابور السابق ما زال نشطًا؛ تم تخطي هذه الدورة.');

            return self::SUCCESS;
        }

        try {
            return Artisan::call('queue:work', [
                'connection' => 'database',
                '--queue' => 'default',
                '--stop-when-empty' => true,
                '--max-time' => 45,
                '--timeout' => 20,
                '--tries' => 3,
                '--no-interaction' => true,
            ]);
        } finally {
            $lock->release();
        }
    }
}

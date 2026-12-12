<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

#[Signature('background:run')]
#[Description('تشغيل دفعة آمنة من مهام قاعدة البيانات المجدولة')]
class RunBackgroundQueue extends Command
{
    public function handle(): int
    {
        if (config('queue.default') !== 'database') {
            $this->error('يجب ضبط QUEUE_CONNECTION=database.');

            return self::FAILURE;
        }

        $lock = Cache::lock('background:worker:lock', 180);
        if (! $lock->get()) {
            $this->warn('عامل آخر قيد التشغيل.');

            return self::SUCCESS;
        }

        try {
            Cache::put('background:worker:last_seen', now()->toIso8601String(), now()->addMinutes(10));

            return Artisan::call('queue:work', [
                'connection' => 'database',
                '--queue' => 'default,exports',
                '--stop-when-empty' => true,
                '--max-time' => 45,
                '--timeout' => 100,
                '--tries' => 3,
                '--memory' => 256,
                '--no-interaction' => true,
            ]);
        } finally {
            $lock->release();
        }
    }
}

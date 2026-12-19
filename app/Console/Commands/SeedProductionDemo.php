<?php

namespace App\Console\Commands;

use App\Models\User;
use Database\Seeders\QuickDemoSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

#[Signature('production:seed-demo')]
#[Description('Seed demo data on production after explicit maintenance + DB reset')]
class SeedProductionDemo extends Command
{
    public function handle(): int
    {
        // 1. Maintenance mode إلزامي
        if (! app()->isDownForMaintenance()) {
            $this->error('فعّل وضع الصيانة أولاً: php artisan down');
            return self::FAILURE;
        }

        // 2. Super Admin موجود
        $actor = User::query()
            ->where('email', config('kokshoping.admin.email'))
            ->first();

        if (! $actor || ! $actor->is_active || ! $actor->hasRole('Super Admin')) {
            $this->error('Super Admin غير موجود أو غير مفعّل.');
            return self::FAILURE;
        }

        // 3. DB فاضية
        if (DB::table('sales_invoices')->exists() || DB::table('purchase_invoices')->exists()) {
            $this->error('قاعدة البيانات ليست فارغة.');
            return self::FAILURE;
        }

        $this->info('بدء زرع البيانات التجريبية...');
        app(QuickDemoSeeder::class)->run();
        $this->info('✅ تم بنجاح.');

        return self::SUCCESS;
    }
}
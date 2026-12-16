<?php

namespace Database\Seeders;

use App\Enums\TreasuryAccountType;
use App\Models\User;
use App\Services\CommercialInitializationService;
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

            $treasuries = app(StorefrontTreasurySetupService::class);
            foreach (['USD', 'SYP'] as $currency) {
                $treasuries->enable($currency, TreasuryAccountType::Cashbox, $actor);
                $treasuries->enable($currency, TreasuryAccountType::Wallet, $actor);
            }
        }, attempts: 3);
    }
}

<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\CommercialInitializationService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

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
        app(CommercialInitializationService::class)->initialize($actor);
    }
}

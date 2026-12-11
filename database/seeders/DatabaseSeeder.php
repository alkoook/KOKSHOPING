<?php

namespace Database\Seeders;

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
            ReferenceDataSeeder::class,
            StoreSettingsSeeder::class,
            AdminUserSeeder::class,
            KokiloAccountingSeeder::class,
        ]);
    }
}

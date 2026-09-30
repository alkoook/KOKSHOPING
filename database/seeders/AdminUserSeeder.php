<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminUserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $user = User::query()->firstOrCreate(
            ['email' => config('kokshoping.admin.email')],
            [
                'name' => config('kokshoping.admin.name'),
                'password' => config('kokshoping.admin.password'),
                'email_verified_at' => now(),
                'is_active' => true,
                'locale' => 'ar',
                'theme' => 'system',
            ],
        );

        if (! $user->wasRecentlyCreated && Hash::check('123456', $user->password)) {
            $user->forceFill(['password' => config('kokshoping.admin.password')])->save();
        }

        $user->syncRoles(['Super Admin']);
    }
}

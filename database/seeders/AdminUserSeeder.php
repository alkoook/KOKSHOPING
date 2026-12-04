<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminUserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('إنشاء حساب المدير التجريبي مسموح في بيئة التطوير والاختبار فقط.');
        }

        $email = config('kokshoping.admin.email');
        $password = config('kokshoping.admin.password');

        if (! is_string($email) || ! filter_var($email, FILTER_VALIDATE_EMAIL) || ! is_string($password) || mb_strlen($password) < 12 || $password === '123456' || $password === 'ChangeMe123!') {
            throw new RuntimeException('حدد بريد مدير صالحاً وكلمة مرور فريدة لا تقل عن 12 محرفاً قبل إنشاء الحساب التجريبي.');
        }

        $user = User::query()->firstOrCreate(
            ['email' => $email],
            [
                'name' => config('kokshoping.admin.name'),
                'password' => $password,
                'email_verified_at' => now(),
                'is_active' => true,
                'locale' => 'ar',
                'theme' => 'system',
            ],
        );

        $legacyAccount = ! $user->wasRecentlyCreated && Hash::check('123456', $user->password);

        if (! $user->wasRecentlyCreated && ! $legacyAccount) {
            return;
        }

        if ($legacyAccount) {
            $user->forceFill(['password' => $password])->save();
        }

        $user->syncRoles(['Super Admin']);
    }
}

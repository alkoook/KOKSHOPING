<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

#[Signature('production:create-super-admin {--name= : اسم المدير} {--email= : بريده الإلكتروني} {--confirm : تأكيد إنشاء حساب إنتاجي جديد}')]
#[Description('إنشاء مدير أعلى للإنتاج بكلمة مرور مخفية، دون تشغيل بذور التطوير')]
class CreateProductionSuperAdmin extends Command
{
    public function handle(): int
    {
        if (! app()->isProduction() || ! $this->option('confirm')) {
            $this->error('هذا الأمر مخصص للإنتاج ويتطلب الخيار --confirm.');

            return self::FAILURE;
        }

        $name = trim((string) ($this->option('name') ?: $this->ask('اسم المدير')));
        $email = mb_strtolower(trim((string) ($this->option('email') ?: $this->ask('البريد الإلكتروني'))));

        if (Validator::make(['name' => $name, 'email' => $email], [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
        ])->fails()) {
            $this->error('أدخل اسمًا وبريدًا إلكترونيًا صالحين.');

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->error('هذا البريد مستخدم بالفعل؛ لن تُغيّر صلاحيات الحساب الحالي تلقائيًا.');

            return self::FAILURE;
        }

        $role = Role::query()->where('name', 'Super Admin')->where('guard_name', 'web')->first();

        if ($role === null) {
            $this->error('دور Super Admin غير موجود. هيّئ الأدوار والصلاحيات أولًا باستخدام RolePermissionSeeder فقط.');

            return self::FAILURE;
        }

        $password = $this->secret('كلمة مرور جديدة (لن تظهر)');
        $confirmation = $this->secret('تأكيد كلمة المرور');

        if (! is_string($password) || $password !== $confirmation || Validator::make(['password' => $password], [
            'password' => ['required', Password::min(12)->mixedCase()->numbers()->symbols()],
        ])->fails()) {
            $this->error('كلمتا المرور غير متطابقتين أو لا تحققان 12 حرفًا مع أحرف كبيرة وصغيرة وأرقام ورموز.');

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($name, $email, $password, $role): void {
                $user = User::query()->forceCreate([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                    'email_verified_at' => now(),
                    'is_active' => true,
                    'locale' => 'ar',
                    'theme' => 'system',
                ]);
                $user->assignRole($role);
            });
        } catch (\Throwable) {
            $this->error('تعذر إنشاء الحساب. تحقق من البريد وقاعدة البيانات دون إعادة تشغيل البذور.');

            return self::FAILURE;
        }

        $this->info('أُنشئ حساب Super Admin بنجاح.');

        return self::SUCCESS;
    }
}

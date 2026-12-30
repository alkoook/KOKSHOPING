<?php

namespace App\Console\Commands;

use App\Http\Middleware\EnsureMasterInstallation;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Spatie\Permission\Models\Role;

#[Signature('master:bootstrap')]
#[Description('تهيئة حساب الإدارة المركزية الأول بطريقة تفاعلية')]
class BootstrapGrandMaster extends Command
{
    public function handle(EnsureMasterInstallation $guard, AuditService $audit): int
    {
        if (config('kokshoping.installation') !== 'master' || ! $this->input->isInteractive()) {
            $this->error('هذا الأمر تفاعلي ومتاح لتثبيت الإدارة المركزية فقط.');

            return self::FAILURE;
        }
        $guard->handle(Request::create('/'), fn () => response(''));

        return Cache::lock('master-bootstrap', 120)->block(5, function () use ($audit): int {
            if (User::query()->whereHas('roles', fn ($query) => $query->where('name', 'Grand Master')->where('guard_name', 'web'))->exists()) {
                $this->error('تمت تهيئة حساب الإدارة المركزية مسبقاً.');

                return self::FAILURE;
            }
            $name = trim((string) $this->ask('الاسم'));
            $email = trim((string) $this->ask('البريد الإلكتروني'));
            $password = (string) $this->secret('كلمة المرور');
            $confirmation = (string) $this->secret('تأكيد كلمة المرور');
            $validator = Validator::make(compact('name', 'email', 'password'), [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', 'string', 'min:16', 'max:1024', 'regex:/[a-z]/', 'regex:/[A-Z]/', 'regex:/[0-9]/', 'regex:/[^a-zA-Z0-9]/'],
            ]);
            if ($validator->fails() || $password !== $confirmation) {
                $this->error('تحقق من الاسم والبريد الفريد وكلمة مرور قوية من 16 محرفاً على الأقل وتأكيدها.');

                return self::FAILURE;
            }

            DB::transaction(function () use ($name, $email, $password, $audit): void {
                $role = Role::findOrCreate('Grand Master', 'web');
                $user = User::query()->create(['name' => $name, 'email' => $email, 'password' => $password, 'is_active' => true, 'locale' => 'ar']);
                $user->assignRole($role);
                $audit->record('master.owner_bootstrapped', $user, $user);
            }, attempts: 3);
            $this->info('تم إنشاء حساب الإدارة المركزية.');

            return self::SUCCESS;
        });
    }
}

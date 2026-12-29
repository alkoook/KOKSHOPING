<?php

use App\Models\AccountingConfiguration;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

it('refuses production administrator creation without an explicit confirmation', function () {
    User::query()->count();
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:create-super-admin', ['--name' => 'مالك المتجر', '--email' => 'owner@example.test'])
            ->assertFailed();

        expect(User::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('refuses to elevate an existing account in production', function () {
    $existing = User::factory()->create(['email' => 'owner@example.test']);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:create-super-admin', [
            '--name' => 'مالك المتجر', '--email' => 'owner@example.test', '--confirm' => true,
        ])->assertFailed();

        expect($existing->fresh()->hasRole('Super Admin'))->toBeFalse();
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('creates an active super administrator with a hidden validated password', function () {
    $this->seed(RolePermissionSeeder::class);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:create-super-admin', [
            '--name' => 'مالك المتجر', '--email' => 'owner@example.test', '--confirm' => true,
        ])
            ->expectsQuestion('كلمة مرور جديدة (لن تظهر)', 'StrongPass2026!')
            ->expectsQuestion('تأكيد كلمة المرور', 'StrongPass2026!')
            ->assertSuccessful();

        $user = User::query()->where('email', 'owner@example.test')->firstOrFail();
        expect($user->hasRole('Super Admin'))->toBeTrue()
            ->and($user->is_active)->toBeTrue()
            ->and($user->email_verified_at)->not->toBeNull()
            ->and(Hash::check('StrongPass2026!', $user->password))->toBeTrue()
            ->and(Role::query()->where('name', 'Super Admin')->exists())->toBeTrue();
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('initializes missing standard role grants while creating the first production administrator', function () {
    User::query()->count();
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:create-super-admin', [
            '--name' => 'مدير جديد', '--email' => 'fresh-owner@example.test', '--confirm' => true,
        ])
            ->expectsQuestion('كلمة مرور جديدة (لن تظهر)', 'StrongPass2026!')
            ->expectsQuestion('تأكيد كلمة المرور', 'StrongPass2026!')
            ->assertSuccessful();

        $admin = User::query()->where('email', 'fresh-owner@example.test')->firstOrFail();
        expect($admin->hasRole('Super Admin'))->toBeTrue()
            ->and($admin->can('products.create'))->toBeTrue()
            ->and(Permission::query()->where('name', 'products.create')->exists())->toBeTrue();
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('rejects a weak administrator password without creating an account', function () {
    $this->seed(RolePermissionSeeder::class);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:create-super-admin', [
            '--name' => 'مالك المتجر', '--email' => 'owner@example.test', '--confirm' => true,
        ])
            ->expectsQuestion('كلمة مرور جديدة (لن تظهر)', 'weak-password')
            ->expectsQuestion('تأكيد كلمة المرور', 'weak-password')
            ->assertFailed();

        expect(User::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('does not process production queue jobs in a development environment', function () {
    $this->artisan('production:process-queue')->assertFailed();
});

it('reports unsafe production configuration without mutating financial settings', function () {
    User::query()->count();
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:check')->assertFailed();

        expect(AccountingConfiguration::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

it('validates the production URL against the selected installation', function (string $installation, string $url, ?string $expectedError) {
    config(['kokshoping.installation' => $installation, 'app.url' => $url]);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        Artisan::call('production:check');
        $output = Artisan::output();

        if ($expectedError === null) {
            expect($output)->not->toContain('اضبط APP_URL=')
                ->not->toContain('هوية التثبيت غير صالحة');
        } else {
            expect($output)->toContain($expectedError);
        }
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
})->with([
    ['branch1', 'https://kokilo-sy.com', null],
    ['branch2', 'https://branch2.kokilo-sy.com', null],
    ['branch2', 'https://kokilo-sy.com', 'اضبط APP_URL=https://branch2.kokilo-sy.com'],
    ['unknown', 'https://kokilo-sy.com', 'هوية التثبيت غير صالحة'],
]);

it('updates only unchanged legacy storefront brand defaults when explicitly confirmed', function () {
    Setting::query()->create(['key' => 'store.name', 'value' => 'KOKSHOPING', 'type' => 'string', 'group' => 'company', 'is_public' => true]);
    Setting::query()->create(['key' => 'brand.name.ar', 'value' => 'متجري الخاص', 'type' => 'string', 'group' => 'brand', 'is_public' => true]);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:refresh-brand-defaults')->assertFailed();
        expect(Setting::query()->where('key', 'store.name')->value('value'))->toBe('KOKSHOPING');

        $this->artisan('production:refresh-brand-defaults', ['--confirm' => true])->assertSuccessful();
        $this->artisan('production:refresh-brand-defaults', ['--confirm' => true])->assertSuccessful();

        expect(Setting::query()->where('key', 'store.name')->value('value'))->toBe('KOKILO')
            ->and(Setting::query()->where('key', 'brand.name.ar')->value('value'))->toBe('متجري الخاص');
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

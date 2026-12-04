<?php

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;

it('upgrades only the legacy bootstrap password and preserves later custom passwords', function () {
    config()->set('kokshoping.admin.email', 'local-admin@example.test');
    config()->set('kokshoping.admin.password', 'unique-local-password-2026');
    $this->seed(RolePermissionSeeder::class);

    $user = User::factory()->create([
        'email' => config('kokshoping.admin.email'),
        'password' => Hash::make('123456'),
    ]);

    $this->seed(AdminUserSeeder::class);

    expect(Hash::check(config('kokshoping.admin.password'), $user->fresh()->password))->toBeTrue();

    $user->forceFill(['password' => Hash::make('owner-chosen-password')])->save();

    $this->seed(AdminUserSeeder::class);

    expect(Hash::check('owner-chosen-password', $user->fresh()->password))->toBeTrue()
        ->and($user->fresh()->hasRole('Super Admin'))->toBeTrue();
});

it('refuses missing bootstrap credentials and does not elevate an unrelated existing account', function () {
    $this->seed(RolePermissionSeeder::class);
    config()->set('kokshoping.admin.email', null);
    config()->set('kokshoping.admin.password', null);

    expect(fn () => $this->seed(AdminUserSeeder::class))->toThrow(RuntimeException::class);
    expect(User::query()->count())->toBe(0);

    config()->set('kokshoping.admin.email', 'existing@example.test');
    config()->set('kokshoping.admin.password', 'unique-local-password-2026');
    $existing = User::factory()->create(['email' => 'existing@example.test', 'password' => Hash::make('owner-secret-password')]);
    $this->seed(AdminUserSeeder::class);

    expect($existing->fresh()->hasRole('Super Admin'))->toBeFalse()
        ->and(Hash::check('owner-secret-password', $existing->fresh()->password))->toBeTrue();
});

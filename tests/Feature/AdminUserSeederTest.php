<?php

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;

it('upgrades only the legacy bootstrap password and preserves later custom passwords', function () {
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

<?php

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;

test('production accounting initialization requires a named authorized operator and confirmation', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => true]);
    $actor->assignRole('Super Admin');
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:initialize-accounting', ['--actor' => $actor->email])->assertFailed();
        $this->artisan('production:initialize-accounting', ['--actor' => $actor->email, '--activate-usd' => true, '--confirm' => true])->assertFailed();

        expect(Account::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('production accounting dry run is read only and confirmed initialization is repeatable', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => true]);
    $actor->assignRole('Super Admin');
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:initialize-accounting', ['--actor' => $actor->email, '--dry-run' => true])->assertSuccessful();
        expect(Account::query()->count())->toBe(0);

        $options = ['--actor' => $actor->email, '--confirm' => true];
        $this->artisan('production:initialize-accounting', $options)->assertSuccessful();
        $accountCount = Account::query()->count();
        $this->artisan('production:initialize-accounting', $options)->assertSuccessful();

        expect($accountCount)->toBeGreaterThan(0)
            ->and(Account::query()->count())->toBe($accountCount)
            ->and(AuditLog::query()->where('event', 'accounting.production_initialization')->count())->toBe(2);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

<?php

use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\CommercialInitializationService;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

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
            ->and(FinancialPeriod::query()->count())->toBe(0)
            ->and(TreasuryAccount::query()->count())->toBe(0)
            ->and(JournalEntry::query()->count())->toBe(0)
            ->and(AuditLog::query()->where('event', 'accounting.production_initialization')->count())->toBe(2);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('commercial initialization preserves customized reference data and role grants on repeat', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => true]);
    $actor->assignRole('Super Admin');
    $category = Category::factory()->create(['slug' => 'electronics', 'name' => 'قسم مخصص', 'is_active' => false]);
    $archivedCategory = Category::factory()->create(['slug' => 'fashion']);
    $archivedCategory->delete();
    $salesRole = Role::findByName('Sales', 'web');
    $salesRole->givePermissionTo('reports.view');

    $first = app(CommercialInitializationService::class)->initialize($actor);
    $second = app(CommercialInitializationService::class)->initialize($actor);

    expect($first['created'])->toBeGreaterThan(0)
        ->and($second['created'])->toBe(0)
        ->and($salesRole->fresh()->hasPermissionTo('reports.view'))->toBeTrue()
        ->and($category->fresh()->name)->toBe('قسم مخصص')
        ->and($category->fresh()->is_active)->toBeFalse()
        ->and(Category::query()->where('slug', 'electronics')->count())->toBe(1)
        ->and(Category::withTrashed()->where('slug', 'fashion')->count())->toBe(1)
        ->and(Category::withTrashed()->findOrFail($archivedCategory->id)->trashed())->toBeTrue()
        ->and(TreasuryAccount::query()->count())->toBe(0);
});

test('commercial initialization rejects an inactive super admin without writes', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => false]);
    $actor->assignRole('Super Admin');

    expect(fn () => app(CommercialInitializationService::class)->initialize($actor))->toThrow(DomainException::class);
    expect(Account::query()->count())->toBe(0);
});

test('commercial initialization blocks unsafe courier role grants without deleting them', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => true]);
    $actor->assignRole('Super Admin');
    $courierRole = Role::findByName('Courier', 'web');
    $courierRole->givePermissionTo('reports.view');

    expect(fn () => app(CommercialInitializationService::class)->initialize($actor))->toThrow(DomainException::class);

    expect(Account::query()->count())->toBe(0)
        ->and($courierRole->fresh()->hasPermissionTo('reports.view'))->toBeTrue();
});

test('production currency activation requires both approvals and never creates opening balances', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => true]);
    $actor->assignRole('Super Admin');
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:initialize-accounting', [
            '--actor' => $actor->email,
            '--confirm' => true,
            '--activate-usd' => true,
            '--approve-usd' => true,
        ])->assertSuccessful();

        expect(AccountingConfiguration::query()->where('singleton_key', 1)->firstOrFail()->functional_currency_code)->toBe('USD')
            ->and(AccountingConfiguration::query()->where('singleton_key', 1)->firstOrFail()->activated_at)->not->toBeNull()
            ->and(FinancialPeriod::query()->count())->toBe(0)
            ->and(TreasuryAccount::query()->count())->toBe(0)
            ->and(JournalEntry::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('local database seeding initializes the standard chart without invoking the local accounting demo', function () {
    Storage::fake('public');
    config()->set('kokshoping.admin.email', 'setup@example.test');
    config()->set('kokshoping.admin.password', 'A-local-setup-password-2026!');
    config()->set('kokshoping.admin.name', 'مدير الاختبار');

    $this->seed(DatabaseSeeder::class);
    $accountCount = Account::query()->count();
    $this->seed(DatabaseSeeder::class);

    expect($accountCount)->toBeGreaterThan(0)
        ->and(Account::query()->count())->toBe($accountCount)
        ->and(User::query()->where('email', 'setup@example.test')->firstOrFail()->hasRole('Super Admin'))->toBeTrue()
        ->and(FinancialPeriod::query()->count())->toBe(0)
        ->and(TreasuryAccount::query()->count())->toBe(0);
});

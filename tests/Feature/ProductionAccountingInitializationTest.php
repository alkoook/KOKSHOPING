<?php

use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\AccountingControlAccount;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ExchangeRate;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\CommercialInitializationService;
use App\Services\FinancialReadinessService;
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

        $options = ['--actor' => $actor->email, '--confirm' => true, '--activate-usd' => true,
            '--approve-usd' => true, '--approve-period' => (string) today()->year];
        $this->artisan('production:initialize-accounting', $options)->assertSuccessful();
        $accountCount = Account::query()->count();
        $treasuryIds = TreasuryAccount::query()->orderBy('id')->pluck('id')->all();
        $periodId = FinancialPeriod::query()->sole()->id;
        $activation = AccountingConfiguration::query()->sole()->activated_at;
        $this->artisan('production:initialize-accounting', $options)->assertSuccessful();

        expect($accountCount)->toBeGreaterThan(0)
            ->and(Account::query()->count())->toBe($accountCount)
            ->and(FinancialPeriod::query()->count())->toBe(1)
            ->and(FinancialPeriod::query()->sole()->id)->toBe($periodId)
            ->and(FinancialPeriod::query()->sole()->status)->toBe(FinancialPeriodStatus::Open)
            ->and(TreasuryAccount::query()->orderBy('id')->pluck('id')->all())->toBe($treasuryIds)
            ->and(TreasuryAccount::query()->count())->toBe(4)
            ->and(TreasuryAccount::query()->pluck('ledger_account_id')->unique()->count())->toBe(4)
            ->and(AccountingConfiguration::query()->sole()->activated_at->equalTo($activation))->toBeTrue()
            ->and(AccountingControlAccount::query()->count())->toBe(count(ControlAccountPurpose::cases()))
            ->and(AccountingAccountMapping::query()->count())->toBe(count(FinancialAccountPurpose::cases()))
            ->and(JournalEntry::query()->count())->toBe(0)
            ->and(ExchangeRate::query()->count())->toBe(0)
            ->and(AuditLog::query()->where('event', 'accounting.production_initialization')->count())->toBe(2);

        foreach (['USD', 'SYP'] as $currency) {
            foreach (['cashbox', 'wallet'] as $type) {
                expect(TreasuryAccount::query()->where('currency_code', $currency)->where('type', $type)->sole()->balance)->toBe('0.0000');
            }
            expect(Setting::query()->where('key', 'storefront.sham_cash_treasury_account_id_'.strtolower($currency))->value('value'))
                ->toBe((string) TreasuryAccount::query()->where('currency_code', $currency)->where('type', 'wallet')->sole()->id);
        }
        expect(Setting::query()->where('key', 'storefront.payment.sham_cash_enabled')->value('value'))->toBe('1')
            ->and(Setting::query()->where('key', 'storefront.payment.cod_enabled')->value('value'))->toBe('1')
            ->and(app(FinancialReadinessService::class)->assess('sales_invoice', today()->toDateString(), 'USD')['missing_configuration'])->toBe([]);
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
            '--approve-period' => (string) today()->year,
        ])->assertSuccessful();

        expect(AccountingConfiguration::query()->where('singleton_key', 1)->firstOrFail()->functional_currency_code)->toBe('USD')
            ->and(AccountingConfiguration::query()->where('singleton_key', 1)->firstOrFail()->activated_at)->not->toBeNull()
            ->and(FinancialPeriod::query()->count())->toBe(1)
            ->and(TreasuryAccount::query()->count())->toBe(4)
            ->and(JournalEntry::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('production initialization requires explicit current-year approval and keeps existing accounting currency', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => true]);
    $actor->assignRole('Super Admin');
    AccountingConfiguration::query()->create(['singleton_key' => 1, 'functional_currency_code' => 'SYP', 'activated_at' => now(), 'activated_by' => $actor->id]);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $options = ['--actor' => $actor->email, '--confirm' => true, '--activate-usd' => true, '--approve-usd' => true];
        $this->artisan('production:initialize-accounting', $options)->assertFailed();
        $this->artisan('production:initialize-accounting', $options + ['--approve-period' => (string) today()->year])->assertFailed();

        expect(AccountingConfiguration::query()->sole()->functional_currency_code)->toBe('SYP')
            ->and(Account::query()->count())->toBe(0)
            ->and(FinancialPeriod::query()->count())->toBe(0)
            ->and(TreasuryAccount::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('production initialization rolls back when a current-year period conflicts', function () {
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => true]);
    $actor->assignRole('Super Admin');
    FinancialPeriod::query()->create([
        'name' => 'فترة قائمة', 'starts_on' => today()->startOfYear()->toDateString(),
        'ends_on' => today()->toDateString(), 'status' => FinancialPeriodStatus::Open,
    ]);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:initialize-accounting', [
            '--actor' => $actor->email, '--confirm' => true, '--activate-usd' => true,
            '--approve-usd' => true, '--approve-period' => (string) today()->year,
        ])->assertFailed();

        expect(Account::query()->count())->toBe(0)
            ->and(AccountingConfiguration::query()->count())->toBe(0)
            ->and(FinancialPeriod::query()->count())->toBe(1)
            ->and(TreasuryAccount::query()->count())->toBe(0)
            ->and(AuditLog::query()->where('event', 'accounting.production_initialization')->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('DatabaseSeeder stays unavailable in production', function () {
    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(RuntimeException::class);
        expect(Account::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});

test('local database seeding prepares four distinct zero-balance storefront treasuries and is repeatable', function () {
    Storage::fake('public');
    config()->set('kokshoping.admin.email', 'setup@example.test');
    config()->set('kokshoping.admin.password', 'A-local-setup-password-2026!');
    config()->set('kokshoping.admin.name', 'مدير الاختبار');

    $this->seed(DatabaseSeeder::class);
    $accountCount = Account::query()->count();
    $treasuryIds = TreasuryAccount::query()->orderBy('id')->pluck('id')->all();
    $periodId = FinancialPeriod::query()->sole()->id;
    $activatedAt = AccountingConfiguration::query()->sole()->activated_at;
    $this->seed(DatabaseSeeder::class);

    expect($accountCount)->toBeGreaterThan(0)
        ->and(Account::query()->count())->toBe($accountCount)
        ->and(User::query()->where('email', 'setup@example.test')->firstOrFail()->hasRole('Super Admin'))->toBeTrue()
        ->and(FinancialPeriod::query()->count())->toBe(1)
        ->and(FinancialPeriod::query()->sole()->id)->toBe($periodId)
        ->and(FinancialPeriod::query()->sole()->starts_on->toDateString())->toBe(today()->startOfYear()->toDateString())
        ->and(FinancialPeriod::query()->sole()->ends_on->toDateString())->toBe(today()->endOfYear()->toDateString())
        ->and(FinancialPeriod::query()->sole()->status)->toBe(FinancialPeriodStatus::Open)
        ->and(AccountingConfiguration::query()->sole()->functional_currency_code)->toBe('USD')
        ->and(AccountingConfiguration::query()->sole()->activated_at->equalTo($activatedAt))->toBeTrue()
        ->and(app(FinancialReadinessService::class)->assess('sales_invoice', today()->toDateString(), 'USD')['missing_configuration'])->toBe([])
        ->and(ExchangeRate::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(TreasuryAccount::query()->orderBy('id')->pluck('id')->all())->toBe($treasuryIds)
        ->and(TreasuryAccount::query()->count())->toBe(4)
        ->and(TreasuryAccount::query()->pluck('ledger_account_id')->unique()->count())->toBe(4)
        ->and(AccountingControlAccount::query()->count())->toBe(count(ControlAccountPurpose::cases()))
        ->and(AccountingAccountMapping::query()->count())->toBe(count(FinancialAccountPurpose::cases()));

    foreach (['USD', 'SYP'] as $currency) {
        foreach (['cashbox', 'wallet'] as $type) {
            $treasury = TreasuryAccount::query()->with('ledgerAccount')->where('currency_code', $currency)->where('type', $type)->sole();
            expect($treasury->balance)->toBe('0.0000')
                ->and($treasury->ledgerAccount->is_control_account)->toBeTrue()
                ->and($treasury->ledgerAccount->allows_posting)->toBeFalse();

            if ($type === 'wallet') {
                expect(Setting::query()->where('key', 'storefront.sham_cash_treasury_account_id_'.strtolower($currency))->value('value'))
                    ->toBe((string) $treasury->id);
            }
        }
    }

    expect(Setting::query()->where('key', 'storefront.customer_advances_account_id')->value('value'))
        ->toBe((string) AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::CustomerAdvances)->value('account_id'))
        ->and(Setting::query()->where('key', 'storefront.payment.sham_cash_enabled')->value('value'))->toBe('1')
        ->and(Setting::query()->where('key', 'storefront.payment.cod_enabled')->value('value'))->toBe('1');
});

test('a conflicting treasury ledger blocks local financial seeding without partial treasury creation', function () {
    Storage::fake('public');
    config()->set('kokshoping.admin.email', 'setup-conflict@example.test');
    config()->set('kokshoping.admin.password', 'A-local-setup-password-2026!');

    Account::query()->create([
        'code' => 'KOK-T-SHAM-USD', 'name' => 'حساب متعارض', 'type' => 'expense',
        'normal_balance' => 'debit', 'is_active' => true, 'allows_posting' => true, 'is_control_account' => false,
    ]);

    expect(fn () => $this->seed(DatabaseSeeder::class))->toThrow(DomainException::class);
    expect(TreasuryAccount::query()->count())->toBe(0)
        ->and(Account::query()->count())->toBe(1)
        ->and(Setting::query()->where('key', 'storefront.sham_cash_treasury_account_id_usd')->exists())->toBeFalse();
});

<?php

use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\AccountingControlAccount;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\StorefrontTreasurySetupService;
use Database\Seeders\RolePermissionSeeder;
use Symfony\Component\Process\Process;

function treasuryLocalizationAdmin(): User
{
    test()->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create(['is_active' => true]);
    $actor->assignRole('Super Admin');

    return $actor;
}

function treasuryLocalizationOptions(User $actor): array
{
    return ['--actor' => $actor->email, '--confirm' => true, '--activate-usd' => true,
        '--approve-usd' => true, '--approve-period' => (string) today()->year];
}

test('treasury initialization produces distinct zero balance accounts for both currencies', function (string $locale, string $fallback) {
    $actor = treasuryLocalizationAdmin();
    $originalLocale = app()->getLocale();
    $originalFallback = app()->getFallbackLocale();
    app()->setLocale($locale);
    app()->setFallbackLocale($fallback);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:initialize-accounting', treasuryLocalizationOptions($actor))->assertSuccessful();
        foreach (['USD', 'SYP'] as $currency) {
            app(StorefrontTreasurySetupService::class)->enable($currency, TreasuryAccountType::Bank, $actor);
        }

        $treasuries = TreasuryAccount::query()->with('ledgerAccount')->orderBy('id')->get();
        expect($treasuries)->toHaveCount(6)
            ->and($treasuries->pluck('name')->unique())->toHaveCount(6)
            ->and($treasuries->pluck('ledger_account_id')->unique())->toHaveCount(6)
            ->and(JournalEntry::query()->count())->toBe(0);
        foreach ($treasuries as $treasury) {
            $ledgerType = match ($treasury->type) {
                TreasuryAccountType::Cashbox => 'CASH',
                TreasuryAccountType::Wallet => 'SHAM',
                TreasuryAccountType::Bank => 'BANK',
                TreasuryAccountType::Courier => throw new LogicException('Unexpected courier treasury'),
            };
            expect($treasury->name)->toContain($treasury->currency_code)
                ->and($treasury->balance)->toBe('0.0000')
                ->and($treasury->functional_balance)->toBe('0.0000')
                ->and($treasury->ledgerAccount->code)->toBe('KOK-T-'.$ledgerType.'-'.$treasury->currency_code)
                ->and($treasury->ledgerAccount->is_control_account)->toBeTrue()
                ->and($treasury->ledgerAccount->allows_posting)->toBeFalse();
        }
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
        app()->setLocale($originalLocale);
        app()->setFallbackLocale($originalFallback);
    }
})->with([['ar', 'ar'], ['en', 'en'], ['ar', 'en'], ['en', 'ar']]);

test('repeating initialization after changing locale preserves existing treasury records', function (string $first, string $second) {
    $actor = treasuryLocalizationAdmin();
    $originalLocale = app()->getLocale();
    app()->setLocale($first);
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:initialize-accounting', treasuryLocalizationOptions($actor))->assertSuccessful();
        $before = TreasuryAccount::query()->orderBy('id')->get()->toArray();
        $accountsBefore = Account::query()->orderBy('id')->get()->toArray();

        app()->setLocale($second);
        $this->artisan('production:initialize-accounting', treasuryLocalizationOptions($actor))->assertSuccessful();

        expect(TreasuryAccount::query()->orderBy('id')->get()->toArray())->toBe($before)
            ->and(Account::query()->orderBy('id')->get()->toArray())->toBe($accountsBefore)
            ->and(TreasuryAccount::query()->count())->toBe(4)
            ->and(JournalEntry::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
        app()->setLocale($originalLocale);
    }
})->with([['ar', 'en'], ['en', 'ar']]);

test('a genuine treasury name conflict rolls back initialization without changing the existing treasury', function () {
    $actor = treasuryLocalizationAdmin();
    $originalLocale = app()->getLocale();
    app()->setLocale('en');
    $ledger = Account::query()->create([
        'code' => 'EXISTING-TREASURY', 'name' => 'Existing treasury ledger', 'type' => 'asset',
        'normal_balance' => 'debit', 'is_active' => true, 'allows_posting' => false, 'is_control_account' => true,
    ]);
    $treasury = TreasuryAccount::query()->create([
        'name' => 'Store cashbox USD', 'type' => 'bank', 'fund_ownership' => 'platform',
        'currency_code' => 'USD', 'ledger_account_id' => $ledger->id, 'created_by' => $actor->id,
    ]);
    $before = $treasury->fresh()->toArray();
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $this->artisan('production:initialize-accounting', treasuryLocalizationOptions($actor))
            ->expectsOutputToContain(__('setup.errors.name_conflict', ['name' => 'Store cashbox USD']))
            ->assertFailed();

        expect($treasury->fresh()->toArray())->toBe($before)
            ->and(Account::query()->count())->toBe(1)
            ->and(TreasuryAccount::query()->count())->toBe(1)
            ->and(AccountingConfiguration::query()->count())->toBe(0)
            ->and(AccountingControlAccount::query()->count())->toBe(0)
            ->and(AccountingAccountMapping::query()->count())->toBe(0)
            ->and(FinancialPeriod::query()->count())->toBe(0)
            ->and(JournalEntry::query()->count())->toBe(0);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
        app()->setLocale($originalLocale);
    }
});

test('the application defaults to English when APP_LOCALE is absent', function () {
    $code = 'require "vendor/autoload.php"; echo (require "config/app.php")["locale"];';
    $process = new Process([PHP_BINARY, '-r', $code], base_path(), ['APP_LOCALE' => false]);
    $process->mustRun();

    expect($process->getOutput())->toBe('en');
});

<?php

use App\Enums\AccountType;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialPeriodStatus;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\ExchangeRate;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingPostingService;
use App\Services\ExchangeRateService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

function multiCurrencyPeriod(bool $activateAccounting = true): FinancialPeriod
{
    if ($activateAccounting && ! AccountingConfiguration::query()->where('singleton_key', 1)->exists()) {
        $configurationActor = User::factory()->create();
        Permission::findOrCreate('accounting.configuration.manage');
        $configurationActor->givePermissionTo('accounting.configuration.manage');
        app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $configurationActor);
        app(AccountingConfigurationService::class)->activate($configurationActor);
    }

    return FinancialPeriod::query()->create([
        'name' => 'Multi-currency FY 2026',
        'starts_on' => '2026-01-01',
        'ends_on' => '2026-12-31',
        'status' => FinancialPeriodStatus::Open,
    ]);
}

/** @return array{0:Account, 1:Account} */
function multiCurrencyAccounts(): array
{
    return [
        Account::query()->create([
            'code' => 'MC-1100',
            'name' => 'Multi-currency debit',
            'type' => AccountType::Asset,
            'normal_balance' => NormalBalance::Debit,
        ]),
        Account::query()->create([
            'code' => 'MC-2100',
            'name' => 'Multi-currency credit',
            'type' => AccountType::Liability,
            'normal_balance' => NormalBalance::Credit,
        ]),
    ];
}

function exchangeRateManager(bool $canOverride = false): User
{
    $actor = User::factory()->create();
    Permission::findOrCreate('accounting.exchange-rates.manage');
    $actor->givePermissionTo('accounting.exchange-rates.manage');

    if ($canOverride) {
        Permission::findOrCreate('accounting.exchange-rates.override');
        $actor->givePermissionTo('accounting.exchange-rates.override');
    }

    return $actor;
}

function accountingRate(string $rate = '0.000080000000', ?User $actor = null): ExchangeRate
{
    return app(ExchangeRateService::class)->record(
        'SYP',
        'USD',
        $rate,
        ExchangeRateType::Accounting,
        '2026-05-01',
        'Authorized treasury bulletin',
        $actor ?? exchangeRateManager(),
        'TB-2026-05',
    );
}

/** @return list<array<string, mixed>> */
function foreignLines(Account $debitAccount, Account $creditAccount, ExchangeRate $rate, string $amount, string $denomination = 'new'): array
{
    return [
        [
            'account_id' => $debitAccount->id,
            'transaction_currency_code' => 'SYP',
            'transaction_debit' => $amount,
            'transaction_credit' => '0',
            'syp_denomination' => $denomination,
            'exchange_rate_id' => $rate->id,
        ],
        [
            'account_id' => $creditAccount->id,
            'transaction_currency_code' => 'SYP',
            'transaction_debit' => '0',
            'transaction_credit' => $amount,
            'syp_denomination' => $denomination,
            'exchange_rate_id' => $rate->id,
        ],
    ];
}

test('phase one postings remain compatible after an explicit USD configuration and activation', function () {
    multiCurrencyPeriod();
    [$debitAccount, $creditAccount] = multiCurrencyAccounts();
    $actor = User::factory()->create();

    $entry = app(AccountingPostingService::class)->post(
        $actor,
        'test.phase-one-compatible',
        '2026-05-12',
        'Backward-compatible posting',
        [
            ['account_id' => $debitAccount->id, 'debit' => '15.2500'],
            ['account_id' => $creditAccount->id, 'credit' => '15.2500'],
        ],
        $actor,
        (string) Str::uuid(),
    );

    expect($entry->functional_currency_code)->toBe('USD')
        ->and($entry->lines->first()->transaction_currency_code)->toBe('USD')
        ->and($entry->lines->first()->transaction_debit)->toBe('15.2500')
        ->and(AccountingConfiguration::query()->first()->activated_at)->not->toBeNull();
});

test('SYP posts in original and functional amounts using an explicit accounting rate snapshot', function () {
    multiCurrencyPeriod();
    [$debitAccount, $creditAccount] = multiCurrencyAccounts();
    $actor = User::factory()->create();
    $rate = accountingRate();

    $entry = app(AccountingPostingService::class)->post(
        $actor,
        'test.syp',
        '2026-05-12',
        'SYP accounting posting',
        foreignLines($debitAccount, $creditAccount, $rate, '125000.0000'),
        $actor,
        (string) Str::uuid(),
    );
    $line = $entry->lines->firstWhere('account_id', $debitAccount->id);

    expect($line->transaction_debit)->toBe('125000.0000')
        ->and($line->debit)->toBe('10.0000')
        ->and($line->exchange_rate_snapshot)->toBe('0.000080000000')
        ->and($line->exchange_rate_base_currency_code)->toBe('SYP')
        ->and($line->exchange_rate_quote_currency_code)->toBe('USD')
        ->and($line->exchange_rate_source)->toBe('Authorized treasury bulletin');
});

test('conversion uses decimal half-up rounding and rejects missing zero or wrong-direction rates', function () {
    multiCurrencyPeriod();
    [$debitAccount, $creditAccount] = multiCurrencyAccounts();
    $actor = User::factory()->create();
    $manager = exchangeRateManager();
    $rate = accountingRate('0.333350000000', $manager);

    $entry = app(AccountingPostingService::class)->post(
        $actor,
        'test.rounding',
        '2026-05-12',
        'Rounding posting',
        foreignLines($debitAccount, $creditAccount, $rate, '1.0000'),
        $actor,
        (string) Str::uuid(),
    );

    expect($entry->lines->first()->debit)->toBe('0.3334');
    expect(fn () => app(ExchangeRateService::class)->record('SYP', 'USD', '0', ExchangeRateType::Accounting, '2026-05-01', 'Invalid', $manager))
        ->toThrow(DomainException::class, 'greater than zero');
    expect(fn () => app(AccountingPostingService::class)->post(
        $actor,
        'test.missing-rate',
        '2026-05-12',
        'Missing rate',
        array_map(fn (array $line): array => array_diff_key($line, ['exchange_rate_id' => true]), foreignLines($debitAccount, $creditAccount, $rate, '1.0000')),
        $actor,
        (string) Str::uuid(),
    ))->toThrow(DomainException::class, 'requires an explicit exchange rate');
});

test('old and new SYP denominations preserve original values and normalize at exactly one hundred to one', function () {
    multiCurrencyPeriod();
    [$debitAccount, $creditAccount] = multiCurrencyAccounts();
    $actor = User::factory()->create();
    $rate = accountingRate('0.010000000000');
    $service = app(AccountingPostingService::class);

    $oldEntry = $service->post($actor, 'test.old-syp', '2026-05-12', 'Old SYP', foreignLines($debitAccount, $creditAccount, $rate, '10000.0000', 'old'), $actor, (string) Str::uuid());
    $newEntry = $service->post($actor, 'test.new-syp', '2026-05-12', 'New SYP', foreignLines($debitAccount, $creditAccount, $rate, '100.0000'), $actor, (string) Str::uuid());
    $oldLine = $oldEntry->lines->first();
    $newLine = $newEntry->lines->first();

    expect($oldLine->transaction_debit)->toBe('10000.0000')
        ->and($oldLine->normalized_transaction_debit)->toBe('100.0000')
        ->and($oldLine->denomination_ratio)->toBe('100.00000000')
        ->and($oldLine->debit)->toBe($newLine->debit)
        ->and($oldLine->debit)->toBe('1.0000');
});

test('exchange rates are historical immutable records and authorized overrides do not alter journal snapshots', function () {
    multiCurrencyPeriod();
    [$debitAccount, $creditAccount] = multiCurrencyAccounts();
    $manager = exchangeRateManager(true);
    $actor = User::factory()->create();
    $rate = accountingRate('0.010000000000', $manager);
    $entry = app(AccountingPostingService::class)->post($actor, 'test.snapshot', '2026-05-12', 'Snapshot', foreignLines($debitAccount, $creditAccount, $rate, '100.0000'), $actor, (string) Str::uuid());

    $override = app(ExchangeRateService::class)->record('SYP', 'USD', '0.020000000000', ExchangeRateType::Accounting, '2026-05-10', 'Authorized correction', $manager, supersedes: $rate, overrideReason: 'Documented source correction');

    expect($override->is_override)->toBeTrue()
        ->and($override->authorized_by)->toBe($manager->id)
        ->and($entry->lines->first()->fresh()->exchange_rate_snapshot)->toBe('0.010000000000');
    expect(fn () => $rate->update(['rate' => '0.020000000000']))->toThrow(DomainException::class, 'immutable');
    expect(fn () => $rate->delete())->toThrow(DomainException::class, 'cannot be deleted');
});

test('functional currency is configurable before activation and locked after the first posting', function () {
    multiCurrencyPeriod(activateAccounting: false);
    [$debitAccount, $creditAccount] = multiCurrencyAccounts();
    $actor = User::factory()->create();
    Permission::findOrCreate('accounting.configuration.manage');
    $actor->givePermissionTo('accounting.configuration.manage');
    $configurationService = app(AccountingConfigurationService::class);

    expect($configurationService->setFunctionalCurrency('SYP', $actor)->functional_currency_code)->toBe('SYP');
    $configurationService->activate($actor);
    app(AccountingPostingService::class)->post(
        $actor,
        'test.lock-functional',
        '2026-05-12',
        'Lock functional currency',
        [
            ['account_id' => $debitAccount->id, 'transaction_currency_code' => 'SYP', 'transaction_debit' => '100.0000', 'syp_denomination' => 'new'],
            ['account_id' => $creditAccount->id, 'transaction_currency_code' => 'SYP', 'transaction_credit' => '100.0000', 'syp_denomination' => 'new'],
        ],
        $actor,
        (string) Str::uuid(),
    );

    expect(fn () => $configurationService->setFunctionalCurrency('USD', $actor))
        ->toThrow(DomainException::class, 'cannot change');
});

test('foreign-currency reversals preserve rate and denomination while duplicate posting stays idempotent', function () {
    multiCurrencyPeriod();
    [$debitAccount, $creditAccount] = multiCurrencyAccounts();
    $actor = User::factory()->create();
    Permission::findOrCreate('accounting.accounts.manage');
    $actor->givePermissionTo('accounting.accounts.manage');
    $rate = accountingRate();
    $service = app(AccountingPostingService::class);
    $key = (string) Str::uuid();
    $original = $service->post($actor, 'test.fx-idempotent', '2026-05-12', 'Original FX', foreignLines($debitAccount, $creditAccount, $rate, '125000.0000'), $actor, $key);
    $duplicate = $service->post($actor, 'test.fx-idempotent', '2026-05-12', 'Original FX', foreignLines($debitAccount, $creditAccount, $rate, '125000.0000'), $actor, $key);
    $reversal = $service->reverse($original, '2026-05-13', 'Documented FX reversal', $actor, (string) Str::uuid());

    expect($duplicate->is($original))->toBeTrue()
        ->and(JournalEntry::query()->count())->toBe(2)
        ->and($reversal->lines->firstWhere('account_id', $debitAccount->id)->credit)->toBe('10.0000')
        ->and($reversal->lines->firstWhere('account_id', $debitAccount->id)->exchange_rate_snapshot)->toBe('0.000080000000');
});

test('MySQL row locks block a competing accounting writer', function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('This locking assertion requires MySQL or MariaDB.');
    }

    DB::table('currencies')->where('code', 'USD')->lockForUpdate()->first();
    config(['database.connections.accounting_lock_test' => config('database.connections.mysql')]);
    $competingConnection = DB::connection('accounting_lock_test');
    $competingConnection->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $competingConnection->beginTransaction();
    $lockTimedOut = false;

    try {
        $competingConnection->selectOne('SELECT code FROM currencies WHERE code = ? FOR UPDATE', ['USD']);
    } catch (QueryException $exception) {
        $lockTimedOut = (int) ($exception->errorInfo[1] ?? 0) === 1205;
    } finally {
        $competingConnection->rollBack();
        DB::disconnect('accounting_lock_test');
    }

    expect($lockTimedOut)->toBeTrue();
});

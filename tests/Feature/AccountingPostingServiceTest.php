<?php

use App\Enums\AccountType;
use App\Enums\FinancialPeriodStatus;
use App\Enums\JournalEntryStatus;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingPostingService;
use App\Services\FinancialPeriodService;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

function accountingPeriod(FinancialPeriodStatus $status = FinancialPeriodStatus::Open): FinancialPeriod
{
    if (! AccountingConfiguration::query()->where('singleton_key', 1)->exists()) {
        $configurationActor = User::factory()->create();
        Permission::findOrCreate('accounting.configuration.manage');
        $configurationActor->givePermissionTo('accounting.configuration.manage');
        app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $configurationActor);
        app(AccountingConfigurationService::class)->activate($configurationActor);
    }

    return FinancialPeriod::query()->create([
        'name' => 'FY-2026-'.$status->value,
        'starts_on' => '2026-01-01',
        'ends_on' => '2026-12-31',
        'status' => $status,
    ]);
}

function accountingAccount(string $code, array $attributes = []): Account
{
    $modelAttributes = Arr::except($attributes, ['with_child']);

    return Account::query()->create([
        'code' => $code,
        'name' => 'Account '.$code,
        'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit,
        'is_active' => true,
        'allows_posting' => true,
        'is_control_account' => false,
        ...$modelAttributes,
    ]);
}

/** @return list<array{account_id:int, debit:string, credit:string}> */
function balancedAccountingLines(Account $debitAccount, Account $creditAccount): array
{
    return [
        ['account_id' => $debitAccount->id, 'debit' => '125.1000', 'credit' => '0'],
        ['account_id' => $creditAccount->id, 'debit' => '0', 'credit' => '125.1000'],
    ];
}

test('a balanced entry posts atomically with exact decimal totals and traceability', function () {
    $period = accountingPeriod();
    $actor = User::factory()->create();
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100', [
        'type' => AccountType::Liability,
        'normal_balance' => NormalBalance::Credit,
    ]);

    $entry = app(AccountingPostingService::class)->post(
        $actor,
        'test.accrual',
        '2026-05-12',
        'Test accrual posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
    );

    expect($entry->status)->toBe(JournalEntryStatus::Posted)
        ->and($entry->financial_period_id)->toBe($period->id)
        ->and($entry->source_type)->toBe($actor->getMorphClass())
        ->and($entry->source_id)->toBe($actor->id)
        ->and($entry->lines->firstWhere('account_id', $debitAccount->id)->debit)->toBe('125.1000')
        ->and($entry->lines->firstWhere('account_id', $creditAccount->id)->credit)->toBe('125.1000')
        ->and($entry->posted_at)->not->toBeNull();
    $this->assertDatabaseHas('audit_logs', ['event' => 'journal_entry.posted', 'subject_id' => $entry->id]);
});

test('an unbalanced entry is rejected without partial financial records', function () {
    accountingPeriod();
    $actor = User::factory()->create();
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100');

    expect(fn () => app(AccountingPostingService::class)->post(
        $actor,
        'test.unbalanced',
        '2026-05-12',
        'Unbalanced posting',
        [
            ['account_id' => $debitAccount->id, 'debit' => '10.0000'],
            ['account_id' => $creditAccount->id, 'credit' => '9.9999'],
        ],
        $actor,
        (string) Str::uuid(),
    ))->toThrow(DomainException::class, 'must balance exactly');

    expect(JournalEntry::query()->count())->toBe(0);
});

test('posting to a closed period is prohibited', function () {
    accountingPeriod(FinancialPeriodStatus::Closed);
    $actor = User::factory()->create();
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100');

    expect(fn () => app(AccountingPostingService::class)->post(
        $actor,
        'test.closed',
        '2026-05-12',
        'Closed period posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
    ))->toThrow(DomainException::class, 'closed financial period');

    expect(JournalEntry::query()->count())->toBe(0);
});

test('a soft-closed period requires explicit override permission', function () {
    accountingPeriod(FinancialPeriodStatus::SoftClosed);
    $actor = User::factory()->create();
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100');
    $service = app(AccountingPostingService::class);

    expect(fn () => $service->post(
        $actor,
        'test.soft-close',
        '2026-05-12',
        'Soft-closed posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
    ))->toThrow(DomainException::class, 'override permission');

    Permission::findOrCreate('accounting.periods.override');
    $actor->givePermissionTo('accounting.periods.override');
    $entry = $service->post(
        $actor,
        'test.soft-close',
        '2026-05-12',
        'Soft-closed posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
    );

    expect($entry->status)->toBe(JournalEntryStatus::Posted);
    $this->assertDatabaseHas('audit_logs', [
        'event' => 'financial_period.posting_override',
        'subject_id' => $entry->financial_period_id,
        'actor_id' => $actor->id,
    ]);
});

test('inactive restricted control and parent accounts reject direct posting', function (array $attributes) {
    accountingPeriod();
    $actor = User::factory()->create();
    $invalidAccount = accountingAccount('1100', $attributes);
    $validAccount = accountingAccount('2100');

    if (($attributes['with_child'] ?? false) === true) {
        accountingAccount('1100.01', ['parent_id' => $invalidAccount->id]);
    }

    expect(fn () => app(AccountingPostingService::class)->post(
        $actor,
        'test.invalid-account',
        '2026-05-12',
        'Invalid account posting',
        balancedAccountingLines($invalidAccount, $validAccount),
        $actor,
        (string) Str::uuid(),
    ))->toThrow(DomainException::class, 'does not allow direct posting');
})->with([
    'inactive account' => [['is_active' => false]],
    'non-posting account' => [['allows_posting' => false]],
    'control account' => [['allows_posting' => false, 'is_control_account' => true]],
    'parent account' => [['with_child' => true]],
]);

test('posted entries and their lines are immutable', function () {
    accountingPeriod();
    $actor = User::factory()->create();
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100');
    $entry = app(AccountingPostingService::class)->post(
        $actor,
        'test.immutable',
        '2026-05-12',
        'Immutable posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
    );
    $line = $entry->lines->first();

    expect(fn () => $entry->update(['description' => 'Changed']))
        ->toThrow(DomainException::class, 'immutable');
    expect(fn () => $entry->delete())
        ->toThrow(DomainException::class, 'cannot be deleted');
    expect(fn () => $line->update(['debit' => '1.0000']))
        ->toThrow(DomainException::class, 'immutable');
    expect(fn () => $line->delete())
        ->toThrow(DomainException::class, 'immutable');
    expect(fn () => $entry->lines()->create([
        'account_id' => $debitAccount->id,
        'debit' => '1.0000',
        'credit' => '0.0000',
    ]))->toThrow(DomainException::class, 'cannot be added');
});

test('a reversal posts swapped lines without changing the original entry', function () {
    accountingPeriod();
    $actor = User::factory()->create();
    Permission::findOrCreate('accounting.accounts.manage');
    $actor->givePermissionTo('accounting.accounts.manage');
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100');
    $service = app(AccountingPostingService::class);
    $original = $service->post(
        $actor,
        'test.reversible',
        '2026-05-12',
        'Original posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
    );

    $reversal = $service->reverse(
        $original,
        '2026-05-13',
        'Correction of documented test posting',
        $actor,
        (string) Str::uuid(),
    );
    $replayedReversal = $service->reverse($original, '2026-05-13', 'Correction of documented test posting', $actor, $reversal->idempotency_key);

    expect($reversal->reversal_of_id)->toBe($original->id)
        ->and($reversal->lines->firstWhere('account_id', $debitAccount->id)->credit)->toBe('125.1000')
        ->and($reversal->lines->firstWhere('account_id', $creditAccount->id)->debit)->toBe('125.1000')
        ->and($replayedReversal->is($reversal))->toBeTrue()
        ->and($original->fresh()->status)->toBe(JournalEntryStatus::Posted)
        ->and(JournalEntry::query()->count())->toBe(2);
    $this->assertDatabaseHas('audit_logs', ['event' => 'journal_entry.reversed', 'subject_id' => $reversal->id]);
});

test('duplicate source postings return one database-enforced journal entry', function () {
    accountingPeriod();
    $actor = User::factory()->create();
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100');
    $service = app(AccountingPostingService::class);
    $key = (string) Str::uuid();

    $first = $service->post(
        $actor,
        'test.idempotent',
        '2026-05-12',
        'Idempotent posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        $key,
    );
    $sameKey = $service->post(
        $actor,
        'test.idempotent',
        '2026-05-12',
        'Idempotent posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        $key,
    );
    $sameSource = $service->post(
        $actor,
        'test.idempotent',
        '2026-05-12',
        'Idempotent posting',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
    );

    expect($sameKey->is($first))->toBeTrue()
        ->and($sameSource->is($first))->toBeTrue()
        ->and(JournalEntry::query()->count())->toBe(1);

    expect(fn () => $service->post(
        $actor,
        'test.idempotent',
        '2026-05-12',
        'Idempotent posting',
        [
            ['account_id' => $debitAccount->id, 'debit' => '126.1000', 'credit' => '0'],
            ['account_id' => $creditAccount->id, 'debit' => '0', 'credit' => '126.1000'],
        ],
        $actor,
        $key,
    ))->toThrow(DomainException::class, 'different financial lines');
});

test('an idempotency key assigned to another posting is rejected even when the source already has an entry', function () {
    accountingPeriod();
    $actor = User::factory()->create();
    $otherSource = User::factory()->create();
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100');
    $service = app(AccountingPostingService::class);
    $sourceKey = (string) Str::uuid();
    $otherKey = (string) Str::uuid();

    $service->post($actor, 'test.source-entry', '2026-05-12', 'Source entry', balancedAccountingLines($debitAccount, $creditAccount), $actor, $sourceKey);
    $service->post($otherSource, 'test.other-entry', '2026-05-12', 'Other entry', balancedAccountingLines($debitAccount, $creditAccount), $actor, $otherKey);

    expect(fn () => $service->post(
        $actor,
        'test.source-entry',
        '2026-05-12',
        'Conflicting idempotency key',
        balancedAccountingLines($debitAccount, $creditAccount),
        $actor,
        $otherKey,
    ))->toThrow(DomainException::class, 'belongs to a different posting');
    expect(JournalEntry::query()->count())->toBe(2);
});

test('a draft cannot bypass the posting service with unbalanced lines', function () {
    $period = accountingPeriod();
    $actor = User::factory()->create();
    $debitAccount = accountingAccount('1100');
    $creditAccount = accountingAccount('2100');
    $entry = JournalEntry::query()->create([
        'entry_number' => 'JE-BYPASS-1',
        'financial_period_id' => $period->id,
        'entry_date' => '2026-05-12',
        'functional_currency_code' => 'USD',
        'status' => JournalEntryStatus::Draft,
        'posting_type' => 'test.bypass',
        'source_type' => $actor->getMorphClass(),
        'source_id' => $actor->id,
        'idempotency_key' => (string) Str::uuid(),
        'description' => 'Attempted bypass',
        'posted_by' => $actor->id,
    ]);
    $entry->lines()->create(['account_id' => $debitAccount->id, 'debit' => '10.0000', 'credit' => '0.0000']);
    $entry->lines()->create(['account_id' => $creditAccount->id, 'debit' => '0.0000', 'credit' => '9.0000']);

    expect(fn () => $entry->update([
        'status' => JournalEntryStatus::Posted,
        'posted_at' => now(),
    ]))->toThrow(DomainException::class, 'must balance exactly');
    expect($entry->fresh()->status)->toBe(JournalEntryStatus::Draft);
});

test('protected control accounts require both an explicit system flag and dedicated permission', function () {
    accountingPeriod();
    $actor = User::factory()->create();
    $controlAccount = accountingAccount('1200', [
        'allows_posting' => false,
        'is_control_account' => true,
    ]);
    $creditAccount = accountingAccount('2200');
    $service = app(AccountingPostingService::class);

    expect(fn () => $service->post(
        $actor,
        'test.control-denied',
        '2026-05-12',
        'Unauthorized control posting',
        balancedAccountingLines($controlAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
        allowControlAccountPosting: true,
    ))->toThrow(DomainException::class, 'protected control account');

    Permission::findOrCreate('accounting.control-accounts.post');
    $actor->givePermissionTo('accounting.control-accounts.post');
    $entry = $service->post(
        $actor,
        'test.control-authorized',
        '2026-05-12',
        'Authorized system control posting',
        balancedAccountingLines($controlAccount, $creditAccount),
        $actor,
        (string) Str::uuid(),
        allowControlAccountPosting: true,
    );

    expect($entry->status)->toBe(JournalEntryStatus::Posted);
});

test('financial period management requires authorization and prevents overlaps', function () {
    $unauthorized = User::factory()->create();
    $authorized = User::factory()->create();
    Permission::findOrCreate('accounting.periods.manage');
    $authorized->givePermissionTo('accounting.periods.manage');
    $service = app(FinancialPeriodService::class);

    expect(fn () => $service->create('FY 2026', '2026-01-01', '2026-12-31', $unauthorized))
        ->toThrow(DomainException::class, 'not authorized');

    $period = $service->create('FY 2026', '2026-01-01', '2026-12-31', $authorized);

    expect($period->status)->toBe(FinancialPeriodStatus::Open);
    expect(fn () => $service->create('Overlap', '2026-12-01', '2027-11-30', $authorized))
        ->toThrow(DomainException::class, 'cannot overlap');
});

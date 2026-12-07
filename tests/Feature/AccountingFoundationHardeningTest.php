<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\AccountingControlAccount;
use App\Models\FinancialPeriod;
use App\Models\User;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingControlAccountService;
use App\Services\FinancialPeriodService;
use App\Services\FinancialReadinessService;
use DomainException;
use Spatie\Permission\Models\Permission;

function accountingFoundationAccount(string $code, AccountType $type, NormalBalance $balance, bool $posting = true): Account
{
    return Account::query()->create([
        'code' => $code,
        'name' => 'Foundation '.$code,
        'type' => $type,
        'normal_balance' => $balance,
        'is_active' => true,
        'allows_posting' => $posting,
        'is_control_account' => ! $posting,
    ]);
}

function accountingFoundationActor(array $permissions = []): User
{
    $actor = User::factory()->create();

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    if ($permissions !== []) {
        $actor->givePermissionTo($permissions);
    }

    return $actor;
}

test('functional currency remains unactivated until an authorized explicit activation', function () {
    $actor = accountingFoundationActor(['accounting.configuration.manage']);
    $service = app(AccountingConfigurationService::class);

    $saved = $service->setFunctionalCurrency('USD', $actor);

    expect($saved->activated_at)->toBeNull()
        ->and(app(FinancialReadinessService::class)->assess('sales_invoice', '2026-05-10', 'USD')['status'])->toBe('not_ready');

    $activated = $service->activate($actor);

    expect($activated->activated_at)->not->toBeNull()
        ->and(AccountingConfiguration::query()->first()->functional_currency_code)->toBe('USD');
});

test('financial mappings validate purpose and reject duplicate account reuse with audit trail', function () {
    $actor = accountingFoundationActor(['accounting.accounts.manage']);
    $service = app(AccountingAccountMappingService::class);
    $revenue = accountingFoundationAccount('F-4100', AccountType::Revenue, NormalBalance::Credit);
    $expense = accountingFoundationAccount('F-5100', AccountType::Expense, NormalBalance::Debit);
    $inactiveRevenue = accountingFoundationAccount('F-4101', AccountType::Revenue, NormalBalance::Credit);
    $inactiveRevenue->update(['is_active' => false]);

    expect(fn () => $service->configure(FinancialAccountPurpose::ProductSalesRevenue->value, $expense->id, $actor))
        ->toThrow(DomainException::class);
    expect(fn () => $service->configure(FinancialAccountPurpose::ProductSalesRevenue->value, $inactiveRevenue->id, $actor))
        ->toThrow(DomainException::class);

    $service->configure(FinancialAccountPurpose::ProductSalesRevenue->value, $revenue->id, $actor);

    expect(fn () => $service->configure(FinancialAccountPurpose::OperatingExpenses->value, $revenue->id, $actor))
        ->toThrow(DomainException::class);
    expect(fn () => $service->configure(FinancialAccountPurpose::OperatingExpenses->value, $expense->id, User::factory()->create()))
        ->toThrow(DomainException::class);

    $this->assertDatabaseHas('accounting_account_mappings', ['purpose' => FinancialAccountPurpose::ProductSalesRevenue->value, 'account_id' => $revenue->id]);
    $this->assertDatabaseHas('audit_logs', ['event' => 'accounting.account_mapping.created', 'actor_id' => $actor->id]);
});

test('control account mappings reuse the protected control-account service', function () {
    $actor = accountingFoundationActor(['accounting.treasury.configure']);
    $receivables = accountingFoundationAccount('F-1200', AccountType::Asset, NormalBalance::Debit, posting: false);
    $mapping = app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::Receivables, $receivables, $actor);

    expect($mapping->purpose)->toBe(ControlAccountPurpose::Receivables)
        ->and($mapping->account_id)->toBe($receivables->id)
        ->and(AccountingControlAccount::query()->count())->toBe(1);
});

test('financial readiness reports exact missing activation mapping and open-period requirements without mutation', function () {
    $actor = accountingFoundationActor();
    $period = FinancialPeriod::query()->create([
        'name' => 'Readiness period',
        'starts_on' => '2026-01-01',
        'ends_on' => '2026-12-31',
        'status' => FinancialPeriodStatus::Open,
    ]);

    $result = app(FinancialReadinessService::class)->assess('sales_invoice', '2026-05-10', 'USD', $actor);

    expect($result['status'])->toBe('not_ready')
        ->and($result['missing_configuration'])->not->toBeEmpty()
        ->and(AccountingConfiguration::query()->count())->toBe(0)
        ->and(FinancialPeriod::query()->count())->toBe(1)
        ->and($period->status)->toBe(FinancialPeriodStatus::Open);
});

test('readiness identifies missing accounting FX rate and unapproved tax treatment', function () {
    $actor = accountingFoundationActor([
        'accounting.accounts.manage',
        'accounting.configuration.manage',
        'accounting.treasury.configure',
    ]);
    app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $actor);
    app(AccountingConfigurationService::class)->activate($actor);
    FinancialPeriod::query()->create([
        'name' => 'FX readiness period',
        'starts_on' => '2026-01-01',
        'ends_on' => '2026-12-31',
        'status' => FinancialPeriodStatus::Open,
    ]);
    $receivables = accountingFoundationAccount('F-1200', AccountType::Asset, NormalBalance::Debit, posting: false);
    $revenue = accountingFoundationAccount('F-4100', AccountType::Revenue, NormalBalance::Credit);
    app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::Receivables, $receivables, $actor);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::ProductSalesRevenue->value, $revenue->id, $actor);

    $result = app(FinancialReadinessService::class)->assess('sales_invoice', '2026-05-10', 'SYP', $actor, '2.0000');

    expect($result['status'])->toBe('not_ready')
        ->and(implode(' ', $result['missing_configuration']))->toContain('سعر محاسبي')
        ->and($result['business_decisions'])->not->toBeEmpty();
});

test('financial period creation and transitions are transactionally audited and rejected transitions remain recorded', function () {
    $actor = accountingFoundationActor(['accounting.periods.manage']);
    AccountingConfiguration::query()->create(['singleton_key' => 1, 'functional_currency_code' => 'USD']);
    $service = app(FinancialPeriodService::class);
    $period = $service->create('FY 2026', '2026-01-01', '2026-12-31', $actor);
    $service->changeStatus($period, FinancialPeriodStatus::SoftClosed, $actor, 'Month-end review');
    $service->changeStatus($period->fresh(), FinancialPeriodStatus::Closed, $actor, 'Final close');

    expect(fn () => $service->changeStatus($period->fresh(), FinancialPeriodStatus::Open, $actor, 'Correction'))
        ->toThrow(DomainException::class, 'explicit permission');

    $this->assertDatabaseHas('audit_logs', ['event' => 'financial_period.created', 'subject_id' => $period->id]);
    $this->assertDatabaseHas('audit_logs', ['event' => 'financial_period.status_changed', 'subject_id' => $period->id]);
    $this->assertDatabaseHas('audit_logs', ['event' => 'financial_period.status_change_rejected', 'subject_id' => $period->id]);
    expect($period->fresh()->status)->toBe(FinancialPeriodStatus::Closed);
});

test('closed financial period can be reopened only with separate permission and an audited reason', function () {
    $actor = accountingFoundationActor(['accounting.periods.manage']);
    AccountingConfiguration::query()->create(['singleton_key' => 1, 'functional_currency_code' => 'USD']);
    $service = app(FinancialPeriodService::class);
    $period = $service->create('FY 2027', '2027-01-01', '2027-12-31', $actor);
    $service->changeStatus($period, FinancialPeriodStatus::Closed, $actor, 'Final close');

    expect(fn () => $service->changeStatus($period->fresh(), FinancialPeriodStatus::Open, $actor, 'Correction needed'))
        ->toThrow(DomainException::class, 'permission');
    expect($period->fresh()->status)->toBe(FinancialPeriodStatus::Closed);

    Permission::findOrCreate('accounting.periods.reopen', 'web');
    $actor->givePermissionTo('accounting.periods.reopen');
    expect(fn () => $service->changeStatus($period->fresh(), FinancialPeriodStatus::Open, $actor, 'short'))
        ->toThrow(DomainException::class, 'documented reason');

    $reopened = $service->changeStatus($period->fresh(), FinancialPeriodStatus::Open, $actor, 'Correction of verified journal mismatch');

    expect($reopened->status)->toBe(FinancialPeriodStatus::Open);
    $this->assertDatabaseHas('audit_logs', ['event' => 'financial_period.reopened', 'subject_id' => $period->id]);
});

test('account mapping administration route rejects users without accounting permissions', function () {
    $this->actingAs(User::factory()->create())->get(route('admin.accounting.configuration'))->assertForbidden();

    $administrator = accountingFoundationActor(['accounting.accounts.manage']);
    $this->actingAs($administrator)->get(route('admin.accounting.configuration'))
        ->assertOk()
        ->assertSee('إعداد المحاسبة')
        ->assertSee('خريطة الحسابات');
});

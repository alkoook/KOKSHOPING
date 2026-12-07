<?php

use App\Enums\AccountType;
use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\OpenItemType;
use App\Enums\TreasuryAccountType;
use App\Enums\TreasuryMovementType;
use App\Livewire\Admin\Reports\Index as ReportsIndex;
use App\Models\Account;
use App\Models\FinancialPeriod;
use App\Models\OpenItem;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingPostingService;
use App\Services\AccountingReportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

test('trial balance and ledger use posted journal lines including reversals and opening balances', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('accounting.configuration.manage', 'web');
    Permission::findOrCreate('accounting.accounts.manage', 'web');
    $actor->givePermissionTo(['accounting.configuration.manage', 'accounting.accounts.manage']);
    app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $actor);
    app(AccountingConfigurationService::class)->activate($actor);
    FinancialPeriod::query()->create(['name' => '2026', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => FinancialPeriodStatus::Open]);
    $cash = Account::query()->create(['code' => '1100', 'name' => 'النقدية', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true]);
    $capital = Account::query()->create(['code' => '3100', 'name' => 'رأس المال', 'type' => AccountType::Equity, 'normal_balance' => NormalBalance::Credit, 'is_active' => true, 'allows_posting' => true]);
    $revenue = Account::query()->create(['code' => '4100', 'name' => 'الإيرادات', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Credit, 'is_active' => true, 'allows_posting' => true]);
    $expense = Account::query()->create(['code' => '5100', 'name' => 'المصروفات', 'type' => AccountType::Expense, 'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true]);
    $posting = app(AccountingPostingService::class);
    $opening = $posting->post($actor, 'test.opening', '2026-05-01', 'رصيد افتتاحي', [
        ['account_id' => $cash->id, 'debit' => '125.0000', 'credit' => '0'],
        ['account_id' => $capital->id, 'debit' => '0', 'credit' => '125.0000'],
    ], $actor, (string) Str::uuid());
    $posting->post($actor, 'test.movement', '2026-06-01', 'حركة', [
        ['account_id' => $cash->id, 'debit' => '30.0000', 'credit' => '0'],
        ['account_id' => $capital->id, 'debit' => '0', 'credit' => '30.0000'],
    ], $actor, (string) Str::uuid());
    $posting->reverse($opening, '2026-06-15', 'تصحيح', $actor, (string) Str::uuid());
    $posting->post($actor, 'test.revenue', '2026-06-20', 'إيراد', [
        ['account_id' => $cash->id, 'debit' => '20.0000', 'credit' => '0'],
        ['account_id' => $revenue->id, 'debit' => '0', 'credit' => '20.0000'],
    ], $actor, (string) Str::uuid());
    $posting->post($actor, 'test.expense', '2026-06-21', 'مصروف', [
        ['account_id' => $expense->id, 'debit' => '8.0000', 'credit' => '0'],
        ['account_id' => $cash->id, 'debit' => '0', 'credit' => '8.0000'],
    ], $actor, (string) Str::uuid());

    $report = app(AccountingReportService::class);
    $balance = $report->trialBalance('2026-06-01', '2026-06-30', 'USD');
    $cashRow = $balance['accounts']->firstWhere('account.id', $cash->id);
    $ledger = $report->ledger($cash->id, '2026-06-01', '2026-06-30', 'USD');
    $income = $report->incomeStatement($balance);
    $sheet = $report->balanceSheet('2026-06-30', 'USD');
    Permission::findOrCreate('reports.view', 'web');
    $actor->givePermissionTo('reports.view');

    expect($cashRow['opening_debit'])->toBe('125.0000')
        ->and($cashRow['debit'])->toBe('50.0000')
        ->and($cashRow['credit'])->toBe('133.0000')
        ->and($cashRow['closing_debit'])->toBe('42.0000')
        ->and($balance['period_debit'])->toBe('183.0000')
        ->and($balance['period_credit'])->toBe('183.0000')
        ->and($balance['closing_debit'])->toBe('50.0000')
        ->and($balance['closing_credit'])->toBe('50.0000')
        ->and($income['net_income'])->toBe('12.0000')
        ->and($sheet['assets'])->toBe('42.0000')
        ->and($sheet['equity'])->toBe('30.0000')
        ->and($sheet['retained_earnings'])->toBe('12.0000')
        ->and($sheet['difference'])->toBe('0.0000')
        ->and($ledger->total())->toBe(4)
        ->and($ledger->first()->entry->reversal_of_id)->toBeNull();

    Livewire::actingAs($actor)->test(ReportsIndex::class)
        ->set('dateFrom', '2026-06-01')
        ->set('dateTo', '2026-06-30')
        ->set('accountId', (string) $cash->id)
        ->assertSee('ميزان المراجعة')
        ->assertSee('12.0000')
        ->assertSee($opening->entry_number);
});

test('financial reports remain permission protected', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('admin.reports.index'))->assertForbidden();
    Livewire::actingAs($user)->test(ReportsIndex::class)->assertForbidden();
});

test('cash movement excludes internal transfers and current aging keeps currencies separate', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00:00'));
    $actor = User::factory()->create();
    $cash = Account::query()->create(['code' => '1191', 'name' => 'صندوق الاختبار', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => false, 'is_control_account' => true]);
    $treasury = TreasuryAccount::query()->create(['name' => 'صندوق التقارير', 'type' => TreasuryAccountType::Cashbox, 'fund_ownership' => FundOwnership::Platform, 'currency_code' => 'USD', 'ledger_account_id' => $cash->id, 'created_by' => $actor->id]);
    foreach ([
        [TreasuryMovementType::Deposit, 'in', '100.0000'],
        [TreasuryMovementType::Withdrawal, 'out', '30.0000'],
        [TreasuryMovementType::TransferIn, 'in', '900.0000'],
    ] as [$type, $direction, $amount]) {
        TreasuryMovement::query()->create([
            'treasury_account_id' => $treasury->id, 'type' => $type, 'direction' => $direction,
            'original_amount' => $amount, 'normalized_amount' => $amount, 'functional_amount' => $amount,
            'balance_after' => '0', 'functional_balance_after' => '0', 'idempotency_key' => (string) Str::uuid(),
            'occurred_on' => '2026-12-05', 'created_by' => $actor->id, 'status' => 'posted',
        ]);
    }
    Permission::findOrCreate('accounting.configuration.manage', 'web');
    Permission::findOrCreate('accounting.accounts.manage', 'web');
    $actor->givePermissionTo(['accounting.configuration.manage', 'accounting.accounts.manage']);
    app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $actor);
    app(AccountingConfigurationService::class)->activate($actor);
    FinancialPeriod::query()->create(['name' => 'تقرير الأعمار', 'starts_on' => '2026-01-01', 'ends_on' => '2026-12-31', 'status' => FinancialPeriodStatus::Open]);
    $receivable = Account::query()->create(['code' => '1192', 'name' => 'ذمة الاختبار', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true]);
    $revenue = Account::query()->create(['code' => '4192', 'name' => 'إيراد الاختبار', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Credit, 'is_active' => true, 'allows_posting' => true]);
    $entry = app(AccountingPostingService::class)->post($actor, 'test.aging', '2026-10-01', 'اعتراف ذمة اختبارية', [
        ['account_id' => $receivable->id, 'debit' => '25.0000'],
        ['account_id' => $revenue->id, 'credit' => '25.0000'],
    ], $actor, (string) Str::uuid());
    OpenItem::query()->create([
        'item_number' => 'AGE-1', 'type' => OpenItemType::Receivable,
        'party_type' => $actor->getMorphClass(), 'party_id' => $actor->id,
        'currency_code' => 'USD', 'original_amount' => '25', 'normalized_amount' => '25',
        'functional_amount' => '25', 'outstanding_amount' => '25', 'outstanding_functional_amount' => '25',
        'idempotency_key' => (string) Str::uuid(), 'recognized_on' => '2026-10-01',
        'due_date' => '2026-11-20', 'status' => 'open', 'created_by' => $actor->id,
        'recognition_journal_entry_id' => $entry->id,
    ]);

    $reports = app(AccountingReportService::class);
    $cashFlow = $reports->cashMovements('2026-12-01', '2026-12-31');
    $classified = $reports->classifiedCashFlow('2026-12-01', '2026-12-31');
    $aging = $reports->currentAging();
    $historicalAging = $reports->agingAsOf('2026-10-15');
    $beforeRecognition = $reports->agingAsOf('2026-09-30');

    expect($cashFlow['USD']['receipts'])->toBe('100.0000')
        ->and($cashFlow['USD']['disbursements'])->toBe('30.0000')
        ->and($cashFlow['USD']['net'])->toBe('70.0000')
        ->and($classified['unclassified']['receipts'])->toBe('100.0000')
        ->and($classified['unclassified']['disbursements'])->toBe('30.0000')
        ->and($aging['receivable:USD']['days_1_30'])->toBe('25.0000')
        ->and($aging['receivable:USD']['total'])->toBe('25.0000');
    expect($historicalAging['receivable:USD']['not_due'])->toBe('25.0000')
        ->and($beforeRecognition)->toBe([]);
    Permission::findOrCreate('reports.view', 'web');
    $actor->givePermissionTo('reports.view');
    Livewire::actingAs($actor)->test(ReportsIndex::class)
        ->set('dateFrom', '2026-12-01')
        ->set('dateTo', '2026-12-31')
        ->assertSee('حركة النقد الخارجية')
        ->assertSee('أعمار الذمم بتاريخ التقرير')
        ->assertSee('70.0000');

    app(AccountingPostingService::class)->reverse($entry, '2026-12-05', 'إلغاء ذمة اختبارية موثق', $actor, (string) Str::uuid());
    expect($reports->agingAsOf('2026-10-15')['receivable:USD']['total'])->toBe('25.0000')
        ->and($reports->agingAsOf('2026-12-05'))->toBe([]);
});

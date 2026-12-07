<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\PaymentMethod;
use App\Enums\TreasuryAccountType;
use App\Livewire\Admin\Expenses\Index as ExpensesIndex;
use App\Models\Account;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingControlAccountService;
use App\Services\ExpensePostingService;
use App\Services\TreasuryService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/** @return array{actor:User,category:ExpenseCategory,expenseAccount:Account,treasury:TreasuryAccount} */
function cashExpenseContext(): array
{
    $actor = User::factory()->create();
    $permissions = ['expenses.manage', 'accounting.accounts.manage', 'accounting.treasury.manage', 'accounting.treasury.configure', 'accounting.configuration.manage'];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission, 'web');
    }

    $actor->givePermissionTo($permissions);
    FinancialPeriod::query()->create([
        'name' => 'Expense test '.today()->year,
        'starts_on' => today()->startOfYear()->toDateString(),
        'ends_on' => today()->endOfYear()->toDateString(),
        'status' => FinancialPeriodStatus::Open,
    ]);
    app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $actor);
    app(AccountingConfigurationService::class)->activate($actor);

    $cashAccount = Account::query()->create([
        'code' => '1010', 'name' => 'صندوق الاختبار', 'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'allows_posting' => false, 'is_control_account' => true,
    ]);
    $expenseAccount = Account::query()->create([
        'code' => '5100', 'name' => 'مصروفات التشغيل', 'type' => AccountType::Expense,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'allows_posting' => true, 'is_control_account' => false,
    ]);
    $capitalAccount = Account::query()->create([
        'code' => '3100', 'name' => 'رأس المال', 'type' => AccountType::Equity,
        'normal_balance' => NormalBalance::Credit, 'is_active' => true,
        'allows_posting' => true, 'is_control_account' => false,
    ]);
    $treasuryService = app(TreasuryService::class);
    $treasury = $treasuryService->createAccount('صندوق USD', TreasuryAccountType::Cashbox, FundOwnership::Platform, 'USD', $cashAccount, $actor);
    $treasuryService->deposit($treasury, '100.0000', today()->toDateString(), $capitalAccount, $actor, (string) Str::uuid());

    return ['actor' => $actor, 'category' => ExpenseCategory::factory()->create(), 'expenseAccount' => $expenseAccount, 'treasury' => $treasury];
}

test('cash expense posts exactly one balanced ledger entry and withdrawal', function () {
    $context = cashExpenseContext();
    $service = app(ExpensePostingService::class);
    $service->configureCategory($context['category'], $context['expenseAccount'], $context['actor']);
    $expense = Expense::factory()->create([
        'expense_category_id' => $context['category']->id,
        'status' => DocumentStatus::Draft,
        'amount' => '25.0000',
    ]);

    $posted = $service->postCash($expense, $context['treasury'], $context['actor']);
    $replayed = $service->postCash($expense, $context['treasury'], $context['actor']);

    expect($posted->status)->toBe(DocumentStatus::Posted)
        ->and($replayed->id)->toBe($posted->id)
        ->and($posted->treasuryMovement->source_id)->toBe($expense->id)
        ->and($posted->journal_entry_id)->toBe($posted->treasuryMovement->journal_entry_id)
        ->and($context['treasury']->fresh()->balance)->toBe('75.0000')
        ->and(TreasuryMovement::query()->count())->toBe(2)
        ->and(JournalEntry::query()->count())->toBe(2);

    $lines = $posted->journalEntry->lines()->get()->keyBy('account_id');
    expect($lines[$context['expenseAccount']->id]->debit)->toBe('25.0000')
        ->and($lines[$context['treasury']->ledger_account_id]->credit)->toBe('25.0000');
});

test('cash expense without approved category account cannot change cash or become posted', function () {
    $context = cashExpenseContext();
    $expense = Expense::factory()->create(['expense_category_id' => $context['category']->id, 'status' => DocumentStatus::Draft]);

    expect(fn () => app(ExpensePostingService::class)->postCash($expense, $context['treasury'], $context['actor']))
        ->toThrow(DomainException::class, 'اربطه بحساب');
    expect($expense->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($context['treasury']->fresh()->balance)->toBe('100.0000')
        ->and(TreasuryMovement::query()->count())->toBe(1);
});

test('insufficient cash rolls back expense posting and its journal', function () {
    $context = cashExpenseContext();
    app(ExpensePostingService::class)->configureCategory($context['category'], $context['expenseAccount'], $context['actor']);
    $expense = Expense::factory()->create(['expense_category_id' => $context['category']->id, 'status' => DocumentStatus::Draft, 'amount' => '125.0000']);

    expect(fn () => app(ExpensePostingService::class)->postCash($expense, $context['treasury'], $context['actor']))
        ->toThrow(DomainException::class);
    expect($expense->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($context['treasury']->fresh()->balance)->toBe('100.0000')
        ->and(TreasuryMovement::query()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(1);
});

test('expense posting refuses an actor without both expense and treasury permissions', function () {
    $context = cashExpenseContext();
    app(ExpensePostingService::class)->configureCategory($context['category'], $context['expenseAccount'], $context['actor']);
    $expense = Expense::factory()->create(['expense_category_id' => $context['category']->id, 'status' => DocumentStatus::Draft]);
    $unprivilegedActor = User::factory()->create();

    expect(fn () => app(ExpensePostingService::class)->postCash($expense, $context['treasury'], $unprivilegedActor))
        ->toThrow(DomainException::class, 'تفويض');
    expect($expense->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and(TreasuryMovement::query()->count())->toBe(1);
});

test('cash expense refuses a treasury type that does not match the recorded payment method', function () {
    $context = cashExpenseContext();
    app(ExpensePostingService::class)->configureCategory($context['category'], $context['expenseAccount'], $context['actor']);
    $expense = Expense::factory()->create([
        'expense_category_id' => $context['category']->id,
        'status' => DocumentStatus::Draft,
        'payment_method' => PaymentMethod::BankTransfer,
    ]);

    expect(fn () => app(ExpensePostingService::class)->postCash($expense, $context['treasury'], $context['actor']))
        ->toThrow(DomainException::class, 'نوع الخزينة');
    expect($expense->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($context['treasury']->fresh()->balance)->toBe('100.0000');
});

test('posted expenses are immutable and the admin can configure and post a valid draft', function () {
    $context = cashExpenseContext();
    $expense = Expense::factory()->create(['expense_category_id' => $context['category']->id, 'status' => DocumentStatus::Draft]);

    Livewire::actingAs($context['actor'])->test(ExpensesIndex::class)
        ->set('mappingCategoryId', (string) $context['category']->id)
        ->set('mappingAccountId', (string) $context['expenseAccount']->id)
        ->call('configureCategory')
        ->assertHasNoErrors()
        ->set('postingTreasuryAccountId', (string) $context['treasury']->id)
        ->call('postCash', $expense->id)
        ->assertHasNoErrors()
        ->assertSee('مرحّل ومدفوع');

    expect($expense->fresh()->status)->toBe(DocumentStatus::Posted)
        ->and($context['treasury']->fresh()->balance)->toBe('75.0000');
    expect(fn () => $expense->fresh()->update(['amount' => '26.0000']))
        ->toThrow(DomainException::class, 'لا يمكن تعديل مصروف مرحّل');
});

test('accrued expense creates a supplier payable and settles it in two atomic payments', function () {
    $context = cashExpenseContext();
    $actor = $context['actor'];
    foreach (['accounting.open-items.create', 'accounting.control-accounts.post', 'accounting.payments.manage'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $payables = Account::query()->create([
        'code' => '2100', 'name' => 'ذمم الموردين', 'type' => AccountType::Liability,
        'normal_balance' => NormalBalance::Credit, 'is_active' => true,
        'allows_posting' => false, 'is_control_account' => true,
    ]);
    $advances = Account::query()->create([
        'code' => '2200', 'name' => 'سلف الموردين', 'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'allows_posting' => false, 'is_control_account' => true,
    ]);
    $controls = app(AccountingControlAccountService::class);
    $controls->configure(ControlAccountPurpose::Payables, $payables, $actor);
    $controls->configure(ControlAccountPurpose::SupplierAdvances, $advances, $actor);
    $posting = app(ExpensePostingService::class);
    $posting->configureCategory($context['category'], $context['expenseAccount'], $actor);
    $supplier = Supplier::factory()->create();
    $expense = Expense::factory()->create([
        'expense_category_id' => $context['category']->id, 'status' => DocumentStatus::Draft,
        'payment_method' => PaymentMethod::Credit, 'supplier_id' => $supplier->id, 'amount' => '25.0000',
    ]);

    $posted = $posting->postAccrued($expense, $actor);
    expect($posting->postAccrued($expense, $actor)->id)->toBe($posted->id)
        ->and($posted->openItem->outstanding_amount)->toBe('25.0000')
        ->and($context['treasury']->fresh()->balance)->toBe('100.0000')
        ->and($posted->journalEntry->lines()->where('account_id', $context['expenseAccount']->id)->value('debit'))->toBe('25.0000')
        ->and($posted->journalEntry->lines()->where('account_id', $payables->id)->value('credit'))->toBe('25.0000');

    $firstKey = (string) Str::uuid();
    $first = $posting->settleAccrued($posted, $context['treasury'], '10.0000', today()->toDateString(), $actor, $firstKey);
    expect($posting->settleAccrued($posted, $context['treasury'], '10.0000', today()->toDateString(), $actor, $firstKey)->id)->toBe($first->id)
        ->and($posted->openItem->fresh()->outstanding_amount)->toBe('15.0000')
        ->and($context['treasury']->fresh()->balance)->toBe('90.0000');

    $posting->settleAccrued($posted, $context['treasury'], '15.0000', today()->toDateString(), $actor, (string) Str::uuid());
    expect($posted->openItem->fresh()->outstanding_amount)->toBe('0.0000')
        ->and($context['treasury']->fresh()->balance)->toBe('75.0000')
        ->and(OpenItem::query()->count())->toBe(1);

    $secondExpense = Expense::factory()->create([
        'expense_category_id' => $context['category']->id, 'status' => DocumentStatus::Draft,
        'payment_method' => PaymentMethod::Credit, 'supplier_id' => $supplier->id, 'amount' => '5.0000',
    ]);
    Livewire::actingAs($actor)->test(ExpensesIndex::class)
        ->call('postAccrued', $secondExpense->id)
        ->assertHasNoErrors()
        ->assertSee('مرحّل كذمة مورد')
        ->call('openSettlement', $secondExpense->id)
        ->set('settlementTreasuryId', (string) $context['treasury']->id)
        ->call('settleAccrued')
        ->assertHasNoErrors();
    expect($secondExpense->fresh()->openItem->outstanding_amount)->toBe('0.0000');
});

<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\OpenItemType;
use App\Enums\SettlementDirection;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Enums\TreasuryMovementType;
use App\Livewire\Admin\Customers\Show as CustomerShow;
use App\Livewire\Admin\Treasury\Index as TreasuryIndex;
use App\Models\Account;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\PaymentAllocation;
use App\Models\Supplier;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingControlAccountService;
use App\Services\AccountingPostingService;
use App\Services\ExchangeRateService;
use App\Services\OpenItemService;
use App\Services\PartyAccountSummaryService;
use App\Services\PaymentAllocationService;
use App\Services\TreasuryService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/** @return array<string, mixed> */
function phase2bContext(): array
{
    FinancialPeriod::query()->create([
        'name' => 'Phase 2B FY 2026',
        'starts_on' => '2026-01-01',
        'ends_on' => '2026-12-31',
        'status' => FinancialPeriodStatus::Open,
    ]);
    $actor = User::factory()->create();
    $permissions = [
        'accounting.control-accounts.post',
        'accounting.treasury.configure',
        'accounting.treasury.manage',
        'accounting.payments.manage',
        'accounting.open-items.create',
        'accounting.exchange-rates.manage',
        'accounting.configuration.manage',
    ];

    foreach ($permissions as $permission) {
        Permission::findOrCreate($permission);
    }

    $actor->givePermissionTo($permissions);
    $accountingConfiguration = app(AccountingConfigurationService::class);
    $accountingConfiguration->setFunctionalCurrency('USD', $actor);
    $accountingConfiguration->activate($actor);
    $accounts = [
        'cash_usd' => phase2bAccount('1110', AccountType::Asset, NormalBalance::Debit, true),
        'bank_usd' => phase2bAccount('1120', AccountType::Asset, NormalBalance::Debit, true),
        'cash_syp' => phase2bAccount('1130', AccountType::Asset, NormalBalance::Debit, true),
        'third_party_cash' => phase2bAccount('1140', AccountType::Asset, NormalBalance::Debit, true),
        'receivables' => phase2bAccount('1210', AccountType::Asset, NormalBalance::Debit, true),
        'supplier_advances' => phase2bAccount('1310', AccountType::Asset, NormalBalance::Debit, true),
        'payables' => phase2bAccount('2110', AccountType::Liability, NormalBalance::Credit, true),
        'customer_advances' => phase2bAccount('2210', AccountType::Liability, NormalBalance::Credit, true),
        'third_party_funds' => phase2bAccount('2310', AccountType::Liability, NormalBalance::Credit, true),
        'fx_gain' => phase2bAccount('4210', AccountType::Revenue, NormalBalance::Credit, true),
        'fx_loss' => phase2bAccount('5210', AccountType::Expense, NormalBalance::Debit, true),
        'revenue' => phase2bAccount('4110', AccountType::Revenue, NormalBalance::Credit),
        'expense' => phase2bAccount('5110', AccountType::Expense, NormalBalance::Debit),
        'capital' => phase2bAccount('3110', AccountType::Equity, NormalBalance::Credit),
    ];
    $controlService = app(AccountingControlAccountService::class);
    $mappings = [
        [ControlAccountPurpose::Receivables, 'receivables'],
        [ControlAccountPurpose::Payables, 'payables'],
        [ControlAccountPurpose::CustomerAdvances, 'customer_advances'],
        [ControlAccountPurpose::SupplierAdvances, 'supplier_advances'],
        [ControlAccountPurpose::RealizedFxGain, 'fx_gain'],
        [ControlAccountPurpose::RealizedFxLoss, 'fx_loss'],
        [ControlAccountPurpose::ThirdPartyFunds, 'third_party_funds'],
    ];

    foreach ($mappings as [$purpose, $key]) {
        $controlService->configure($purpose, $accounts[$key], $actor);
    }

    $treasury = app(TreasuryService::class);

    return [
        'actor' => $actor,
        'accounts' => $accounts,
        'usd_cash' => $treasury->createAccount('USD Cashbox', TreasuryAccountType::Cashbox, FundOwnership::Platform, 'USD', $accounts['cash_usd'], $actor),
        'usd_bank' => $treasury->createAccount('USD Bank', TreasuryAccountType::Bank, FundOwnership::Platform, 'USD', $accounts['bank_usd'], $actor),
        'syp_cash' => $treasury->createAccount('SYP Cashbox', TreasuryAccountType::Cashbox, FundOwnership::Platform, 'SYP', $accounts['cash_syp'], $actor),
        'third_party_cash' => $treasury->createAccount('Third-party Wallet', TreasuryAccountType::Wallet, FundOwnership::ThirdParty, 'USD', $accounts['third_party_cash'], $actor),
    ];
}

function phase2bAccount(string $code, AccountType $type, NormalBalance $normalBalance, bool $control = false): Account
{
    return Account::query()->create([
        'code' => $code,
        'name' => 'Phase 2B '.$code,
        'type' => $type,
        'normal_balance' => $normalBalance,
        'is_active' => true,
        'allows_posting' => ! $control,
        'is_control_account' => $control,
    ]);
}

function phase2bRate(string $base, string $quote, string $rate, User $actor): ExchangeRate
{
    return app(ExchangeRateService::class)->record($base, $quote, $rate, ExchangeRateType::Accounting, '2026-05-01', 'Phase 2B authorized test rate', $actor);
}

test('USD deposits withdrawals and transfers reconcile to treasury movements and the general ledger', function () {
    $context = phase2bContext();
    $treasury = app(TreasuryService::class);

    $treasury->deposit($context['usd_cash'], '500.0000', '2026-05-10', $context['accounts']['capital'], $context['actor'], (string) Str::uuid());
    $treasury->withdraw($context['usd_cash'], '50.0000', '2026-05-11', $context['accounts']['expense'], $context['actor'], (string) Str::uuid());
    $treasury->transfer($context['usd_cash'], $context['usd_bank'], '100.0000', '2026-05-12', $context['actor'], (string) Str::uuid());

    expect($context['usd_cash']->refresh()->balance)->toBe('350.0000')
        ->and($context['usd_bank']->refresh()->balance)->toBe('100.0000');
    expect(collect($treasury->reconcile($context['usd_cash']))->except('ledger_balance')->every(fn (mixed $value): bool => $value === true))->toBeTrue();
    expect(fn () => $treasury->withdraw($context['usd_cash'], '351.0000', '2026-05-13', $context['accounts']['expense'], $context['actor'], (string) Str::uuid()))
        ->toThrow(DomainException::class, 'cannot be inactive, overdrawn');
});

test('repeated treasury commands return their original posted movement without changing balances', function () {
    $context = phase2bContext();
    $treasury = app(TreasuryService::class);
    $depositKey = (string) Str::uuid();
    $transferKey = (string) Str::uuid();

    $deposit = $treasury->deposit($context['usd_cash'], '100.0000', '2026-05-10', $context['accounts']['capital'], $context['actor'], $depositKey);
    $sameDeposit = $treasury->deposit($context['usd_cash'], '100.0000', '2026-05-10', $context['accounts']['capital'], $context['actor'], $depositKey);
    $transfer = $treasury->transfer($context['usd_cash'], $context['usd_bank'], '25.0000', '2026-05-11', $context['actor'], $transferKey);
    $sameTransfer = $treasury->transfer($context['usd_cash'], $context['usd_bank'], '25.0000', '2026-05-11', $context['actor'], $transferKey);

    expect($sameDeposit->is($deposit))->toBeTrue()
        ->and($sameTransfer['out']->is($transfer['out']))->toBeTrue()
        ->and($context['usd_cash']->fresh()->balance)->toBe('75.0000')
        ->and($context['usd_bank']->fresh()->balance)->toBe('25.0000')
        ->and(TreasuryMovement::query()->count())->toBe(3)
        ->and(JournalEntry::query()->count())->toBe(2);
    expect(fn () => $treasury->transfer($context['usd_cash'], $context['usd_bank'], '30.0000', '2026-05-11', $context['actor'], $transferKey))
        ->toThrow(DomainException::class, 'مفتاح الحركة مستخدم');
});

test('treasury administration requires permission and posts a balanced deposit from the Arabic form', function () {
    $unauthorized = User::factory()->create();
    $this->actingAs($unauthorized)->get(route('admin.accounting.treasury'))->assertForbidden();

    $context = phase2bContext();
    Livewire::actingAs($context['actor'])->test(TreasuryIndex::class)
        ->assertSee('إدارة الخزينة')
        ->set('sourceId', (string) $context['usd_cash']->id)
        ->set('offsetAccountId', (string) $context['accounts']['capital']->id)
        ->set('amount', '40.0000')
        ->set('movementDate', '2026-05-10')
        ->set('description', 'رصيد افتتاحي موثق')
        ->call('recordMovement')
        ->assertHasNoErrors();

    expect($context['usd_cash']->fresh()->balance)->toBe('40.0000')
        ->and(TreasuryMovement::query()->count())->toBe(1)
        ->and(app(TreasuryService::class)->reconcile($context['usd_cash']->fresh())['ledger_matches_functional_balance'])->toBeTrue();
});

test('historical old SYP deposits preserve denomination while balances use new SYP', function () {
    $context = phase2bContext();
    $rate = phase2bRate('SYP', 'USD', '0.010000000000', $context['actor']);

    $key = (string) Str::uuid();
    $movement = TreasuryMovement::query()->create([
        'treasury_account_id' => $context['syp_cash']->id, 'type' => TreasuryMovementType::Deposit,
        'direction' => 'in', 'original_amount' => '10000.0000', 'normalized_amount' => '100.0000',
        'functional_amount' => '0.0000', 'balance_after' => '100.0000', 'functional_balance_after' => '1.0000',
        'syp_denomination' => SypDenomination::Old, 'idempotency_key' => $key, 'occurred_on' => '2026-05-10',
        'created_by' => $context['actor']->id, 'status' => 'draft', 'description' => 'Synthetic historical deposit fixture',
    ]);
    $entry = app(AccountingPostingService::class)->post($movement, 'treasury.deposit', '2026-05-10', 'Synthetic historical deposit fixture', [
        ['account_id' => $context['syp_cash']->ledger_account_id, 'transaction_currency_code' => 'SYP', 'transaction_debit' => '10000.0000', 'syp_denomination' => 'old', 'exchange_rate_id' => $rate->id],
        ['account_id' => $context['accounts']['capital']->id, 'transaction_currency_code' => 'SYP', 'transaction_credit' => '10000.0000', 'syp_denomination' => 'old', 'exchange_rate_id' => $rate->id],
    ], $context['actor'], $key, allowControlAccountPosting: true);
    $movement->update(['functional_amount' => '1.0000', 'journal_entry_id' => $entry->id, 'exchange_rate_id' => $rate->id, 'exchange_rate_snapshot' => $rate->rate, 'status' => 'posted']);
    $context['syp_cash']->update(['balance' => '100.0000', 'functional_balance' => '1.0000']);

    expect($movement->original_amount)->toBe('10000.0000')
        ->and($movement->normalized_amount)->toBe('100.0000')
        ->and($movement->functional_amount)->toBe('1.0000')
        ->and($movement->syp_denomination)->toBe(SypDenomination::Old)
        ->and($context['syp_cash']->refresh()->balance)->toBe('100.0000');
    expect(app(TreasuryService::class)->reconcile($context['syp_cash'])['ledger_matches_functional_balance'])->toBeTrue();
    expect(fn () => app(TreasuryService::class)->deposit($context['syp_cash'], '10000.0000', '2026-05-10', $context['accounts']['capital'], $context['actor'], (string) Str::uuid(), $rate, SypDenomination::Old))->toThrow(DomainException::class);
});

test('customer receipts remain advances and can be partially allocated without recognizing new revenue', function () {
    $context = phase2bContext();
    $customer = Customer::factory()->create();
    $openItems = app(OpenItemService::class);
    $settlements = app(PaymentAllocationService::class);
    $item = $openItems->recognize(OpenItemType::Receivable, $customer, 'USD', '150.0000', '2026-05-10', $context['accounts']['revenue'], $context['actor'], (string) Str::uuid());
    $payment = $settlements->recordPayment(SettlementDirection::Receipt, $customer, $context['usd_cash'], '100.0000', '2026-05-11', $context['actor'], (string) Str::uuid());

    $paymentEntry = JournalEntry::query()->findOrFail($payment->journal_entry_id);
    expect($paymentEntry->lines()->where('account_id', $context['accounts']['revenue']->id)->exists())->toBeFalse();
    $allocation = $settlements->allocate($payment, $item, '60.0000', '60.0000', '2026-05-12', $context['actor'], (string) Str::uuid());

    expect($allocation->realized_fx_gain)->toBe('0.0000')
        ->and($payment->refresh()->unapplied_amount)->toBe('40.0000')
        ->and($item->refresh()->outstanding_amount)->toBe('90.0000');
    expect(app(PartyAccountSummaryService::class)->summarize($customer))->toBe([
        ['currency' => 'USD', 'recognized' => '150.0000', 'outstanding' => '90.0000', 'unapplied' => '40.0000'],
    ]);
    Permission::findOrCreate('customers.manage');
    $context['actor']->givePermissionTo('customers.manage');
    Livewire::actingAs($context['actor'])->test(CustomerShow::class, ['customer' => $customer])
        ->assertSee('أرصدة العميل حسب العملة')
        ->assertSee('90.00')
        ->assertSee('40.00');
    expect(fn () => $settlements->allocate($payment, $item, '41.0000', '41.0000', '2026-05-13', $context['actor'], (string) Str::uuid()))
        ->toThrow(DomainException::class, 'cannot be negative or exceed');
});

test('cross-currency allocation records a realized FX loss from historical carrying values', function () {
    $context = phase2bContext();
    $customer = Customer::factory()->create();
    $sypToUsd = phase2bRate('SYP', 'USD', '0.010000000000', $context['actor']);
    $usdToSyp = phase2bRate('USD', 'SYP', '111.111111111111', $context['actor']);
    $item = app(OpenItemService::class)->recognize(OpenItemType::Receivable, $customer, 'SYP', '10000.0000', '2026-05-10', $context['accounts']['revenue'], $context['actor'], (string) Str::uuid(), $sypToUsd, SypDenomination::New);
    $payment = app(PaymentAllocationService::class)->recordPayment(SettlementDirection::Receipt, $customer, $context['usd_cash'], '90.0000', '2026-05-11', $context['actor'], (string) Str::uuid());

    $allocation = app(PaymentAllocationService::class)->allocate($payment, $item, '90.0000', '10000.0000', '2026-05-12', $context['actor'], (string) Str::uuid(), $usdToSyp);

    expect($allocation->payment_functional_amount)->toBe('90.0000')
        ->and($allocation->document_functional_amount)->toBe('100.0000')
        ->and($allocation->realized_fx_loss)->toBe('10.0000')
        ->and($item->refresh()->status)->toBe('settled');
});

test('controlled cash exchange realizes the difference from actual treasury carrying value', function () {
    $context = phase2bContext();
    $rate = phase2bRate('SYP', 'USD', '0.010000000000', $context['actor']);
    $treasury = app(TreasuryService::class);
    $treasury->deposit($context['syp_cash'], '100.0000', '2026-05-10', $context['accounts']['capital'], $context['actor'], (string) Str::uuid(), $rate, SypDenomination::New);

    $exchange = $treasury->exchange($context['syp_cash'], $context['usd_cash'], '100.0000', '0.8000', '2026-05-11', $context['actor'], (string) Str::uuid(), destinationDenomination: null, sourceDenomination: SypDenomination::New);

    expect($exchange['realized_fx_loss'])->toBe('0.2000')
        ->and($context['syp_cash']->refresh()->balance)->toBe('0.0000')
        ->and($context['usd_cash']->refresh()->balance)->toBe('0.8000');
    expect($treasury->reconcile($context['usd_cash'])['ledger_matches_functional_balance'])->toBeTrue();
});

test('treasury administration exposes authorized currency exchange and read-only reconciliation', function () {
    $context = phase2bContext();
    $treasury = app(TreasuryService::class);
    $rate = phase2bRate('SYP', 'USD', '0.010000000000', $context['actor']);
    $treasury->deposit($context['usd_cash'], '100.0000', '2026-05-10', $context['accounts']['capital'], $context['actor'], (string) Str::uuid());

    Livewire::actingAs($context['actor'])->test(TreasuryIndex::class)
        ->set('movementType', 'exchange')
        ->set('sourceId', (string) $context['usd_cash']->id)
        ->set('destinationId', (string) $context['syp_cash']->id)
        ->set('amount', '10.0000')
        ->set('destinationAmount', '1000.0000')
        ->set('exchangeRateId', (string) $rate->id)
        ->set('movementDate', '2026-05-11')
        ->set('description', 'صرف موثق من الدولار إلى الليرة')
        ->call('recordMovement')
        ->assertHasNoErrors()
        ->set('reconciliationAccountId', (string) $context['syp_cash']->id)
        ->call('reconcile')
        ->assertHasNoErrors()
        ->assertSee('مطابق');

    expect($context['usd_cash']->fresh()->balance)->toBe('90.0000')
        ->and($context['syp_cash']->fresh()->balance)->toBe('1000.0000')
        ->and($treasury->reconcile($context['syp_cash']->fresh())['ledger_matches_functional_balance'])->toBeTrue();
});

test('unapplied payments reverse safely and third-party funds cannot settle platform receivables', function () {
    $context = phase2bContext();
    $customer = Customer::factory()->create();
    $settlements = app(PaymentAllocationService::class);
    $payment = $settlements->recordPayment(SettlementDirection::Receipt, $customer, $context['usd_cash'], '50.0000', '2026-05-11', $context['actor'], (string) Str::uuid());
    $reversed = $settlements->reversePayment($payment, '2026-05-12', 'Documented correction', $context['actor'], (string) Str::uuid());

    expect($reversed->status)->toBe('reversed')
        ->and($context['usd_cash']->refresh()->balance)->toBe('0.0000')
        ->and(TreasuryMovement::query()->count())->toBe(2);

    $item = app(OpenItemService::class)->recognize(OpenItemType::Receivable, $customer, 'USD', '20.0000', '2026-05-13', $context['accounts']['revenue'], $context['actor'], (string) Str::uuid());
    $thirdPartyPayment = $settlements->recordPayment(SettlementDirection::Receipt, $customer, $context['third_party_cash'], '20.0000', '2026-05-13', $context['actor'], (string) Str::uuid());
    expect(fn () => $settlements->allocate($thirdPartyPayment, $item, '20.0000', '20.0000', '2026-05-14', $context['actor'], (string) Str::uuid()))
        ->toThrow(DomainException::class, 'cannot settle platform open items');
    expect(PaymentAllocation::query()->count())->toBe(0);
});

test('supplier disbursements remain advances and one payment allocates atomically across multiple payables', function () {
    $context = phase2bContext();
    $supplier = Supplier::factory()->create();
    $treasury = app(TreasuryService::class);
    $openItems = app(OpenItemService::class);
    $settlements = app(PaymentAllocationService::class);
    $treasury->deposit($context['usd_cash'], '150.0000', '2026-05-09', $context['accounts']['capital'], $context['actor'], (string) Str::uuid());
    $firstItemKey = (string) Str::uuid();
    $firstItem = $openItems->recognize(OpenItemType::Payable, $supplier, 'USD', '40.0000', '2026-05-10', $context['accounts']['expense'], $context['actor'], $firstItemKey);
    $firstItemReplay = $openItems->recognize(OpenItemType::Payable, $supplier, 'USD', '40.0000', '2026-05-10', $context['accounts']['expense'], $context['actor'], $firstItemKey);
    expect($firstItemReplay->is($firstItem))->toBeTrue();
    expect(fn () => $openItems->recognize(OpenItemType::Payable, $supplier, 'USD', '41.0000', '2026-05-10', $context['accounts']['expense'], $context['actor'], $firstItemKey))
        ->toThrow(DomainException::class, 'different financial request');
    $secondItem = $openItems->recognize(OpenItemType::Payable, $supplier, 'USD', '30.0000', '2026-05-10', $context['accounts']['expense'], $context['actor'], (string) Str::uuid());
    $paymentKey = (string) Str::uuid();
    $payment = $settlements->recordPayment(SettlementDirection::Disbursement, $supplier, $context['usd_cash'], '100.0000', '2026-05-11', $context['actor'], $paymentKey);
    $duplicate = $settlements->recordPayment(SettlementDirection::Disbursement, $supplier, $context['usd_cash'], '100.0000', '2026-05-11', $context['actor'], $paymentKey);
    expect(fn () => $settlements->recordPayment(SettlementDirection::Disbursement, $supplier, $context['usd_cash'], '101.0000', '2026-05-11', $context['actor'], $paymentKey))
        ->toThrow(DomainException::class, 'different financial request');

    $firstAllocationKey = (string) Str::uuid();
    $secondAllocationKey = (string) Str::uuid();
    $allocations = $settlements->allocateMany($payment, [
        ['open_item' => $firstItem, 'payment_amount' => '40.0000', 'document_amount' => '40.0000', 'idempotency_key' => $firstAllocationKey],
        ['open_item' => $secondItem, 'payment_amount' => '30.0000', 'document_amount' => '30.0000', 'idempotency_key' => $secondAllocationKey],
    ], '2026-05-12', $context['actor']);

    expect($settlements->allocate($payment, $firstItem, '40.0000', '40.0000', '2026-05-12', $context['actor'], $firstAllocationKey)->is($allocations[0]))->toBeTrue();
    expect(fn () => $settlements->allocate($payment, $firstItem, '39.0000', '39.0000', '2026-05-12', $context['actor'], $firstAllocationKey))
        ->toThrow(DomainException::class, 'different settlement request');

    expect($duplicate->is($payment))->toBeTrue()
        ->and($allocations)->toHaveCount(2)
        ->and($payment->refresh()->unapplied_amount)->toBe('30.0000')
        ->and($firstItem->refresh()->status)->toBe('settled')
        ->and($secondItem->refresh()->status)->toBe('settled')
        ->and($context['usd_cash']->refresh()->balance)->toBe('50.0000');
});

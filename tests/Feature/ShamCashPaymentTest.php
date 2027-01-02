<?php

use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TreasuryAccountType;
use App\Enums\TreasuryMovementType;
use App\Livewire\Admin\Orders\Show;
use App\Models\Account;
use App\Models\FinancialPeriod;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingControlAccountService;
use App\Services\AuditService;
use App\Services\InvoiceCreationService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontPaymentService;
use App\Services\StorefrontSettings;
use App\Services\TreasuryService;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\ValuedInventoryFixture;

/**
 * Points the ShamCash settings at the treasury accounts and the Customer Advances
 * control account created by PaymentIntegrationTestContext.
 *
 * @param  array{usd_cash: TreasuryAccount, syp_cash: TreasuryAccount, capital: Account}  $context
 */
function shamCashConfigure(array $context, User $actor): void
{
    $advances = app(AccountingControlAccountService::class)->account(ControlAccountPurpose::CustomerAdvances);

    foreach ([$context['usd_cash'], $context['syp_cash']] as $wallet) {
        $wallet->update(['type' => TreasuryAccountType::Wallet]);
    }
    app(StorefrontSettings::class)->update([
        'storefront.sham_cash_destination' => 'SYNTHETIC-ACCOUNT-1',
        'storefront.sham_cash_treasury_account_id_usd' => (string) $context['usd_cash']->id,
        'storefront.sham_cash_treasury_account_id_syp' => (string) $context['syp_cash']->id,
        'storefront.customer_advances_account_id' => (string) $advances->id,
    ], app(AuditService::class), $actor);
}

function shamCashPendingOrder(string $total = '45.5000'): array
{
    $order = Order::factory()->create([
        'payment_method' => PaymentMethod::ShamCash,
        'payment_status' => PaymentStatus::PendingVerification,
        'grand_total' => $total,
    ]);
    $attempt = PaymentAttempt::factory()->for($order)->create(['amount' => $total]);

    return [$order, $attempt];
}

function shamCashNothingWritten(): bool
{
    return Payment::query()->count() === 0
        && SettlementPayment::query()->count() === 0
        && TreasuryMovement::query()->whereIn('type', [TreasuryMovementType::PaymentReceipt, TreasuryMovementType::PaymentDisbursement])->count() === 0;
}

test('verifying a prepaid Sham Cash order records one customer advance and stays idempotent', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    shamCashConfigure($context, $actor);
    [$order, $attempt] = shamCashPendingOrder();
    $service = app(StorefrontPaymentService::class);

    $first = $service->verify($attempt, $actor);
    $second = $service->verify($attempt, $actor);

    $settlement = $first->settlementPayment;

    expect($second->is($first))->toBeTrue()
        ->and(Payment::query()->count())->toBe(1)
        ->and(SettlementPayment::query()->count())->toBe(1)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::PaymentReceipt)->count())->toBe(1)
        ->and($first->payable->is($order->customer))->toBeTrue()
        ->and($first->method)->toBe(PaymentMethod::ShamCash)
        ->and($settlement->unapplied_amount)->toBe('45.5000')
        ->and($context['usd_cash']->refresh()->balance)->toBe('45.5000')
        ->and(app(TreasuryService::class)->reconcile($context['usd_cash'])['ledger_matches_functional_balance'])->toBeTrue()
        ->and($attempt->refresh()->status)->toBe(PaymentAttemptStatus::Verified)
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::Paid);

    $entries = JournalEntry::query()
        ->where('source_type', $settlement->getMorphClass())
        ->where('source_id', $settlement->id)
        ->get();
    $advances = app(AccountingControlAccountService::class)->account(ControlAccountPurpose::CustomerAdvances);

    expect($entries)->toHaveCount(1)
        ->and(bccomp((string) $entries->first()->lines()->where('account_id', $advances->id)->value('credit'), '45.5000', 4))->toBe(0)
        ->and(bccomp((string) $entries->first()->lines()->where('account_id', $context['usd_cash']->ledgerAccount->id)->value('debit'), '45.5000', 4))->toBe(0);
});

test('verifying an order that already has a posted sales invoice settles the invoice directly', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    shamCashConfigure($context, $actor);
    [$order, $attempt] = shamCashPendingOrder();

    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '10.0000', 'price' => '45.5000']);
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'valuation_quantity' => '5.0000', 'valuation_value' => bcmul((string) $variant->effectiveCost(), '5.0000', 4), 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    $draft = app(InvoiceCreationService::class)->createSale(
        $order->customer,
        $warehouse,
        today()->toDateString(),
        'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '45.5000']],
        $actor,
    );
    $invoice = app(SalesInvoiceService::class)->post($draft, $actor, true);
    // The admin invoice form does not pass order_id yet, so link it without model events.
    SalesInvoice::query()->whereKey($invoice->id)->update(['order_id' => $order->id]);

    $payment = app(StorefrontPaymentService::class)->verify($attempt, $actor);

    expect($payment->payable->is($invoice))->toBeTrue()
        ->and($invoice->fresh()->paid_total)->toBe('45.5000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000')
        ->and($payment->settlementPayment->allocations()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1)
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::Paid);
});

test('verification is blocked with no financial writes when the accounting settings are missing', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    [$order, $attempt] = shamCashPendingOrder();
    $service = app(StorefrontPaymentService::class);

    expect(fn () => $service->verify($attempt, $actor))
        ->toThrow(DomainException::class, 'مفقود');

    // Treasury configured, Customer Advances account still missing.
    app(StorefrontSettings::class)->update([
        'storefront.sham_cash_destination' => 'SYNTHETIC-ACCOUNT-1',
        'storefront.sham_cash_treasury_account_id_usd' => (string) $context['usd_cash']->id,
    ], app(AuditService::class), $actor);

    expect(fn () => $service->verify($attempt, $actor))
        ->toThrow(DomainException::class, 'Customer Advances');

    expect(shamCashNothingWritten())->toBeTrue()
        ->and($attempt->refresh()->status)->toBe(PaymentAttemptStatus::PendingVerification)
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::PendingVerification);
});

test('verification is blocked when the Customer Advances setting does not match the control account mapping', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    shamCashConfigure($context, $actor);
    app(StorefrontSettings::class)->update([
        'storefront.customer_advances_account_id' => (string) $context['capital']->id,
    ], app(AuditService::class), $actor);
    [$order, $attempt] = shamCashPendingOrder();

    expect(fn () => app(StorefrontPaymentService::class)->verify($attempt, $actor))
        ->toThrow(DomainException::class, 'غير صالح');

    expect(shamCashNothingWritten())->toBeTrue()
        ->and($attempt->refresh()->status)->toBe(PaymentAttemptStatus::PendingVerification)
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::PendingVerification);
});

test('a user without payment permissions cannot verify and nothing is written', function () {
    $admin = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($admin);
    shamCashConfigure($context, $admin);
    [$order, $attempt] = shamCashPendingOrder();
    $clerk = User::factory()->create();

    expect(fn () => app(StorefrontPaymentService::class)->verify($attempt, $clerk))
        ->toThrow(DomainException::class, 'لا تملك صلاحية');

    expect(shamCashNothingWritten())->toBeTrue()
        ->and($attempt->refresh()->status)->toBe(PaymentAttemptStatus::PendingVerification)
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::PendingVerification);
});

test('an authorized admin can verify a storefront payment from order details', function () {
    Permission::findOrCreate('orders.view');
    Permission::findOrCreate('orders.update');
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $actor->givePermissionTo(['orders.view', 'orders.update']);
    shamCashConfigure($context, $actor);
    [$order, $attempt] = shamCashPendingOrder('20.0000');

    $this->actingAs($actor);
    Livewire::test(Show::class, ['order' => $order])
        ->call('verifyPayment', $attempt->id)
        ->assertHasNoErrors();

    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(Payment::query()->count())->toBe(1)
        ->and(SettlementPayment::query()->count())->toBe(1);
});

test('the order page shows a clear error instead of crashing when the settings are missing', function () {
    Permission::findOrCreate('orders.view');
    Permission::findOrCreate('orders.update');
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    $actor->givePermissionTo(['orders.view', 'orders.update']);
    [$order, $attempt] = shamCashPendingOrder('20.0000');

    $this->actingAs($actor);
    Livewire::test(Show::class, ['order' => $order])
        ->call('verifyPayment', $attempt->id)
        ->assertHasErrors(['payment']);

    expect(shamCashNothingWritten())->toBeTrue()
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::PendingVerification);
});

test('a closed financial period rolls the whole verification back', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    shamCashConfigure($context, $actor);
    [$order, $attempt] = shamCashPendingOrder();
    $entriesBefore = JournalEntry::query()->count();

    FinancialPeriod::query()->firstOrFail()->update(['status' => FinancialPeriodStatus::Closed]);

    expect(fn () => app(StorefrontPaymentService::class)->verify($attempt, $actor))
        ->toThrow(DomainException::class);

    expect(shamCashNothingWritten())->toBeTrue()
        ->and(JournalEntry::query()->count())->toBe($entriesBefore)
        ->and($context['usd_cash']->refresh()->balance)->toBe('0.0000')
        ->and($attempt->refresh()->status)->toBe(PaymentAttemptStatus::PendingVerification)
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::PendingVerification);
});

test('rejecting a pending reference is idempotent and does not create a payment', function () {
    $order = Order::factory()->create(['payment_status' => PaymentStatus::PendingVerification]);
    $attempt = PaymentAttempt::factory()->for($order)->create();
    $actor = User::factory()->create();
    $service = app(StorefrontPaymentService::class);

    $service->reject($attempt, $actor, 'Reference not found');
    $service->reject($attempt, $actor, 'Reference not found');

    expect($attempt->refresh()->status)->toBe(PaymentAttemptStatus::Rejected)
        ->and($attempt->rejection_reason)->toBe('Reference not found')
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and(Payment::query()->count())->toBe(0);
});

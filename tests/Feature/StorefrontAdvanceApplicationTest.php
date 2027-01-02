<?php

use App\Enums\ControlAccountPurpose;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TreasuryAccountType;
use App\Enums\TreasuryMovementType;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentAttempt;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingControlAccountService;
use App\Services\AuditService;
use App\Services\InventoryService;
use App\Services\InvoiceCreationService;
use App\Services\OrderService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontAdvanceRefundService;
use App\Services\StorefrontPaymentService;
use App\Services\StorefrontSettings;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\ValuedInventoryFixture;

/** Prepares the ShamCash settings and returns the actor used by every test. */
function advanceApplyActor(): User
{
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');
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

    return $actor;
}

/** Creates an order and verifies its ShamCash payment, which records the customer advance. */
function advanceApplyOrder(User $actor, string $amount): Order
{
    $order = Order::factory()->create([
        'payment_method' => PaymentMethod::ShamCash,
        'payment_status' => PaymentStatus::PendingVerification,
        'grand_total' => $amount,
    ]);
    $attempt = PaymentAttempt::factory()->for($order)->create(['amount' => $amount]);
    app(StorefrontPaymentService::class)->verify($attempt, $actor);

    return $order->refresh();
}

/** Creates a draft sales invoice, optionally linked to the order, ready to be posted. */
function advanceApplyDraft(User $actor, Customer $customer, string $price, ?Order $linkedOrder): SalesInvoice
{
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '10.0000', 'price' => $price]);
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'valuation_quantity' => '5.0000', 'valuation_value' => '50.0000', 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    $draft = app(InvoiceCreationService::class)->createSale(
        $customer,
        $warehouse,
        today()->toDateString(),
        'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => $price]],
        $actor,
    );

    if ($linkedOrder !== null) {
        // The admin invoice form does not pass order_id yet, so link it without model events.
        SalesInvoice::query()->whereKey($draft->id)->update(['order_id' => $linkedOrder->id]);
    }

    return $draft->refresh();
}

test('posting an invoice linked to a prepaid order settles it fully from the advance, exactly once', function () {
    $actor = advanceApplyActor();
    $order = advanceApplyOrder($actor, '45.5000');
    $draft = advanceApplyDraft($actor, $order->customer, '45.5000', $order);
    $service = app(SalesInvoiceService::class);

    $invoice = $service->post($draft, $actor, true);
    $service->post($draft, $actor, true);

    $settlement = SettlementPayment::query()->firstOrFail();
    $allocation = PaymentAllocation::query()->firstOrFail();
    $advances = app(AccountingControlAccountService::class)->account(ControlAccountPurpose::CustomerAdvances);
    $receivables = app(AccountingControlAccountService::class)->account(ControlAccountPurpose::Receivables);

    expect($invoice->fresh()->paid_total)->toBe('45.5000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000')
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('status'))->toBe('settled')
        ->and($settlement->fresh()->unapplied_amount)->toBe('0.0000')
        ->and($settlement->fresh()->status)->toBe('applied')
        ->and(PaymentAllocation::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::PaymentReceipt)->count())->toBe(1)
        ->and(bccomp((string) $allocation->journalEntry->lines()->where('account_id', $advances->id)->value('debit'), '45.5000', 4))->toBe(0)
        ->and(bccomp((string) $allocation->journalEntry->lines()->where('account_id', $receivables->id)->value('credit'), '45.5000', 4))->toBe(0);
});

test('an advance smaller than the invoice settles it partially', function () {
    $actor = advanceApplyActor();
    $order = advanceApplyOrder($actor, '20.0000');
    $draft = advanceApplyDraft($actor, $order->customer, '45.5000', $order);

    $invoice = app(SalesInvoiceService::class)->post($draft, $actor, true);

    expect($invoice->fresh()->paid_total)->toBe('20.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::PartiallyPaid)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('25.5000')
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('status'))->toBe('partially_settled')
        ->and(SettlementPayment::query()->firstOrFail()->unapplied_amount)->toBe('0.0000')
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

test('an advance larger than the invoice leaves the remainder unapplied', function () {
    $actor = advanceApplyActor();
    $order = advanceApplyOrder($actor, '60.0000');
    $draft = advanceApplyDraft($actor, $order->customer, '45.5000', $order);

    $invoice = app(SalesInvoiceService::class)->post($draft, $actor, true);
    $settlement = SettlementPayment::query()->firstOrFail();

    expect($invoice->fresh()->paid_total)->toBe('45.5000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($settlement->unapplied_amount)->toBe('14.5000')
        ->and($settlement->status)->toBe('partially_applied')
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

test('an invoice that is not linked to the order does not consume the advance', function () {
    $actor = advanceApplyActor();
    $order = advanceApplyOrder($actor, '45.5000');
    $draft = advanceApplyDraft($actor, $order->customer, '45.5000', null);

    $invoice = app(SalesInvoiceService::class)->post($draft, $actor, true);

    expect($invoice->fresh()->paid_total)->toBe('0.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and(SettlementPayment::query()->firstOrFail()->unapplied_amount)->toBe('45.5000')
        ->and(PaymentAllocation::query()->count())->toBe(0);
});

test('an invoice for a different customer is rejected without consuming the advance', function () {
    $actor = advanceApplyActor();
    $order = advanceApplyOrder($actor, '45.5000');
    $draft = advanceApplyDraft($actor, Customer::factory()->create(), '45.5000', $order);

    expect(fn () => app(SalesInvoiceService::class)->post($draft, $actor, true))
        ->toThrow(DomainException::class, 'لا يمكن ربط فاتورة بطلب لعميل');

    expect($draft->fresh()->status->value)->toBe('draft')
        ->and(SettlementPayment::query()->firstOrFail()->unapplied_amount)->toBe('45.5000')
        ->and(PaymentAllocation::query()->count())->toBe(0);
});

test('a real storefront order cannot be invoiced through the separate stock-deducting sale workflow', function () {
    $actor = advanceApplyActor();
    $order = advanceApplyOrder($actor, '45.5000');
    $draft = advanceApplyDraft($actor, $order->customer, '45.5000', $order);
    $item = $draft->items()->firstOrFail();
    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_variant_id' => $item->product_variant_id,
        'product_name' => $item->product_name,
        'sku' => $item->sku,
        'quantity' => '1.0000',
        'unit_price' => '45.5000',
        'discount_total' => '0.0000',
        'tax_total' => '0.0000',
        'line_total' => '45.5000',
    ]);

    expect(fn () => app(SalesInvoiceService::class)->post($draft, $actor, true))
        ->toThrow(DomainException::class, 'بيانات الفاتورة لا تطابق الطلب المسلّم');

    expect($draft->fresh()->status->value)->toBe('draft')
        ->and(InventoryLevel::query()->where('product_variant_id', $item->product_variant_id)->firstOrFail()->quantity)->toBe('5.0000')
        ->and(PaymentAllocation::query()->count())->toBe(0);
});

test('delivering a prepaid storefront order invoices it and allocates its ShamCash advance atomically', function () {
    $actor = advanceApplyActor();
    $order = advanceApplyOrder($actor, '20.0000');
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '6.0000', 'price' => '20.0000']);
    $variant->product->update(['track_inventory' => true]);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '3.0000',
        'valuation_quantity' => '3.0000',
        'valuation_value' => '18.0000',
        'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order->update([
        'status' => OrderStatus::Shipped,
        'channel' => 'storefront',
        'source_warehouse_id' => $warehouse->id,
        'subtotal' => '20.0000',
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '1.0000',
        'unit_price' => '20.0000',
        'line_total' => '20.0000',
    ]);

    app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    $invoice = SalesInvoice::query()->where('order_id', $order->id)->firstOrFail();

    expect($invoice->status->value)->toBe('posted')
        ->and($invoice->fresh()->paid_total)->toBe('20.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(PaymentAllocation::query()->count())->toBe(1)
        ->and(InventoryLevel::query()->where('product_variant_id', $variant->id)->firstOrFail()->quantity)->toBe('2.0000');
});

test('a cancelled Sham Cash advance is refunded only after confirmed external transfer and never twice', function () {
    $actor = advanceApplyActor();
    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');
    $order = advanceApplyOrder($actor, '20.0000');
    app(OrderService::class)->transition($order, OrderStatus::Cancelled, $actor);
    $service = app(StorefrontAdvanceRefundService::class);

    expect(fn () => $service->confirmExternalRefund($order, $actor, 'SHAM-REF-1', false))
        ->toThrow(DomainException::class);

    $refund = $service->confirmExternalRefund($order, $actor, 'SHAM-REF-1', true);
    $retry = $service->confirmExternalRefund($order, $actor, 'SHAM-REF-1', true);

    expect($retry->is($refund))->toBeTrue()
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Refunded)
        ->and($refund->direction)->toBe('outgoing')
        ->and(Payment::query()->where('direction', 'outgoing')->count())->toBe(1)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::Withdrawal)->count())->toBe(1)
        ->and(SettlementPayment::query()->firstOrFail()->treasuryAccount->balance)->toBe('0.0000');
});

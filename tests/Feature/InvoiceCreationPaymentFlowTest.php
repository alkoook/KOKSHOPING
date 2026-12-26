<?php

use App\Enums\AccountType;
use App\Enums\DocumentStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\TreasuryAccountType;
use App\Livewire\Admin\PurchaseInvoices\Form as PurchaseForm;
use App\Livewire\Admin\SalesInvoices\Form as SaleForm;
use App\Models\Account;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\TreasuryService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\ValuedInventoryFixture;

test('direct sale form posts and collects one real receipt atomically', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000', 'cost' => '4.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '3.0000', 'valuation_quantity' => '3.0000',
        'valuation_value' => '12.0000', 'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);

    Livewire::actingAs($actor)->test(SaleForm::class)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '20.0000']])
        ->set('completionAction', 'post_pay')
        ->set('controlTransferredConfirmed', true)
        ->set('paymentAmount', '20.0000')
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->call('save')
        ->assertHasNoErrors();

    $invoice = SalesInvoice::query()->sole();
    expect($invoice->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->customer?->code)->toBe('KOKILO-SYSTEM-WALKIN')
        ->and($invoice->paid_total)->toBe('20.0000')
        ->and($invoice->items()->firstOrFail()->line_cost)->toBe('4.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('20.0000')
        ->and($level->fresh()->quantity)->toBe('2.0000')
        ->and(Payment::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('type', 'sale')->count())->toBe(1);
});

test('direct sale form records an actual electronic receipt in a matching wallet', function (): void {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    $ledger = Account::query()->create([
        'code' => 'P-1120', 'name' => 'Test USD wallet', 'type' => AccountType::Asset,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'allows_posting' => false, 'is_control_account' => true,
    ]);
    $wallet = app(TreasuryService::class)->createAccount('Test Sham Cash USD', TreasuryAccountType::Wallet, FundOwnership::Platform, 'USD', $ledger, $actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000', 'cost' => '4.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '1.0000', 'valuation_quantity' => '1.0000',
        'valuation_value' => '4.0000', 'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);

    Livewire::actingAs($actor)->test(SaleForm::class)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '20.0000']])
        ->set('completionAction', 'post_pay')
        ->set('controlTransferredConfirmed', true)
        ->set('paymentAmount', '20.0000')
        ->set('treasuryAccountId', (string) $wallet->id)
        ->set('paymentMethod', 'sham_cash')
        ->set('paymentReference', 'TEST-TRANSFER-1')
        ->call('save')
        ->assertHasNoErrors();

    expect(SalesInvoice::query()->sole()->paid_total)->toBe('20.0000')
        ->and($wallet->fresh()->balance)->toBe('20.0000')
        ->and(Payment::query()->sole()->reference)->toBe('TEST-TRANSFER-1')
        ->and($level->fresh()->quantity)->toBe('0.0000');
});

test('direct sale form refuses deferred posting without a customer or receipt', function (): void {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000']);

    Livewire::actingAs($actor)->test(SaleForm::class)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '20.0000']])
        ->set('completionAction', 'post')
        ->set('controlTransferredConfirmed', true)
        ->call('save')
        ->assertHasErrors(['customerId']);

    expect(SalesInvoice::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0);
});

test('named customer sale can post unpaid without inventing a cash receipt', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000', 'cost' => '4.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '2.0000', 'valuation_quantity' => '2.0000',
        'valuation_value' => '8.0000', 'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);

    Livewire::actingAs($actor)->test(SaleForm::class)
        ->set('customerId', $customer->id)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '20.0000']])
        ->set('completionAction', 'post')
        ->set('controlTransferredConfirmed', true)
        ->call('save')
        ->assertHasNoErrors();

    $invoice = SalesInvoice::query()->sole();
    expect($invoice->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->customer_id)->toBe($customer->id)
        ->and($invoice->paid_total)->toBe('0.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('0.0000')
        ->and(Payment::query()->count())->toBe(0)
        ->and($level->fresh()->quantity)->toBe('1.0000');
});

test('named customer sale can post with a partial receipt and an attributable receivable', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000', 'cost' => '4.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '1.0000', 'valuation_quantity' => '1.0000',
        'valuation_value' => '4.0000', 'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);

    Livewire::actingAs($actor)->test(SaleForm::class)
        ->set('customerId', $customer->id)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '20.0000']])
        ->set('completionAction', 'post_pay')
        ->set('controlTransferredConfirmed', true)
        ->set('paymentAmount', '7.0000')
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->call('save')
        ->assertHasNoErrors();

    $invoice = SalesInvoice::query()->sole();
    expect($invoice->customer_id)->toBe($customer->id)
        ->and($invoice->paid_total)->toBe('7.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('7.0000')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('13.0000');
});

test('purchase form posts a partial supplier payment only after actual treasury funding', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '30.0000']);
    app(TreasuryService::class)->deposit($context['usd_cash'], '50.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid());

    Livewire::actingAs($actor)->test(PurchaseForm::class)
        ->set('supplierId', $supplier->id)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '2.0000', 'unit_cost' => '30.0000']])
        ->set('completionAction', 'post_pay')
        ->set('goodsReceivedAndControlTransferred', true)
        ->set('paymentAmount', '20.0000')
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->call('save')
        ->assertHasNoErrors();

    $invoice = PurchaseInvoice::query()->sole();
    expect($invoice->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->paid_total)->toBe('20.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('30.0000')
        ->and(InventoryLevel::query()->where('product_variant_id', $variant->id)->value('quantity'))->toBe('2.0000')
        ->and(Payment::query()->count())->toBe(1);
    foreach (JournalEntry::query()->get() as $entry) {
        expect(bccomp((string) $entry->lines()->sum('debit'), (string) $entry->lines()->sum('credit'), 4))->toBe(0);
    }
});

test('purchase form can settle the full amount from documented available funds', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '30.0000']);
    app(TreasuryService::class)->deposit($context['usd_cash'], '40.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid());

    Livewire::actingAs($actor)->test(PurchaseForm::class)
        ->set('supplierId', $supplier->id)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_cost' => '30.0000']])
        ->set('completionAction', 'post_pay')
        ->set('goodsReceivedAndControlTransferred', true)
        ->set('paymentAmount', '30.0000')
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->call('save')
        ->assertHasNoErrors();

    $invoice = PurchaseInvoice::query()->sole();
    expect($invoice->paid_total)->toBe('30.0000')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('10.0000');
});

test('purchase form can post on supplier credit without a treasury payment', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '30.0000']);

    Livewire::actingAs($actor)->test(PurchaseForm::class)
        ->set('supplierId', $supplier->id)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_cost' => '30.0000']])
        ->set('completionAction', 'post')
        ->set('goodsReceivedAndControlTransferred', true)
        ->call('save')
        ->assertHasNoErrors();

    $invoice = PurchaseInvoice::query()->sole();
    expect($invoice->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->paid_total)->toBe('0.0000')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('30.0000')
        ->and(Payment::query()->count())->toBe(0)
        ->and($context['usd_cash']->fresh()->balance)->toBe('0.0000');
});

test('purchase payment failure rolls back the new invoice and stock receipt', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '30.0000']);

    Livewire::actingAs($actor)->test(PurchaseForm::class)
        ->set('supplierId', $supplier->id)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_cost' => '30.0000']])
        ->set('completionAction', 'post_pay')
        ->set('goodsReceivedAndControlTransferred', true)
        ->set('paymentAmount', '30.0000')
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->call('save')
        ->assertHasErrors(['paymentAmount']);

    expect(PurchaseInvoice::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0)
        ->and($context['usd_cash']->fresh()->balance)->toBe('0.0000');
});

test('invoice creation refuses a payment method that does not match the selected treasury', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000']);

    Livewire::actingAs($actor)->test(SaleForm::class)
        ->set('warehouseId', $warehouse->id)
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '20.0000']])
        ->set('completionAction', 'post_pay')
        ->set('controlTransferredConfirmed', true)
        ->set('paymentAmount', '20.0000')
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->set('paymentMethod', 'sham_cash')
        ->call('save')
        ->assertHasErrors(['paymentMethod']);

    expect(SalesInvoice::query()->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0)
        ->and($context['usd_cash']->fresh()->balance)->toBe('0.0000');
});

test('operator can explicitly correct a zero-priced draft line from its independent SYP selling price', function (): void {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    $variant = ProductVariant::factory()->create(['price' => '7.0000', 'price_syp' => '1000.0000']);

    Livewire::actingAs($actor)->test(SaleForm::class)
        ->set('currency', 'SYP')
        ->set('lines', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '0.0000']])
        ->call('useCurrentPrice', 0)
        ->assertHasNoErrors()
        ->assertSet('lines.0.unit_price', '1000.0000');

    expect(SalesInvoice::query()->count())->toBe(0);
});

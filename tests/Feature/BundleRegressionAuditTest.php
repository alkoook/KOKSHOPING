<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\InventoryMovementType;
use App\Enums\NormalBalance;
use App\Enums\OrderStatus;
use App\Models\Account;
use App\Models\Bundle;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingControlAccountService;
use App\Services\BundleCatalogService;
use App\Services\InventoryLayerService;
use App\Services\InvoiceCreationService;
use App\Services\OrderService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontOrderService;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\SalesInvoiceAccountingTestContext;

function auditSettings(): void
{
    Setting::query()->firstOrCreate(['key' => 'currency.default'], ['value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->firstOrCreate(['key' => 'storefront.sham_cash_destination'], ['value' => 'TEST-ACCOUNT', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
}

function auditStockedVariant(string $price = '20.0000', string $cost = '10.0000', string $stock = '10.0000'): ProductVariant
{
    $product = Product::factory()->create(['price' => $price, 'cost' => $cost, 'published_at' => now()->subDay()]);
    $variant = ProductVariant::factory()->for($product)->create(['price' => $price, 'cost' => $cost]);
    $warehouse = Warehouse::query()->firstOrCreate(['code' => 'MAIN'], ['name' => 'المستودع الرئيسي', 'is_active' => true]);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => $stock,
        'reserved_quantity' => '0.0000',
    ]);

    return $variant;
}

function auditCustomerData(): array
{
    return ['name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12', 'payment_method' => 'sham_cash', 'payment_reference' => 'SC-TEST-1001'];
}

test('bundle revenue and discount reconcile exactly in USD and SYP', function () {
    auditSettings();
    $a = auditStockedVariant('10.0000');
    $a->update(['price_syp' => '1000.0000']);
    $a->product->update(['price_syp' => '1000.0000']);
    $b = auditStockedVariant('10.0000');
    $b->update(['price_syp' => '1000.0000']);
    $b->product->update(['price_syp' => '1000.0000']);
    $c = auditStockedVariant('10.0000');
    $c->update(['price_syp' => '1000.0000']);
    $c->product->update(['price_syp' => '1000.0000']);

    // Three equal components at 10 each (standalone 30), bundle priced at 20 forces rounding.
    $bundle = Bundle::factory()->create(['price_usd' => '20.0000', 'price_syp' => '2000.0000']);
    $bundle->items()->createMany([
        ['product_variant_id' => $a->id, 'quantity' => '1'],
        ['product_variant_id' => $b->id, 'quantity' => '1'],
        ['product_variant_id' => $c->id, 'quantity' => '1'],
    ]);

    foreach (['USD' => '20.0000', 'SYP' => '2000.0000'] as $currency => $expected) {
        $quote = app(BundleCatalogService::class)->quote($bundle, 1, $currency);
        $allocatedTotal = '0.0000';
        $discountTotal = '0.0000';
        foreach ($quote['lines'] as $line) {
            $allocatedTotal = bcadd($allocatedTotal, $line['line_total'], 4);
            $discountTotal = bcadd($discountTotal, $line['discount_total'], 4);
        }

        expect($allocatedTotal)->toBe($expected)
            ->and(bcadd($allocatedTotal, $discountTotal, 4))->toBe($quote['standalone_total'])
            ->and($discountTotal)->toBe(bcsub($quote['standalone_total'], $expected, 4));
    }
});

test('bundle and individual purchases share stock without overselling', function () {
    auditSettings();
    $variant = auditStockedVariant('20.0000', '10.0000', '5.0000');
    $bundle = Bundle::factory()->create(['price_usd' => '30.0000']);
    $bundle->items()->create(['product_variant_id' => $variant->id, 'quantity' => '2']);

    app(StorefrontOrderService::class)->place([$variant->id => 3], auditCustomerData(), (string) Str::uuid());
    app(StorefrontOrderService::class)->place([], auditCustomerData(), (string) Str::uuid(), [$bundle->id => 1]);

    expect(InventoryLevel::where('product_variant_id', $variant->id)->firstOrFail()->reserved_quantity)->toBe('5.0000');

    expect(fn () => app(StorefrontOrderService::class)->place([$variant->id => 1], auditCustomerData(), (string) Str::uuid()))
        ->toThrow(DomainException::class);
});

test('cancelling a bundle order releases its component reservations', function () {
    auditSettings();
    $variant = auditStockedVariant('20.0000', '10.0000', '5.0000');
    $bundle = Bundle::factory()->create(['price_usd' => '30.0000']);
    $bundle->items()->create(['product_variant_id' => $variant->id, 'quantity' => '2']);

    $order = app(StorefrontOrderService::class)->place([], auditCustomerData(), (string) Str::uuid(), [$bundle->id => 1]);
    expect(InventoryLevel::where('product_variant_id', $variant->id)->firstOrFail()->reserved_quantity)->toBe('2.0000');

    $actor = User::factory()->create();
    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');

    app(OrderService::class)->transition($order, OrderStatus::Cancelled, $actor, 'إلغاء اختبار');

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and(InventoryLevel::where('product_variant_id', $variant->id)->firstOrFail()->reserved_quantity)->toBe('0.0000')
        ->and(InventoryLevel::where('product_variant_id', $variant->id)->firstOrFail()->quantity)->toBe('5.0000');
});

test('partial bundle component return uses allocated price and original FIFO cost', function () {
    auditSettings();
    $actor = User::factory()->create();
    SalesInvoiceAccountingTestContext::configure($actor);
    Permission::findOrCreate('sales.refund', 'web');
    $actor->givePermissionTo('sales.refund');

    $returnsAccount = Account::query()->create(['code' => 'R-4100', 'name' => 'Sales returns', 'type' => AccountType::Revenue, 'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true, 'is_control_account' => false]);
    $refundLiability = Account::query()->create(['code' => 'R-2200', 'name' => 'Customer refunds payable', 'type' => AccountType::Liability, 'normal_balance' => NormalBalance::Credit, 'is_active' => true, 'allows_posting' => false, 'is_control_account' => true]);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::SalesReturnsAndAllowances->value, $returnsAccount->id, $actor);
    app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::CustomerRefundsPayable, $refundLiability, $actor);

    $warehouse = Warehouse::query()->firstOrCreate(['code' => 'MAIN'], ['name' => 'المستودع الرئيسي', 'is_active' => true]);
    $productA = Product::factory()->create(['price' => '20.0000', 'cost' => '8.0000', 'published_at' => now()->subDay()]);
    $variantA = ProductVariant::factory()->for($productA)->create(['price' => '20.0000', 'cost' => '8.0000']);
    $productB = Product::factory()->create(['price' => '30.0000', 'cost' => '12.0000', 'published_at' => now()->subDay()]);
    $variantB = ProductVariant::factory()->for($productB)->create(['price' => '30.0000', 'cost' => '12.0000']);

    foreach ([['variant' => $variantA, 'value' => '16.0000'], ['variant' => $variantB, 'value' => '24.0000']] as $entry) {
        $variant = $entry['variant'];
        InventoryLevel::query()->create([
            'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
            'quantity' => '2.0000', 'reserved_quantity' => '0.0000',
            'valuation_quantity' => '2.0000', 'valuation_value' => $entry['value'], 'valuation_currency_code' => 'USD',
        ]);
        $receipt = StockMovement::query()->create([
            'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
            'type' => InventoryMovementType::Purchase, 'quantity_change' => '2.0000',
            'quantity_before' => '0.0000', 'quantity_after' => '2.0000', 'occurred_at' => now()->subDay(),
        ]);
        app(InventoryLayerService::class)->receive($receipt, $entry['value'], 'USD');
    }

    $bundle = Bundle::factory()->create(['price_usd' => '40.0000']);
    $bundle->items()->createMany([
        ['product_variant_id' => $variantA->id, 'quantity' => '1'],
        ['product_variant_id' => $variantB->id, 'quantity' => '1'],
    ]);

    $order = app(StorefrontOrderService::class)->place([], auditCustomerData(), (string) Str::uuid(), [$bundle->id => 1]);
    $order->update(['status' => OrderStatus::Delivered]);
    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);

    $invoice->refresh()->load('items');
    expect($invoice->cost_total)->toBe('20.0000');

    $componentA = $invoice->items->firstWhere('product_variant_id', $variantA->id);
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$componentA->id => '1.0000'], $actor, 'مرتجع مكوّن جزئي', (string) Str::uuid(), [$componentA->id => 'sellable']);

    $returnItem = $return->items->first();
    expect($returnItem->unit_price)->toBe('16.0000')
        ->and($returnItem->line_total)->toBe('16.0000')
        ->and($returnItem->line_cost)->toBe('8.0000')
        ->and($returnItem->functional_cost)->toBe('8.0000')
        ->and(InventoryLevel::where('product_variant_id', $variantA->id)->firstOrFail()->quantity)->toBe('2.0000');
});

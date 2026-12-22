<?php

use App\Enums\DocumentStatus;
use App\Enums\OrderStatus;
use App\Livewire\Admin\Bundles\Index as BundlesIndex;
use App\Livewire\Admin\Promotions\Index as PromotionsIndex;
use App\Livewire\Storefront\Cart as StorefrontCartPage;
use App\Models\Bundle;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\BundleCatalogService;
use App\Services\InvoiceCreationService;
use App\Services\PromotionPricingService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontCart;
use App\Services\StorefrontOrderService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\SalesInvoiceAccountingTestContext;
use Tests\Support\ValuedInventoryFixture;

function bundleVariant(string $price = '20.0000', string $cost = '10.0000'): ProductVariant
{
    $product = Product::factory()->create(['price' => $price, 'cost' => $cost, 'published_at' => now()->subDay()]);
    $variant = ProductVariant::factory()->for($product)->create(['price' => $price, 'cost' => $cost]);
    $warehouse = Warehouse::query()->firstOrCreate(['code' => 'MAIN'], ['name' => 'المستودع الرئيسي', 'is_active' => true]);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '50.0000',
        'reserved_quantity' => '0.0000',
    ]);

    return $variant;
}

function bundleFixtureSettings(): void
{
    Setting::query()->firstOrCreate(['key' => 'currency.default'], ['value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->firstOrCreate(['key' => 'storefront.sham_cash_destination'], ['value' => 'TEST-ACCOUNT', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
}

test('multi-product promotions apply to every targeted product and variant', function () {
    bundleFixtureSettings();
    $first = bundleVariant('20.0000');
    $second = bundleVariant('30.0000');

    $promotion = Promotion::factory()->create([
        'scope' => 'multi',
        'product_id' => null,
        'discount_type' => 'percentage',
        'value' => '10.0000',
        'priority' => 1,
    ]);
    $promotion->products()->sync([$first->product_id, $second->product_id]);

    $service = app(PromotionPricingService::class);

    expect($service->quote($first->load('product'), 1, 'USD')['promotion_id'])->toBe($promotion->id)
        ->and($service->quote($first->load('product'), 1, 'USD')['effective_unit_price'])->toBe('18.0000')
        ->and($service->quote($second->load('product'), 1, 'USD')['effective_unit_price'])->toBe('27.0000');
});

test('multi-product promotions can also target specific variants', function () {
    bundleFixtureSettings();
    $variant = bundleVariant('40.0000');

    $promotion = Promotion::factory()->create([
        'scope' => 'multi',
        'product_id' => null,
        'discount_type' => 'fixed_price',
        'value' => '32.0000',
        'currency_code' => 'USD',
    ]);
    $promotion->variants()->sync([$variant->id]);

    $quote = app(PromotionPricingService::class)->quote($variant->load('product'), 2, 'USD');

    expect($quote['promotion_id'])->toBe($promotion->id)
        ->and($quote['effective_unit_price'])->toBe('32.0000')
        ->and($quote['discount_total'])->toBe('16.0000');
});

test('bundle quote allocates the combined price and discount across component lines', function () {
    bundleFixtureSettings();
    $a = bundleVariant('20.0000');
    $b = bundleVariant('10.0000');

    $bundle = Bundle::factory()->create(['price_usd' => '30.0000']);
    $bundle->items()->createMany([
        ['product_variant_id' => $a->id, 'quantity' => '1', 'sort_order' => 0],
        ['product_variant_id' => $b->id, 'quantity' => '2', 'sort_order' => 1],
    ]);

    $quote = app(BundleCatalogService::class)->quote($bundle, 1, 'USD');

    expect($quote['unit_price'])->toBe('30.0000')
        ->and($quote['standalone_total'])->toBe('40.0000')
        ->and($quote['discount_total'])->toBe('10.0000')
        ->and($quote['lines'])->toHaveCount(2)
        ->and($quote['lines'][0]['line_total'])->toBe('15.0000')
        ->and($quote['lines'][1]['line_total'])->toBe('15.0000')
        ->and(bcadd($quote['lines'][0]['line_total'], $quote['lines'][1]['line_total'], 4))->toBe('30.0000')
        ->and($quote['lines'][0]['original_unit_price'])->toBe('20.0000')
        ->and($quote['lines'][1]['effective_unit_price'])->toBe('7.5000');
});

test('bundle price and availability are currency aware for USD and SYP', function () {
    bundleFixtureSettings();
    $a = bundleVariant('20.0000');
    $a->update(['price_syp' => '1000.0000']);
    $a->product->update(['price_syp' => '1000.0000']);
    $b = bundleVariant('10.0000');
    $b->update(['price_syp' => '500.0000']);
    $b->product->update(['price_syp' => '500.0000']);

    $bundle = Bundle::factory()->create(['price_usd' => '30.0000', 'price_syp' => '1500.0000']);
    $bundle->items()->createMany([
        ['product_variant_id' => $a->id, 'quantity' => '1'],
        ['product_variant_id' => $b->id, 'quantity' => '1'],
    ]);

    $service = app(BundleCatalogService::class);
    $usd = $service->quote($bundle, 1, 'USD');
    $syp = $service->quote($bundle, 1, 'SYP');

    expect($usd['unit_price'])->toBe('30.0000')
        ->and($usd['standalone_total'])->toBe('30.0000')
        ->and($syp['unit_price'])->toBe('1500.0000')
        ->and($syp['standalone_total'])->toBe('1500.0000');
});

test('bundle availability is limited by the scarcest component', function () {
    bundleFixtureSettings();
    $a = bundleVariant('20.0000');
    $b = bundleVariant('10.0000');

    foreach (InventoryLevel::where('product_variant_id', $b->id)->get() as $level) {
        $level->update(['quantity' => '5.0000']);
    }

    $bundle = Bundle::factory()->create(['price_usd' => '25.0000']);
    $bundle->items()->createMany([
        ['product_variant_id' => $a->id, 'quantity' => '1'],
        ['product_variant_id' => $b->id, 'quantity' => '3'],
    ]);

    expect(app(BundleCatalogService::class)->availableQuantity($bundle->load('items.variant.product')))->toBe(1);
});

test('bundle purchase expands components reserves inventory allocates prices and increments usage', function () {
    bundleFixtureSettings();
    $a = bundleVariant('20.0000');
    $b = bundleVariant('10.0000');

    $bundle = Bundle::factory()->create(['price_usd' => '30.0000', 'usage_limit' => 5]);
    $bundle->items()->createMany([
        ['product_variant_id' => $a->id, 'quantity' => '1'],
        ['product_variant_id' => $b->id, 'quantity' => '2'],
    ]);

    $order = app(StorefrontOrderService::class)->place([], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-TEST-1001',
    ], (string) Str::uuid(), [$bundle->id => 1]);

    expect($order->subtotal)->toBe('40.0000')
        ->and($order->discount_total)->toBe('10.0000')
        ->and($order->grand_total)->toBe('30.0000')
        ->and($order->items)->toHaveCount(2)
        ->and($order->items->pluck('bundle_id')->filter()->unique()->all())->toBe([$bundle->id])
        ->and($order->items->every(fn ($item) => $item->promotion_id === null))->toBeTrue()
        ->and($bundle->fresh()->usage_count)->toBe(1);

    $reserved = InventoryLevel::whereIn('product_variant_id', [$a->id, $b->id])->sum('reserved_quantity');
    expect(bccomp((string) $reserved, '3', 4))->toBe(0);
});

test('bundle discount is deterministic and components never stack an extra promotion', function () {
    bundleFixtureSettings();
    $a = bundleVariant('20.0000');

    Promotion::factory()->for($a->product)->create(['value' => '50.0000', 'priority' => 9]);

    $bundle = Bundle::factory()->create(['price_usd' => '10.0000']);
    $bundle->items()->create(['product_variant_id' => $a->id, 'quantity' => '1']);

    $order = app(StorefrontOrderService::class)->place([], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-TEST-1001',
    ], (string) Str::uuid(), [$bundle->id => 1]);

    $item = $order->items->first();
    expect($item->promotion_id)->toBeNull()
        ->and($item->original_unit_price)->toBe('20.0000')
        ->and($item->effective_unit_price)->toBe('10.0000')
        ->and($item->line_total)->toBe('10.0000');
});

test('admin can create a multi-product promotion and a bundle', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('promotions.manage');

    $a = bundleVariant('20.0000');
    $b = bundleVariant('30.0000');

    Livewire::actingAs($user)->test(PromotionsIndex::class)
        ->call('create')
        ->set('title', 'عرض متعدد')
        ->set('scope', 'multi')
        ->set('multiProductIds', [$a->product_id, $b->product_id])
        ->set('value', '15')
        ->set('isActive', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(Promotion::query()->where('title', 'عرض متعدد')->first()->products()->count())->toBe(2);

    Livewire::actingAs($user)->test(BundlesIndex::class)
        ->call('create')
        ->set('name', 'باقة تجريبية')
        ->set('bundleCurrency', 'USD')
        ->set('bundlePrice', '40.0000')
        ->set('items', [
            ['product_variant_id' => $a->id, 'quantity' => '1'],
            ['product_variant_id' => $b->id, 'quantity' => '1'],
        ])
        ->set('isActive', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(Bundle::query()->where('name', 'باقة تجريبية')->first()->items()->count())->toBe(2);
});

test('bundle management requires the promotions permission', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('admin.bundles.index'))->assertForbidden();
    $user->givePermissionTo('promotions.manage');
    Livewire::actingAs($user)->test(BundlesIndex::class)->assertOk();
});

test('storefront cart totals include bundle discounts and grand total stays exact', function () {
    bundleFixtureSettings();
    $a = bundleVariant('20.0000');
    $b = bundleVariant('10.0000');

    $bundle = Bundle::factory()->create(['price_usd' => '30.0000']);
    $bundle->items()->createMany([
        ['product_variant_id' => $a->id, 'quantity' => '1'],
        ['product_variant_id' => $b->id, 'quantity' => '2'],
    ]);

    $cart = app(StorefrontCart::class);
    $cart->addBundle($bundle->id, 1);

    $totals = $cart->totals();
    expect($totals['subtotal'])->toBe('40.0000')
        ->and($totals['discount_total'])->toBe('10.0000')
        ->and($totals['grand_total'])->toBe('30.0000')
        ->and($cart->bundleItems())->toHaveCount(1);
});

test('bundle only and mixed carts render as purchasable lines and survive quantity changes', function () {
    bundleFixtureSettings();
    $variant = bundleVariant('20.0000');
    $bundle = Bundle::factory()->create(['name' => 'باقة الاختبار', 'price_usd' => '15.0000']);
    $bundle->items()->create(['product_variant_id' => $variant->id, 'quantity' => '1']);
    $cart = app(StorefrontCart::class);
    $cart->addBundle($bundle->id);

    Livewire::test(StorefrontCartPage::class)
        ->assertSee('باقة الاختبار')
        ->assertDontSee('سلتك فارغة')
        ->assertSee('15.00')
        ->call('updateBundle', $bundle->id, 2)
        ->assertSee('30.00');
    expect($cart->rawBundles())->toBe([$bundle->id => 2]);

    $cart->add($variant->id);
    Livewire::test(StorefrontCartPage::class)
        ->assertSee('باقة الاختبار')
        ->assertSee($variant->product->name)
        ->call('removeBundle', $bundle->id)
        ->assertDontSee('باقة الاختبار')
        ->assertDontSee('سلتك فارغة');
    expect($cart->rawBundles())->toBe([])
        ->and($cart->count())->toBe(1);
});

test('bundle components consume their own FIFO cost layers when the invoice is posted', function () {
    bundleFixtureSettings();
    $actor = User::factory()->create();
    SalesInvoiceAccountingTestContext::configure($actor);

    $warehouse = Warehouse::query()->firstOrCreate(['code' => 'MAIN'], ['name' => 'المستودع الرئيسي', 'is_active' => true]);
    $product = Product::factory()->create(['price' => '20.0000', 'cost' => '8.0000', 'published_at' => now()->subDay()]);
    $variant = ProductVariant::factory()->for($product)->create(['price' => '20.0000', 'cost' => '8.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '10.0000',
        'reserved_quantity' => '0.0000',
        'valuation_quantity' => '10.0000',
        'valuation_value' => '80.0000',
        'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);

    $bundle = Bundle::factory()->create(['price_usd' => '15.0000']);
    $bundle->items()->create(['product_variant_id' => $variant->id, 'quantity' => '1']);

    $order = app(StorefrontOrderService::class)->place([], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-TEST-1001',
    ], (string) Str::uuid(), [$bundle->id => 1]);

    $order->update(['status' => OrderStatus::Delivered]);
    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->fresh()->cost_total)->toBe('8.0000')
        ->and($invoice->fresh()->items->first()->unit_cost_snapshot)->toBe('8.0000')
        ->and($invoice->fresh()->items->first()->bundle_id)->toBe($bundle->id);
});

test('bundle usage limit is enforced without overselling beyond the limit', function () {
    bundleFixtureSettings();
    $variant = bundleVariant('20.0000');

    $bundle = Bundle::factory()->create(['price_usd' => '18.0000', 'usage_limit' => 1]);
    $bundle->items()->create(['product_variant_id' => $variant->id, 'quantity' => '1']);

    app(StorefrontOrderService::class)->place([], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-TEST-1001',
    ], (string) Str::uuid(), [$bundle->id => 1]);

    expect($bundle->fresh()->usage_count)->toBe(1);
    expect(fn () => app(StorefrontOrderService::class)->place([], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-TEST-1002',
    ], (string) Str::uuid(), [$bundle->id => 1]))->toThrow(DomainException::class);
});

<?php

use App\Enums\ExchangeRateType;
use App\Enums\OrderStatus;
use App\Enums\SypDenomination;
use App\Jobs\SendTelegramMessage;
use App\Livewire\Admin\Orders\Create;
use App\Livewire\Admin\Promotions\Index as PromotionsIndex;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\DeliveryCompany;
use App\Models\DeliveryCompanyCollection;
use App\Models\InventoryCostLayer;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Setting;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExchangeRateService;
use App\Services\InvoiceCreationService;
use App\Services\OrderService;
use App\Services\OrderShippingManifestService;
use App\Services\PromotionPricingService;
use App\Services\PurchaseInvoiceService;
use App\Services\StorefrontCart;
use App\Services\StorefrontOrderService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\PaymentIntegrationTestContext;

function mixedVariants(): array
{
    $warehouse = Warehouse::factory()->create(['code' => 'MAIN']);
    Currency::query()->firstOrCreate(['code' => 'SYP'], ['name' => 'ليرة سورية', 'decimal_places' => 2, 'is_active' => true]);
    Setting::query()->create(['key' => 'currency.default', 'value' => 'SYP', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->create(['key' => 'storefront.sham_cash_destination', 'value' => 'DEMO', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
    $variants = [];
    foreach (['Blue', 'Green', 'Purple', 'After'] as $name) {
        $product = Product::factory()->create(['name' => $name, 'price' => '7.0000', 'price_syp' => '1000.0000', 'published_at' => now()->subDay()]);
        $variant = ProductVariant::factory()->for($product)->create(['sku' => $name, 'price' => '7.0000', 'price_syp' => '1000.0000']);
        InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '40.0000', 'reserved_quantity' => '0.0000']);
        $variants[$name] = $variant;
    }

    return $variants;
}

function mixedPromotion(array $variants, string $strategy = 'exact'): Promotion
{
    $promotion = Promotion::factory()->create([
        'scope' => 'multi', 'product_id' => null, 'discount_type' => 'mixed_quantity_total',
        'value' => '0.0000', 'currency_code' => 'SYP', 'quantity_tiers' => ['2' => '1800', '3' => '2500'],
        'overflow_strategy' => $strategy,
    ]);
    $promotion->products()->sync(collect($variants)->map(fn (ProductVariant $variant): int => $variant->product_id)->all());

    return $promotion;
}

test('mixed tiers aggregate distinct lines and allocate the exact discount', function () {
    $variants = mixedVariants();
    $promotion = mixedPromotion($variants);
    $pricing = app(PromotionPricingService::class);
    $lines = collect(['Blue', 'Green', 'After'])->map(fn (string $name): array => ['variant' => $variants[$name]->load('product'), 'quantity' => 1]);
    $quotes = $pricing->quoteLines($lines, 'SYP');

    expect(collect($quotes)->reduce(fn (string $sum, array $quote): string => bcadd($sum, $quote['line_total'], 4), '0.0000'))->toBe('2500.0000')
        ->and(collect($quotes)->reduce(fn (string $sum, array $quote): string => bcadd($sum, $quote['discount_total'], 4), '0.0000'))->toBe('500.0000')
        ->and(collect($quotes)->pluck('promotion_id')->unique()->all())->toBe([$promotion->id]);
});

test('admin must explicitly configure overflow behavior before activating mixed promotion', function () {
    $variants = mixedVariants();
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('promotions.manage');
    $form = Livewire::actingAs($user)->test(PromotionsIndex::class)
        ->call('create')->set('title', 'عرض الكميات المختلطة')->set('scope', 'multi')
        ->set('multiProductIds', [$variants['Blue']->product_id, $variants['Green']->product_id])
        ->set('discountType', 'mixed_quantity_total')->set('currencyCode', 'SYP')
        ->set('tierLines', "2 = 1800\n3 = 2500")->set('isActive', true);
    $form->call('save')->assertHasErrors(['overflowStrategy']);
    $form->set('overflowStrategy', 'exact')->call('save')->assertHasNoErrors();
    $promotion = Promotion::query()->where('title', 'عرض الكميات المختلطة')->sole();
    expect($promotion->quantity_tiers)->toBe(['2' => '1800', '3' => '2500'])
        ->and($promotion->overflow_strategy)->toBe('exact')
        ->and($promotion->is_active)->toBeTrue();
});

test('single and ineligible units do not qualify and repeat policy prices larger groups', function () {
    $variants = mixedVariants();
    mixedPromotion(array_intersect_key($variants, array_flip(['Blue', 'Green', 'Purple'])), 'repeat');
    $pricing = app(PromotionPricingService::class);
    $single = $pricing->quoteLines(collect([['variant' => $variants['Blue']->load('product'), 'quantity' => 1]]), 'SYP');
    $mixed = $pricing->quoteLines(collect([
        ['variant' => $variants['Blue'], 'quantity' => 2],
        ['variant' => $variants['Green']->load('product'), 'quantity' => 1],
        ['variant' => $variants['Purple']->load('product'), 'quantity' => 2],
        ['variant' => $variants['After']->load('product'), 'quantity' => 1],
    ]), 'SYP');

    expect($single[$variants['Blue']->id]['line_total'])->toBe('1000.0000')
        ->and(collect($mixed)->reduce(fn (string $sum, array $quote): string => bcadd($sum, $quote['line_total'], 4), '0.0000'))->toBe('5300.0000')
        ->and($mixed[$variants['After']->id]['line_total'])->toBe('1000.0000');
});

test('repeat groups use actual individual prices rather than a rounded average', function () {
    $variants = mixedVariants();
    $variants['Blue']->update(['price_syp' => '1500.0000']);
    mixedPromotion($variants, 'repeat');
    $quotes = app(PromotionPricingService::class)->quoteLines(collect([
        ['variant' => $variants['Blue']->load('product'), 'quantity' => 1],
        ['variant' => $variants['Green']->load('product'), 'quantity' => 1],
        ['variant' => $variants['Purple']->load('product'), 'quantity' => 1],
        ['variant' => $variants['After']->load('product'), 'quantity' => 1],
    ]), 'SYP');
    expect(collect($quotes)->reduce(fn (string $sum, array $quote): string => bcadd($sum, $quote['line_total'], 4), '0.0000'))->toBe('3500.0000');
});

test('mixed offers obey currency dates and the explicit overflow policy', function () {
    $variants = mixedVariants();
    $promotion = mixedPromotion($variants, 'exact');
    $pricing = app(PromotionPricingService::class);
    $two = collect([['variant' => $variants['Blue']->load('product'), 'quantity' => 1], ['variant' => $variants['Green']->load('product'), 'quantity' => 1]]);
    $four = collect([['variant' => $variants['Blue'], 'quantity' => 4]]);

    expect($pricing->quoteLines($two, 'USD')[$variants['Blue']->id]['promotion_id'])->toBeNull()
        ->and($pricing->quoteLines($four, 'SYP')[$variants['Blue']->id]['line_total'])->toBe('4000.0000');
    $promotion->update(['is_active' => false]);
    expect($pricing->quoteLines($two, 'SYP')[$variants['Blue']->id]['promotion_id'])->toBeNull();
    $promotion->update(['is_active' => true, 'ends_at' => now()->subDay()]);
    expect($pricing->quoteLines($two, 'SYP')[$variants['Blue']->id]['promotion_id'])->toBeNull();
});

test('default base SKU is not selectable when explicit variants exist', function () {
    $variants = mixedVariants();
    $base = $variants['Blue'];
    $explicit = ProductVariant::factory()->for($base->product)->create(['option_signature' => 'color-blue', 'sku' => 'BLUE-EXPLICIT', 'price_syp' => '1000.0000']);
    expect(ProductVariant::query()->sellable()->whereKey($base->id)->exists())->toBeFalse()
        ->and(ProductVariant::query()->sellable()->whereKey($explicit->id)->exists())->toBeTrue()
        ->and($base->product->fresh()->storefrontVariants()->pluck('id')->all())->toBe([$explicit->id]);
});

test('manual order route requires an order-management permission', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('admin.orders.create'))->assertForbidden();
    $user->givePermissionTo('orders.update');
    Livewire::actingAs($user)->test(Create::class)->assertOk();
});

test('operator submits a manual order through the Arabic form without a storefront account', function () {
    $variants = mixedVariants();
    mixedPromotion($variants);
    $method = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'SYP', 'is_active' => true]);
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('orders.update');

    Livewire::actingAs($user)->test(Create::class)
        ->set('name', 'أحمد')->set('phone', '0944123456')
        ->set('address', 'دمشق شارع النصر بناء 12')
        ->set('source', 'instagram')->set('paymentMethod', 'sham_cash')->set('paymentReference', 'SC-1234')
        ->set('shippingMethodId', $method->id)->set('shippingAreaId', $area->id)
        ->set('cart', [$variants['Blue']->id => 1, $variants['Green']->id => 1, $variants['After']->id => 1])
        ->call('submit')->assertHasNoErrors();

    expect(Order::query()->sole()->customer_name)->toBe('أحمد')
        ->and(Order::query()->sole()->grand_total)->toBe('2500.0000')
        ->and(Order::query()->sole()->order_source)->toBe('instagram')
        ->and(Order::query()->sole()->items()->count())->toBe(3)
        ->and(Customer::query()->count())->toBe(1);
});

test('selecting an existing customer reuses the normalized phone record', function () {
    $variants = mixedVariants();
    $customer = Customer::factory()->create(['name' => 'أحمد محمد علي', 'phone' => '+963944123456', 'phone_normalized' => '+963944123456']);
    $method = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'SYP', 'is_active' => true]);
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('orders.update');

    Livewire::actingAs($user)->test(Create::class)->call('selectCustomer', $customer->id)
        ->assertSet('name', 'أحمد محمد علي')->assertSet('phone', '+963944123456')
        ->set('address', 'دمشق شارع النصر بناء 12')
        ->set('shippingMethodId', $method->id)->set('shippingAreaId', $area->id)
        ->set('paymentMethod', 'sham_cash')->set('paymentReference', 'SC-1234')
        ->set('cart', [$variants['Blue']->id => 1])->call('submit')->assertHasNoErrors();

    expect(Customer::query()->count())->toBe(1)
        ->and(Order::query()->sole()->customer_id)->toBe($customer->id);
});

test('Instagram COD order stays unpaid and only reserves the chosen variants', function () {
    $variants = mixedVariants();
    mixedPromotion($variants);
    $company = DeliveryCompany::query()->create(['name' => 'شركة تجريبية', 'is_active' => true]);
    $method = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'delivery_company_id' => $company->id, 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'SYP', 'is_active' => true]);
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('orders.update');
    $this->actingAs($user);

    $order = app(StorefrontOrderService::class)->place([
        $variants['Blue']->id => 1, $variants['Green']->id => 1, $variants['After']->id => 1,
    ], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id,
        'payment_method' => 'cash_on_delivery', 'order_source' => 'instagram',
    ], (string) Str::uuid());

    expect($order->grand_total)->toBe('2500.0000')
        ->and($order->payment_status->value)->toBe('unpaid')
        ->and($order->salesInvoice)->toBeNull()
        ->and($order->items()->count())->toBe(3);
    foreach (['Blue', 'Green', 'After'] as $name) {
        expect(InventoryLevel::query()->where('product_variant_id', $variants[$name]->id)->value('reserved_quantity'))->toBe('1.0000');
    }
});

test('cancelling an unconfirmed manual order releases stock without creating an invoice', function () {
    $variants = mixedVariants();
    $this->seed(RolePermissionSeeder::class);
    $actor = User::factory()->create();
    $actor->givePermissionTo('orders.update');
    $this->actingAs($actor);
    $order = app(StorefrontOrderService::class)->place([$variants['Blue']->id => 1], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1234', 'order_source' => 'instagram',
    ], (string) Str::uuid());
    app(OrderService::class)->transition($order, OrderStatus::Cancelled, $actor);

    expect(InventoryLevel::query()->where('product_variant_id', $variants['Blue']->id)->value('reserved_quantity'))->toBe('0.0000')
        ->and($order->fresh()->salesInvoice)->toBeNull()
        ->and($order->fresh()->payment_status->value)->not->toBe('paid');
});

test('manual order queues one Telegram message after commit with source and COD amount', function () {
    $variants = mixedVariants();
    mixedPromotion($variants);
    $company = DeliveryCompany::query()->create(['name' => 'شركة تجريبية', 'is_active' => true]);
    $method = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'delivery_company_id' => $company->id, 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'SYP', 'is_active' => true]);
    foreach (['telegram.enabled' => '1', 'telegram.event.new_orders' => '1'] as $key => $value) {
        Setting::query()->create(['key' => $key, 'value' => $value, 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
    }
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('orders.update');
    $this->actingAs($user);
    Queue::fake();
    Cache::forget('telegram.queued:'.hash('sha256', 'order.created:1'));
    $key = (string) Str::uuid();
    $data = [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id,
        'payment_method' => 'cash_on_delivery', 'order_source' => 'instagram',
    ];
    $service = app(StorefrontOrderService::class);
    $order = $service->place([$variants['Blue']->id => 1, $variants['Green']->id => 1], $data, $key);
    $service->place([$variants['Blue']->id => 1, $variants['Green']->id => 1], $data, $key);

    Queue::assertPushed(SendTelegramMessage::class, 1);
    $message = Queue::pushed(SendTelegramMessage::class)->first()->message;
    expect($message)->toContain('إنستغرام', 'التحصيل عند التسليم: 1800 SYP')
        ->not->toContain('internal_notes');
    Cache::forget('telegram.queued:'.hash('sha256', 'order.created:'.$order->id));
});

test('idempotent manual order retains source and SYP snapshots without collecting payment', function () {
    $variants = mixedVariants();
    mixedPromotion($variants);
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('orders.update');
    $this->actingAs($user);
    $key = (string) Str::uuid();
    $cart = [$variants['Blue']->id => 1, $variants['Green']->id => 1, $variants['After']->id => 1];
    $data = [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1234',
        'order_source' => 'instagram', 'created_by' => $user->id,
    ];
    $service = app(StorefrontOrderService::class);
    $order = $service->place($cart, $data, $key);
    $same = $service->place($cart, $data, $key);

    expect($same->id)->toBe($order->id)
        ->and($order->order_source)->toBe('instagram')
        ->and($order->subtotal)->toBe('3000.0000')
        ->and($order->discount_total)->toBe('500.0000')
        ->and($order->grand_total)->toBe('2500.0000')
        ->and($order->payment_status->value)->toBe('pending_verification')
        ->and(Order::query()->count())->toBe(1)
        ->and($order->items->reduce(fn (string $sum, $item): string => bcadd($sum, (string) $item->discount_total, 4), '0.0000'))->toBe('500.0000');
});

test('storefront cart and manual order use identical mixed pricing', function () {
    $variants = mixedVariants();
    mixedPromotion($variants);
    $cart = app(StorefrontCart::class);
    $cart->add($variants['Blue']->id);
    $cart->add($variants['Green']->id);
    $cart->add($variants['After']->id);
    $quoted = $cart->totals();
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('orders.update');
    $this->actingAs($user);
    $order = app(StorefrontOrderService::class)->place($cart->raw(), [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1234', 'order_source' => 'instagram',
    ], (string) Str::uuid());

    expect($quoted['subtotal'])->toBe($order->subtotal)
        ->and($quoted['discount_total'])->toBe($order->discount_total)
        ->and($quoted['grand_total'])->toBe($order->grand_total);
});

test('order-to-invoice conversion retains the historical mixed discount allocation', function () {
    $variants = mixedVariants();
    mixedPromotion($variants);
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo(['orders.update', 'sales.create']);
    $this->actingAs($user);
    $order = app(StorefrontOrderService::class)->place([
        $variants['Blue']->id => 1, $variants['Green']->id => 1, $variants['After']->id => 1,
    ], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1234', 'order_source' => 'instagram',
    ], (string) Str::uuid());
    $order->update(['status' => OrderStatus::Delivered]);
    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $user);

    expect($invoice->grand_total)->toBe('2500.0000')
        ->and($invoice->discount_total)->toBe('500.0000')
        ->and($invoice->items->reduce(fn (string $sum, $item): string => bcadd($sum, (string) $item->line_total, 4), '0.0000'))->toBe('2500.0000');
});

test('delivered mixed COD order posts one invoice with historical FIFO COGS and no cash receipt', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    $this->seed(RolePermissionSeeder::class);
    $actor->givePermissionTo(['orders.update', 'delivery.confirm']);
    $this->actingAs($actor);
    Setting::query()->create(['key' => 'currency.default', 'value' => 'SYP', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting, today()->toDateString(), 'Isolated scenario rate', $actor);
    $warehouse = Warehouse::factory()->create(['code' => 'MAIN']);
    $variants = [];
    foreach (['Blue' => ['40', '400'], 'Green' => ['10', '400'], 'After' => ['25', '300']] as $name => [$quantity, $cost]) {
        $product = Product::factory()->create(['name' => $name, 'price' => '7.0000', 'price_syp' => '1000.0000', 'published_at' => now()->subDay()]);
        $variants[$name] = ProductVariant::factory()->for($product)->create(['sku' => 'SCENARIO-'.$name, 'price' => '7.0000', 'price_syp' => '1000.0000']);
        $purchase = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'SYP', [
            ['variant_id' => $variants[$name]->id, 'quantity' => $quantity, 'unit_cost' => $cost],
        ], $actor, sypDenomination: SypDenomination::New);
        app(PurchaseInvoiceService::class)->post($purchase, $actor, true);
    }
    mixedPromotion($variants);
    $company = DeliveryCompany::query()->create(['name' => 'شركة تجريبية', 'is_active' => true]);
    $method = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'delivery_company_id' => $company->id, 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'SYP', 'is_active' => true]);
    $order = app(StorefrontOrderService::class)->place([
        $variants['Blue']->id => 1, $variants['Green']->id => 1, $variants['After']->id => 1,
    ], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id,
        'payment_method' => 'cash_on_delivery', 'order_source' => 'instagram',
    ], (string) Str::uuid());
    expect($order->grand_total)->toBe('2500.0000')->and($order->salesInvoice)->toBeNull();

    $orders = app(OrderService::class);
    foreach ([OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered] as $status) {
        $order = $orders->transition($order, $status, $actor);
    }
    $invoice = $order->salesInvoice()->with('items')->sole();
    expect($invoice->status->value)->toBe('posted')
        ->and($invoice->grand_total)->toBe('2500.0000')
        ->and($invoice->cost_total)->toBe('1100.0000')
        ->and($invoice->profit_total)->toBe('1400.0000')
        ->and($invoice->paid_total)->toBe('2500.0000')
        ->and($order->salesInvoice()->count())->toBe(1);
    expect(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000');
    expect(DeliveryCompanyCollection::query()->where('order_id', $order->id)->sum('normalized_amount'))->toBe('2500.0000');
    expect(TreasuryAccount::query()->where('type', 'cashbox')->sum('balance'))->toBe('0.0000');
    foreach ($variants as $variant) {
        expect(InventoryLevel::query()->where('product_variant_id', $variant->id)->value('reserved_quantity'))->toBe('0.0000');
    }
    expect(InventoryLevel::query()->where('product_variant_id', $variants['Blue']->id)->value('quantity'))->toBe('39.0000')
        ->and(InventoryCostLayer::query()->where('product_variant_id', $variants['Blue']->id)->value('remaining_quantity'))->toBe('39.0000');
    $entry = JournalEntry::query()->with('lines.account')->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->sole();
    $debit = $entry->lines->reduce(fn (string $sum, $line): string => bcadd($sum, (string) $line->debit, 4), '0.0000');
    $credit = $entry->lines->reduce(fn (string $sum, $line): string => bcadd($sum, (string) $line->credit, 4), '0.0000');
    expect($debit)->toBe($credit)
        ->and($entry->lines->firstWhere('account.code', 'T-5100')?->debit)->toBe('11.0000')
        ->and($entry->lines->firstWhere('account.code', 'T-4100')?->credit)->toBe('25.0000');
});

test('unauthorized operator cannot replace automatic discounts', function () {
    $variants = mixedVariants();
    mixedPromotion($variants);
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('orders.update');
    $this->actingAs($user);

    expect(fn () => app(StorefrontOrderService::class)->place([$variants['Blue']->id => 1], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1234', 'order_source' => 'instagram',
        'manual_discount_type' => 'fixed', 'manual_discount_value' => '100', 'manual_discount_reason' => 'اتفاق مع العميل',
    ], (string) Str::uuid()))->toThrow(HttpException::class);
    expect(Order::query()->count())->toBe(0);
});

test('authorized manual discount replaces rather than stacks with promotion and source filters exports', function () {
    $variants = mixedVariants();
    mixedPromotion($variants);
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo(['orders.update', 'sales.create']);
    $this->actingAs($user);
    $order = app(StorefrontOrderService::class)->place([$variants['Blue']->id => 1, $variants['Green']->id => 1], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1234', 'order_source' => 'facebook',
        'manual_discount_type' => 'fixed', 'manual_discount_value' => '100', 'manual_discount_reason' => 'اتفاق مع العميل',
    ], (string) Str::uuid());

    expect($order->discount_total)->toBe('100.0000')
        ->and($order->grand_total)->toBe('1900.0000')
        ->and($order->items->reduce(fn (string $sum, $item): string => bcadd($sum, (string) $item->automatic_discount_total, 4), '0.0000'))->toBe('200.0000')
        ->and($order->items->reduce(fn (string $sum, $item): string => bcadd($sum, (string) $item->manual_discount_total, 4), '0.0000'))->toBe('100.0000')
        ->and(app(OrderShippingManifestService::class)->query(['order_source' => 'facebook'])->count())->toBe(1)
        ->and(app(OrderShippingManifestService::class)->query(['order_source' => 'instagram'])->count())->toBe(0)
        ->and(collect(app(OrderShippingManifestService::class)->rows(['order_source' => 'facebook']))->first()[17])->toBe('فيسبوك');
});

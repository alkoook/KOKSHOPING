<?php

use App\Livewire\Admin\Settings\Index;
use App\Livewire\Storefront\ProductShow;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StorefrontSettings;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;

function pixelOrder(array $overrides = []): Order
{
    $order = Order::factory()->create([
        'order_number' => 'ORD-PIXEL-1001',
        'tracking_token' => (string) Str::uuid(),
        'currency' => 'SYP',
        'grand_total' => '12500.0000',
        ...$overrides,
    ]);
    $order->items()->create([
        'product_variant_id' => null,
        'product_name' => 'Pixel Product',
        'sku' => 'PIXEL-SKU-1',
        'quantity' => '2.0000',
        'unit_price' => '6250.0000',
        'line_total' => '12500.0000',
    ]);

    return $order;
}

test('storefront does not render Meta Pixel when the setting is empty', function () {
    $this->get(route('storefront.home'))
        ->assertOk()
        ->assertDontSee('fbevents.js')
        ->assertDontSee("fbq('init'");
});

test('storefront renders configured Meta Pixel while admin does not', function () {
    Setting::query()->create([
        'key' => 'storefront.meta_pixel_id',
        'value' => '123456789012345',
        'type' => 'string',
        'group' => 'storefront',
        'is_public' => true,
    ]);

    $this->get(route('storefront.home'))
        ->assertOk()
        ->assertSee("fbq('init', '123456789012345')", false)
        ->assertSee('fbevents.js');

    $admin = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $user): bool => $user->is($admin));

    Livewire::actingAs($admin)->test(Index::class)
        ->assertDontSee('fbevents.js')
        ->assertDontSee('fbq(\'init\'');
});

test('Meta Pixel ID accepts only 10 to 20 digits in storefront settings', function () {
    $admin = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $user): bool => $user->is($admin));

    foreach (['123456789', '123456789012345678901', '12345abc9012'] as $invalidPixelId) {
        Livewire::actingAs($admin)->test(Index::class)
            ->set('storefront.meta_pixel_id', $invalidPixelId)
            ->call('save')
            ->assertHasErrors(['storefront.meta_pixel_id']);
    }
});

test('valid Meta Pixel ID is managed and exposed as a storefront setting', function () {
    $admin = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $user): bool => $user->is($admin));

    Livewire::actingAs($admin)->test(Index::class)
        ->assertSee('wire:model="storefront.meta_pixel_id"', false)
        ->set('storefront.meta_pixel_id', '123456789012345')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::query()->where('key', 'storefront.meta_pixel_id')->value('value'))->toBe('123456789012345')
        ->and(app(StorefrontSettings::class)->get('storefront.meta_pixel_id'))->toBe('123456789012345');
});

test('purchase tracking is rendered only once on the success page with order value currency and ids', function () {
    Setting::query()->create([
        'key' => 'storefront.meta_pixel_id',
        'value' => '123456789012345',
        'type' => 'string',
        'group' => 'storefront',
        'is_public' => true,
    ]);
    $order = pixelOrder();

    $response = $this->get(route('storefront.orders.success', $order->tracking_token))
        ->assertOk()
        ->assertSee('data-meta-pixel-purchase', false)
        ->assertSee('data-meta-order-value="12500.0000"', false)
        ->assertSee('data-meta-order-currency="SYP"', false)
        ->assertSee('data-meta-order-content-ids="[&quot;PIXEL-SKU-1&quot;]"', false);

    expect(substr_count($response->getContent(), 'data-meta-pixel-purchase'))->toBe(1);

    $this->get(route('storefront.orders.track', $order->tracking_token))
        ->assertOk()
        ->assertDontSee('data-meta-pixel-purchase', false);
});

test('product detail renders ViewContent data and add to cart dispatches its event', function () {
    Setting::query()->create([
        'key' => 'storefront.meta_pixel_id',
        'value' => '123456789012345',
        'type' => 'string',
        'group' => 'storefront',
        'is_public' => true,
    ]);
    $product = Product::factory()->create(['name' => 'Tracked Product', 'published_at' => now()->subMinute()]);
    $variant = ProductVariant::factory()->for($product)->create(['price' => '22.5000']);
    $warehouse = Warehouse::factory()->create();
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '8.0000',
        'reserved_quantity' => '0.0000',
    ]);

    $this->get(route('storefront.products.show', $product))
        ->assertOk()
        ->assertSee('data-meta-pixel-view-content', false)
        ->assertSee('data-meta-content-value="22.5000"', false)
        ->assertSee('data-meta-content-currency="USD"', false);

    Livewire::test(ProductShow::class, ['product' => $product])
        ->call('addToCart')
        ->assertDispatched('meta-pixel-add-to-cart');
});

<?php

use App\Enums\OrderStatus;
use App\Livewire\Admin\Promotions\Index as PromotionsIndex;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceCreationService;
use App\Services\InvoicePresentationService;
use App\Services\PromotionPricingService;
use App\Services\StorefrontCart;
use App\Services\StorefrontOrderService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;

function offerFixture(): ProductVariant
{
    $warehouse = Warehouse::factory()->create(['code' => 'MAIN']);
    $product = Product::factory()->create(['price' => '20.0000', 'published_at' => now()->subDay()]);
    $variant = ProductVariant::factory()->for($product)->create(['price' => '20.0000']);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '20.0000',
        'reserved_quantity' => '0.0000',
    ]);
    Setting::query()->create(['key' => 'currency.default', 'value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->create(['key' => 'storefront.sham_cash_destination', 'value' => 'TEST-ACCOUNT', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);

    return $variant;
}

test('offers select one highest-priority discount and never stack', function () {
    $variant = offerFixture();
    Promotion::factory()->for($variant->product)->create(['value' => '50.0000', 'priority' => 1]);
    $chosen = Promotion::factory()->for($variant->product)->create(['value' => '10.0000', 'priority' => 2]);
    $quote = app(PromotionPricingService::class)->quote($variant->load('product'), 2, 'USD');

    expect($quote['promotion_id'])->toBe($chosen->id)
        ->and($quote['original_unit_price'])->toBe('20.0000')
        ->and($quote['effective_unit_price'])->toBe('18.0000')
        ->and($quote['discount_total'])->toBe('4.0000')
        ->and($quote['line_total'])->toBe('36.0000');
});

test('currency quantity schedule and usage limit are enforced by the pricing service', function () {
    $variant = offerFixture();
    $promotion = Promotion::factory()->for($variant->product)->create([
        'discount_type' => 'quantity_price', 'value' => '15.0000', 'currency_code' => 'USD',
        'minimum_quantity' => 3, 'usage_limit' => 1,
    ]);
    $service = app(PromotionPricingService::class);

    expect($service->quote($variant->load('product'), 2, 'USD')['promotion_id'])->toBeNull()
        ->and($service->quote($variant, 1, 'USD')['upcoming_minimum_quantity'])->toBe(3)
        ->and($service->quote($variant, 3, 'SYP')['promotion_id'])->toBeNull()
        ->and($service->quote($variant, 3, 'USD')['line_total'])->toBe('45.0000');

    $promotion->update(['usage_count' => 1]);
    expect($service->quote($variant, 3, 'USD')['promotion_id'])->toBeNull();
    $promotion->update(['usage_count' => 0, 'starts_at' => now()->addDay()]);
    expect($service->quote($variant, 3, 'USD')['promotion_id'])->toBeNull();
});

test('checkout revalidates the offer and retains immutable order price snapshots', function () {
    $variant = offerFixture();
    $promotion = Promotion::factory()->for($variant->product)->create(['value' => '25.0000', 'usage_limit' => 1]);
    $cart = app(StorefrontCart::class);
    $cart->add($variant->id, 2);
    expect($cart->totals())->toMatchArray(['subtotal' => '40.0000', 'discount_total' => '10.0000', 'grand_total' => '30.0000']);

    $order = app(StorefrontOrderService::class)->place([$variant->id => 2], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-TEST-1001',
    ], (string) Str::uuid());

    expect($order->subtotal)->toBe('40.0000')
        ->and($order->discount_total)->toBe('10.0000')
        ->and($order->grand_total)->toBe('30.0000')
        ->and($order->items->first()->promotion_id)->toBe($promotion->id)
        ->and($order->items->first()->original_unit_price)->toBe('20.0000')
        ->and($order->items->first()->effective_unit_price)->toBe('15.0000')
        ->and($promotion->fresh()->usage_count)->toBe(1);

    $this->seed(RolePermissionSeeder::class);
    $salesActor = User::factory()->create();
    $salesActor->givePermissionTo('sales.create');
    $order->update(['status' => OrderStatus::Delivered]);
    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $salesActor);
    expect($invoice->discount_total)->toBe('10.0000')
        ->and($invoice->grand_total)->toBe('30.0000')
        ->and($invoice->items->first()->promotion_id)->toBe($promotion->id)
        ->and($invoice->items->first()->original_unit_price)->toBe('20.0000')
        ->and($invoice->items->first()->effective_unit_price)->toBe('15.0000');
    $invoice->load('payments');
    $print = view('livewire.admin.invoices.print', [
        'invoice' => $invoice,
        'documentType' => 'sales',
        'documentPresentation' => app(InvoicePresentationService::class)->dataForSales($invoice),
    ])->render();
    expect($print)->toContain('عرض مطبق')
        ->and(preg_match('/خصم السطر[^<]*<bdi[^>]*>10(?:\\.00)?\\s+USD<\/bdi>/u', $print))->toBe(1);

    $promotion->update(['is_active' => false]);
    expect($order->fresh()->items->first()->effective_unit_price)->toBe('15.0000')
        ->and($cart->totals()['grand_total'])->toBe('40.0000');
});

test('promotion management requires its explicit permission', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $this->actingAs($user)->get(route('admin.promotions.index'))->assertForbidden();
    $user->givePermissionTo('promotions.manage');
    Livewire::actingAs($user)->test(PromotionsIndex::class)->assertOk();
});

test('authorized admin can save a percentage offer and storefront discovery shows it', function () {
    $variant = offerFixture();
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->givePermissionTo('promotions.manage');

    Livewire::actingAs($user)->test(PromotionsIndex::class)
        ->call('create')
        ->set('title', 'عرض الشتاء')
        ->set('productId', $variant->product_id)
        ->set('value', '20')
        ->set('isActive', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(Promotion::query()->where('title', 'عرض الشتاء')->first()?->is_active)->toBeTrue();
    $this->get(route('storefront.offers'))->assertOk()->assertSee($variant->product->name);
    $this->get(route('storefront.home'))->assertOk()->assertSee($variant->product->name);
});

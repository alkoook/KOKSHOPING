<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Storefront\OrderTracking;
use App\Models\Order;
use Illuminate\Support\Str;
use Livewire\Livewire;

function trackableOrder(): Order
{
    $order = Order::factory()->create([
        'order_number' => 'ORD-TRACK-1001',
        'tracking_token' => (string) Str::uuid(),
        'customer_name' => 'Tracking Customer',
        'customer_phone' => '+963944123456',
        'shipping_region' => 'Damascus',
        'shipping_city' => 'Damascus',
        'shipping_area' => 'Mazzeh',
        'shipping_address' => 'Safe customer address',
        'notes' => 'INTERNAL CUSTOMER NOTE MUST STAY HIDDEN',
        'status' => OrderStatus::Pending,
        'payment_status' => PaymentStatus::PendingVerification,
        'grand_total' => '30.0000',
    ]);
    $order->items()->create([
        'product_name' => 'Tracked Product',
        'sku' => 'TRACK-SKU',
        'quantity' => '1.0000',
        'unit_price' => '30.0000',
        'line_total' => '30.0000',
        'attributes_snapshot' => [['attribute' => 'Color', 'value' => 'Black']],
    ]);
    $order->statusHistory()->create(['to_status' => OrderStatus::Pending, 'notes' => 'INTERNAL STATUS NOTE MUST STAY HIDDEN']);

    return $order;
}

test('a valid unguessable tracking token shows only customer-safe order data', function () {
    $order = trackableOrder();

    $this->get(route('storefront.orders.track', $order->tracking_token))
        ->assertOk()
        ->assertSee('ORD-TRACK-1001')
        ->assertSee('Tracked Product')
        ->assertSee('Safe customer address')
        ->assertDontSee('INTERNAL CUSTOMER NOTE MUST STAY HIDDEN')
        ->assertDontSee('INTERNAL STATUS NOTE MUST STAY HIDDEN')
        ->assertDontSee('TRACK-SKU');
});

test('random tracking tokens and raw order ids are rejected', function () {
    $order = trackableOrder();

    $this->get(route('storefront.orders.track', (string) Str::uuid()))->assertNotFound();
    $this->get(route('storefront.orders.track', (string) $order->id))->assertNotFound();
});

test('order number lookup requires the matching normalized phone', function () {
    $order = trackableOrder();

    Livewire::test(OrderTracking::class)
        ->set('orderNumber', $order->order_number)
        ->set('phone', '٠٩٤٤ ١٢٣ ٤٥٦')
        ->call('track')
        ->assertRedirect(route('storefront.orders.track', $order->tracking_token));

    Livewire::test(OrderTracking::class)
        ->set('orderNumber', $order->order_number)
        ->set('phone', '+963955000000')
        ->call('track')
        ->assertHasErrors('tracking')
        ->assertSet('order', null);
});
test('tracking supports original and legacy stored phone formats', function (string $storedPhone) {
    $order = trackableOrder();

    $order->update(['customer_phone' => $storedPhone]);

    foreach ([
        '0944123456',
        '944123456',
        '+963944123456',
        '00963944123456',
        '٠٩٤٤ ١٢٣ ٤٥٦',
    ] as $phone) {
        Livewire::test(OrderTracking::class)
            ->set('orderNumber', $order->order_number)
            ->set('phone', $phone)
            ->call('track')
            ->assertRedirect(route('storefront.orders.track', $order->tracking_token));
    }

    Livewire::test(OrderTracking::class)
        ->set('orderNumber', $order->order_number)
        ->set('phone', '0955000000')
        ->call('track')
        ->assertHasErrors('tracking');
})->with([
    '0944123456',
    '944123456',
    '+963944123456',
    '+944123456',
    '٠٩٤٤ ١٢٣ ٤٥٦',
]);

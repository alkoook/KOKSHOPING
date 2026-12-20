<?php

use App\Enums\OrderStatus;
use App\Livewire\Admin\Orders\Index;
use App\Models\DeliveryCompany;
use App\Models\Order;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

test('thermal order receipts only render eligible orders for authorized administrators without changing orders', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $confirmed = Order::factory()->create(['status' => OrderStatus::Confirmed, 'customer_name' => 'أحمد محمد علي', 'shipping_address' => 'شارع النصر، البناء الثاني']);
    $pending = Order::factory()->create(['status' => OrderStatus::Pending]);

    $this->actingAs($user)->get(route('admin.orders.labels', ['selected_ids' => [$confirmed->id]]))
        ->assertOk()->assertSee($confirmed->order_number)->assertSee('أحمد محمد علي')
        ->assertSee('إيصال طلب — ليس فاتورة مالية')->assertSee('معاينة PDF وطباعته');
    $this->get(route('admin.orders.labels', ['selected_ids' => [$pending->id]]))
        ->assertRedirect(route('admin.orders.index'))
        ->assertSessionHas('warning', fn (string $message): bool => str_contains($message, $pending->order_number));
    expect($confirmed->fresh()->status)->toBe(OrderStatus::Confirmed);
});

test('thermal order PDFs use 80 mm pages and one receipt per order without changing records', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $orders = Order::factory()->count(3)->create([
        'status' => OrderStatus::Confirmed,
        'customer_name' => 'أحمد محمد علي',
        'customer_phone' => '0933000000',
        'shipping_address' => 'دمشق، شارع النصر، البناء الثاني',
    ]);
    $journalCount = DB::table('journal_entries')->count();
    $paymentCount = DB::table('payments')->count();

    foreach ([1, 3] as $count) {
        $selected = $orders->take($count);
        $response = $this->actingAs($user)->get(route('admin.orders.labels', [
            'selected_ids' => $selected->modelKeys(), 'format' => 'pdf',
        ]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $contents = $response->getContent();
        expect($contents)->toStartWith('%PDF-');
        expect(preg_match_all('/\/Type\s*\/Page\b/', $contents))->toBe($count);
        expect(preg_match('/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/', $contents, $box))->toBe(1);
        expect(abs((float) $box[1] - 80 * 72 / 25.4))->toBeLessThan(0.01)
            ->and((float) $box[2])->toBeGreaterThan(40 * 72 / 25.4);
    }

    expect($orders->every(fn (Order $order) => $order->fresh()->status === OrderStatus::Confirmed))->toBeTrue();
    expect(DB::table('journal_entries')->count())->toBe($journalCount)
        ->and(DB::table('payments')->count())->toBe($paymentCount);
});

test('long thermal receipts grow instead of clipping the address', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $order = Order::factory()->create([
        'status' => OrderStatus::Confirmed,
        'customer_name' => 'أحمد محمد علي',
        'shipping_address' => str_repeat('شارع النصر، البناء الثاني، الطابق الثالث، ', 12),
    ]);

    $this->actingAs($user)->get(route('admin.orders.labels', [
        'selected_ids' => [$order->id], 'format' => 'pdf',
    ]))->assertOk();
    expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
});

test('order receipt PDF uses a fixed 80 mm roll width', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $order = Order::factory()->create([
        'status' => OrderStatus::Confirmed,
        'customer_name' => 'أحمد علي',
        'shipping_address' => 'دمشق، المزة',
    ]);

    $contents = $this->actingAs($user)->get(route('admin.orders.labels', [
        'selected_ids' => [$order->id], 'format' => 'pdf',
    ]))->assertOk()->getContent();

    expect(preg_match('/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/', $contents, $box))->toBe(1);
    expect(abs((float) $box[1] - 80 * 72 / 25.4))->toBeLessThan(0.01);
});

test('unauthorized users cannot print labels or bulk change order status', function () {
    $user = User::factory()->create(['is_active' => true]);
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    $this->actingAs($user)->get(route('admin.orders.labels', ['selected_ids' => [$order->id]]))->assertForbidden();
    $this->get(route('admin.orders.labels', ['selected_ids' => [$order->id], 'format' => 'pdf']))->assertForbidden();
    Livewire::actingAs($user)->test(Index::class)->set('selectedIds', [$order->id])->set('bulkStatus', 'confirmed')
        ->call('changeSelectedStatus')->assertForbidden();
    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

test('bulk company assignment preserves the shipping fee and refuses sent orders', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    Permission::findOrCreate('orders.update', 'web');
    $user->givePermissionTo(['orders.view', 'orders.update']);
    $company = DeliveryCompany::query()->create(['name' => 'شركة الشام', 'is_active' => true]);
    $method = ShippingMethod::query()->create(['name' => 'شركة الشام', 'delivery_company_id' => $company->id, 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'المزة', 'price' => '5.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $eligible = Order::factory()->create(['status' => OrderStatus::Pending, 'shipping_area' => 'المزة', 'shipping_total' => '3.0000']);
    $sent = Order::factory()->create(['status' => OrderStatus::Shipped, 'shipping_area' => 'المزة', 'shipping_total' => '3.0000']);

    Livewire::actingAs($user)->test(Index::class)->set('selectedIds', [$eligible->id, $sent->id])
        ->set('bulkShippingMethodId', (string) $method->id)->call('assignSelectedShippingMethod')->assertHasErrors('selectedIds');

    expect($eligible->fresh()->shipping_method_id)->toBe($method->id)
        ->and($eligible->fresh()->shipping_area_id)->toBe($area->id)
        ->and($eligible->fresh()->shipping_total)->toBe('3.0000')
        ->and($sent->fresh()->shipping_method_id)->toBeNull();
});

test('select page selects filtered rows and bulk changes only allowed statuses once', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    Permission::findOrCreate('orders.update', 'web');
    $user->givePermissionTo(['orders.view', 'orders.update']);
    $pending = Order::factory()->create(['status' => OrderStatus::Pending]);
    $confirmed = Order::factory()->create(['status' => OrderStatus::Confirmed]);

    Livewire::actingAs($user)->test(Index::class)->set('status', 'pending')->call('selectPage')
        ->assertSet('selectedIds', [$pending->id])->set('bulkStatus', 'cancelled')
        ->call('changeSelectedStatus')->assertHasNoErrors();

    expect($pending->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($confirmed->fresh()->status)->toBe(OrderStatus::Confirmed)
        ->and($pending->salesInvoice()->count())->toBe(0);
});

test('mixed eligible and under-review selection warns without printing, changing, or excluding orders', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $confirmed = Order::factory()->create(['status' => OrderStatus::Confirmed]);
    $pending = Order::factory()->create(['status' => OrderStatus::Pending]);

    Livewire::actingAs($user)->test(Index::class)
        ->set('selectedIds', [$confirmed->id, $pending->id])
        ->call('printSelectedLabels')
        ->assertDispatched('kok-toast', type: 'warning')
        ->assertNotDispatched('kok-open-print-tab')
        ->assertSet('selectedIds', [$confirmed->id, $pending->id])
        ->assertSet('printIneligible.0.id', $pending->id)
        ->assertSet('printIneligible.0.order_number', $pending->order_number)
        ->assertSet('printIneligible.0.status_label', 'قيد المراجعة');

    expect($confirmed->fresh()->status)->toBe(OrderStatus::Confirmed)
        ->and($pending->fresh()->status)->toBe(OrderStatus::Pending);
});

test('operator can deselect only the ineligible orders while keeping the eligible selection', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $confirmed = Order::factory()->create(['status' => OrderStatus::Confirmed]);
    $pending = Order::factory()->create(['status' => OrderStatus::Pending]);

    Livewire::actingAs($user)->test(Index::class)
        ->set('selectedIds', [$confirmed->id, $pending->id])
        ->call('printSelectedLabels')
        ->assertSet('printIneligible.0.id', $pending->id)
        ->call('deselectIneligible')
        ->assertSet('selectedIds', [$confirmed->id])
        ->assertSet('printIneligible', []);
});

test('all-eligible selection opens the thermal print document in a new tab', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $confirmed = Order::factory()->create(['status' => OrderStatus::Confirmed]);
    $shipped = Order::factory()->create(['status' => OrderStatus::Shipped]);

    $url = route('admin.orders.labels', ['selected_ids' => [$confirmed->id, $shipped->id]]);

    Livewire::actingAs($user)->test(Index::class)
        ->set('selectedIds', [$confirmed->id, $shipped->id])
        ->call('printSelectedLabels')
        ->assertNotDispatched('kok-toast')
        ->assertDispatched('kok-open-print-tab', url: $url)
        ->assertSet('printIneligible', []);
});

test('direct print URL with mixed statuses redirects gracefully without exposing errors or changing orders', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $confirmed = Order::factory()->create(['status' => OrderStatus::Confirmed]);
    $pending = Order::factory()->create(['status' => OrderStatus::Pending]);
    $cancelled = Order::factory()->create(['status' => OrderStatus::Cancelled]);

    $this->actingAs($user)->get(route('admin.orders.labels', [
        'selected_ids' => [$confirmed->id, $pending->id, $cancelled->id],
    ]))->assertRedirect(route('admin.orders.index'))
        ->assertSessionHas('warning', function (string $message) use ($pending, $cancelled, $confirmed): bool {
            return str_contains($message, $pending->order_number)
                && str_contains($message, $cancelled->order_number)
                && ! str_contains($message, $confirmed->order_number);
        });

    expect($confirmed->fresh()->status)->toBe(OrderStatus::Confirmed)
        ->and($pending->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($cancelled->fresh()->status)->toBe(OrderStatus::Cancelled);
});

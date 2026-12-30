<?php

use App\Enums\OrderStatus;
use App\Livewire\Admin\Orders\Index;
use App\Models\DeliveryCompany;
use App\Models\Order;
use App\Models\Setting;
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
        ->assertSee('إيصال طلب — ليس فاتورة مالية')->assertSee('window.print()');
    $this->get(route('admin.orders.labels', ['selected_ids' => [$pending->id]]))
        ->assertRedirect(route('admin.orders.index'))
        ->assertSessionHas('warning', fn (string $message): bool => str_contains($message, $pending->order_number));
    expect($confirmed->fresh()->status)->toBe(OrderStatus::Confirmed);
});

test('thermal order HTML provides one receipt per selected order without changing records', function () {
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
            'selected_ids' => $selected->modelKeys(),
        ]))->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertHeader('Cache-Control', 'no-store, private');
        $contents = $response->getContent();
        expect(substr_count($contents, 'class="thermal-sheet"'))->toBe($count)
            ->and($contents)->toContain('--thermal-paper: 80mm')
            ->toContain('window.print()')
            ->not->toContain('application/pdf');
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
        'selected_ids' => [$order->id],
    ]))->assertOk()->assertSee($order->shipping_address);
    expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
});

test('order receipt HTML uses the configured thermal roll width', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $order = Order::factory()->create([
        'status' => OrderStatus::Confirmed,
        'customer_name' => 'أحمد علي',
        'shipping_address' => 'دمشق، المزة',
    ]);

    $contents = $this->actingAs($user)->get(route('admin.orders.labels', [
        'selected_ids' => [$order->id],
    ]))->assertOk()->getContent();

    expect($contents)->toContain('--thermal-paper: 80mm')->toContain('padding: 10mm');
});

test('bulk thermal printing uses 80 mm while single receipts keep their configured width', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    Setting::query()->create(['key' => 'invoice.thermal_width', 'value' => '58', 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);
    $order = Order::factory()->create(['status' => OrderStatus::Confirmed]);

    $this->actingAs($user)->get(route('admin.orders.labels', ['selected_ids' => [$order->id]]))
        ->assertOk()->assertSee('--thermal-paper: 58mm', false);
    $this->get(route('admin.orders.labels', ['selected_ids' => [$order->id], 'paper' => '80']))
        ->assertOk()->assertSee('--thermal-paper: 80mm', false);
});

test('unauthorized users cannot print labels or bulk change order status', function () {
    $user = User::factory()->create(['is_active' => true]);
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    $this->actingAs($user)->get(route('admin.orders.labels', ['selected_ids' => [$order->id]]))->assertForbidden();
    $this->get(route('admin.orders.labels', ['selected_ids' => [$order->id]]))->assertForbidden();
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
        ->set('bulkShippingMethodId', (string) $method->id)->call('assignSelectedShippingMethod')->assertHasErrors('selectedIds')
        ->assertSet('bulkResult', 'تم تنفيذ الإجراء لـ 1 من أصل 2 طلب.')
        ->assertCount('bulkFailures', 1);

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
        ->call('changeSelectedStatus')->assertHasNoErrors()
        ->assertSet('bulkResult', 'تم تنفيذ الإجراء لـ 1 من أصل 1 طلب.')
        ->assertSet('bulkFailures', []);

    expect($pending->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($confirmed->fresh()->status)->toBe(OrderStatus::Confirmed)
        ->and($pending->salesInvoice()->count())->toBe(0);
});

test('select all filtered includes orders beyond the current page and excludes other statuses', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    Order::factory()->count(22)->create(['status' => OrderStatus::Pending]);
    Order::factory()->create(['status' => OrderStatus::Confirmed]);

    Livewire::actingAs($user)->test(Index::class)->set('status', 'pending')
        ->call('selectAllFiltered')->assertHasNoErrors()
        ->assertCount('selectedIds', 22);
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

    $url = route('admin.orders.labels', ['selected_ids' => [$confirmed->id, $shipped->id], 'paper' => '80']);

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

<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Admin\Orders\Index as OrdersIndex;
use App\Models\BackgroundTask;
use App\Models\Order;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Services\FinancialExportWriter;
use App\Services\OrderShippingManifestService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;

test('filtered shipping manifests include only matching orders across selection and zero prepaid COD', function () {
    $method = ShippingMethod::query()->create(['name' => 'شركة دمشق', 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'المزة', 'price' => '3.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $otherArea = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'البرامكة', 'price' => '3.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $matching = Order::factory()->create(['status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::Unpaid, 'payment_method' => PaymentMethod::CashOnDelivery, 'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id, 'grand_total' => '40.0000']);
    $other = Order::factory()->create(['status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::Unpaid, 'payment_method' => PaymentMethod::CashOnDelivery, 'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id, 'grand_total' => '20.0000']);
    Order::factory()->create(['status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::Unpaid, 'payment_method' => PaymentMethod::CashOnDelivery, 'shipping_method_id' => $method->id, 'shipping_area_id' => $otherArea->id, 'grand_total' => '90.0000']);
    $prepaid = Order::factory()->create(['status' => OrderStatus::Delivered, 'payment_status' => PaymentStatus::Paid, 'payment_method' => PaymentMethod::ShamCash, 'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id, 'grand_total' => '50.0000']);
    $service = app(OrderShippingManifestService::class);
    $filters = ['status' => 'pending', 'area_id' => (string) $area->id, 'shipping_method_id' => (string) $method->id, 'payment_status' => 'unpaid', 'from' => today()->toDateString(), 'to' => today()->toDateString()];

    expect($service->query($filters)->count())->toBe(2)
        ->and($service->summary($filters)['totals']['USD']['orders'])->toBe('60.0000')
        ->and($service->summary($filters)['totals']['USD']['collect'])->toBe('60.0000')
        ->and($service->summary($filters, [$matching->id])['count'])->toBe(1)
        ->and($service->summary($filters, [$matching->id])['totals']['USD']['collect'])->toBe('40.0000')
        ->and($service->amountToCollect($prepaid))->toBe('0.0000');

    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $this->actingAs($user)->get(route('admin.orders.print', ['filters' => $filters, 'selected_ids' => [$matching->id]]))
        ->assertOk()->assertSee($matching->order_number)->assertDontSee($other->order_number);
});

test('queued shipping XLSX and PDF contain all filtered orders without pagination loss', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $orders = collect(range(1, 23))->map(fn () => Order::factory()->create([
        'status' => OrderStatus::Pending, 'payment_status' => PaymentStatus::Unpaid,
        'payment_method' => PaymentMethod::CashOnDelivery, 'grand_total' => '10.0000',
    ]));
    $filters = ['status' => 'pending'];
    foreach (['xlsx', 'pdf'] as $format) {
        $task = BackgroundTask::query()->create([
            'user_id' => $user->id, 'kind' => 'orders_manifest', 'format' => $format,
            'request_hash' => hash('sha256', $format), 'status' => 'pending',
            'parameters' => ['from' => 'كل التواريخ', 'to' => 'كل التواريخ', 'currency' => 'متعدد العملات', 'filters' => $filters, 'selected_ids' => []],
        ]);
        $path = app(FinancialExportWriter::class)->write($task, fn (int $progress) => null);
        Storage::disk('local')->assertExists($path);
        if ($format === 'xlsx') {
            $sheet = IOFactory::load(Storage::disk('local')->path($path))->getActiveSheet();
            expect($sheet->getHighestRow())->toBe(25);
            $contents = $sheet->toArray();
            expect(collect($contents)->flatten()->contains($orders->last()->order_number))->toBeTrue();
        } else {
            expect(Storage::disk('local')->get($path))->toStartWith('%PDF');
        }
    }
});

test('order listing queues a selected filtered export and denies unauthorized exports', function () {
    Bus::fake();
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    Livewire::actingAs($user)->test(OrdersIndex::class)
        ->set('status', 'pending')
        ->set('selectedIds', [$order->id])
        ->call('requestExport', 'xlsx', 'selected')
        ->assertHasNoErrors();
    $task = BackgroundTask::query()->where('kind', 'orders_manifest')->firstOrFail();
    expect($task->parameters['filters']['status'])->toBe('pending')
        ->and($task->parameters['selected_ids'])->toBe([$order->id]);

    Livewire::actingAs(User::factory()->create())->test(OrdersIndex::class)
        ->call('requestExport', 'pdf')->assertForbidden();
});

test('shipping manifest downloads require ownership and current order permission', function () {
    Storage::fake('local');
    Storage::disk('local')->put('private/background-reports/manifest.pdf', '%PDF-1.4 test');
    $owner = User::factory()->create(['is_active' => true]);
    $other = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $owner->givePermissionTo('orders.view');
    $other->givePermissionTo('orders.view');
    $task = BackgroundTask::query()->create([
        'user_id' => $owner->id, 'kind' => 'orders_manifest', 'format' => 'pdf',
        'request_hash' => hash('sha256', 'manifest-download'), 'status' => 'completed',
        'parameters' => ['filters' => []], 'file_path' => 'private/background-reports/manifest.pdf',
    ]);

    $this->actingAs($other)->get(route('admin.background-tasks.download', $task))->assertForbidden();
    $this->actingAs($owner)->get(route('admin.background-tasks.download', $task))->assertOk();
    $owner->revokePermissionTo('orders.view');
    $this->actingAs($owner)->get(route('admin.background-tasks.download', $task))->assertForbidden();
});

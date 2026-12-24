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
use PhpOffice\PhpSpreadsheet\Cell\DataType;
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
    $method = ShippingMethod::query()->create(['name' => 'شركة تجريبية', 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $orders = collect(range(1, 23))->map(fn () => Order::factory()->create([
        'status' => OrderStatus::Confirmed, 'payment_status' => PaymentStatus::Unpaid,
        'payment_method' => PaymentMethod::CashOnDelivery, 'grand_total' => '10.0000',
        'shipping_area_id' => $area->id, 'customer_phone' => '0944123456',
    ]));
    $filters = ['status' => 'confirmed'];
    foreach (['xlsx', 'pdf'] as $format) {
        $task = BackgroundTask::query()->create([
            'user_id' => $user->id, 'kind' => 'orders_manifest', 'format' => $format,
            'request_hash' => hash('sha256', $format), 'status' => 'pending',
            'parameters' => ['from' => 'كل التواريخ', 'to' => 'كل التواريخ', 'currency' => 'متعدد العملات', 'filters' => $filters, 'selected_ids' => []],
        ]);
        $path = app(FinancialExportWriter::class)->write($task, fn (int $progress) => null);
        Storage::disk('local')->assertExists($path);
        if ($format === 'xlsx') {
            $workbook = IOFactory::load(Storage::disk('local')->path($path));
            $sheet = $workbook->getSheetByName('الشحنات');
            expect($workbook->getSheetNames())->toBe(['الشحنات', 'التعليمات'])
                ->and($sheet->getCell('J25')->getValue())->toContain($orders->last()->order_number)
                ->and($sheet->getCell('A26')->getValue())->toBeNull();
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
    $order = Order::factory()->create(['status' => OrderStatus::Confirmed]);

    Livewire::actingAs($user)->test(OrdersIndex::class)
        ->set('status', 'confirmed')
        ->set('selectedIds', [$order->id])
        ->call('requestExport', 'xlsx', 'selected')
        ->assertHasNoErrors();
    $task = BackgroundTask::query()->where('kind', 'orders_manifest')->firstOrFail();
    expect($task->parameters['filters']['status'])->toBe('confirmed')
        ->and($task->parameters['selected_ids'])->toBe([$order->id]);

    Livewire::actingAs(User::factory()->create())->test(OrdersIndex::class)
        ->call('requestExport', 'pdf')->assertForbidden();
});

test('orders list XLSX rejects ineligible selected orders rather than silently omitting them', function () {
    Bus::fake();
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $pending = Order::factory()->create(['status' => OrderStatus::Pending]);

    Livewire::actingAs($user)->test(OrdersIndex::class)
        ->set('selectedIds', [$pending->id])
        ->call('requestExport', 'xlsx', 'selected')
        ->assertHasErrors(['selectedIds']);

    expect(BackgroundTask::query()->where('kind', 'orders_manifest')->count())->toBe(0);
});

test('the orders list XLSX action exports selected area names and Syrian phones without changing financial records', function (string $storedPhone) {
    Storage::fake('local');
    Bus::fake();
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    $user->givePermissionTo('orders.view');
    $method = ShippingMethod::query()->create(['name' => 'شركة دمشق', 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '3.0000', 'currency_code' => 'SYP', 'is_active' => true]);
    $order = Order::factory()->create([
        'status' => OrderStatus::Confirmed,
        'shipping_method_id' => $method->id,
        'shipping_area_id' => $area->id,
        'shipping_city' => 'قيمة قديمة',
        'shipping_area' => 'منطقة قديمة',
        'shipping_address' => 'شارع الاختبار ١٢',
        'customer_phone' => $storedPhone,
        'grand_total' => '2500.0000',
        'currency' => 'SYP',
    ]);
    $excluded = Order::factory()->create(['status' => OrderStatus::Pending]);

    Livewire::actingAs($user)->test(OrdersIndex::class)
        ->set('selectedIds', [$order->id])
        ->call('requestExport', 'xlsx', 'selected')
        ->assertHasNoErrors();
    $task = BackgroundTask::query()->where('kind', 'orders_manifest')->firstOrFail();
    $path = app(FinancialExportWriter::class)->write($task, fn (int $progress) => null);
    $sheet = IOFactory::load(Storage::disk('local')->path($path))->getActiveSheet();

    $template = IOFactory::load(resource_path('templates/CustomerShipmentsImportTemplate.xlsx'));
    $original = $template->getSheetByName('الشحنات');
    expect($sheet->rangeToArray('A1:K1'))->toBe($original->rangeToArray('A1:K1'))
        ->and($sheet->getCell('B3')->getValue())->toBe('+963')
        ->and($sheet->getCell('B3')->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($sheet->getCell('C3')->getValue())->toBe('944123456')
        ->and($sheet->getCell('C3')->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($sheet->getCell('F3')->getValue())->toBe('دمشق، شارع الاختبار ١٢')
        ->and($sheet->getCell('D3')->getValue())->toBeNull()
        ->and($sheet->getCell('E3')->getValue())->toBeNull()
        ->and((string) $sheet->getCell('H3')->getValue())->toBe('2500')
        ->and($sheet->getCell('H3')->getDataType())->toBe(DataType::TYPE_NUMERIC)
        ->and($sheet->getCell('J3')->getValue())->toContain($order->order_number)
        ->and($sheet->getCell('J3')->getValue())->not->toContain($excluded->order_number)
        ->and($sheet->getCell('A4')->getValue())->toBeNull()
        ->and($sheet->getRightToLeft())->toBe($original->getRightToLeft())
        ->and($sheet->getColumnDimension('F')->getWidth())->toBe($original->getColumnDimension('F')->getWidth())
        ->and($sheet->getRowDimension(1)->getRowHeight())->toBe($original->getRowDimension(1)->getRowHeight())
        ->and($sheet->getStyle('A1')->getHashCode())->toBe($original->getStyle('A1')->getHashCode())
        ->and($sheet->getDataValidation('G3:G20')->getFormula1())->toBe($original->getDataValidation('G21:G502')->getFormula1())
        ->and($sheet->getCell('A2')->getValue())->toBeNull()
        ->and($sheet->getParent()->getSheetNames())->toBe($template->getSheetNames())
        ->and($sheet->getParent()->getSheetByName('التعليمات')->rangeToArray('A1:D26'))->toBe($template->getSheetByName('التعليمات')->rangeToArray('A1:D26'));
    expect($order->fresh()->grand_total)->toBe('2500.0000')
        ->and($order->fresh()->customer_phone)->toBe($storedPhone);
})->with([
    '0944123456',
    '944123456',
    '+944123456',
    '+963944123456',
    '00963944123456',
    '٠٩٤٤ ١٢٣ ٤٥٦',
]);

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

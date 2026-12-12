<?php

use App\Enums\AccountType;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Jobs\GenerateReportExport;
use App\Livewire\Admin\Couriers\Index as CourierManagement;
use App\Livewire\Auth\Login;
use App\Livewire\Courier\Index as CourierPortal;
use App\Models\Account;
use App\Models\BackgroundTask;
use App\Models\Courier;
use App\Models\CourierFinancialAdjustment;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryBatch;
use App\Models\ExpenseCategory;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingReportService;
use App\Services\CodCollectionService;
use App\Services\Code39Barcode;
use App\Services\DeliveryOperationsService;
use App\Services\ExchangeRateService;
use App\Services\FinancialExportWriter;
use App\Services\InventoryService;
use App\Services\InventoryValuationService;
use App\Services\InvoiceCreationService;
use App\Services\PurchaseInvoiceService;
use App\Services\ReportCenterService;
use App\Services\TreasuryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\PaymentIntegrationTestContext;

function deliveryOrder(Warehouse $warehouse, ProductVariant $variant, User $actor): Order
{
    $order = Order::factory()->create([
        'created_by' => $actor->id, 'source_warehouse_id' => $warehouse->id,
        'status' => OrderStatus::Confirmed, 'payment_method' => PaymentMethod::Cash,
        'grand_total' => '10.0000', 'subtotal' => '10.0000',
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id, 'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name, 'sku' => $variant->sku,
        'quantity' => '1.0000', 'unit_price' => '10.0000', 'line_total' => '10.0000',
    ]);

    return $order;
}

test('ordinary delivery overview hides legacy custody tools and denies courier access', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');

    $response = $this->actingAs($admin)->get(route('admin.delivery.index'));
    $response->assertOk()->assertDontSee('تحصيلات المندوبين')->assertSee('عمليات التوصيل');

    $courier = User::factory()->create();
    $courier->assignRole('Courier');
    $this->actingAs($courier)->get(route('admin.delivery.index'))->assertForbidden();
});

test('adding couriers automatically provisions separate zero-balance custody accounts by active currency', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    foreach (['USD', 'SYP'] as $currency) {
        Currency::query()->firstOrCreate(['code' => $currency], ['name' => $currency, 'is_active' => true, 'decimal_places' => 2]);
    }

    foreach (['مندوب أول', 'مندوب ثان'] as $name) {
        Livewire::actingAs($admin)->test(CourierManagement::class)
            ->set('name', $name)->set('phone', '0933000000')->call('save')->assertHasNoErrors();
    }

    $couriers = Courier::query()->with('treasuryAccounts')->orderBy('id')->get();
    expect($couriers)->toHaveCount(2)
        ->and($couriers[0]->treasuryAccounts)->toHaveCount(2)
        ->and($couriers[1]->treasuryAccounts)->toHaveCount(2)
        ->and($couriers[0]->treasuryAccounts->pluck('id')->intersect($couriers[1]->treasuryAccounts->pluck('id')))->toBeEmpty()
        ->and($couriers->flatMap->treasuryAccounts->every(fn ($account): bool => $account->balance === '0.0000' && $account->type === TreasuryAccountType::Courier))->toBeTrue();
});

test('courier management creates a restricted login only with matching credentials', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'دولار', 'is_active' => true, 'decimal_places' => 2]);

    $component = Livewire::actingAs($admin)->test(CourierManagement::class)
        ->set('name', 'مندوب الدخول')->set('phone', '0933000000')
        ->set('createLogin', true)->set('loginEmail', 'courier@example.test')
        ->set('loginPassword', 'long-courier-password')->set('loginPasswordConfirmation', 'different-password');
    $component->call('save')->assertHasErrors(['loginPassword']);
    expect(User::query()->where('email', 'courier@example.test')->exists())->toBeFalse();

    $component->set('loginPasswordConfirmation', 'long-courier-password')->call('save')->assertHasNoErrors();
    $courier = Courier::query()->with('user.roles', 'treasuryAccounts')->firstOrFail();
    expect($courier->user->email)->toBe('courier@example.test')
        ->and($courier->user->hasRole('Courier'))->toBeTrue()
        ->and($courier->user->can('reports.view'))->toBeFalse()
        ->and($courier->treasuryAccounts)->toHaveCount(Currency::query()->where('is_active', true)->count());
});

test('bulk preparation and dispatch are atomic and prevent duplicate assignment', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000']);
    app(InventoryService::class)->reserve($variant, $warehouse, '2.0000');
    $first = deliveryOrder($warehouse, $variant, $admin);
    $second = deliveryOrder($warehouse, $variant, $admin);
    $courier = Courier::query()->create(['name' => 'مندوب الاختبار', 'phone' => '0933000000', 'kind' => 'internal']);
    $operations = app(DeliveryOperationsService::class);

    expect($operations->prepare([$first->id, $second->id], $admin))->toBe(2);
    expect(fn () => $operations->prepare([$first->id], $admin))->toThrow(DomainException::class);
    $batch = $operations->createBatch($courier, [$first->id, $second->id], $admin);
    $operations->dispatch($batch, $admin);

    expect($first->fresh()->status)->toBe(OrderStatus::Shipped)
        ->and($second->fresh()->status)->toBe(OrderStatus::Shipped)
        ->and(DeliveryAssignment::query()->count())->toBe(2)
        ->and($batch->fresh()->status)->toBe('dispatched');
    expect(fn () => $operations->dispatch($batch, $admin))->toThrow(DomainException::class);
    $this->actingAs($admin)->get(route('admin.delivery.labels', ['batch' => $batch, 'width' => 58]))
        ->assertOk()->assertSee($first->order_number)->assertSee('58mm', false);
    $this->actingAs($admin)->get(route('admin.delivery.manifest', $batch))->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

test('courier reporting is isolated and requires administrative confirmation', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $courierUser = User::factory()->create();
    $courierUser->assignRole('Courier');
    $otherCourier = User::factory()->create();
    $otherCourier->assignRole('Courier');
    $courier = Courier::query()->create(['name' => 'مندوب أول', 'phone' => '0933000001', 'user_id' => $courierUser->id]);
    Courier::query()->create(['name' => 'مندوب آخر', 'phone' => '0933000002', 'user_id' => $otherCourier->id]);
    $order = Order::factory()->create(['status' => OrderStatus::Shipped]);
    $batch = DeliveryBatch::query()->create(['batch_number' => 'DLV-TEST-1', 'courier_id' => $courier->id, 'status' => 'dispatched', 'created_by' => $admin->id]);
    $assignment = DeliveryAssignment::query()->create(['order_id' => $order->id, 'courier_id' => $courier->id, 'delivery_batch_id' => $batch->id, 'status' => 'dispatched']);

    $operations = app(DeliveryOperationsService::class);
    expect(fn () => $operations->report($assignment, $otherCourier, 'customer_unavailable', null, null, 'العميل غير متاح'))
        ->toThrow(DomainException::class);
    $operations->report($assignment, $courierUser, 'customer_unavailable', null, null, 'العميل غير متاح');
    expect($order->fresh()->status)->toBe(OrderStatus::Shipped)
        ->and($assignment->fresh()->status)->toBe('reported');
    $operations->confirmReport($assignment, $admin);
    expect($order->fresh()->status)->toBe(OrderStatus::FailedDelivery)
        ->and($assignment->fresh()->status)->toBe('failed');
    $this->actingAs($otherCourier)->get(route('courier.index'))->assertOk()->assertDontSee($order->order_number);
    $this->actingAs($otherCourier)->get(route('admin.delivery.manifest', $batch))->assertForbidden();
    $this->actingAs($otherCourier)->get(route('admin.reports.center', ['slug' => 'profit-loss']))->assertForbidden();
    $this->actingAs($otherCourier)->get(route('admin.products.index'))->assertForbidden();
    $this->actingAs($courierUser)->get(route('admin.delivery.manifest', $batch))->assertOk();

    $nextOrder = Order::factory()->create(['status' => OrderStatus::Shipped]);
    $nextAssignment = DeliveryAssignment::query()->create(['order_id' => $nextOrder->id, 'active_order_id' => $nextOrder->id, 'courier_id' => $courier->id, 'delivery_batch_id' => $batch->id, 'status' => 'dispatched']);
    $proposed = now(config('app.business_timezone'))->addDay()->format('Y-m-d H:i');
    $operations->report($nextAssignment, $courierUser, 'rescheduled', null, null, 'العميل طلب موعداً جديداً', $proposed);
    $operations->confirmReport($nextAssignment, $admin);
    expect($nextAssignment->fresh()->status)->toBe('dispatched')
        ->and($nextOrder->fresh()->status)->toBe(OrderStatus::Shipped)
        ->and($nextAssignment->fresh()->rescheduled_for)->not->toBeNull();

    Storage::fake('local');
    Storage::disk('local')->put('private/delivery-proofs/test.jpg', 'local proof');
    $nextAssignment->update(['proof_path' => 'private/delivery-proofs/test.jpg']);
    $this->actingAs($courierUser)->get(route('delivery.proofs.download', $nextAssignment))->assertOk();
    $this->actingAs($otherCourier)->get(route('delivery.proofs.download', $nextAssignment))->assertForbidden();

    $prepaidOrder = Order::factory()->create(['status' => OrderStatus::Shipped, 'payment_method' => PaymentMethod::ShamCash]);
    $prepaidAssignment = DeliveryAssignment::query()->create([
        'order_id' => $prepaidOrder->id, 'active_order_id' => $prepaidOrder->id,
        'courier_id' => $courier->id, 'delivery_batch_id' => $batch->id, 'status' => 'dispatched',
    ]);
    Livewire::actingAs($courierUser)->test(CourierPortal::class)
        ->call('select', $prepaidAssignment->id)
        ->set('outcome', 'delivered')
        ->assertSet('requiresCollection', false)
        ->assertDontSee('المبلغ المحصل عند الدفع نقداً');
    expect(fn () => $operations->report($prepaidAssignment, $courierUser, 'delivered', '10.0000', null, 'تم تسليم الطلب المدفوع مسبقاً'))
        ->toThrow(DomainException::class);
    $operations->report($prepaidAssignment, $courierUser, 'delivered', null, null, 'تم تسليم الطلب المدفوع مسبقاً');
    expect($prepaidAssignment->fresh()->reported_amount)->toBeNull();
});

test('a physically received failed parcel remains reserved in quarantine and damaged stock is written off once', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    PaymentIntegrationTestContext::configure($admin);
    $loss = Account::query()->create([
        'code' => 'DLV-LOSS', 'name' => 'خسائر تلف التوصيل', 'type' => AccountType::Expense,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'allows_posting' => true, 'is_control_account' => false,
    ]);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::InventoryLossesAndAdjustments->value, $loss->id, $admin);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $purchase = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD', [
        ['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_cost' => '6.0000'],
    ], $admin);
    app(PurchaseInvoiceService::class)->post($purchase, $admin, true);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order = Order::factory()->create(['source_warehouse_id' => $warehouse->id, 'status' => OrderStatus::FailedDelivery]);
    OrderItem::query()->create([
        'order_id' => $order->id, 'product_variant_id' => $variant->id, 'product_name' => $variant->product->name,
        'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '10.0000', 'line_total' => '10.0000',
    ]);
    $courier = Courier::query()->create(['name' => 'مندوب الفحص', 'phone' => '0933000099']);
    $batch = DeliveryBatch::query()->create(['batch_number' => 'DLV-INSPECT-1', 'courier_id' => $courier->id, 'status' => 'dispatched', 'created_by' => $admin->id]);
    $assignment = DeliveryAssignment::query()->create([
        'order_id' => $order->id, 'active_order_id' => $order->id, 'courier_id' => $courier->id,
        'delivery_batch_id' => $batch->id, 'status' => 'failed',
    ]);

    $operations = app(DeliveryOperationsService::class);
    $operations->inspectReturnedParcel($assignment, $admin, 'quarantined', 'استلم المتجر الطرد وعزله حتى استكمال الفحص');
    expect($assignment->fresh()->status)->toBe('quarantined')
        ->and($order->fresh()->status)->toBe(OrderStatus::FailedDelivery)
        ->and($variant->inventoryLevels()->first()->reserved_quantity)->toBe('1.0000');

    $result = $operations->inspectReturnedParcel($assignment, $admin, 'damaged', 'محضر فحص يثبت تلف القطعة بعد رجوع الطرد');
    expect($result->status)->toBe('received')
        ->and($result->parcel_condition)->toBe('damaged')
        ->and($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($variant->inventoryLevels()->first()->quantity)->toBe('1.0000')
        ->and($variant->inventoryLevels()->first()->reserved_quantity)->toBe('0.0000')
        ->and($variant->inventoryLevels()->first()->valuation_value)->toBe('6.0000')
        ->and(app(InventoryValuationService::class)->reconcile()['matched'])->toBeTrue();
    expect($operations->inspectReturnedParcel($assignment, $admin, 'damaged', 'محضر فحص يثبت تلف القطعة بعد رجوع الطرد')->id)->toBe($result->id);
    expect(fn () => $operations->inspectReturnedParcel($assignment, $admin, 'sellable', 'محاولة تغيير نتيجة الفحص بعد الشطب'))
        ->toThrow(DomainException::class);

    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $sellableOrder = Order::factory()->create(['source_warehouse_id' => $warehouse->id, 'status' => OrderStatus::FailedDelivery]);
    OrderItem::query()->create([
        'order_id' => $sellableOrder->id, 'product_variant_id' => $variant->id, 'product_name' => $variant->product->name,
        'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '10.0000', 'line_total' => '10.0000',
    ]);
    $sellableAssignment = DeliveryAssignment::query()->create([
        'order_id' => $sellableOrder->id, 'active_order_id' => $sellableOrder->id,
        'courier_id' => $courier->id, 'delivery_batch_id' => $batch->id, 'status' => 'failed',
    ]);
    $operations->inspectReturnedParcel($sellableAssignment, $admin, 'sellable', 'استلم المتجر الطرد والقطعة سليمة وصالحة للبيع');
    expect($sellableAssignment->fresh()->status)->toBe('received')
        ->and($sellableOrder->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($variant->inventoryLevels()->first()->quantity)->toBe('1.0000')
        ->and($variant->inventoryLevels()->first()->reserved_quantity)->toBe('0.0000');
});

test('reassignment keeps the former batch history and creates a single new active assignment', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '3.0000']);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order = deliveryOrder($warehouse, $variant, $admin);
    $order->update(['status' => OrderStatus::Shipped]);
    $firstCourier = Courier::query()->create(['name' => 'مندوب أول', 'phone' => '0933000001']);
    $nextCourier = Courier::query()->create(['name' => 'مندوب ثان', 'phone' => '0933000002']);
    $oldBatch = DeliveryBatch::query()->create(['batch_number' => 'DLV-OLD', 'courier_id' => $firstCourier->id, 'status' => 'dispatched', 'created_by' => $admin->id]);
    $old = DeliveryAssignment::query()->create(['order_id' => $order->id, 'active_order_id' => $order->id, 'courier_id' => $firstCourier->id, 'delivery_batch_id' => $oldBatch->id, 'status' => 'dispatched']);

    $nextBatch = app(DeliveryOperationsService::class)->reassign($old, $nextCourier, $admin, 'العميل طلب مندوباً آخر');
    expect($old->fresh()->status)->toBe('reassigned')
        ->and($old->fresh()->active_order_id)->toBeNull()
        ->and($oldBatch->assignments()->count())->toBe(1)
        ->and($order->fresh()->deliveryAssignment->courier_id)->toBe($nextCourier->id);
    app(DeliveryOperationsService::class)->dispatch($nextBatch, $admin);
    expect($order->fresh()->status)->toBe(OrderStatus::Shipped)
        ->and($nextBatch->fresh()->status)->toBe('dispatched');
});

test('Code 39 barcode rejects unsafe order numbers and wraps the encoded order', function () {
    $barcode = app(Code39Barcode::class)->svg('ORD-123')->toHtml();
    expect($barcode)->toContain('<svg')->toContain('<rect')->toContain('ORD-123');
    expect(app(Code39Barcode::class)->svg('ABCDEFGHIJKLMNOPQRSTUVWXYZ')->toHtml())->toContain('ABCDEFGHIJKLMNOPQRSTUVWXYZ');
    expect(fn () => app(Code39Barcode::class)->svg('<script>'))->toThrow(DomainException::class);
});

test('courier credentials open the courier portal instead of the unauthorized admin dashboard', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create();
    $user->assignRole('Courier');
    Courier::query()->create(['name' => 'مندوب الدخول', 'phone' => '0933000099', 'user_id' => $user->id]);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('login')
        ->assertRedirect(route('courier.index'));
});

test('large manifests use one private queued PDF task and retain courier isolation', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $courierUser = User::factory()->create();
    $courierUser->assignRole('Courier');
    $courier = Courier::query()->create(['name' => 'مندوب الكشف', 'phone' => '0933000088', 'user_id' => $courierUser->id]);
    $batch = DeliveryBatch::query()->create(['batch_number' => 'DLV-LARGE-1', 'courier_id' => $courier->id, 'status' => 'dispatched', 'created_by' => $admin->id]);
    for ($index = 0; $index < 31; $index++) {
        $order = Order::factory()->create(['status' => OrderStatus::Shipped]);
        DeliveryAssignment::query()->create(['order_id' => $order->id, 'active_order_id' => $order->id, 'courier_id' => $courier->id, 'delivery_batch_id' => $batch->id, 'status' => 'dispatched']);
    }
    Queue::fake();
    Storage::fake('local');

    $this->actingAs($admin)->get(route('admin.delivery.manifest', $batch))->assertRedirect(route('admin.background-tasks.index'));
    $this->actingAs($admin)->get(route('admin.delivery.manifest', $batch))->assertRedirect(route('admin.background-tasks.index'));
    expect(BackgroundTask::query()->count())->toBe(1);
    Queue::assertPushed(GenerateReportExport::class, 1);
    $task = BackgroundTask::query()->firstOrFail();
    $path = app(FinancialExportWriter::class)->write($task, fn (int $progress) => null);
    expect(Storage::disk('local')->get($path))->toStartWith('%PDF');
    $task->update(['status' => 'completed', 'file_path' => $path]);
    $this->actingAs($admin)->get(route('delivery.manifest-tasks.download', $task))->assertOk();
    $this->actingAs($courierUser)->get(route('delivery.manifest-tasks.download', $task))->assertForbidden();
    $this->actingAs($courierUser)->get(route('admin.delivery.manifest', $batch))->assertRedirect(route('courier.index'));
    expect(BackgroundTask::query()->count())->toBe(2);
    Queue::assertPushed(GenerateReportExport::class, 2);
});

test('courier can attach private delivery proof without posting financial transactions', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $user = User::factory()->create();
    $user->assignRole('Courier');
    $courier = Courier::query()->create(['name' => 'مندوب الإثبات', 'phone' => '0933000077', 'user_id' => $user->id]);
    $order = Order::factory()->create(['status' => OrderStatus::Shipped]);
    $batch = DeliveryBatch::query()->create(['batch_number' => 'DLV-PROOF', 'courier_id' => $courier->id, 'status' => 'dispatched', 'created_by' => $admin->id]);
    $assignment = DeliveryAssignment::query()->create(['order_id' => $order->id, 'active_order_id' => $order->id, 'courier_id' => $courier->id, 'delivery_batch_id' => $batch->id, 'status' => 'dispatched']);
    Storage::fake('local');

    Livewire::actingAs($user)->test(CourierPortal::class)
        ->call('select', $assignment->id)
        ->set('outcome', 'customer_unavailable')
        ->set('notes', 'لم يرد العميل على الاتصال')
        ->set('proof', UploadedFile::fake()->image('delivery-proof.jpg'))
        ->call('submit')
        ->assertHasNoErrors();

    $assignment->refresh();
    expect($assignment->status)->toBe('reported')
        ->and($assignment->proof_path)->toStartWith('private/delivery-proofs/');
    expect(Storage::disk('local')->exists($assignment->proof_path))->toBeTrue();
    expect($order->fresh()->status)->toBe(OrderStatus::Shipped);
});

test('fifteen mixed currency orders dispatch to two couriers with isolated custody and partial settlements', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $cash = PaymentIntegrationTestContext::configure($admin);
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting, today()->toDateString(), 'Delivery test rate', $admin);

    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'price' => '20.0000', 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $purchase = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD', [
        ['variant_id' => $variant->id, 'quantity' => '15.0000', 'unit_cost' => '6.0000'],
    ], $admin);
    app(PurchaseInvoiceService::class)->post($purchase, $admin, true);
    $couriers = [];
    foreach ([1, 2] as $index) {
        $courier = Courier::query()->create(['name' => 'مندوب '.$index, 'phone' => '093300000'.$index]);
        foreach (['USD', 'SYP'] as $currency) {
            $ledger = Account::query()->create([
                'code' => 'DEL-'.$index.'-'.$currency, 'name' => 'Custody '.$index.' '.$currency,
                'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit,
                'is_active' => true, 'is_control_account' => true, 'allows_posting' => false,
            ]);
            $account = app(TreasuryService::class)->createAccount('Custody '.$index.' '.$currency, TreasuryAccountType::Courier, FundOwnership::Platform, $currency, $ledger, $admin);
            $courier->treasuryAccounts()->attach($account->id, ['currency_code' => $currency]);
        }
        $couriers[] = $courier;
    }

    $orders = [];
    for ($index = 0; $index < 15; $index++) {
        $currency = $index >= 5 && $index < 10 ? 'SYP' : 'USD';
        $price = $currency === 'SYP' ? '2000.0000' : '20.0000';
        $method = $index < 10 ? PaymentMethod::CashOnDelivery : PaymentMethod::ShamCash;
        $order = Order::factory()->create([
            'customer_id' => Customer::factory()->create()->id,
            'created_by' => $admin->id, 'source_warehouse_id' => $warehouse->id,
            'status' => OrderStatus::Confirmed, 'channel' => 'storefront',
            'payment_method' => $method, 'currency' => $currency,
            'subtotal' => $price, 'grand_total' => $price,
        ]);
        OrderItem::query()->create([
            'order_id' => $order->id, 'product_variant_id' => $variant->id,
            'product_name' => $variant->product->name, 'sku' => $variant->sku,
            'quantity' => '1.0000', 'unit_price' => $price, 'line_total' => $price,
        ]);
        $orders[] = $order;
    }
    app(InventoryService::class)->reserve($variant, $warehouse, '15.0000');
    $operations = app(DeliveryOperationsService::class);
    expect($operations->prepare(array_map(fn (Order $order): int => $order->id, $orders), $admin))->toBe(15);
    $firstBatch = $operations->createBatch($couriers[0], array_map(fn (Order $order): int => $order->id, array_slice($orders, 0, 8)), $admin);
    $secondBatch = $operations->createBatch($couriers[1], array_map(fn (Order $order): int => $order->id, array_slice($orders, 8)), $admin);
    $operations->dispatch($firstBatch, $admin);
    $operations->dispatch($secondBatch, $admin);

    foreach (array_slice($orders, 0, 10) as $order) {
        $assignment = $order->fresh()->deliveryAssignment;
        $collected = $order->payment_method === PaymentMethod::CashOnDelivery ? (string) $order->grand_total : null;
        $operations->report($assignment, $admin, 'delivered', $collected, $order->currency === 'SYP' ? 'new' : null, 'تم تسليم الطلب واستلام المبلغ');
        $operations->confirmReport($assignment, $admin);
        if ($order->payment_method === PaymentMethod::CashOnDelivery) {
            $account = $assignment->courier->treasuryAccounts()->wherePivot('currency_code', $order->currency)->firstOrFail();
            app(CodCollectionService::class)->collect($order->fresh(), $account, $admin, 'DLV-'.$assignment->id, $order->currency === 'SYP' ? SypDenomination::New : null, $collected);
        }
    }
    foreach (array_slice($orders, 10) as $order) {
        $assignment = $order->fresh()->deliveryAssignment;
        $operations->report($assignment, $admin, 'customer_unavailable', null, null, 'العميل غير متاح عند التسليم');
        $operations->confirmReport($assignment, $admin);
    }
    expect(DeliveryAssignment::query()->where('status', 'confirmed')->count())->toBe(10)
        ->and(DeliveryAssignment::query()->where('status', 'failed')->count())->toBe(5)
        ->and(InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->value('quantity'))->toBe('5.0000');

    $failedAssignment = $orders[10]->fresh()->deliveryAssignment;
    $reassignedBatch = $operations->reassign($failedAssignment, $couriers[0], $admin, 'العميل طلب إعادة التوصيل بعد تعذر الاستلام');
    $operations->dispatch($reassignedBatch, $admin);
    expect($failedAssignment->fresh()->status)->toBe('reassigned')
        ->and($orders[10]->fresh()->status)->toBe(OrderStatus::Shipped)
        ->and($orders[10]->fresh()->deliveryAssignment->courier_id)->toBe($couriers[0]->id);
    expect(fn () => $operations->report($orders[0]->fresh()->deliveryAssignment, $admin, 'delivered', '20.0000', null, 'تكرار غير مسموح'))
        ->toThrow(DomainException::class);

    $feeAccount = Account::query()->create([
        'code' => 'DLV-FEE-EXP', 'name' => 'أجور التوصيل', 'type' => AccountType::Expense,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true, 'is_control_account' => false,
    ]);
    $feeCategory = ExpenseCategory::factory()->create(['ledger_account_id' => $feeAccount->id]);
    $feeKey = (string) Str::uuid();
    $fee = $operations->recordFinancialAdjustment($firstBatch, $admin, 'fee', '10.0000', 'USD', null, 'أجر توصيل معتمد للدفعة الأولى', $feeKey, $feeCategory);
    expect($operations->recordFinancialAdjustment($firstBatch, $admin, 'fee', '10.0000', 'USD', null, 'أجر توصيل معتمد للدفعة الأولى', $feeKey, $feeCategory)->id)->toBe($fee->id);
    $operations->reviewFinancialAdjustment($fee, $admin, 'approve_fee', 'اعتماد أجر المندوب مقابل الطلبات المسلمة');
    expect($fee->fresh()->status)->toBe('approved')
        ->and($fee->fresh()->expense->status->value)->toBe('posted');
    expect($operations->reviewFinancialAdjustment($fee, $admin, 'approve_fee', 'اعتماد أجر المندوب مقابل الطلبات المسلمة')->id)->toBe($fee->id);
    $shortage = $operations->recordFinancialAdjustment($firstBatch, $admin, 'shortage', '3.0000', 'USD', null, 'المندوب أبلغ عن عجز يحتاج تحقيقاً', (string) Str::uuid());
    $operations->reviewFinancialAdjustment($shortage, $admin, 'review_discrepancy', 'العجز قيد التحقيق ولم يعتمد أي شطب');
    $courierUser = User::factory()->create();
    $courierUser->assignRole('Courier');
    expect(fn () => $operations->recordFinancialAdjustment($firstBatch, $courierUser, 'shortage', '1.0000', 'USD', null, 'محاولة غير مخولة لتسجيل عجز', (string) Str::uuid()))
        ->toThrow(DomainException::class);
    expect($shortage->fresh()->status)->toBe('reviewed_unresolved')
        ->and($shortage->fresh()->expense_id)->toBeNull()
        ->and(CourierFinancialAdjustment::query()->count())->toBe(2);

    $settlementKey = (string) Str::uuid();
    $firstUsd = $operations->settle($firstBatch, $cash['usd_cash'], '40.0000', $admin, $settlementKey, 'DELIVERY-USD-1');
    expect($operations->settle($firstBatch, $cash['usd_cash'], '40.0000', $admin, $settlementKey, 'DELIVERY-USD-1')->id)->toBe($firstUsd->id);
    $secondUsd = $operations->settle($firstBatch, $cash['usd_cash'], '50.0000', $admin, (string) Str::uuid(), 'DELIVERY-USD-2');
    expect($firstUsd->amount)->toBe('40.0000')->and($secondUsd->amount)->toBe('50.0000');
    $this->actingAs($admin)->get(route('admin.delivery.settlements.receipt', $firstUsd))->assertOk()->assertSee('DELIVERY-USD-1');
    expect(fn () => $operations->settle($firstBatch, $cash['usd_cash'], '1.0000', $admin, (string) Str::uuid(), 'OVER-USD'))
        ->toThrow(DomainException::class);
    expect($cash['usd_cash']->fresh()->balance)->toBe('90.0000');
    $operations->settle($firstBatch, $cash['syp_cash'], '6000.0000', $admin, (string) Str::uuid(), 'DELIVERY-SYP-1', SypDenomination::New);
    $operations->settle($secondBatch, $cash['syp_cash'], '4000.0000', $admin, (string) Str::uuid(), 'DELIVERY-SYP-2', SypDenomination::New);
    expect($cash['syp_cash']->fresh()->balance)->toBe('10000.0000');

    $level = InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->firstOrFail();
    expect($level->reserved_quantity)->toBe('5.0000')
        ->and($level->valuation_value)->toBe('30.0000');
    $statement = app(AccountingReportService::class)->incomeStatement(
        app(AccountingReportService::class)->trialBalance(today()->toDateString(), today()->toDateString(), 'USD')
    );
    expect($statement['revenue'])->toBe('200.0000')
        ->and($statement['expenses'])->toBe('70.0000')
        ->and($statement['net_income'])->toBe('130.0000');
    $center = app(ReportCenterService::class);
    $today = today()->toDateString();
    expect(SalesInvoice::query()->where('status', 'posted')->where('currency', 'USD')->count())->toBe(5)
        ->and(DB::table('sales_invoice_items')->count())->toBe(10)
        ->and(SalesInvoice::query()->where('status', 'posted')->where('currency', 'USD')->whereDate('invoice_date', $today)->count())->toBe(5);
    $profitReport = $center->report('profit-loss', $today, $today, 'USD');
    $productReport = $center->report('product-profitability', $today, $today, 'USD');
    $valuationReport = $center->report('inventory-valuation', $today, $today, 'USD');
    expect($profitReport['rows']->items()[10]['amount'])->toBe('130.0000')
        ->and($profitReport['rows']->items()[6]['amount'])->toBe('-10.0000')
        ->and($profitReport['summary']['صافي النتيجة'])->toBe('130.0000')
        ->and($productReport['rows']->total())->toBe(1)
        ->and(bccomp((string) $productReport['rows']->items()[0]->gross_profit, '70.0000', 4))->toBe(0)
        ->and($productReport['summary']['ربح إجمالي'])->toBe('70.0000')
        ->and(bccomp((string) $valuationReport['rows']->items()[0]->valuation_value, '30.0000', 4))->toBe(0);
    $courierReport = $center->report('couriers', $today, $today, 'USD');
    expect($courierReport['summary']['تحصيل مؤكد'])->toBe('100.0000')
        ->and($courierReport['summary']['عهدة مسوّاة'])->toBe('90.0000')
        ->and($courierReport['summary']['أجور معتمدة'])->toBe('10.0000')
        ->and($courierReport['summary']['عهدة متبقية'])->toBe('0.0000');
    $totals = DB::table('journal_entry_lines')->selectRaw('SUM(debit) debit, SUM(credit) credit')->first();
    expect(bccomp((string) $totals->debit, (string) $totals->credit, 4))->toBe(0);
});

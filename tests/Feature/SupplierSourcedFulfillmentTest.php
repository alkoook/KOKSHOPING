<?php

use App\Enums\ExchangeRateType;
use App\Enums\OrderStatus;
use App\Livewire\Admin\Orders\Show as OrderShow;
use App\Livewire\Admin\Products\Form as ProductForm;
use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierAvailability;
use App\Models\SupplierProcurement;
use App\Models\SupplierQuantityReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ExchangeRateService;
use App\Services\OrderService;
use App\Services\StorefrontCart;
use App\Services\StorefrontOrderService;
use App\Services\SupplierFulfillmentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

function supplierCommerceFixture(string $quantity = '3.0000', string $mode = 'supplier_sourced'): array
{
    $product = Product::factory()->create(['fulfillment_mode' => $mode, 'track_inventory' => true, 'is_featured' => false]);
    $variant = ProductVariant::factory()->for($product)->create(['sku' => 'SUPPLIER-'.Str::upper(Str::random(8))]);
    $warehouse = Warehouse::factory()->create(['code' => 'MAIN-'.Str::upper(Str::random(4))]);
    $supplier = Supplier::factory()->create();
    $admin = User::factory()->create();
    foreach (['supplier_availability.manage', 'supplier_procurements.manage', 'orders.update', 'orders.view'] as $permissionName) {
        Permission::findOrCreate($permissionName, 'web');
    }
    $admin->givePermissionTo(['supplier_availability.manage', 'supplier_procurements.manage', 'orders.update', 'orders.view']);

    if ($mode === 'supplier_sourced') {
        app(SupplierFulfillmentService::class)->approveAvailability($variant, $admin, $quantity, 24, $supplier);
    }

    return [$product, $variant, $warehouse, $supplier, $admin];
}

function supplierCheckoutData(): array
{
    Setting::query()->firstOrCreate(
        ['key' => 'storefront.sham_cash_destination'],
        ['value' => 'TEST-ACCOUNT', 'type' => 'string', 'group' => 'storefront', 'is_public' => true],
    );
    $shippingMethod = ShippingMethod::query()->create([
        'name' => 'توصيل الاختبار',
        'is_active' => true,
    ]);
    $shippingArea = ShippingArea::query()->create([
        'shipping_method_id' => $shippingMethod->id,
        'name' => 'منطقة الاختبار',
        'price' => '5.0000',
        'currency_code' => 'USD',
        'is_active' => true,
    ]);

    return [
        'name' => 'Test Customer Name', 'phone' => '+963944123456', 'alternative_phone' => null,
        'region' => 'Damascus', 'city' => 'Damascus', 'area' => 'Mazzeh', 'address' => 'Testing street number 12',
        'landmark' => null, 'notes' => null, 'payment_reference' => 'SC-TEST-1234',
        'shipping_method_id' => $shippingMethod->id, 'shipping_area_id' => $shippingArea->id,
    ];
}

test('legacy products remain on legacy inventory availability without backfilled fulfillment classification', function () {
    [$product, $variant, $warehouse] = supplierCommerceFixture('3.0000', 'stock_owned');
    $product->update(['fulfillment_mode' => null]);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '2.0000', 'reserved_quantity' => '0.0000']);

    expect($product->refresh()->fulfillment_mode)->toBeNull()
        ->and($variant->fresh()->availableQuantity())->toBe('2.0000');
});

test('fulfillment mode cannot hide owned stock or orphan supplier order reservations', function () {
    [$stockProduct, $stockVariant, $warehouse] = supplierCommerceFixture('3.0000', 'stock_owned');
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $stockVariant->id, 'quantity' => '1.0000', 'reserved_quantity' => '0.0000']);
    expect(fn () => $stockProduct->update(['fulfillment_mode' => 'supplier_sourced']))->toThrow(DomainException::class);

    [$supplierProduct, $supplierVariant] = supplierCommerceFixture('2.0000');
    app(StorefrontOrderService::class)->place([$supplierVariant->id => 1], supplierCheckoutData(), (string) Str::uuid());
    expect(fn () => $supplierProduct->update(['fulfillment_mode' => 'stock_owned']))->toThrow(DomainException::class);
});

test('supplier sourced SKUs are blocked until approved and expired approvals block cart operations', function () {
    [, $variant] = supplierCommerceFixture();
    SupplierAvailability::query()->where('product_variant_id', $variant->id)->update(['status' => 'unavailable']);

    expect(fn () => app(StorefrontCart::class)->add($variant->id))->toThrow(DomainException::class);

    SupplierAvailability::query()->where('product_variant_id', $variant->id)->update(['status' => 'available', 'expires_at' => now()->subMinute()]);
    expect(fn () => app(StorefrontCart::class)->update($variant->id, 1))->toThrow(DomainException::class);
});

test('supplier checkout atomically reserves confirmed quantity without owned stock or stock movements', function () {
    [, $variant, $warehouse] = supplierCommerceFixture('2.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 2], supplierCheckoutData(), (string) Str::uuid());
    $availability = SupplierAvailability::query()->where('product_variant_id', $variant->id)->firstOrFail();

    expect($order->items)->toHaveCount(1)
        ->and(SupplierQuantityReservation::query()->where('order_item_id', $order->items->first()->id)->value('quantity'))->toBe('2.0000')
        ->and($availability->reserved_quantity)->toBe('2.0000')
        ->and(InventoryLevel::query()->where('product_variant_id', $variant->id)->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(InventoryLevel::query()->where('warehouse_id', $warehouse->id)->count())->toBe(0);
});

test('supplier sourced orders do not require an owned stock warehouse', function () {
    [, $variant, $warehouse] = supplierCommerceFixture('1.0000');
    $warehouse->delete();

    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], supplierCheckoutData(), (string) Str::uuid());

    expect($order->source_warehouse_id)->toBeNull()
        ->and(SupplierQuantityReservation::query()->where('order_item_id', $order->items->first()->id)->exists())->toBeTrue()
        ->and(InventoryLevel::query()->where('product_variant_id', $variant->id)->count())->toBe(0);
});

test('supplier quantity limit is enforced at checkout and failed checkout leaves no partial order', function () {
    [, $variant] = supplierCommerceFixture('1.0000');

    expect(fn () => app(StorefrontOrderService::class)->place([$variant->id => 2], supplierCheckoutData(), (string) Str::uuid()))
        ->toThrow(DomainException::class);

    expect(Order::query()->count())->toBe(0)
        ->and(SupplierQuantityReservation::query()->count())->toBe(0)
        ->and(SupplierAvailability::query()->where('product_variant_id', $variant->id)->value('reserved_quantity'))->toBe('0.0000');
});

test('cancelling a supplier sourced order releases its reservation without inventory changes', function () {
    [, $variant, , , $admin] = supplierCommerceFixture('3.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 2], supplierCheckoutData(), (string) Str::uuid());
    $reservation = SupplierQuantityReservation::query()->where('order_item_id', $order->items->first()->id)->firstOrFail();

    app(OrderService::class)->transition($order, OrderStatus::Cancelled, $admin);

    expect($reservation->refresh()->status)->toBe('released')
        ->and(SupplierAvailability::query()->where('product_variant_id', $variant->id)->value('reserved_quantity'))->toBe('0.0000')
        ->and(StockMovement::query()->count())->toBe(0);
});

test('supplier sourced order cannot ship after procurement evidence without an approved ownership and accounting path', function () {
    [, $variant, , $supplier, $admin] = supplierCommerceFixture('2.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 2], supplierCheckoutData(), (string) Str::uuid());
    $orders = app(OrderService::class);
    $orders->transition($order, OrderStatus::Confirmed, $admin);
    $orders->transition($order, OrderStatus::Processing, $admin);

    expect(fn () => $orders->transition($order, OrderStatus::Shipped, $admin))->toThrow(DomainException::class);
    expect($order->refresh()->status)->toBe(OrderStatus::Processing);

    app(SupplierFulfillmentService::class)->recordProcurement($order->items->first(), [
        'idempotency_key' => (string) Str::uuid(),
        'quantity' => '1.0000', 'unit_cost' => '8.0000', 'currency' => 'USD',
        'purchased_at' => now()->toDateTimeString(), 'supplier_id' => $supplier->id,
    ], $admin);

    expect(fn () => $orders->transition($order, OrderStatus::Shipped, $admin))->toThrow(DomainException::class);

    app(SupplierFulfillmentService::class)->recordProcurement($order->items->first(), [
        'idempotency_key' => (string) Str::uuid(),
        'quantity' => '1.0000', 'unit_cost' => '8.0000', 'currency' => 'USD',
        'purchased_at' => now()->toDateTimeString(), 'supplier_id' => $supplier->id,
    ], $admin);

    expect(fn () => $orders->transition($order, OrderStatus::Shipped, $admin))
        ->toThrow(DomainException::class, 'لا يمكن شحن الطلب المورّد من المورد بعد');

    expect($order->refresh()->status)->toBe(OrderStatus::Processing)
        ->and($order->salesInvoice()->exists())->toBeFalse()
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(DB::table('journal_entries')->count())->toBe(0)
        ->and(DB::table('purchase_invoices')->count())->toBe(0);
});

test('a previously shipped supplier sourced order cannot be delivered without creating an unvalued invoice', function () {
    [, $variant, , $supplier, $admin] = supplierCommerceFixture('1.0000');
    Permission::findOrCreate('sales.create', 'web');
    $admin->givePermissionTo('sales.create');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], supplierCheckoutData(), (string) Str::uuid());
    app(SupplierFulfillmentService::class)->recordProcurement($order->items->first(), [
        'idempotency_key' => (string) Str::uuid(),
        'quantity' => '1.0000', 'unit_cost' => '8.0000', 'currency' => 'USD',
        'purchased_at' => now()->toDateTimeString(), 'supplier_id' => $supplier->id,
    ], $admin);
    $order->update(['status' => OrderStatus::Shipped]);

    expect(fn () => app(OrderService::class)->transition($order, OrderStatus::Delivered, $admin))
        ->toThrow(DomainException::class, 'لا يمكن شحن الطلب المورّد من المورد بعد');

    expect($order->refresh()->status)->toBe(OrderStatus::Shipped)
        ->and($order->salesInvoice()->exists())->toBeFalse()
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(DB::table('journal_entries')->count())->toBe(0);
});

test('cancelling a supplier order with recorded procurement requires reconciliation instead of silently losing its evidence', function () {
    [, $variant, , $supplier, $admin] = supplierCommerceFixture('1.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], supplierCheckoutData(), (string) Str::uuid());
    $procurement = app(SupplierFulfillmentService::class)->recordProcurement($order->items->first(), [
        'idempotency_key' => (string) Str::uuid(),
        'quantity' => '1.0000', 'unit_cost' => '8.0000', 'currency' => 'USD',
        'purchased_at' => now()->toDateTimeString(), 'supplier_id' => $supplier->id,
    ], $admin);

    expect(fn () => app(OrderService::class)->transition($order, OrderStatus::Cancelled, $admin))
        ->toThrow(DomainException::class, 'لا يمكن إلغاء طلب سُجّل له شراء من المورد');

    expect($order->refresh()->status)->toBe(OrderStatus::Pending)
        ->and($procurement->fresh()->exists)->toBeTrue()
        ->and($order->items->first()->supplierReservation()->first()->status)->toBe('fulfilled')
        ->and(DB::table('journal_entries')->count())->toBe(0);
});

test('actual supplier procurement preserves original currency and consumes only supplier reservation', function () {
    [, $variant, , $supplier, $admin] = supplierCommerceFixture('3.0000');
    Currency::query()->whereKey('USD')->update(['is_active' => true]);
    AccountingConfiguration::query()->firstOrCreate(['singleton_key' => 1], ['functional_currency_code' => 'USD']);
    $order = app(StorefrontOrderService::class)->place([$variant->id => 2], supplierCheckoutData(), (string) Str::uuid());
    $item = $order->items->first();

    $procurementData = [
        'idempotency_key' => (string) Str::uuid(),
        'quantity' => '1.0000', 'unit_cost' => '12.3456', 'currency' => 'USD',
        'purchased_at' => now()->toDateTimeString(), 'supplier_id' => $supplier->id,
        'reference' => 'REAL-RECEIPT-1', 'receipt_path' => null, 'notes' => 'Purchased for this customer order.',
    ];
    $procurement = app(SupplierFulfillmentService::class)->recordProcurement($item, $procurementData, $admin);
    $duplicate = app(SupplierFulfillmentService::class)->recordProcurement($item, $procurementData, $admin);

    expect($procurement->refresh()->original_unit_cost)->toBe('12.3456')
        ->and($procurement->functional_unit_cost)->toBe('12.3456')
        ->and($procurement->original_currency)->toBe('USD')
        ->and($procurement->supplier_id)->toBe($supplier->id)
        ->and($duplicate->is($procurement))->toBeTrue()
        ->and(SupplierProcurement::query()->where('order_item_id', $item->id)->count())->toBe(1)
        ->and($item->supplierReservation()->first()->consumed_quantity)->toBe('1.0000')
        ->and(SupplierAvailability::query()->where('product_variant_id', $variant->id)->value('confirmed_quantity'))->toBe('2.0000')
        ->and(InventoryLevel::query()->where('product_variant_id', $variant->id)->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(DB::table('purchase_invoices')->count())->toBe(0);
});

test('estimated supplier quotation remains separate from actual procurement records', function () {
    [, $variant, , , $admin] = supplierCommerceFixture();
    Currency::query()->whereKey('USD')->update(['is_active' => true]);
    app(SupplierFulfillmentService::class)->approveAvailability($variant, $admin, '3.0000', 24, null, '9.5000', 'USD');

    expect(SupplierAvailability::query()->where('product_variant_id', $variant->id)->value('estimated_unit_cost'))->toBe('9.5000')
        ->and(SupplierProcurement::query()->count())->toBe(0)
        ->and(DB::table('purchase_invoices')->count())->toBe(0);
});

test('supplier availability is enforced at the purchasable variant level', function () {
    [$product, $availableVariant, , $supplier, $admin] = supplierCommerceFixture('1.0000');
    $unapprovedVariant = ProductVariant::factory()->for($product)->create(['sku' => 'UNAPPROVED-'.Str::upper(Str::random(6)), 'option_signature' => 'second']);
    app(SupplierFulfillmentService::class)->markUnavailable($availableVariant, $admin);

    expect($availableVariant->fresh()->availableQuantity())->toBe('0.0000')
        ->and($unapprovedVariant->availableQuantity())->toBe('0.0000')
        ->and(SupplierAvailability::query()->where('product_variant_id', $unapprovedVariant->id)->exists())->toBeFalse();
});

test('old SYP procurement preserves denomination while normalizing only the stored functional equivalent', function () {
    [, $variant, , $supplier, $admin] = supplierCommerceFixture('1.0000');
    AccountingConfiguration::query()->firstOrCreate(['singleton_key' => 1], ['functional_currency_code' => 'SYP']);
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], supplierCheckoutData(), (string) Str::uuid());

    expect(fn () => app(SupplierFulfillmentService::class)->recordProcurement($order->items->first(), [
        'idempotency_key' => (string) Str::uuid(),
        'quantity' => '1.0000', 'unit_cost' => '1000.0000', 'currency' => 'SYP', 'denomination' => 'old',
        'purchased_at' => now()->toDateTimeString(), 'supplier_id' => $supplier->id,
    ], $admin))->toThrow(DomainException::class, 'الليرة السورية الحالية');
    $procurement = SupplierProcurement::query()->create([
        'idempotency_key' => (string) Str::uuid(), 'order_item_id' => $order->items->first()->id, 'product_variant_id' => $variant->id,
        'supplier_id' => $supplier->id, 'quantity' => '1.0000', 'original_unit_cost' => '1000.0000', 'original_currency' => 'SYP',
        'syp_denomination' => 'old', 'functional_unit_cost' => '10.0000', 'functional_currency' => 'SYP',
        'exchange_rate_snapshot' => '1.000000000000', 'purchased_at' => now(), 'recorded_by' => $admin->id,
    ]);

    expect($procurement->original_unit_cost)->toBe('1000.0000')
        ->and($procurement->syp_denomination)->toBe('old')
        ->and($procurement->functional_unit_cost)->toBe('10.0000')
        ->and($procurement->exchange_rate_snapshot)->toBe('1.000000000000');
});

test('supplier procurement snapshots the historical accounting exchange rate when available', function () {
    [, $variant, , $supplier, $admin] = supplierCommerceFixture('1.0000');
    AccountingConfiguration::query()->firstOrCreate(['singleton_key' => 1], ['functional_currency_code' => 'USD']);
    Permission::findOrCreate('accounting.exchange-rates.manage', 'web');
    $admin->givePermissionTo('accounting.exchange-rates.manage');
    $rate = app(ExchangeRateService::class)->record('SYP', 'USD', '0.020000000000', ExchangeRateType::Accounting, '2025-01-01', 'Test fixture rate', $admin);
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], supplierCheckoutData(), (string) Str::uuid());

    $procurement = app(SupplierFulfillmentService::class)->recordProcurement($order->items->first(), [
        'idempotency_key' => (string) Str::uuid(), 'quantity' => '1.0000', 'unit_cost' => '10.0000',
        'currency' => 'SYP', 'denomination' => 'new', 'purchased_at' => '2025-01-02 10:00:00',
        'supplier_id' => $supplier->id,
    ], $admin);

    expect($procurement->original_unit_cost)->toBe('10.0000')
        ->and($procurement->original_currency)->toBe('SYP')
        ->and($procurement->functional_unit_cost)->toBe('0.2000')
        ->and($procurement->exchange_rate_id)->toBe($rate->id)
        ->and($procurement->exchange_rate_snapshot)->toBe('0.020000000000');
});

test('users without supplier availability permission cannot approve supplier stock', function () {
    [, $variant] = supplierCommerceFixture();

    expect(fn () => app(SupplierFulfillmentService::class)->approveAvailability($variant, User::factory()->create(), '5.0000'))
        ->toThrow(HttpException::class);
});

test('admin product and order views render supplier availability and procurement controls', function () {
    [$product, $variant, , $supplier, $admin] = supplierCommerceFixture();
    Permission::findOrCreate('products.update', 'web');
    $admin->givePermissionTo('products.update');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], supplierCheckoutData(), (string) Str::uuid());

    Livewire::actingAs($admin)->test(ProductForm::class, ['product' => $product])
        ->assertSee('اعتماد توفر المورد لكل SKU')
        ->assertSet('availabilityInputs.'.$variant->id.'.supplier_id', $supplier->id)
        ->assertSee('تأكيد/تحديث التوفر');
    Livewire::actingAs($admin)->test(OrderShow::class, ['order' => $order])
        ->assertSee('توريد من المورد')
        ->assertSee('تسجيل الشراء الفعلي');
});

test('supplier procurement form initializes its date and reports invalid dates in Arabic', function () {
    [, $variant, , , $admin] = supplierCommerceFixture('1.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], supplierCheckoutData(), (string) Str::uuid());
    $itemId = $order->items->first()->id;

    Livewire::actingAs($admin)->test(OrderShow::class, ['order' => $order])
        ->assertSet("procurementInputs.{$itemId}.purchased_at", now()->format('Y-m-d\TH:i'))
        ->assertSee('محجوز لدى المورد')
        ->set("procurementInputs.{$itemId}.purchased_at", 'not-a-date')
        ->call('recordSupplierProcurement', $itemId)
        ->assertHasErrors(["procurementInputs.{$itemId}.purchased_at" => 'date_format'])
        ->assertSee('أدخل تاريخ الشراء ووقته بصيغة صحيحة.');
});

test('private supplier receipts are only downloadable by users with order view permission', function () {
    [, $variant, , $supplier, $admin] = supplierCommerceFixture('1.0000');
    Currency::query()->whereKey('USD')->update(['is_active' => true]);
    AccountingConfiguration::query()->firstOrCreate(['singleton_key' => 1], ['functional_currency_code' => 'USD']);
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], supplierCheckoutData(), (string) Str::uuid());
    Storage::disk('local')->put('supplier-receipts/private.pdf', '%PDF-1.4 test');
    $procurement = app(SupplierFulfillmentService::class)->recordProcurement($order->items->first(), [
        'idempotency_key' => (string) Str::uuid(),
        'quantity' => '1.0000', 'unit_cost' => '2.0000', 'currency' => 'USD', 'purchased_at' => now()->toDateTimeString(),
        'supplier_id' => $supplier->id, 'receipt_path' => 'supplier-receipts/private.pdf',
    ], $admin);

    $this->actingAs(User::factory()->create())->get(route('admin.supplier-procurements.receipt', $procurement))->assertForbidden();
    $this->actingAs($admin)->get(route('admin.supplier-procurements.receipt', $procurement))->assertOk();
});

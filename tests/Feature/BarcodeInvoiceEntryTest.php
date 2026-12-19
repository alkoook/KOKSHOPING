<?php

use App\Enums\AttributeType;
use App\Enums\DocumentStatus;
use App\Livewire\Admin\SalesInvoices\Form;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AdministrativeProductLookupService;
use App\Services\InvoiceCreationService;
use App\Services\PurchaseInvoiceService;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\PurchaseInvoiceAccountingTestContext;
use Tests\Support\SalesInvoiceAccountingTestContext;

it('looks up active variants by name, SKU, barcode and variant attribute', function (): void {
    $variant = ProductVariant::factory()->create(['sku' => 'LOOKUP-SKU', 'barcode' => 'LOOKUP-123']);
    $attribute = Attribute::query()->create([
        'name' => 'Color',
        'code' => 'color',
        'type' => AttributeType::Select,
        'is_filterable' => true,
        'is_variant_axis' => true,
    ]);
    $option = AttributeOption::query()->create([
        'attribute_id' => $attribute->id,
        'label' => 'Midnight Blue',
        'code' => 'midnight-blue',
        'is_active' => true,
    ]);
    $variant->options()->attach($option);
    $lookup = app(AdministrativeProductLookupService::class);

    expect($lookup->search($variant->product->name)->modelKeys())->toContain($variant->id)
        ->and($lookup->search('LOOKUP-SKU')->modelKeys())->toContain($variant->id)
        ->and($lookup->search('LOOKUP-123')->modelKeys())->toContain($variant->id)
        ->and($lookup->search('Midnight Blue')->modelKeys())->toContain($variant->id)
        ->and($lookup->findByScannedCode('LOOKUP-123')->is($variant))->toBeTrue();
});

it('adds an exact scanned barcode before a highlighted search result and preserves existing sale lines', function (): void {
    $actor = User::factory()->create();
    SalesInvoiceAccountingTestContext::configure($actor);
    $first = ProductVariant::factory()->for(Product::factory()->create(['name' => 'Keyboard product']))->create(['barcode' => 'KEYBOARD-ONE', 'sku' => 'KB-ONE']);
    $second = ProductVariant::factory()->for(Product::factory()->create(['name' => 'Keyboard product']))->create(['barcode' => 'KEYBOARD-TWO', 'sku' => 'KB-TWO']);

    Livewire::actingAs($actor)->test(Form::class)
        ->call('submitProductSearch', 'Keyboard product', 1)
        ->assertSet('lines.0.variant_id', $second->id)
        ->call('submitProductSearch', 'KEYBOARD-ONE', 1)
        ->assertSet('lines.1.variant_id', $first->id)
        ->assertSet('variantSearch', '')
        ->call('submitProductSearch', 'KEYBOARD-ONE', 0)
        ->assertSet('lines.1.quantity', '2.0000');
});

it('keeps purchase lines unchanged when a keyboard search has no matching variant', function (): void {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);

    Livewire::actingAs($actor)->test(App\Livewire\Admin\PurchaseInvoices\Form::class)
        ->call('submitProductSearch', 'NOT-A-BARCODE', 0)
        ->assertHasErrors(['variantSearch'])
        ->assertSet('lines', []);
});

it('scans sales items into draft lines without changing inventory and preserves distinct prices', function (): void {
    $actor = User::factory()->create();
    SalesInvoiceAccountingTestContext::configure($actor);
    $variant = ProductVariant::factory()->create(['barcode' => 'SALE-SCAN-1', 'price' => '20.0000']);
    $warehouse = Warehouse::factory()->create();
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '7.0000',
    ]);

    Livewire::actingAs($actor)
        ->test(Form::class)
        ->set('warehouseId', $warehouse->id)
        ->set('barcodeInput', 'SALE-SCAN-1')
        ->call('scanBarcode')
        ->assertSet('lines.0.quantity', '1.0000')
        ->set('lines.0.unit_price', '18.0000')
        ->set('barcodeInput', 'SALE-SCAN-1')
        ->call('scanBarcode')
        ->assertSet('lines.1.quantity', '1.0000')
        ->set('barcodeInput', 'SALE-SCAN-1')
        ->call('scanBarcode')
        ->assertSet('lines.1.quantity', '2.0000')
        ->call('save')
        ->assertHasNoErrors();

    $invoice = SalesInvoice::query()->latest('id')->firstOrFail();
    $invoice->load('items');

    expect($invoice->items)->toHaveCount(2)
        ->and($invoice->items->pluck('unit_price')->all())->toBe(['18.0000', '20.0000'])
        ->and($invoice->items->pluck('quantity')->all())->toBe(['1.0000', '2.0000'])
        ->and($invoice->status->value)->toBe('draft')
        ->and($level->fresh()->quantity)->toBe('7.0000')
        ->and(StockMovement::query()->count())->toBe(0);
});

it('scans purchase items into draft lines without changing inventory and preserves distinct costs', function (): void {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);
    $supplier = Supplier::factory()->create();
    $variant = ProductVariant::factory()->create(['barcode' => 'PURCHASE-SCAN-1', 'cost' => '9.0000']);
    $warehouse = Warehouse::factory()->create();
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '3.0000',
    ]);

    Livewire::actingAs($actor)
        ->test(App\Livewire\Admin\PurchaseInvoices\Form::class)
        ->set('supplierId', $supplier->id)
        ->set('warehouseId', $warehouse->id)
        ->set('barcodeInput', 'PURCHASE-SCAN-1')
        ->call('scanBarcode')
        ->assertSet('lines.0.quantity', '1.0000')
        ->set('lines.0.unit_cost', '8.0000')
        ->set('barcodeInput', 'PURCHASE-SCAN-1')
        ->call('scanBarcode')
        ->assertSet('lines.1.quantity', '1.0000')
        ->set('barcodeInput', 'PURCHASE-SCAN-1')
        ->call('scanBarcode')
        ->assertSet('lines.1.quantity', '2.0000');

    Livewire::actingAs($actor)
        ->test(App\Livewire\Admin\PurchaseInvoices\Form::class)
        ->set('supplierId', $supplier->id)
        ->set('warehouseId', $warehouse->id)
        ->set('barcodeInput', 'PURCHASE-SCAN-1')
        ->call('scanBarcode')
        ->set('lines.0.unit_cost', '8.0000')
        ->set('barcodeInput', 'PURCHASE-SCAN-1')
        ->call('scanBarcode')
        ->set('lines.1.unit_cost', '9.0000')
        ->set('barcodeInput', 'PURCHASE-SCAN-1')
        ->call('scanBarcode')
        ->call('save')
        ->assertHasNoErrors();

    $invoice = PurchaseInvoice::query()->latest('id')->firstOrFail();
    $invoice->load('items');

    expect($invoice->items)->toHaveCount(2)
        ->and($invoice->items->pluck('unit_cost')->all())->toBe(['8.0000', '9.0000'])
        ->and($invoice->items->pluck('quantity')->all())->toBe(['1.0000', '2.0000'])
        ->and($invoice->status->value)->toBe('draft')
        ->and($level->fresh()->quantity)->toBe('3.0000')
        ->and(StockMovement::query()->count())->toBe(0);
});

it('validates barcode uniqueness when managing a product variant', function (): void {
    $actor = User::factory()->create();
    Permission::findOrCreate('products.update', 'web');
    $actor->givePermissionTo('products.update');
    $first = ProductVariant::factory()->create(['barcode' => 'UNIQUE-BARCODE-1']);
    $second = ProductVariant::factory()->create(['barcode' => 'UNIQUE-BARCODE-2']);

    Livewire::actingAs($actor)
        ->test(App\Livewire\Admin\Products\Form::class, ['product' => $first->product])
        ->set("variantBarcodes.{$first->id}", 'UPDATED-BARCODE')
        ->call('saveVariantBarcode', $first->id)
        ->assertHasNoErrors();

    expect($first->fresh()->barcode)->toBe('UPDATED-BARCODE');

    Livewire::actingAs($actor)
        ->test(App\Livewire\Admin\Products\Form::class, ['product' => $first->product])
        ->set("variantBarcodes.{$first->id}", 'UNIQUE-BARCODE-2')
        ->call('saveVariantBarcode', $first->id)
        ->assertHasErrors('barcode');
});

it('saves the product barcode on its default variant and rejects duplicate codes', function (): void {
    $actor = User::factory()->create();
    Permission::findOrCreate('products.update', 'web');
    $actor->givePermissionTo('products.update');
    $variant = ProductVariant::factory()->create();
    $conflictingVariant = ProductVariant::factory()->create(['barcode' => 'ALREADY-USED']);

    Livewire::actingAs($actor)
        ->test(App\Livewire\Admin\Products\Form::class, ['product' => $variant->product])
        ->set('defaultVariantBarcode', 'PRODUCT-DEFAULT-1')
        ->call('save')
        ->assertHasNoErrors();

    expect($variant->fresh()->barcode)->toBe('PRODUCT-DEFAULT-1');

    Livewire::actingAs($actor)
        ->test(App\Livewire\Admin\Products\Form::class, ['product' => $variant->product])
        ->set('defaultVariantBarcode', $conflictingVariant->barcode)
        ->call('save')
        ->assertHasErrors('defaultVariantBarcode');
});

it('posts and safely cancels repeated purchase lines with historical line costs', function (): void {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);
    $supplier = Supplier::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '5.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '0.0000',
    ]);
    $invoice = app(InvoiceCreationService::class)->createPurchase(
        $supplier,
        $warehouse,
        today()->toDateString(),
        'USD',
        [
            ['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_cost' => '8.0000'],
            ['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_cost' => '9.0000'],
        ],
        $actor,
    );

    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    $invoice->refresh()->load('items');

    expect($invoice->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->items->pluck('unit_cost')->all())->toBe(['8.0000', '9.0000'])
        ->and($variant->fresh()->cost)->toBe('9.0000')
        ->and(bccomp((string) $invoice->posting_cost_snapshot['variants'][(string) $variant->id]['before'], '5.0000', 4))->toBe(0)
        ->and($invoice->posting_cost_snapshot['variants'][(string) $variant->id]['after'])->toBe('9.0000')
        ->and($level->fresh()->quantity)->toBe('2.0000');

    app(PurchaseInvoiceService::class)->cancel($invoice, $actor, 'Cancel duplicate line test');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Cancelled)
        ->and($variant->fresh()->cost)->toBeNull()
        ->and($level->fresh()->quantity)->toBe('0.0000');
});

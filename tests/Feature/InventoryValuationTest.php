<?php

use App\Enums\AccountType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\InventoryMovementType;
use App\Enums\NormalBalance;
use App\Livewire\Admin\Inventory\Index;
use App\Models\Account;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\InventoryOpening;
use App\Models\JournalEntry;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\InventoryLayerService;
use App\Services\InventoryService;
use App\Services\InventoryValuationService;
use App\Services\InvoiceCreationService;
use App\Services\PurchaseInvoiceService;
use App\Services\SalesInvoiceService;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use Spatie\Permission\Models\Permission;
use Tests\Support\PurchaseInvoiceAccountingTestContext;
use Tests\Support\SalesInvoiceAccountingTestContext;

function valuationPurchaseFixture(User $actor, string $startingQuantity = '0.0000'): array
{
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['track_inventory' => true]);
    $variant->product->update(['track_inventory' => true, 'fulfillment_mode' => null]);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => $startingQuantity,
        'reserved_quantity' => '0.0000',
    ]);
    $invoice = PurchaseInvoice::factory()->for(Supplier::factory())->for($warehouse)->for($actor, 'creator')->create([
        'currency' => 'USD',
        'subtotal' => '30.0000',
        'grand_total' => '30.0000',
        'discount_total' => '0.0000',
        'tax_total' => '0.0000',
        'shipping_total' => '0.0000',
    ]);

    foreach ([1, 2] as $index) {
        $invoice->items()->create([
            'product_variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'sku' => $variant->sku,
            'quantity' => '1.0000',
            'unit_cost' => $index === 1 ? '10.0000' : '20.0000',
            'discount_total' => '0.0000',
            'tax_total' => '0.0000',
            'line_total' => $index === 1 ? '10.0000' : '20.0000',
        ]);
    }

    return [$invoice, $level, $variant];
}

function valuationOpeningAccount(): Account
{
    return Account::query()->create([
        'code' => 'T-3000', 'name' => 'Opening equity', 'type' => AccountType::Equity,
        'normal_balance' => NormalBalance::Credit, 'is_active' => true,
        'allows_posting' => true, 'is_control_account' => false,
    ]);
}

it('records a verified opening as a balanced immutable journal and replays only the identical request', function () {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);
    foreach (['inventory.adjust', 'accounting.accounts.manage', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    [, $level] = valuationPurchaseFixture($actor, '3.0000');
    $equity = valuationOpeningAccount();
    $key = (string) Uuid::uuid4();
    $service = app(InventoryValuationService::class);

    $opening = $service->open($level, '3.0000', '7.0000', $equity, $actor, today()->toDateString(), 'جرد وتكلفة افتتاحية مثبتة للاختبار', $key);
    $replayed = $service->open($level, '3.0000', '7.0000', $equity, $actor, today()->toDateString(), 'جرد وتكلفة افتتاحية مثبتة للاختبار', $key);

    expect($replayed->id)->toBe($opening->id)
        ->and($level->fresh()->valuation_quantity)->toBe('3.0000')
        ->and($level->fresh()->valuation_value)->toBe('21.0000')
        ->and(InventoryOpening::query()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and($opening->journalEntry->lines()->sum('debit'))->toEqual('21.0000')
        ->and($opening->journalEntry->lines()->sum('credit'))->toEqual('21.0000');

    expect($service->reconcile()['matched'])->toBeTrue();

    expect(fn () => $service->open($level, '3.0000', '8.0000', $equity, $actor, today()->toDateString(), 'جرد وتكلفة افتتاحية مثبتة للاختبار', $key))
        ->toThrow(DomainException::class);
    expect(fn () => $opening->update(['functional_value' => '1.0000']))->toThrow(DomainException::class);
});

it('values repeated invoice lines for one variant and reverses the receipt only while no later stock movement exists', function () {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);
    [$invoice, $level, $variant] = valuationPurchaseFixture($actor);
    $service = app(PurchaseInvoiceService::class);

    $service->post($invoice, $actor, true);
    expect($level->fresh()->valuation_quantity)->toBe('2.0000')
        ->and($level->fresh()->valuation_value)->toBe('30.0000')
        ->and($variant->stockMovements()->where('type', 'purchase')->whereNotNull('functional_value_change')->count())->toBe(2);

    $service->cancel($invoice, $actor, 'اختبار عكس الاستلام المتعدد');
    expect($level->fresh()->valuation_quantity)->toBe('0.0000')
        ->and($level->fresh()->valuation_value)->toBe('0.0000')
        ->and($variant->stockMovements()->where('type', 'purchase_return')->whereNotNull('functional_value_change')->count())->toBe(2);
});

it('blocks receiving into an unverified historical quantity without changing inventory or accounting', function () {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);
    [$invoice, $level] = valuationPurchaseFixture($actor, '5.0000');

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'الرصيد السابق غير مقوّم');
    expect($level->fresh()->quantity)->toBe('5.0000')
        ->and($level->fresh()->valuation_value)->toBeNull()
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('allows authorized opening approval from inventory while refusing an unauthorized user', function () {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);
    foreach (['inventory.adjust', 'accounting.accounts.manage', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    [, $level] = valuationPurchaseFixture($actor, '3.0000');
    $equity = valuationOpeningAccount();

    Livewire::actingAs($actor)->test(Index::class)
        ->call('openValuation', $level->id)
        ->set('openingUnitCost', '7.0000')
        ->set('openingAccountId', (string) $equity->id)
        ->set('openingNote', 'محضر جرد موثق برقم اختبار 123')
        ->call('approveOpening')
        ->assertHasNoErrors();

    expect($level->fresh()->valuation_value)->toBe('21.0000');
    Livewire::actingAs(User::factory()->create())->test(Index::class)
        ->call('openValuation', $level->id)
        ->assertForbidden();
});

it('moves the exact historical FIFO layer value between warehouses without changing total inventory asset', function () {
    $actor = User::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['track_inventory' => true]);
    InventoryLevel::query()->create([
        'warehouse_id' => $source->id, 'product_variant_id' => $variant->id,
        'quantity' => '3.0000', 'valuation_quantity' => '3.0000',
        'valuation_value' => '10.0000', 'valuation_currency_code' => 'USD',
    ]);
    $receipt = StockMovement::query()->create([
        'warehouse_id' => $source->id, 'product_variant_id' => $variant->id,
        'type' => InventoryMovementType::Purchase, 'quantity_change' => '3.0000',
        'quantity_before' => '0.0000', 'quantity_after' => '3.0000', 'occurred_at' => now(),
    ]);
    app(InventoryLayerService::class)->receive($receipt, '10.0000', 'USD');
    $movements = app(InventoryService::class)->transfer($variant, $source, $destination, '1.0000', $actor, 'نقل تجريبي مقوّم', (string) Uuid::uuid4());
    $sourceLevel = InventoryLevel::query()->where('warehouse_id', $source->id)->firstOrFail();
    $destinationLevel = InventoryLevel::query()->where('warehouse_id', $destination->id)->firstOrFail();

    expect($sourceLevel->valuation_value)->toBe('6.6667')
        ->and($destinationLevel->valuation_value)->toBe('3.3333')
        ->and($movements['out']->functional_value_change)->toBe('-3.3333')
        ->and($movements['in']->functional_value_change)->toBe('3.3333')
        ->and(bcadd($sourceLevel->valuation_value, $destinationLevel->valuation_value, 4))->toBe('10.0000');

    expect(fn () => $movements['out']->update(['quantity_change' => '-2.0000']))->toThrow(DomainException::class);
    expect(fn () => $movements['out']->delete())->toThrow(DomainException::class);
});

it('reconciles purchase acquisition and a FIFO sale with the inventory ledger', function () {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);
    SalesInvoiceAccountingTestContext::configure($actor);
    [$purchase, $level, $variant] = valuationPurchaseFixture($actor);

    app(PurchaseInvoiceService::class)->post($purchase, $actor, true);
    $sale = app(InvoiceCreationService::class)->createSale(
        Customer::factory()->create(), $purchase->warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '25.0000']], $actor,
    );
    app(SalesInvoiceService::class)->post($sale, $actor, true);
    $reconciliation = app(InventoryValuationService::class)->reconcile();

    expect($level->fresh()->valuation_quantity)->toBe('1.0000')
        ->and($level->fresh()->valuation_value)->toBe('20.0000')
        ->and($sale->fresh()->cost_total)->toBe('10.0000')
        ->and($sale->fresh()->profit_total)->toBe('15.0000')
        ->and($reconciliation['stock_value'])->toBe('20.0000')
        ->and($reconciliation['ledger_value'])->toBe('20.0000')
        ->and($reconciliation['matched'])->toBeTrue();
});

it('posts valued damage and loss atomically at FIFO historical cost and rejects a conflicting replay', function () {
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);
    foreach (['inventory.adjust', 'accounting.accounts.manage', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $lossAccount = Account::query()->create([
        'code' => 'T-5900', 'name' => 'خسائر المخزون', 'type' => AccountType::Expense,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'allows_posting' => true, 'is_control_account' => false,
    ]);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::InventoryLossesAndAdjustments->value, $lossAccount->id, $actor);
    [$purchase, $level, $variant] = valuationPurchaseFixture($actor);
    app(PurchaseInvoiceService::class)->post($purchase, $actor, true);
    $key = (string) Uuid::uuid4();

    $movement = app(InventoryValuationService::class)->writeOff($variant, $purchase->warehouse, '1.0000', InventoryMovementType::Damage, 'محضر تلف موثق', $actor, $key);
    $replayed = app(InventoryValuationService::class)->writeOff($variant, $purchase->warehouse, '1.0000', InventoryMovementType::Damage, 'محضر تلف موثق', $actor, $key);

    expect($replayed->id)->toBe($movement->id)
        ->and($movement->functional_value_change)->toBe('-10.0000')
        ->and($level->fresh()->quantity)->toBe('1.0000')
        ->and($level->fresh()->valuation_value)->toBe('20.0000')
        ->and(app(InventoryValuationService::class)->reconcile()['matched'])->toBeTrue();
    expect(fn () => app(InventoryValuationService::class)->writeOff($variant, $purchase->warehouse, '2.0000', InventoryMovementType::Damage, 'محضر تلف موثق', $actor, $key))
        ->toThrow(DomainException::class);

    Livewire::actingAs($actor)->test(Index::class)
        ->call('openAdjustment', $variant->id, $purchase->warehouse_id)
        ->set('movementType', 'loss')
        ->set('quantityChange', '-1.0000')
        ->set('adjustmentNotes', 'محضر فقد موثق')
        ->call('adjust')
        ->assertHasNoErrors();
    expect($level->fresh()->quantity)->toBe('0.0000')
        ->and($level->fresh()->valuation_value)->toBe('0.0000');
});

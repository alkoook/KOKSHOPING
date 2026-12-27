<?php

use App\Enums\DocumentStatus;
use App\Enums\PaymentMethod;
use App\Livewire\Admin\PurchaseInvoices\Index as PurchaseIndex;
use App\Livewire\Admin\SalesInvoices\Index as SaleIndex;
use App\Models\AuditLog;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\PurchaseInvoiceService;
use App\Services\SalesInvoiceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;

dataset('invoice deletion types', [
    'sale' => [SalesInvoice::class, SalesInvoiceService::class, SaleIndex::class, 'sales.create', 'sales_invoice', 'unit_price'],
    'purchase' => [PurchaseInvoice::class, PurchaseInvoiceService::class, PurchaseIndex::class, 'purchases.create', 'purchase_invoice', 'unit_cost'],
]);

test('authorized operators can delete only clean unposted invoices and retain an audit record', function (string $model, string $service, string $component, string $permission, string $event, string $priceField, DocumentStatus $status): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    $invoice = $model::factory()->create(['status' => DocumentStatus::Draft, 'posted_at' => null]);
    $variant = ProductVariant::factory()->create();
    $item = $invoice->items()->create([
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '1.0000',
        $priceField => '10.0000',
        'line_total' => '10.0000',
    ]);
    $invoice->update(['status' => $status]);

    Livewire::actingAs($actor)->test($component)->call('delete', $invoice->id)->assertHasNoErrors();

    $this->assertModelMissing($invoice);
    $this->assertModelMissing($item);
    $this->assertDatabaseHas('audit_logs', [
        'event' => $event.'.deleted', 'actor_id' => $actor->id,
        'subject_type' => $invoice->getMorphClass(), 'subject_id' => $invoice->id,
    ]);
    $this->assertDatabaseCount('journal_entries', 0);
    $this->assertDatabaseCount('stock_movements', 0);
    $this->assertDatabaseCount('payments', 0);
})->with('invoice deletion types')->with([
    'draft' => [DocumentStatus::Draft],
    'cancelled without posting' => [DocumentStatus::Cancelled],
]);

test('invoice deletion and archiving reject unauthorized callers at both boundaries', function (string $model, string $service, string $component, string $permission, string $event, string $priceField, string $action): void {
    Permission::findOrCreate($permission, 'web');
    $actor = User::factory()->create();
    $invoice = $model::factory()->create();

    expect(fn () => app($service)->{$action}($invoice, $actor))->toThrow(DomainException::class);
    Livewire::actingAs($actor)->test($component)->call($action, $invoice->id)->assertForbidden();

    $this->assertModelExists($invoice);
    expect($invoice->fresh()->archived_at)->toBeNull();
    $this->assertDatabaseMissing('audit_logs', ['event' => $event.'.'.$action.'d', 'subject_id' => $invoice->id]);
})->with('invoice deletion types')->with(['delete', 'archive']);

test('a cancelled invoice that was previously posted cannot be deleted', function (string $model, string $service, string $component, string $permission, string $event, string $priceField): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    $invoice = $model::factory()->create(['status' => DocumentStatus::Cancelled, 'posted_at' => now()]);

    expect(fn () => app($service)->delete($invoice, $actor))
        ->toThrow(DomainException::class, 'لا يمكن حذف فاتورة سبق اعتمادها');

    $this->assertModelExists($invoice);
})->with('invoice deletion types');

test('draft invoices cannot be hidden by archiving', function (string $model, string $service, string $component, string $permission, string $event, string $priceField): void {
    $actor = User::factory()->create();
    $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    $invoice = $model::factory()->create();

    expect(fn () => app($service)->archive($invoice, $actor))
        ->toThrow(DomainException::class, 'لا يمكن أرشفة مسودة');

    expect($invoice->fresh()->archived_at)->toBeNull();
})->with('invoice deletion types');

test('archiving paid sales and partially paid purchases preserves FIFO and every financial record', function (): void {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '10.0000']);
    $creation = app(InvoiceCreationService::class);
    $purchases = app(PurchaseInvoiceService::class);
    $sales = app(SalesInvoiceService::class);
    $purchase = $creation->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD', [
        ['variant_id' => $variant->id, 'quantity' => '5.0000', 'unit_cost' => '4.0000'],
    ], $actor);
    $purchases->post($purchase, $actor, true);
    $sale = $creation->createSale(null, $warehouse, today()->toDateString(), 'USD', [
        ['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '10.0000'],
    ], $actor);
    $sales->postDirectPaid($sale, $context['usd_cash'], PaymentMethod::Cash, $actor, true, (string) Str::uuid());
    app(PaymentService::class)->registerInvoicePayment($purchase, $context['usd_cash'], '5.0000', PaymentMethod::Cash, $actor, now()->toDateTimeString(), (string) Str::uuid());
    $tables = [
        'journal_entries', 'journal_entry_lines', 'inventory_levels', 'stock_movements',
        'inventory_cost_layers', 'inventory_layer_allocations', 'open_items', 'payments',
        'settlement_payments', 'payment_allocations', 'treasury_accounts', 'treasury_movements',
    ];
    $before = collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toArray()]);
    $saleBefore = $sale->fresh()->getAttributes();
    $purchaseBefore = $purchase->fresh()->getAttributes();

    expect(fn () => $sales->delete($sale, $actor))->toThrow(DomainException::class);
    expect(fn () => $purchases->delete($purchase, $actor))->toThrow(DomainException::class);
    $sales->archive($sale, $actor);
    $sales->archive($sale, $actor);
    $purchases->archive($purchase, $actor);
    $purchases->archive($purchase, $actor);

    foreach ($tables as $table) {
        expect(DB::table($table)->orderBy('id')->get()->toArray())->toEqual($before[$table]);
    }
    foreach ([[$sale, $saleBefore], [$purchase, $purchaseBefore]] as [$invoice, $original]) {
        $invoice->refresh();
        expect($invoice->archived_at)->not->toBeNull();
        expect($invoice->archived_by)->toBe($actor->id);
        expect(collect($invoice->getAttributes())->except(['archived_at', 'archived_by', 'updated_at'])->all())
            ->toEqual(collect($original)->except(['archived_at', 'archived_by', 'updated_at'])->all());
    }
    expect($sale->cost_total)->toBe('8.0000');
    expect($sale->paid_total)->toBe('20.0000');
    expect($purchase->paid_total)->toBe('5.0000');
    expect($context['usd_cash']->fresh()->balance)->toBe('15.0000');
    expect(InventoryLevel::query()->sole()->quantity)->toBe('3.0000');
    expect(AuditLog::query()->whereIn('event', ['sales_invoice.archived', 'purchase_invoice.archived'])->count())->toBe(2);

    Livewire::actingAs($actor)->test(SaleIndex::class)->assertDontSee($sale->invoice_number)
        ->set('showArchived', true)->assertSee($sale->invoice_number);
    Livewire::actingAs($actor)->test(PurchaseIndex::class)->assertDontSee($purchase->invoice_number)
        ->set('showArchived', true)->assertSee($purchase->invoice_number);
});

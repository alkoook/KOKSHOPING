<?php

use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditService;
use App\Services\InvoicePresentationService;
use App\Services\StorefrontSettings;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

test('A4 printing remains available alongside all thermal widths', function (string $width) {
    Setting::query()->create(['key' => 'invoice.thermal_width', 'value' => $width, 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);
    Setting::query()->create(['key' => 'invoice.thermal_content_width', 'value' => (string) ((int) $width - 8), 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);

    foreach (['sales' => SalesInvoice::factory()->create(), 'purchases' => PurchaseInvoice::factory()->create()] as $documentType => $invoice) {
        $presentation = app(InvoicePresentationService::class);
        $html = view('livewire.admin.invoices.print', [
            'invoice' => $invoice->load('items', 'payments'),
            'documentType' => $documentType,
            'documentPresentation' => $documentType === 'sales' ? $presentation->dataForSales($invoice) : $presentation->dataForPurchase($invoice),
        ])->render();

        expect($html)->toContain("size: {$width}mm 297mm")
            ->toContain('size: A4 portrait')
            ->toContain($invoice->invoice_number);
    }
})->with(['80', '72', '58']);

test('thermal preferences persist as private managed settings', function () {
    $actor = User::factory()->create();
    app(StorefrontSettings::class)->update([
        'invoice.thermal_width' => '58',
        'invoice.thermal_content_width' => '50',
        'invoice.thermal_margin' => '4',
        'invoice.thermal_font_size' => '9',
    ], app(AuditService::class), $actor);

    expect(app(StorefrontSettings::class)->getManaged('invoice.thermal_width'))->toBe('58')
        ->and(Setting::query()->where('key', 'invoice.thermal_width')->firstOrFail()->is_public)->toBeFalse();
});

test('authorized sales and purchase receipts use print-ready HTML at all configured widths', function (string $width) {
    Setting::query()->create(['key' => 'invoice.thermal_width', 'value' => $width, 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);
    Setting::query()->create(['key' => 'invoice.thermal_content_width', 'value' => (string) ((int) $width - 8), 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('sales.view', 'web');
    Permission::findOrCreate('purchases.view', 'web');
    $user->givePermissionTo(['sales.view', 'purchases.view']);
    $sale = SalesInvoice::factory()->create(['currency' => 'USD']);
    $purchase = PurchaseInvoice::factory()->create(['currency' => 'SYP']);
    $this->get(route('admin.sales.thermal-print', $sale))->assertRedirect();

    foreach ([route('admin.sales.thermal-print', $sale), route('admin.purchases.thermal-print', $purchase)] as $url) {
        $html = $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertHeader('Cache-Control', 'no-store, private')->getContent();
        expect($html)->toContain("--thermal-paper: {$width}mm")
            ->toContain('--thermal-content: '.((int) $width - 8).'mm')
            ->toContain('padding: 10mm')
            ->toContain('document.fonts.ready')
            ->toContain('window.print()')
            ->not->toContain('application/pdf');
    }

    expect($sale->fresh()->status)->toBe($sale->status)
        ->and($purchase->fresh()->status)->toBe($purchase->status);
})->with(['80', '72', '58']);

test('return notes remain private and bound to their invoice', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('sales.view', 'web');
    Permission::findOrCreate('purchases.view', 'web');
    $user->givePermissionTo(['sales.view', 'purchases.view']);
    $sale = SalesInvoice::factory()->create();
    $otherSale = SalesInvoice::factory()->create();
    $purchase = PurchaseInvoice::factory()->create();
    $salesReturn = SalesReturn::query()->create(['return_number' => 'SR-TEST-1', 'sales_invoice_id' => $sale->id, 'warehouse_id' => $sale->warehouse_id, 'return_date' => today(), 'request_key' => (string) Str::uuid(), 'created_by' => $user->id]);
    $otherSalesReturn = SalesReturn::query()->create(['return_number' => 'SR-TEST-2', 'sales_invoice_id' => $otherSale->id, 'warehouse_id' => $otherSale->warehouse_id, 'return_date' => today(), 'request_key' => (string) Str::uuid(), 'created_by' => $user->id]);
    $purchaseReturn = PurchaseReturn::query()->create(['return_number' => 'PR-TEST-1', 'purchase_invoice_id' => $purchase->id, 'warehouse_id' => $purchase->warehouse_id, 'return_date' => today(), 'request_key' => (string) Str::uuid(), 'created_by' => $user->id]);

    $this->get(route('admin.sales.returns.thermal-print', ['invoice' => $sale, 'return' => $salesReturn]))->assertRedirect();
    $this->actingAs($user)->get(route('admin.sales.returns.thermal-print', ['invoice' => $sale, 'return' => $salesReturn]))->assertOk()->assertSee('SR-TEST-1');
    $this->get(route('admin.purchases.returns.thermal-print', ['invoice' => $purchase, 'return' => $purchaseReturn]))->assertOk()->assertSee('PR-TEST-1');
    $this->get(route('admin.sales.returns.thermal-print', ['invoice' => $sale, 'return' => $otherSalesReturn]))->assertNotFound();
});

test('long Arabic invoice lines and large amounts render without redundant zeros', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('sales.view', 'web');
    $user->givePermissionTo('sales.view');
    $invoice = SalesInvoice::factory()->create(['currency' => 'USD', 'subtotal' => '12345678.5000', 'grand_total' => '12345678.5000']);
    foreach (range(1, 8) as $index) {
        $invoice->items()->create(['product_name' => 'منتج عربي ذو اسم طويل يحتاج إلى الالتفاف داخل ورق حراري ضيق رقم '.$index, 'quantity' => '2.0000', 'unit_price' => '1234567.2500', 'line_total' => '2469134.5000']);
    }

    $html = $this->actingAs($user)->get(route('admin.sales.thermal-print', $invoice))->assertOk()->getContent();
    expect($html)->toContain('12,345,678.5 USD')->toContain('منتج عربي ذو اسم طويل')->not->toContain('12,345,678.5000');
});

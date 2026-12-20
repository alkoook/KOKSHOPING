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

test('sales and purchase receipts render in all configured thermal widths', function (string $width) {
    Setting::query()->create(['key' => 'invoice.thermal_width', 'value' => $width, 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);
    Setting::query()->create(['key' => 'invoice.thermal_content_width', 'value' => (string) ((int) $width - 8), 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);

    foreach (['sales' => SalesInvoice::factory()->create(), 'purchases' => PurchaseInvoice::factory()->create()] as $documentType => $invoice) {
        $invoice->load('items', 'payments');
        $presentation = app(InvoicePresentationService::class);
        $html = view('livewire.admin.invoices.print', [
            'invoice' => $invoice,
            'documentType' => $documentType,
            'documentPresentation' => $documentType === 'sales' ? $presentation->dataForSales($invoice) : $presentation->dataForPurchase($invoice),
        ])->render();

        expect($html)->toContain("size: {$width}mm 297mm")
            ->toContain('size: A4 portrait')
            ->toContain('kokilo-logo-black.png')
            ->toContain("--thermal-paper: {$width}mm")
            ->toContain($invoice->invoice_number)
            ->toContain('الرصيد المتبقي');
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

test('authorized users can preview variable-length thermal invoice PDFs without changing financial records', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('sales.view', 'web');
    Permission::findOrCreate('purchases.view', 'web');
    $user->givePermissionTo(['sales.view', 'purchases.view']);
    $sale = SalesInvoice::factory()->create(['currency' => 'USD']);
    $purchase = PurchaseInvoice::factory()->create(['currency' => 'SYP']);

    foreach ([route('admin.sales.thermal-pdf', $sale), route('admin.purchases.thermal-pdf', $purchase)] as $url) {
        $contents = $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        expect($contents)->toStartWith('%PDF-');
        expect(preg_match('/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/', $contents, $box))->toBe(1);
        expect(abs((float) $box[1] - 80 * 72 / 25.4))->toBeLessThan(0.01);
    }

    expect($sale->fresh()->status)->toBe($sale->status)
        ->and($purchase->fresh()->status)->toBe($purchase->status);
});

test('sales and purchase PDF receipts keep exact paper width and one page at every supported size', function (string $width) {
    Setting::query()->create(['key' => 'invoice.thermal_width', 'value' => $width, 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);
    Setting::query()->create(['key' => 'invoice.thermal_content_width', 'value' => (string) ((int) $width - 8), 'type' => 'string', 'group' => 'invoice', 'is_public' => false]);

    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('sales.view', 'web');
    Permission::findOrCreate('purchases.view', 'web');
    $user->givePermissionTo(['sales.view', 'purchases.view']);

    $urls = [route('admin.sales.thermal-pdf', SalesInvoice::factory()->create(['currency' => 'USD'])), route('admin.purchases.thermal-pdf', PurchaseInvoice::factory()->create(['currency' => 'SYP']))];
    $this->get($urls[0])->assertRedirect();

    foreach ($urls as $url) {
        $contents = $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        expect(preg_match('/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/', $contents, $box))->toBe(1)
            ->and(abs((float) $box[1] - ((int) $width * 72 / 25.4)))->toBeLessThan(0.01)
            ->and(preg_match_all('/\/Type\s*\/Page\b/', $contents))->toBe(1);
    }
})->with(['80', '72', '58']);

test('return credit and debit notes have private thermal PDF previews bound to their invoice', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('sales.view', 'web');
    Permission::findOrCreate('purchases.view', 'web');
    $user->givePermissionTo(['sales.view', 'purchases.view']);
    $sale = SalesInvoice::factory()->create();
    $otherSale = SalesInvoice::factory()->create();
    $purchase = PurchaseInvoice::factory()->create();
    $salesReturn = SalesReturn::query()->create([
        'return_number' => 'SR-TEST-1', 'sales_invoice_id' => $sale->id,
        'warehouse_id' => $sale->warehouse_id, 'return_date' => today(),
        'request_key' => (string) Str::uuid(), 'created_by' => $user->id,
    ]);
    $otherSalesReturn = SalesReturn::query()->create([
        'return_number' => 'SR-TEST-2', 'sales_invoice_id' => $otherSale->id,
        'warehouse_id' => $otherSale->warehouse_id, 'return_date' => today(),
        'request_key' => (string) Str::uuid(), 'created_by' => $user->id,
    ]);
    $purchaseReturn = PurchaseReturn::query()->create([
        'return_number' => 'PR-TEST-1', 'purchase_invoice_id' => $purchase->id,
        'warehouse_id' => $purchase->warehouse_id, 'return_date' => today(),
        'request_key' => (string) Str::uuid(), 'created_by' => $user->id,
    ]);

    $this->get(route('admin.sales.returns.thermal-pdf', ['invoice' => $sale, 'return' => $salesReturn]))->assertRedirect();
    $this->actingAs($user)->get(route('admin.sales.returns.thermal-pdf', ['invoice' => $sale, 'return' => $salesReturn]))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(route('admin.purchases.returns.thermal-pdf', ['invoice' => $purchase, 'return' => $purchaseReturn]))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(route('admin.sales.returns.thermal-pdf', ['invoice' => $sale, 'return' => $otherSalesReturn]))->assertNotFound();
});

test('long Arabic invoice lines and large amounts render as one growing receipt without redundant zeros', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('sales.view', 'web');
    $user->givePermissionTo('sales.view');
    $invoice = SalesInvoice::factory()->create([
        'currency' => 'USD', 'subtotal' => '12345678.5000', 'grand_total' => '12345678.5000',
    ]);
    foreach (range(1, 8) as $index) {
        $invoice->items()->create([
            'product_name' => 'منتج عربي ذو اسم طويل يحتاج إلى الالتفاف داخل ورق حراري ضيق رقم '.$index,
            'quantity' => '2.0000', 'unit_price' => '1234567.2500', 'line_total' => '2469134.5000',
        ]);
    }
    $presentation = app(InvoicePresentationService::class)->dataForSales($invoice);
    $html = view('admin.invoices.thermal-pdf', [
        'invoice' => $invoice->load('items', 'payments'), 'return' => null,
        'presentation' => $presentation, 'outstanding' => null, 'font' => 10,
    ])->render();

    expect($html)->toContain('12,345,678.5 USD')->toContain('منتج عربي ذو اسم طويل')->not->toContain('12,345,678.5000');
    $contents = $this->actingAs($user)->get(route('admin.sales.thermal-pdf', $invoice))->assertOk()->getContent();
    expect(preg_match_all('/\/Type\s*\/Page\b/', $contents))->toBe(1);
    expect(preg_match('/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/', $contents, $box))->toBe(1);
    expect((float) $box[2])->toBeGreaterThan(100 * 72 / 25.4);
});

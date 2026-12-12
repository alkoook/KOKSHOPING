<?php

use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditService;
use App\Services\InvoicePresentationService;
use App\Services\StorefrontSettings;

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
            ->toContain('الرصيد المحاسبي المتبقي');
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

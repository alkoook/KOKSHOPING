<?php

use App\Livewire\Admin\Settings\Index;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\SalesInvoiceAccountingTestContext;
use Tests\Support\ValuedInventoryFixture;

test('sales invoice posting snapshots presentation settings and keeps private image assets', function () {
    Storage::fake('local');
    Storage::disk('local')->put('invoice-assets/signature.png', 'signature-image');

    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('sales.view', 'web');
    $user->givePermissionTo('sales.view');
    $settings = app(StorefrontSettings::class);
    $settings->update([
        'invoice.seller_name' => 'Issued Seller LLC',
        'invoice.signature_path' => 'invoice-assets/signature.png',
        'invoice.show_signature_stamp' => '1',
    ], app(AuditService::class), $user);
    expect(AuditLog::query()->where('event', 'settings.updated')->latest('id')->firstOrFail()->new_values['invoice.signature_path'])->toBe('[asset]');

    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '2.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '5.0000',
        'valuation_quantity' => '5.0000',
        'valuation_value' => '10.0000',
        'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);
    $invoice = SalesInvoice::factory()->for(Customer::factory())->for($warehouse)->for($user, 'creator')->create([
        'subtotal' => '10.0000',
        'grand_total' => '10.0000',
    ]);
    $invoice->items()->create([
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '1.0000',
        'unit_price' => '10.0000',
        'line_total' => '10.0000',
    ]);

    SalesInvoiceAccountingTestContext::configure($user);
    app(SalesInvoiceService::class)->post($invoice, $user, true);
    $postedInvoice = $invoice->fresh();
    $snapshot = $postedInvoice->presentation_snapshot;
    $snapshotAsset = $snapshot['assets']['signature'];

    $settings->update(['invoice.seller_name' => 'Changed Seller'], app(AuditService::class), $user);

    expect($snapshot['seller']['name'])->toBe('Issued Seller LLC')
        ->and($postedInvoice->fresh()->presentation_snapshot['seller']['name'])->toBe('Issued Seller LLC')
        ->and($snapshotAsset)->toStartWith('invoice-snapshots/sales/'.$invoice->id.'/')
        ->and(Storage::disk('local')->get($snapshotAsset))->toBe('signature-image');

    expect(fn () => $postedInvoice->update(['presentation_snapshot' => ['seller' => ['name' => 'tampered']]]))
        ->toThrow(LogicException::class);

    $this->actingAs($user)
        ->get(route('admin.sales.document-assets', ['invoice' => $invoice->id, 'asset' => 'signature']))
        ->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');

    $this->get(route('admin.sales.show', ['invoice' => $invoice->id]))
        ->assertOk()
        ->assertSee('invoice-print-document', false)
        ->assertSee('Issued Seller LLC')
        ->assertSee('10.00', false);
});

test('administrators can persist invoice presentation settings without exposing them publicly', function () {
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(Index::class)
        ->set('invoiceSettings.seller_name', 'KOKSHOPING Legal')
        ->set('invoiceSettings.date_format', 'd/m/Y')
        ->set('invoiceSettings.number_format', 'arabic')
        ->call('save')
        ->assertHasNoErrors();

    expect(app(StorefrontSettings::class)->getManaged('invoice.seller_name'))->toBe('KOKSHOPING Legal')
        ->and(app(StorefrontSettings::class)->getManaged('invoice.date_format'))->toBe('d/m/Y')
        ->and(app(StorefrontSettings::class)->all())->not->toHaveKey('invoice.seller_name');
});

test('invoice presentation settings remain private and reject unsafe asset paths', function () {
    $user = User::factory()->create();
    $settings = app(StorefrontSettings::class);

    expect(fn () => $settings->update(
        ['invoice.logo_path' => '../outside.png'],
        app(AuditService::class),
        $user,
    ))->toThrow(InvalidArgumentException::class);

    $settings->update(['invoice.seller_name' => 'Private Seller'], app(AuditService::class), $user);

    expect($settings->get('invoice.seller_name', 'hidden'))->toBe('hidden')
        ->and($settings->all())->not->toHaveKey('invoice.seller_name');
});

test('invoice image uploads reject SVG and safely replace and remove private files', function () {
    Storage::fake('local');
    Storage::disk('local')->put('invoice-assets/shared.png', 'shared-image');
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));
    $settings = app(StorefrontSettings::class);
    $settings->update([
        'invoice.signature_path' => 'invoice-assets/shared.png',
        'invoice.stamp_path' => 'invoice-assets/shared.png',
    ], app(AuditService::class), $user);

    Livewire::actingAs($user)->test(Index::class)
        ->set('invoiceSignatureUpload', UploadedFile::fake()->create('unsafe.svg', 10, 'image/svg+xml'))
        ->call('save')
        ->assertHasErrors(['invoiceSignatureUpload']);

    Livewire::actingAs($user)->test(Index::class)
        ->call('removeInvoiceAsset', 'signature')
        ->assertHasNoErrors();

    Storage::disk('local')->assertExists('invoice-assets/shared.png');
    expect($settings->getManaged('invoice.signature_path'))->toBeNull()
        ->and($settings->getManaged('invoice.stamp_path'))->toBe('invoice-assets/shared.png');

    Livewire::actingAs($user)->test(Index::class)
        ->set('invoiceSignatureUpload', UploadedFile::fake()->image('new-signature.png', 160, 80))
        ->call('save')
        ->assertHasNoErrors();

    $newPath = Setting::query()->where('key', 'invoice.signature_path')->value('value');
    Storage::disk('local')->assertExists($newPath);

    Livewire::actingAs($user)->test(Index::class)
        ->call('removeInvoiceAsset', 'stamp')
        ->assertHasNoErrors();
    Storage::disk('local')->assertMissing('invoice-assets/shared.png');
    Storage::disk('local')->assertExists($newPath);
});

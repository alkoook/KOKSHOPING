<?php

use App\Livewire\Admin\Settings\Index;
use App\Models\AccountingConfiguration;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\AuditService;
use App\Services\StorefrontSettings;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('setting values are cast according to their declared type', function () {
    expect((new Setting(['value' => 'true', 'type' => 'boolean']))->typedValue())->toBeTrue()
        ->and((new Setting(['value' => '42', 'type' => 'integer']))->typedValue())->toBe(42)
        ->and((new Setting(['value' => '12.3400', 'type' => 'decimal']))->typedValue())->toBe('12.3400')
        ->and((new Setting(['value' => '{"enabled":true}', 'type' => 'json']))->typedValue())->toBe(['enabled' => true]);
});

test('public settings expose only the explicit storefront allowlist', function () {
    Setting::query()->create(['key' => 'storefront.hero_headline', 'value' => 'تسوق الآن', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
    Setting::query()->create(['key' => 'invoice.sales_prefix', 'value' => 'SI', 'type' => 'string', 'group' => 'numbering', 'is_public' => false]);
    Setting::query()->create(['key' => 'integration.bot_token', 'value' => 'must-not-leak', 'type' => 'string', 'group' => 'integration', 'is_public' => true]);
    Setting::query()->create(['key' => 'store.name', 'value' => 'Private by flag', 'type' => 'string', 'group' => 'company', 'is_public' => false]);

    $settings = app(StorefrontSettings::class);

    expect($settings->all())->toBe(['storefront.hero_headline' => 'تسوق الآن'])
        ->and($settings->get('invoice.sales_prefix', 'hidden'))->toBe('hidden')
        ->and($settings->get('integration.bot_token', 'hidden'))->toBe('hidden')
        ->and($settings->get('store.name', 'hidden'))->toBe('hidden');
});

test('settings are persisted centrally and audit only changed values', function () {
    $actor = User::factory()->create();
    Setting::query()->create(['key' => 'store.name', 'value' => 'Old name', 'type' => 'string', 'group' => 'company', 'is_public' => true]);
    Setting::query()->create(['key' => 'currency.default', 'value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    $settings = app(StorefrontSettings::class);

    expect($settings->get('store.name'))->toBe('Old name');

    $changes = $settings->update(
        ['store.name' => 'New name', 'currency.default' => 'USD'],
        app(AuditService::class),
        $actor,
    );
    $audit = AuditLog::query()->where('event', 'settings.updated')->firstOrFail();

    expect($changes)->toBe([
        'old' => ['store.name' => 'Old name'],
        'new' => ['store.name' => 'New name'],
    ])
        ->and(Setting::query()->where('key', 'store.name')->value('value'))->toBe('New name')
        ->and($settings->get('store.name'))->toBe('New name')
        ->and($audit->actor_id)->toBe($actor->id)
        ->and($audit->old_values)->toBe(['store.name' => 'Old name'])
        ->and($audit->new_values)->toBe(['store.name' => 'New name'])
        ->and($audit->created_at)->not->toBeNull();
});

test('unchanged settings do not create audit changes', function () {
    $actor = User::factory()->create();
    Setting::query()->create(['key' => 'store.name', 'value' => 'KOKSHOPING', 'type' => 'string', 'group' => 'company', 'is_public' => true]);

    $changes = app(StorefrontSettings::class)->update(
        ['store.name' => 'KOKSHOPING'],
        app(AuditService::class),
        $actor,
    );

    expect($changes)->toBe(['old' => [], 'new' => []])
        ->and(AuditLog::query()->where('event', 'settings.updated')->exists())->toBeFalse();
});

test('settings and audit records roll back with the enclosing transaction', function () {
    $actor = User::factory()->create();
    $settings = app(StorefrontSettings::class);

    expect(fn () => DB::transaction(function () use ($actor, $settings): void {
        $settings->update(['store.name' => 'Temporary name'], app(AuditService::class), $actor);

        throw new RuntimeException('Rollback settings update.');
    }))->toThrow(RuntimeException::class);

    expect(Setting::query()->where('key', 'store.name')->exists())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'settings.updated')->exists())->toBeFalse();
});

test('the default storefront locale applies when no user or session preference exists', function () {
    config(['app.locale' => 'en']);
    Setting::query()->create(['key' => 'locale.default', 'value' => 'ar', 'type' => 'string', 'group' => 'localization', 'is_public' => true]);

    $this->get(route('storefront.home'))
        ->assertSee('<html lang="ar" dir="rtl">', false);
});

test('a visitor session locale takes precedence over the configured storefront locale', function () {
    Setting::query()->create(['key' => 'locale.default', 'value' => 'ar', 'type' => 'string', 'group' => 'localization', 'is_public' => true]);

    $this->withSession(['locale' => 'en'])
        ->get(route('storefront.home'))
        ->assertSee('<html lang="en" dir="ltr">', false);
});

test('an authenticated user locale takes precedence over a visitor session locale', function () {
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar']);
    Setting::query()->create(['key' => 'locale.default', 'value' => 'en', 'type' => 'string', 'group' => 'localization', 'is_public' => true]);

    $this->actingAs($user)
        ->withSession(['locale' => 'en'])
        ->get(route('storefront.home'))
        ->assertSee('<html lang="ar" dir="rtl">', false);
});

test('unsupported locale settings fall back to the configured application locale', function () {
    config(['app.locale' => 'en']);
    Setting::query()->create(['key' => 'locale.default', 'value' => 'fr', 'type' => 'string', 'group' => 'localization', 'is_public' => true]);

    $this->get(route('storefront.home'))
        ->assertSee('<html lang="en" dir="ltr">', false);
});

test('storefront currency accepts active configured currencies without changing accounting currency', function () {
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));
    $configuration = AccountingConfiguration::query()->create([
        'singleton_key' => 1,
        'functional_currency_code' => 'USD',
    ]);

    Livewire::actingAs($user)->test(Index::class)
        ->set('currency', 'syp')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::query()->where('key', 'currency.default')->value('value'))->toBe('SYP')
        ->and($configuration->fresh()->functional_currency_code)->toBe('USD');
});

test('storefront currency rejects codes outside the active currency list', function () {
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(Index::class)
        ->set('currency', 'EUR')
        ->call('save')
        ->assertHasErrors(['currency']);

    expect(Setting::query()->where('key', 'currency.default')->exists())->toBeFalse();
});

test('users without the settings permission cannot open the settings page', function () {
    $this->seed(RolePermissionSeeder::class);
    $user = User::factory()->create(['is_active' => true]);

    $this->actingAs($user)
        ->get(route('admin.settings.index'))
        ->assertForbidden();
});

test('the settings writer refuses unregistered keys that could contain secrets', function () {
    $actor = User::factory()->create();

    expect(fn () => app(StorefrontSettings::class)->update(
        ['integration.bot_token' => 'secret'],
        app(AuditService::class),
        $actor,
    ))->toThrow(InvalidArgumentException::class);
});

test('social links are saved centrally and only enabled configured links appear in the storefront', function () {
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(Index::class)
        ->set('social.facebook.url', 'https://www.facebook.com/kokilo')
        ->set('social.facebook.enabled', '1')
        ->set('social.instagram.url', 'https://www.instagram.com/kokilo')
        ->set('social.instagram.enabled', '0')
        ->set('social.whatsapp.enabled', '1')
        ->set('socialWhatsAppPhone', '+963 944 123 456')
        ->set('socialWhatsAppMessage', 'مرحباً كوكيلو')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::query()->where('key', 'social.facebook.url')->value('value'))->toBe('https://www.facebook.com/kokilo')
        ->and(Setting::query()->where('key', 'social.whatsapp.phone')->value('value'))->toBe('+963 944 123 456');

    $this->get(route('storefront.home'))
        ->assertSee('https://www.facebook.com/kokilo')
        ->assertSee('https://wa.me/963944123456?text=', false)
        ->assertDontSee('https://www.instagram.com/kokilo');
});

test('social settings reject unsafe links without persisting them', function () {
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(Index::class)
        ->set('social.facebook.enabled', '1')
        ->set('social.facebook.url', 'javascript:alert(1)')
        ->call('save')
        ->assertHasErrors(['social.facebook.url']);

    Livewire::actingAs($user)->test(Index::class)
        ->set('social.facebook.enabled', '1')
        ->set('social.facebook.url', 'http://www.facebook.com/kokilo')
        ->call('save')
        ->assertHasErrors(['social.facebook.url']);

    expect(Setting::query()->where('key', 'social.facebook.url')->exists())->toBeFalse();
});

test('brand and store settings save while old store values remain compatible', function () {
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));
    Setting::query()->create(['key' => 'store.name', 'value' => 'Legacy Shop', 'type' => 'string', 'group' => 'company', 'is_public' => true]);
    Setting::query()->create(['key' => 'storefront.contact_phone', 'value' => '+963 11 123 4567', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
    Setting::query()->create(['key' => 'storefront.contact_address', 'value' => 'Old address', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);

    $component = Livewire::actingAs($user)->test(Index::class);

    expect($component->get('storeName'))->toBe('Legacy Shop')
        ->and($component->get('storeInfo.phone'))->toBe('+963 11 123 4567')
        ->and($component->get('storeInfo.address'))->toBe('Old address');

    $component->set('storeInfo.phone', '+963 944 222 333');
    $component->call('save')->assertHasNoErrors();

    expect(Setting::query()->where('key', 'storefront.contact_phone')->value('value'))->toBe('+963 944 222 333')
        ->and(Setting::query()->where('key', 'storefront.contact_address')->value('value'))->toBe('Old address')
        ->and(Setting::query()->where('key', 'brand.name.en')->value('value'))->toBe('Legacy Shop');
});

test('brand uploads are stored safely and replaced files are deleted only after saving', function () {
    Storage::fake('public');
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));
    Storage::disk('public')->put('brand/old-logo.png', 'old-logo');
    Setting::query()->create(['key' => 'brand.asset.primary_logo_path', 'value' => 'brand/old-logo.png', 'type' => 'string', 'group' => 'brand-assets', 'is_public' => false]);

    Livewire::actingAs($user)->test(Index::class)
        ->set('primaryLogoUpload', UploadedFile::fake()->image('new-logo.png', 240, 80))
        ->call('save')
        ->assertHasNoErrors();

    $newPath = Setting::query()->where('key', 'brand.asset.primary_logo_path')->value('value');

    Storage::disk('public')->assertMissing('brand/old-logo.png');
    Storage::disk('public')->assertExists($newPath);
    expect($newPath)->toStartWith('brand/');
    expect(AuditLog::query()->where('event', 'settings.updated')->value('new_values'))
        ->not->toContain($newPath);
});

test('ShamCash QR uploads remain currency specific and are removed without affecting payment state', function () {
    Storage::fake('public');
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(Index::class)
        ->set('shamCashQrUsdUpload', UploadedFile::fake()->image('usd.png', 240, 240))
        ->set('shamCashQrSypUpload', UploadedFile::fake()->image('syp.png', 240, 240))
        ->call('save')->assertHasNoErrors();

    $usdPath = Setting::query()->where('key', 'storefront.sham_cash_qr_path_usd')->value('value');
    $sypPath = Setting::query()->where('key', 'storefront.sham_cash_qr_path_syp')->value('value');
    Storage::disk('public')->assertExists($usdPath);
    Storage::disk('public')->assertExists($sypPath);
    expect(app(StorefrontSettings::class)->get('storefront.sham_cash_qr_url_usd'))->toContain($usdPath)
        ->and(app(StorefrontSettings::class)->get('storefront.sham_cash_qr_url_syp'))->toContain($sypPath);

    Livewire::actingAs($user)->test(Index::class)->call('removeAsset', 'shamCashQrUsd');
    Storage::disk('public')->assertMissing($usdPath);
    Storage::disk('public')->assertExists($sypPath);
});

test('removing one asset preserves a file still referenced by another brand setting', function () {
    Storage::fake('public');
    $user = User::factory()->create(['is_active' => true]);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));
    Storage::disk('public')->put('brand/shared-image.png', 'shared');
    foreach (['primary_logo_path', 'icon_path'] as $assetKey) {
        Setting::query()->create(['key' => 'brand.asset.'.$assetKey, 'value' => 'brand/shared-image.png', 'type' => 'string', 'group' => 'brand-assets', 'is_public' => false]);
    }

    Livewire::actingAs($user)->test(Index::class)
        ->call('removeAsset', 'primaryLogo')
        ->assertHasNoErrors();

    Storage::disk('public')->assertExists('brand/shared-image.png');
    expect(Setting::query()->where('key', 'brand.asset.primary_logo_path')->value('value'))->toBeNull()
        ->and(Setting::query()->where('key', 'brand.asset.icon_path')->value('value'))->toBe('brand/shared-image.png');
});

test('brand asset paths and registration details are not exposed to public settings', function () {
    Storage::fake('public');
    Storage::disk('public')->put('brand/public-logo.png', 'logo');
    Setting::query()->create(['key' => 'brand.asset.primary_logo_path', 'value' => 'brand/public-logo.png', 'type' => 'string', 'group' => 'brand-assets', 'is_public' => false]);
    Setting::query()->create(['key' => 'store.registration_number', 'value' => 'PRIVATE-REG', 'type' => 'string', 'group' => 'store-information', 'is_public' => false]);

    $publicSettings = app(StorefrontSettings::class)->all();

    expect($publicSettings)->toHaveKey('brand.primary_logo_url')
        ->and($publicSettings)->not->toHaveKey('brand.asset.primary_logo_path')
        ->and($publicSettings)->not->toHaveKey('store.registration_number')
        ->and(json_encode($publicSettings))->not->toContain('PRIVATE-REG');
});

test('storefront renders configured branding, metadata, colors, and contact information', function () {
    Storage::fake('public');
    Storage::disk('public')->put('brand/store-logo.png', 'logo');
    Storage::disk('public')->put('brand/store-favicon.png', 'favicon');
    Storage::disk('public')->put('brand/store-social.png', 'social');
    $actor = User::factory()->create();
    app(StorefrontSettings::class)->update([
        'brand.name.ar' => 'متجر كوك',
        'brand.description' => 'تسوق موثوق لكل يوم',
        'brand.color.primary' => '#4F46E5',
        'brand.asset.primary_logo_path' => 'brand/store-logo.png',
        'brand.asset.favicon_path' => 'brand/store-favicon.png',
        'brand.asset.og_image_path' => 'brand/store-social.png',
        'store.phone' => '+963 11 123 4567',
        'store.whatsapp' => '+963 944 123 456',
        'store.email' => 'hello@example.test',
        'store.city' => 'دمشق',
        'store.country' => 'سوريا',
        'store.working_hours' => 'من 9 صباحاً حتى 5 مساءً',
    ], app(AuditService::class), $actor);

    $this->get(route('storefront.home'))
        ->assertSee('متجر كوك')
        ->assertSee('images/branding/KOKILO-Brand-Assets/kokilo-logo-purple.png')
        ->assertSee('images/branding/KOKILO-Brand-Assets/favicon.ico')
        ->assertSee('og:image', false)
        ->assertSee('تسوق موثوق لكل يوم')
        ->assertSee('--kok-brand-primary: #4F46E5;', false)
        ->assertSee('hello@example.test')
        ->assertSee('wa.me/963944123456')
        ->assertSee('من 9 صباحاً حتى 5 مساءً');

    expect(Setting::query()->where('key', 'brand.asset.primary_logo_path')->value('value'))->toBe('brand/store-logo.png')
        ->and(Setting::query()->where('key', 'brand.asset.favicon_path')->value('value'))->toBe('brand/store-favicon.png');
});

test('brand uploads reject SVG files and unauthorized users cannot remove assets', function () {
    Storage::fake('public');
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(Index::class)
        ->set('primaryLogoUpload', UploadedFile::fake()->create('unsafe.svg', 10, 'image/svg+xml'))
        ->call('save')
        ->assertHasErrors(['primaryLogoUpload']);

    $unauthorized = User::factory()->create(['is_active' => true]);
    Livewire::actingAs($unauthorized)->test(Index::class)
        ->call('removeAsset', 'primaryLogo')
        ->assertForbidden();
});

test('brand color inputs reject values outside six-digit HEX format', function () {
    $user = User::factory()->create(['is_active' => true, 'locale' => 'ar', 'theme' => 'system']);
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(Index::class)
        ->set('brand.color_primary', 'rgb(79,70,229)')
        ->call('save')
        ->assertHasErrors(['brand.color_primary']);

    expect(Setting::query()->where('key', 'brand.color.primary')->exists())->toBeFalse();
});

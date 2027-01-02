<?php

namespace App\Livewire\Admin\Settings;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FundOwnership;
use App\Models\Account;
use App\Models\AccountingControlAccount;
use App\Models\TreasuryAccount;
use App\Services\AdminNotificationService;
use App\Services\AuditService;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

class Index extends Component
{
    use WithFileUploads;

    /** @var array<string, string> */
    private const STOREFRONT_KEYS = [
        'collection_treasury_usd' => 'orders.collection.treasury_usd',
        'collection_treasury_syp' => 'orders.collection.treasury_syp',
        'collection_method' => 'orders.collection.method',
        'hero_headline' => 'storefront.hero_headline',
        'hero_subtitle' => 'storefront.hero_subtitle',
        'announcement' => 'storefront.announcement',
        'footer_text' => 'storefront.footer_text',
        'contact_phone' => 'storefront.contact_phone',
        'contact_address' => 'storefront.contact_address',
        'delivery_summary' => 'storefront.delivery_summary',
        'trust_summary' => 'storefront.trust_summary',
        'seo_title' => 'storefront.seo_title',
        'seo_description' => 'storefront.seo_description',
        'meta_pixel_id' => 'storefront.meta_pixel_id',
        'sham_cash_destination' => 'storefront.sham_cash_destination',
        'sham_cash_enabled' => 'storefront.payment.sham_cash_enabled',
        'cod_enabled' => 'storefront.payment.cod_enabled',
        'sham_cash_instructions' => 'storefront.sham_cash_instructions',
        'sham_cash_treasury_account_id_usd' => 'storefront.sham_cash_treasury_account_id_usd',
        'sham_cash_treasury_account_id_syp' => 'storefront.sham_cash_treasury_account_id_syp',
        'customer_advances_account_id' => 'storefront.customer_advances_account_id',
        'page_about' => 'storefront.page.about',
        'page_delivery' => 'storefront.page.delivery',
        'page_returns' => 'storefront.page.returns',
        'page_privacy' => 'storefront.page.privacy',
        'page_terms' => 'storefront.page.terms',
        'page_contact' => 'storefront.page.contact',
    ];

    public string $storeName = 'KOKILO';

    public string $currency = 'USD';

    public string $defaultLocale = 'ar';

    public string $salesPrefix = 'SI';

    public string $purchasePrefix = 'PI';

    public string $preferredLocale = 'ar';

    public string $preferredTheme = 'system';

    /** @var array<string, string> */
    public array $storefront = [];

    /** @var array<string, string> */
    public array $brand = [];

    /** @var array<string, string> */
    public array $storeInfo = [];

    /** @var array<string, array{url:string, enabled:string}> */
    public array $social = [];

    public string $socialWhatsAppPhone = '';

    public string $socialWhatsAppMessage = '';

    public mixed $primaryLogoUpload = null;

    public mixed $darkLogoUpload = null;

    public mixed $brandIconUpload = null;

    public mixed $faviconUpload = null;

    public mixed $openGraphImageUpload = null;

    public mixed $shamCashQrUsdUpload = null;

    public mixed $shamCashQrSypUpload = null;

    /** @var array<string, string> */
    public array $invoiceSettings = [];

    public mixed $invoiceLogoUpload = null;

    public mixed $invoiceAlternateLogoUpload = null;

    public mixed $invoiceSignatureUpload = null;

    public mixed $invoiceStampUpload = null;

    public function mount(StorefrontSettings $settings): void
    {
        $keys = [
            'store.name', 'currency.default', 'locale.default', 'invoice.sales_prefix', 'invoice.purchase_prefix',
            ...array_values(self::STOREFRONT_KEYS),
            'brand.name.ar', 'brand.name.en', 'brand.slogan.ar', 'brand.description',
            'brand.color.primary', 'brand.color.blue', 'brand.color.navy', 'brand.color.light_indigo', 'brand.color.white',
            'store.legal_name', 'store.phone', 'store.whatsapp', 'store.email', 'store.country', 'store.city',
            'store.address', 'store.working_hours', 'store.registration_number', 'storefront.contact_phone',
            ...array_map(fn (string $platform): string => 'social.'.$platform.'.url', ['facebook', 'instagram', 'telegram', 'whatsapp', 'x', 'tiktok', 'youtube']),
            ...array_map(fn (string $platform): string => 'social.'.$platform.'.enabled', ['facebook', 'instagram', 'telegram', 'whatsapp', 'x', 'tiktok', 'youtube']),
            'social.whatsapp.phone', 'social.whatsapp.message',
            'storefront.contact_address', ...array_values($settings->assetSettingKeys()),
            'invoice.logo_path', 'invoice.alternate_logo_path', 'invoice.signature_path', 'invoice.stamp_path',
            'invoice.seller_name', 'invoice.seller_address', 'invoice.seller_phone', 'invoice.seller_email', 'invoice.seller_registration',
            'invoice.footer', 'invoice.terms', 'invoice.show_logo', 'invoice.show_seller', 'invoice.show_customer',
            'invoice.show_tax_registration', 'invoice.show_signature_stamp', 'invoice.date_format', 'invoice.number_format',
            'invoice.thermal_width', 'invoice.thermal_content_width', 'invoice.thermal_margin', 'invoice.thermal_font_size',
        ];
        $values = $settings->valuesForAdmin($keys);
        $this->storeName = $values['brand.name.en'] ?? $values['store.name'] ?? 'KOKILO';
        $this->currency = $values['currency.default'] ?? 'USD';
        $this->defaultLocale = $values['locale.default'] ?? 'ar';
        $this->salesPrefix = $values['invoice.sales_prefix'] ?? 'SI';
        $this->purchasePrefix = $values['invoice.purchase_prefix'] ?? 'PI';
        $this->preferredLocale = auth()->user()->locale;
        $this->preferredTheme = auth()->user()->theme;
        foreach (self::STOREFRONT_KEYS as $property => $key) {
            $this->storefront[$property] = (string) ($values[$key] ?? (in_array($property, ['sham_cash_enabled', 'cod_enabled'], true) ? '1' : ''));
        }
        $this->storefront['collection_method'] = $values['orders.collection.method'] ?? 'cash';

        $this->brand = [
            'name_ar' => (string) ($values['brand.name.ar'] ?? $values['store.name'] ?? 'كوكيلو'),
            'slogan_ar' => (string) ($values['brand.slogan.ar'] ?? 'تسوقك الأذكى، كل يوم'),
            'description' => (string) ($values['brand.description'] ?? ''),
            'color_primary' => (string) ($values['brand.color.primary'] ?? '#4F46E5'),
            'color_blue' => (string) ($values['brand.color.blue'] ?? '#2563EB'),
            'color_navy' => (string) ($values['brand.color.navy'] ?? '#111827'),
            'color_light_indigo' => (string) ($values['brand.color.light_indigo'] ?? '#E0E7FF'),
            'color_white' => (string) ($values['brand.color.white'] ?? '#FFFFFF'),
        ];
        $this->storeInfo = [
            'legal_name' => (string) ($values['store.legal_name'] ?? ''),
            'phone' => (string) ($values['store.phone'] ?? $values['storefront.contact_phone'] ?? ''),
            'whatsapp' => (string) ($values['store.whatsapp'] ?? ''),
            'email' => (string) ($values['store.email'] ?? ''),
            'country' => (string) ($values['store.country'] ?? ''),
            'city' => (string) ($values['store.city'] ?? ''),
            'address' => (string) ($values['store.address'] ?? $values['storefront.contact_address'] ?? ''),
            'working_hours' => (string) ($values['store.working_hours'] ?? ''),
            'registration_number' => (string) ($values['store.registration_number'] ?? ''),
        ];
        foreach (['facebook', 'instagram', 'telegram', 'whatsapp', 'x', 'tiktok', 'youtube'] as $platform) {
            $this->social[$platform] = [
                'url' => (string) ($values['social.'.$platform.'.url'] ?? ''),
                'enabled' => (string) ($values['social.'.$platform.'.enabled'] ?? '0'),
            ];
        }
        $this->socialWhatsAppPhone = (string) ($values['social.whatsapp.phone'] ?? '');
        $this->socialWhatsAppMessage = (string) ($values['social.whatsapp.message'] ?? '');
        $this->invoiceSettings = [
            'seller_name' => (string) ($values['invoice.seller_name'] ?? $values['store.legal_name'] ?? ''),
            'seller_address' => (string) ($values['invoice.seller_address'] ?? $values['store.address'] ?? ''),
            'seller_phone' => (string) ($values['invoice.seller_phone'] ?? $values['store.phone'] ?? ''),
            'seller_email' => (string) ($values['invoice.seller_email'] ?? $values['store.email'] ?? ''),
            'seller_registration' => (string) ($values['invoice.seller_registration'] ?? $values['store.registration_number'] ?? ''),
            'footer' => (string) ($values['invoice.footer'] ?? ''),
            'terms' => (string) ($values['invoice.terms'] ?? ''),
            'show_logo' => (string) ($values['invoice.show_logo'] ?? '1'),
            'show_seller' => (string) ($values['invoice.show_seller'] ?? '1'),
            'show_customer' => (string) ($values['invoice.show_customer'] ?? '1'),
            'show_tax_registration' => (string) ($values['invoice.show_tax_registration'] ?? '1'),
            'show_signature_stamp' => (string) ($values['invoice.show_signature_stamp'] ?? '0'),
            'date_format' => (string) ($values['invoice.date_format'] ?? 'Y-m-d'),
            'number_format' => (string) ($values['invoice.number_format'] ?? 'western'),
            'thermal_width' => (string) ($values['invoice.thermal_width'] ?? '80'),
            'thermal_content_width' => (string) ($values['invoice.thermal_content_width'] ?? '72'),
            'thermal_margin' => (string) ($values['invoice.thermal_margin'] ?? '4'),
            'thermal_font_size' => (string) ($values['invoice.thermal_font_size'] ?? '10'),
        ];
    }

    public function save(AuditService $audit, StorefrontSettings $settings): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $this->currency = strtoupper(trim($this->currency));

        $validated = $this->validate([
            'storefront.collection_treasury_usd' => ['nullable', 'integer', 'exists:treasury_accounts,id'],
            'storefront.collection_treasury_syp' => ['nullable', 'integer', 'exists:treasury_accounts,id'],
            'storefront.collection_method' => ['required', Rule::in(['cash', 'card', 'bank_transfer', 'wallet', 'sham_cash'])],
            'storeName' => ['required', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
            'defaultLocale' => ['required', Rule::in(['ar', 'en'])], 'salesPrefix' => ['required', 'alpha_num', 'max:10'],
            'purchasePrefix' => ['required', 'alpha_num', 'max:10'], 'preferredLocale' => ['required', Rule::in(['ar', 'en'])],
            'preferredTheme' => ['required', Rule::in(['system', 'light', 'dark'])],
            'storefront.hero_headline' => ['nullable', 'string', 'max:160'],
            'storefront.hero_subtitle' => ['nullable', 'string', 'max:500'],
            'storefront.announcement' => ['nullable', 'string', 'max:255'],
            'storefront.footer_text' => ['nullable', 'string', 'max:500'],
            'storefront.contact_phone' => ['nullable', 'string', 'max:40'],
            'storefront.contact_address' => ['nullable', 'string', 'max:255'],
            'storefront.delivery_summary' => ['nullable', 'string', 'max:500'],
            'storefront.trust_summary' => ['nullable', 'string', 'max:500'],
            'storefront.seo_title' => ['nullable', 'string', 'max:70'],
            'storefront.seo_description' => ['nullable', 'string', 'max:170'],
            'storefront.meta_pixel_id' => ['nullable', 'digits_between:10,20'],
            'storefront.sham_cash_destination' => ['nullable', 'string', 'max:100'],
            'storefront.sham_cash_enabled' => ['required', Rule::in(['0', '1'])],
            'storefront.cod_enabled' => ['required', Rule::in(['0', '1'])],
            'storefront.sham_cash_instructions' => ['nullable', 'string', 'max:1000'],
            'storefront.sham_cash_treasury_account_id_usd' => ['nullable', 'integer', 'exists:treasury_accounts,id'],
            'storefront.sham_cash_treasury_account_id_syp' => ['nullable', 'integer', 'exists:treasury_accounts,id'],
            'storefront.customer_advances_account_id' => ['nullable', 'integer', 'exists:accounts,id'],
            'storefront.page_about' => ['nullable', 'string', 'max:10000'],
            'storefront.page_delivery' => ['nullable', 'string', 'max:10000'],
            'storefront.page_returns' => ['nullable', 'string', 'max:10000'],
            'storefront.page_privacy' => ['nullable', 'string', 'max:10000'],
            'storefront.page_terms' => ['nullable', 'string', 'max:10000'],
            'storefront.page_contact' => ['nullable', 'string', 'max:10000'],
            'brand.name_ar' => ['required', 'string', 'max:255'],
            'brand.slogan_ar' => ['nullable', 'string', 'max:255'],
            'brand.description' => ['nullable', 'string', 'max:2000'],
            'brand.color_primary' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand.color_blue' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand.color_navy' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand.color_light_indigo' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'brand.color_white' => ['required', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'storeInfo.legal_name' => ['nullable', 'string', 'max:255'],
            'storeInfo.phone' => ['nullable', 'string', 'max:40'],
            'storeInfo.whatsapp' => ['nullable', 'string', 'max:40'],
            'social' => ['required', 'array'],
            'social.*.url' => ['nullable', 'url', 'starts_with:https://', 'max:500'],
            'social.*.enabled' => ['required', Rule::in(['0', '1'])],
            'socialWhatsAppPhone' => ['nullable', 'regex:/^\+?[0-9\s()-]{7,25}$/'],
            'socialWhatsAppMessage' => ['nullable', 'string', 'max:500'],
            'storeInfo.email' => ['nullable', 'email', 'max:255'],
            'storeInfo.country' => ['nullable', 'string', 'max:120'],
            'storeInfo.city' => ['nullable', 'string', 'max:120'],
            'storeInfo.address' => ['nullable', 'string', 'max:1000'],
            'storeInfo.working_hours' => ['nullable', 'string', 'max:1000'],
            'storeInfo.registration_number' => ['nullable', 'string', 'max:100'],
            'primaryLogoUpload' => ['nullable', 'image', 'mimes:png', 'max:3072'],
            'darkLogoUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096'],
            'brandIconUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'dimensions:ratio=1/1', 'max:2048'],
            'faviconUpload' => ['nullable', 'image', 'mimes:png', 'dimensions:ratio=1/1', 'max:1024'],
            'openGraphImageUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'shamCashQrUsdUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'shamCashQrSypUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'invoiceSettings.seller_name' => ['nullable', 'string', 'max:255'],
            'invoiceSettings.seller_address' => ['nullable', 'string', 'max:1000'],
            'invoiceSettings.seller_phone' => ['nullable', 'string', 'max:40'],
            'invoiceSettings.seller_email' => ['nullable', 'email', 'max:255'],
            'invoiceSettings.seller_registration' => ['nullable', 'string', 'max:100'],
            'invoiceSettings.footer' => ['nullable', 'string', 'max:1000'],
            'invoiceSettings.terms' => ['nullable', 'string', 'max:3000'],
            'invoiceSettings.show_logo' => ['required', 'boolean'],
            'invoiceSettings.show_seller' => ['required', 'boolean'],
            'invoiceSettings.show_customer' => ['required', 'boolean'],
            'invoiceSettings.show_tax_registration' => ['required', 'boolean'],
            'invoiceSettings.show_signature_stamp' => ['required', 'boolean'],
            'invoiceSettings.date_format' => ['required', Rule::in(['Y-m-d', 'd/m/Y', 'd-m-Y'])],
            'invoiceSettings.number_format' => ['required', Rule::in(['western', 'arabic'])],
            'invoiceSettings.thermal_width' => ['required', Rule::in(['80', '72', '58'])],
            'invoiceSettings.thermal_content_width' => ['required', 'integer', 'between:40,80'],
            'invoiceSettings.thermal_margin' => ['required', 'integer', 'between:0,9'],
            'invoiceSettings.thermal_font_size' => ['required', 'integer', 'between:8,14'],
            'invoiceLogoUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:3072'],
            'invoiceAlternateLogoUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:3072'],
            'invoiceSignatureUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'invoiceStampUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);

        $this->validateShamCashAccountingSettings($validated['storefront']);
        if ((int) $validated['invoiceSettings']['thermal_content_width'] + 2 * (int) $validated['invoiceSettings']['thermal_margin'] > (int) $validated['invoiceSettings']['thermal_width']) {
            throw ValidationException::withMessages(['invoiceSettings.thermal_content_width' => 'عرض المحتوى مع الهوامش يتجاوز عرض الورق.']);
        }

        $assetSettingKeys = $settings->assetSettingKeys();
        $oldAssetPaths = $settings->valuesForAdmin(array_values($assetSettingKeys));
        $invoiceAssetKeys = [
            'invoiceLogoUpload' => 'invoice.logo_path',
            'invoiceAlternateLogoUpload' => 'invoice.alternate_logo_path',
            'invoiceSignatureUpload' => 'invoice.signature_path',
            'invoiceStampUpload' => 'invoice.stamp_path',
        ];
        $oldInvoiceAssetPaths = $settings->valuesForAdmin(array_values($invoiceAssetKeys));
        $newAssetPaths = [];
        $storeSettings = [
            'store.name' => $validated['storeName'],
            'currency.default' => $validated['currency'],
            'locale.default' => $validated['defaultLocale'],
            'invoice.sales_prefix' => strtoupper($validated['salesPrefix']),
            'invoice.purchase_prefix' => strtoupper($validated['purchasePrefix']),
            'brand.name.ar' => trim($validated['brand']['name_ar']),
            'brand.name.en' => trim($validated['storeName']),
            'brand.slogan.ar' => trim($validated['brand']['slogan_ar'] ?? ''),
            'brand.description' => trim($validated['brand']['description'] ?? ''),
            'brand.color.primary' => strtoupper($validated['brand']['color_primary']),
            'brand.color.blue' => strtoupper($validated['brand']['color_blue']),
            'brand.color.navy' => strtoupper($validated['brand']['color_navy']),
            'brand.color.light_indigo' => strtoupper($validated['brand']['color_light_indigo']),
            'brand.color.white' => strtoupper($validated['brand']['color_white']),
            'store.legal_name' => trim($validated['storeInfo']['legal_name'] ?? ''),
            'store.phone' => trim($validated['storeInfo']['phone'] ?? ''),
            'store.whatsapp' => trim($validated['storeInfo']['whatsapp'] ?? ''),
            'social.whatsapp.phone' => trim($validated['socialWhatsAppPhone'] ?? ''),
            'social.whatsapp.message' => trim($validated['socialWhatsAppMessage'] ?? ''),
            'store.email' => trim($validated['storeInfo']['email'] ?? ''),
            'store.country' => trim($validated['storeInfo']['country'] ?? ''),
            'store.city' => trim($validated['storeInfo']['city'] ?? ''),
            'store.address' => trim($validated['storeInfo']['address'] ?? ''),
            'store.working_hours' => trim($validated['storeInfo']['working_hours'] ?? ''),
            'store.registration_number' => trim($validated['storeInfo']['registration_number'] ?? ''),
            'storefront.contact_phone' => trim($validated['storeInfo']['phone'] ?? ''),
            'storefront.contact_address' => trim($validated['storeInfo']['address'] ?? ''),
            'invoice.seller_name' => trim($validated['invoiceSettings']['seller_name'] ?? ''),
            'invoice.seller_address' => trim($validated['invoiceSettings']['seller_address'] ?? ''),
            'invoice.seller_phone' => trim($validated['invoiceSettings']['seller_phone'] ?? ''),
            'invoice.seller_email' => trim($validated['invoiceSettings']['seller_email'] ?? ''),
            'invoice.seller_registration' => trim($validated['invoiceSettings']['seller_registration'] ?? ''),
            'invoice.footer' => trim($validated['invoiceSettings']['footer'] ?? ''),
            'invoice.terms' => trim($validated['invoiceSettings']['terms'] ?? ''),
            'invoice.show_logo' => (string) (int) $validated['invoiceSettings']['show_logo'],
            'invoice.show_seller' => (string) (int) $validated['invoiceSettings']['show_seller'],
            'invoice.show_customer' => (string) (int) $validated['invoiceSettings']['show_customer'],
            'invoice.show_tax_registration' => (string) (int) $validated['invoiceSettings']['show_tax_registration'],
            'invoice.show_signature_stamp' => (string) (int) $validated['invoiceSettings']['show_signature_stamp'],
            'invoice.date_format' => $validated['invoiceSettings']['date_format'],
            'invoice.number_format' => $validated['invoiceSettings']['number_format'],
            'invoice.thermal_width' => $validated['invoiceSettings']['thermal_width'],
            'invoice.thermal_content_width' => $validated['invoiceSettings']['thermal_content_width'],
            'invoice.thermal_margin' => $validated['invoiceSettings']['thermal_margin'],
            'invoice.thermal_font_size' => $validated['invoiceSettings']['thermal_font_size'],
        ];
        foreach (['facebook', 'instagram', 'telegram', 'whatsapp', 'x', 'tiktok', 'youtube'] as $platform) {
            $storeSettings['social.'.$platform.'.url'] = trim($validated['social'][$platform]['url'] ?? '');
            $storeSettings['social.'.$platform.'.enabled'] = $validated['social'][$platform]['enabled'];
        }
        foreach (self::STOREFRONT_KEYS as $property => $key) {
            if (in_array($property, ['contact_phone', 'contact_address'], true)) {
                continue;
            }

            $storeSettings[$key] = trim($validated['storefront'][$property] ?? '');
        }

        try {
            foreach ([
                'primaryLogoUpload' => 'primaryLogo',
                'darkLogoUpload' => 'darkLogo',
                'brandIconUpload' => 'icon',
                'faviconUpload' => 'favicon',
                'openGraphImageUpload' => 'ogImage',
                'shamCashQrUsdUpload' => 'shamCashQrUsd',
                'shamCashQrSypUpload' => 'shamCashQrSyp',
            ] as $uploadProperty => $assetName) {
                if ($this->{$uploadProperty} === null) {
                    continue;
                }

                $path = $this->{$uploadProperty}->storePublicly('brand', 'public');
                if (! is_string($path)) {
                    throw new \RuntimeException('Unable to store the uploaded brand asset.');
                }

                $newAssetPaths[] = $path;
                $storeSettings[$assetSettingKeys[$assetName]] = $path;
            }

            foreach ($invoiceAssetKeys as $uploadProperty => $settingKey) {
                if ($this->{$uploadProperty} === null) {
                    continue;
                }

                $path = $this->{$uploadProperty}->store('invoice-assets', 'local');

                if (! is_string($path)) {
                    throw new \RuntimeException('Unable to store the uploaded invoice asset.');
                }

                $newAssetPaths[] = 'private:'.$path;
                $storeSettings[$settingKey] = $path;
            }

            DB::transaction(function () use ($validated, $audit, $settings, $storeSettings): void {
                $user = auth()->user();
                $settings->update($storeSettings, $audit, $user);

                $oldPreferences = [];
                $newPreferences = [];
                foreach (['locale' => 'preferredLocale', 'theme' => 'preferredTheme'] as $column => $property) {
                    if ($user->{$column} !== $validated[$property]) {
                        $oldPreferences['user.'.$column] = $user->{$column};
                        $newPreferences['user.'.$column] = $validated[$property];
                    }
                }

                if ($newPreferences !== []) {
                    $user->update([
                        'locale' => $validated['preferredLocale'],
                        'theme' => $validated['preferredTheme'],
                    ]);
                    $audit->record('settings.updated', $user, $user, $oldPreferences, $newPreferences, request: request());
                }
            });
        } catch (Throwable $exception) {
            Storage::disk('public')->delete(array_filter($newAssetPaths, fn (string $path): bool => ! str_starts_with($path, 'private:')));
            Storage::disk('local')->delete(array_map(fn (string $path): string => substr($path, 8), array_filter($newAssetPaths, fn (string $path): bool => str_starts_with($path, 'private:'))));
            throw $exception;
        }

        app(AdminNotificationService::class)->publish('admin.settings:'.now()->format('Uu'), 'general', 'تحديث الإعدادات', 'تم حفظ إعدادات الإدارة.', null, null, 'administrative');

        foreach ($assetSettingKeys as $settingKey) {
            $oldPath = $oldAssetPaths[$settingKey] ?? null;
            $newPath = $storeSettings[$settingKey] ?? $oldPath;

            if (is_string($oldPath) && $oldPath !== $newPath) {
                $settings->deleteAssetIfUnreferenced($oldPath);
            }
        }

        foreach ($invoiceAssetKeys as $settingKey) {
            $oldPath = $oldInvoiceAssetPaths[$settingKey] ?? null;
            $newPath = $storeSettings[$settingKey] ?? $oldPath;

            if (is_string($oldPath) && $oldPath !== $newPath) {
                $settings->deleteInvoiceAssetIfUnreferenced($oldPath);
            }
        }

        $this->reset(['primaryLogoUpload', 'darkLogoUpload', 'brandIconUpload', 'faviconUpload', 'openGraphImageUpload', 'shamCashQrUsdUpload', 'shamCashQrSypUpload', 'invoiceLogoUpload', 'invoiceAlternateLogoUpload', 'invoiceSignatureUpload', 'invoiceStampUpload']);

        session()->flash('theme_mode', $validated['preferredTheme']);
        session()->flash('success', 'تم حفظ الإعدادات.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم حفظ الإعدادات.');
        $this->redirectRoute('admin.settings.index', navigate: true);
    }

    public function removeAsset(string $assetName, StorefrontSettings $settings, AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);

        $settingKey = $settings->assetSettingKeys()[$assetName] ?? abort(404);
        $path = $settings->getManaged($settingKey);

        if (! is_string($path) || $path === '') {
            return;
        }

        $settings->update([$settingKey => null], $audit, auth()->user());
        $settings->deleteAssetIfUnreferenced($path);
        session()->flash('success', 'تم حذف الملف المحفوظ.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم حذف الملف المحفوظ.');
    }

    public function removeInvoiceAsset(string $assetName, StorefrontSettings $settings, AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);

        $keys = [
            'logo' => 'invoice.logo_path',
            'alternate-logo' => 'invoice.alternate_logo_path',
            'signature' => 'invoice.signature_path',
            'stamp' => 'invoice.stamp_path',
        ];
        $settingKey = $keys[$assetName] ?? abort(404);
        $path = $settings->getManaged($settingKey);

        if (! is_string($path) || $path === '') {
            return;
        }

        $settings->update([$settingKey => null], $audit, auth()->user());
        $settings->deleteInvoiceAssetIfUnreferenced($path);
        session()->flash('success', 'تم حذف ملف الفاتورة المحفوظ.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم حذف ملف الفاتورة المحفوظ.');
    }

    /** @param array<string, mixed> $storefront */
    private function validateShamCashAccountingSettings(array $storefront): void
    {
        $messages = [];

        foreach ([
            'collection_treasury_usd' => 'USD',
            'collection_treasury_syp' => 'SYP',
            'sham_cash_treasury_account_id_usd' => 'USD',
            'sham_cash_treasury_account_id_syp' => 'SYP',
        ] as $field => $currency) {
            $accountId = $storefront[$field] ?? null;

            if ($accountId === null || $accountId === '') {
                continue;
            }

            $account = TreasuryAccount::query()->with('ledgerAccount.children')->find((int) $accountId);

            if ($account === null
                || ! $account->is_active
                || $account->fund_ownership !== FundOwnership::Platform
                || $account->currency_code !== $currency
                || $account->ledgerAccount === null
                || ! $account->ledgerAccount->is_active
                || ! $account->ledgerAccount->is_control_account
                || $account->ledgerAccount->children->isNotEmpty()) {
                $messages['storefront.'.$field] = "يجب اختيار خزينة منصة نشطة بعملة {$currency} وحساب أستاذ عام رقابي نشط.";
            }
        }

        $advanceAccountId = $storefront['customer_advances_account_id'] ?? null;

        if ($advanceAccountId !== null && $advanceAccountId !== '') {
            $advanceAccount = Account::query()->with('children')->find((int) $advanceAccountId);
            $mapping = AccountingControlAccount::query()
                ->where('purpose', ControlAccountPurpose::CustomerAdvances->value)
                ->first();

            if ($advanceAccount === null
                || ! $advanceAccount->is_active
                || $advanceAccount->type !== AccountType::Liability
                || ! $advanceAccount->is_control_account
                || $advanceAccount->allows_posting
                || $advanceAccount->children->isNotEmpty()
                || $mapping === null
                || $mapping->account_id !== $advanceAccount->id) {
                $messages['storefront.customer_advances_account_id'] = 'يجب اختيار حساب التزامات رقابي نشط ومطابق لتعيين Customer Advances المحاسبي.';
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }

    public function render(): View
    {
        $treasuryAccounts = TreasuryAccount::query()
            ->with('ledgerAccount:id,code,name,is_active,is_control_account')
            ->where('is_active', true)
            ->where('fund_ownership', FundOwnership::Platform)
            ->whereIn('currency_code', ['USD', 'SYP'])
            ->orderBy('currency_code')
            ->orderBy('name')
            ->get();
        $customerAdvanceAccounts = Account::query()
            ->where('is_active', true)
            ->where('type', AccountType::Liability)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
        view()->share(compact('treasuryAccounts', 'customerAdvanceAccounts'));
        $publicSettings = app(StorefrontSettings::class)->all();
        $assetPreviews = [
            'primaryLogo' => $publicSettings['brand.primary_logo_url'] ?? null,
            'darkLogo' => $publicSettings['brand.dark_logo_url'] ?? null,
            'icon' => $publicSettings['brand.icon_url'] ?? null,
            'favicon' => $publicSettings['brand.favicon_url'] ?? null,
            'ogImage' => $publicSettings['brand.og_image_url'] ?? null,
            'shamCashQrUsd' => $publicSettings['storefront.sham_cash_qr_url_usd'] ?? null,
            'shamCashQrSyp' => $publicSettings['storefront.sham_cash_qr_url_syp'] ?? null,
        ];

        $invoiceAssetPreviews = [];

        foreach (['logo', 'alternate-logo', 'signature', 'stamp'] as $asset) {
            $invoiceAssetPreviews[$asset] = route('admin.settings.invoice-assets', ['asset' => $asset]);
        }
        $invoiceAssetAvailable = [];
        foreach (['logo' => 'invoice.logo_path', 'alternate-logo' => 'invoice.alternate_logo_path', 'signature' => 'invoice.signature_path', 'stamp' => 'invoice.stamp_path'] as $asset => $key) {
            $invoiceAssetAvailable[$asset] = is_string(app(StorefrontSettings::class)->getManaged($key));
        }

        return view('livewire.admin.settings.index', compact('assetPreviews', 'invoiceAssetPreviews', 'invoiceAssetAvailable'))->layout('layouts.app', ['title' => 'الإعدادات']);
    }
}

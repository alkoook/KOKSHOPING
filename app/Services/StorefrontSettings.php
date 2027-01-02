<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class StorefrontSettings
{
    /** @var list<string> */
    private const PUBLIC_KEYS = [
        'store.name',
        'currency.default',
        'locale.default',
        'storefront.hero_headline',
        'storefront.hero_subtitle',
        'storefront.announcement',
        'storefront.footer_text',
        'storefront.contact_phone',
        'storefront.contact_address',
        'storefront.delivery_summary',
        'storefront.trust_summary',
        'storefront.seo_title',
        'storefront.seo_description',
        'storefront.meta_pixel_id',
        'storefront.sham_cash_destination',
        'storefront.sham_cash_instructions',
        'storefront.page.about',
        'storefront.page.delivery',
        'storefront.page.returns',
        'storefront.page.privacy',
        'storefront.page.terms',
        'storefront.page.contact',
        'brand.name.ar',
        'brand.name.en',
        'brand.slogan.ar',
        'brand.description',
        'brand.color.primary',
        'brand.color.blue',
        'brand.color.navy',
        'brand.color.light_indigo',
        'brand.color.white',
        'store.legal_name',
        'store.phone',
        'store.whatsapp',
        'store.email',
        'store.country',
        'store.city',
        'store.address',
        'store.working_hours',
        'social.facebook.url', 'social.facebook.enabled',
        'social.instagram.url', 'social.instagram.enabled',
        'social.telegram.url', 'social.telegram.enabled',
        'social.whatsapp.url', 'social.whatsapp.enabled', 'social.whatsapp.phone', 'social.whatsapp.message',
        'social.x.url', 'social.x.enabled',
        'social.tiktok.url', 'social.tiktok.enabled',
        'social.youtube.url', 'social.youtube.enabled',
    ];

    /** @var array<string, string> */
    private const PUBLIC_ASSET_URLS = [
        'brand.primary_logo_url' => 'brand.asset.primary_logo_path',
        'brand.dark_logo_url' => 'brand.asset.dark_logo_path',
        'brand.icon_url' => 'brand.asset.icon_path',
        'brand.favicon_url' => 'brand.asset.favicon_path',
        'brand.og_image_url' => 'brand.asset.og_image_path',
        'storefront.sham_cash_qr_url_usd' => 'storefront.sham_cash_qr_path_usd',
        'storefront.sham_cash_qr_url_syp' => 'storefront.sham_cash_qr_path_syp',
    ];

    /** @var array<string, string> */
    private const ASSET_SETTING_KEYS = [
        'primaryLogo' => 'brand.asset.primary_logo_path',
        'darkLogo' => 'brand.asset.dark_logo_path',
        'icon' => 'brand.asset.icon_path',
        'favicon' => 'brand.asset.favicon_path',
        'ogImage' => 'brand.asset.og_image_path',
        'shamCashQrUsd' => 'storefront.sham_cash_qr_path_usd',
        'shamCashQrSyp' => 'storefront.sham_cash_qr_path_syp',
    ];

    /** @var list<string> */
    private const PRIVATE_ASSET_SETTING_KEYS = [
        'invoice.logo_path',
        'invoice.alternate_logo_path',
        'invoice.signature_path',
        'invoice.stamp_path',
    ];

    /** @var array<string, string> */
    private const BRAND_COLOR_DEFAULTS = [
        'primary' => '#4F46E5',
        'blue' => '#2563EB',
        'navy' => '#111827',
        'light_indigo' => '#E0E7FF',
        'white' => '#FFFFFF',
    ];

    /** @var array<string, string> */
    private const SETTING_GROUPS = [
        'orders.collection.treasury_usd' => 'finance',
        'orders.collection.treasury_syp' => 'finance',
        'orders.collection.method' => 'finance',
        'store.name' => 'company',
        'currency.default' => 'finance',
        'locale.default' => 'localization',
        'invoice.sales_prefix' => 'numbering',
        'invoice.purchase_prefix' => 'numbering',
        'invoice.logo_path' => 'invoice',
        'invoice.alternate_logo_path' => 'invoice',
        'invoice.signature_path' => 'invoice',
        'invoice.stamp_path' => 'invoice',
        'invoice.seller_name' => 'invoice',
        'invoice.seller_address' => 'invoice',
        'invoice.seller_phone' => 'invoice',
        'invoice.seller_email' => 'invoice',
        'invoice.seller_registration' => 'invoice',
        'invoice.footer' => 'invoice',
        'invoice.terms' => 'invoice',
        'invoice.show_logo' => 'invoice',
        'invoice.show_seller' => 'invoice',
        'invoice.show_customer' => 'invoice',
        'invoice.show_tax_registration' => 'invoice',
        'invoice.show_signature_stamp' => 'invoice',
        'invoice.date_format' => 'invoice',
        'invoice.number_format' => 'invoice',
        'invoice.thermal_width' => 'invoice',
        'invoice.thermal_content_width' => 'invoice',
        'invoice.thermal_margin' => 'invoice',
        'invoice.thermal_font_size' => 'invoice',
        'storefront.warehouse_id' => 'storefront',
        'storefront.hero_headline' => 'storefront',
        'storefront.hero_subtitle' => 'storefront',
        'storefront.announcement' => 'storefront',
        'storefront.footer_text' => 'storefront',
        'storefront.contact_phone' => 'storefront',
        'storefront.contact_address' => 'storefront',
        'storefront.delivery_summary' => 'storefront',
        'storefront.trust_summary' => 'storefront',
        'storefront.seo_title' => 'storefront',
        'storefront.seo_description' => 'storefront',
        'storefront.meta_pixel_id' => 'storefront',
        'storefront.sham_cash_destination' => 'storefront',
        'storefront.payment.sham_cash_enabled' => 'storefront',
        'storefront.payment.cod_enabled' => 'storefront',
        'storefront.sham_cash_instructions' => 'storefront',
        'storefront.sham_cash_qr_path_usd' => 'storefront',
        'storefront.sham_cash_qr_path_syp' => 'storefront',
        'storefront.sham_cash_treasury_account_id_usd' => 'storefront',
        'storefront.sham_cash_treasury_account_id_syp' => 'storefront',
        'storefront.customer_advances_account_id' => 'storefront',
        'storefront.page.about' => 'storefront',
        'storefront.page.delivery' => 'storefront',
        'storefront.page.returns' => 'storefront',
        'storefront.page.privacy' => 'storefront',
        'storefront.page.terms' => 'storefront',
        'storefront.page.contact' => 'storefront',
        'brand.name.ar' => 'brand',
        'brand.name.en' => 'brand',
        'brand.slogan.ar' => 'brand',
        'brand.description' => 'brand',
        'brand.color.primary' => 'brand',
        'brand.color.blue' => 'brand',
        'brand.color.navy' => 'brand',
        'brand.color.light_indigo' => 'brand',
        'brand.color.white' => 'brand',
        'brand.asset.primary_logo_path' => 'brand-assets',
        'brand.asset.dark_logo_path' => 'brand-assets',
        'brand.asset.icon_path' => 'brand-assets',
        'brand.asset.favicon_path' => 'brand-assets',
        'brand.asset.og_image_path' => 'brand-assets',
        'store.legal_name' => 'store-information',
        'store.phone' => 'store-information',
        'store.whatsapp' => 'store-information',
        'store.email' => 'store-information',
        'store.country' => 'store-information',
        'store.city' => 'store-information',
        'store.address' => 'store-information',
        'store.working_hours' => 'store-information',
        'store.registration_number' => 'store-information',
        'social.facebook.url' => 'social', 'social.facebook.enabled' => 'social',
        'social.instagram.url' => 'social', 'social.instagram.enabled' => 'social',
        'social.telegram.url' => 'social', 'social.telegram.enabled' => 'social',
        'social.whatsapp.url' => 'social', 'social.whatsapp.enabled' => 'social',
        'social.whatsapp.phone' => 'social', 'social.whatsapp.message' => 'social',
        'social.x.url' => 'social', 'social.x.enabled' => 'social',
        'social.tiktok.url' => 'social', 'social.tiktok.enabled' => 'social',
        'social.youtube.url' => 'social', 'social.youtube.enabled' => 'social',
    ];

    /** @var list<string> */
    private const MANAGED_KEYS = [
        'orders.collection.treasury_usd',
        'orders.collection.treasury_syp',
        'orders.collection.method',
        ...self::PUBLIC_KEYS,
        'brand.asset.primary_logo_path',
        'brand.asset.dark_logo_path',
        'brand.asset.icon_path',
        'brand.asset.favicon_path',
        'brand.asset.og_image_path',
        'storefront.sham_cash_qr_path_usd',
        'storefront.sham_cash_qr_path_syp',
        'invoice.sales_prefix',
        'invoice.purchase_prefix',
        'invoice.logo_path',
        'invoice.alternate_logo_path',
        'invoice.signature_path',
        'invoice.stamp_path',
        'invoice.seller_name',
        'invoice.seller_address',
        'invoice.seller_phone',
        'invoice.seller_email',
        'invoice.seller_registration',
        'invoice.footer',
        'invoice.terms',
        'invoice.show_logo',
        'invoice.show_seller',
        'invoice.show_customer',
        'invoice.show_tax_registration',
        'invoice.show_signature_stamp',
        'invoice.date_format',
        'invoice.number_format',
        'invoice.thermal_width',
        'invoice.thermal_content_width',
        'invoice.thermal_margin',
        'invoice.thermal_font_size',
        'storefront.warehouse_id',
        'storefront.payment.sham_cash_enabled',
        'storefront.payment.cod_enabled',
        'storefront.sham_cash_treasury_account_id_usd',
        'storefront.sham_cash_treasury_account_id_syp',
        'storefront.customer_advances_account_id',
        'store.registration_number',
    ];

    /** @var array<string, mixed>|null */
    private ?array $publicSettings = null;

    /** @var array<string, string|null> */
    private array $managedSettings = [];

    /** @var list<string> */
    private array $loadedManagedKeys = [];

    /** @return array<string, mixed> */
    public function all(): array
    {
        if ($this->publicSettings !== null) {
            return $this->publicSettings;
        }

        $settings = Setting::query()
            ->whereIn('key', [...self::PUBLIC_KEYS, ...array_values(self::PUBLIC_ASSET_URLS)])
            ->get()
            ->keyBy('key');

        $publicSettings = $settings
            ->filter(fn (Setting $setting): bool => in_array($setting->key, self::PUBLIC_KEYS, true) && $setting->is_public)
            ->mapWithKeys(fn (Setting $setting): array => [$setting->key => $setting->typedValue()])
            ->all();

        foreach (self::PUBLIC_ASSET_URLS as $urlKey => $pathKey) {
            $path = $settings->get($pathKey)?->value;

            if ($this->isBrandAssetPath($path) && Storage::disk('public')->exists($path)) {
                $publicSettings[$urlKey] = Storage::disk('public')->url($path);
            }
        }

        return $this->publicSettings = $publicSettings;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (! in_array($key, self::PUBLIC_KEYS, true) && ! array_key_exists($key, self::PUBLIC_ASSET_URLS)) {
            return $default;
        }

        return $this->all()[$key] ?? $default;
    }

    /** @return array<string, string> */
    public function brandColors(): array
    {
        $settings = $this->all();
        $colors = [];

        foreach (self::BRAND_COLOR_DEFAULTS as $name => $default) {
            $value = $settings['brand.color.'.$name] ?? $default;
            $colors[$name] = is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/D', $value) === 1
                ? strtoupper($value)
                : $default;
        }

        return $colors;
    }

    /** @param  list<string>  $keys
     * @return array<string, string|null>
     */
    public function valuesForAdmin(array $keys): array
    {
        $requestedKeys = array_values(array_intersect($keys, self::MANAGED_KEYS));
        $unloadedKeys = array_values(array_diff($requestedKeys, $this->loadedManagedKeys));

        if ($unloadedKeys !== []) {
            $this->managedSettings += Setting::query()
                ->whereIn('key', $unloadedKeys)
                ->pluck('value', 'key')
                ->all();
            $this->loadedManagedKeys = array_values(array_unique([...$this->loadedManagedKeys, ...$unloadedKeys]));
        }

        return array_intersect_key($this->managedSettings, array_flip($requestedKeys));
    }

    public function getManaged(string $key, mixed $default = null): mixed
    {
        if (! in_array($key, self::MANAGED_KEYS, true)) {
            return $default;
        }

        return $this->valuesForAdmin([$key])[$key] ?? $default;
    }

    /** @return array<string, string> */
    public function assetSettingKeys(): array
    {
        return self::ASSET_SETTING_KEYS;
    }

    public function deleteAssetIfUnreferenced(string $path): bool
    {
        if (! $this->isBrandAssetPath($path)) {
            return false;
        }

        $referenced = Setting::query()->where('value', $path)->exists();

        if ($referenced) {
            return false;
        }

        return Storage::disk('public')->delete($path);
    }

    public function deleteInvoiceAssetIfUnreferenced(string $path): bool
    {
        if (! str_starts_with($path, 'invoice-assets/') || str_contains($path, '..') || str_contains($path, '\\')) {
            return false;
        }

        if (Setting::query()->where('value', $path)->exists()) {
            return false;
        }

        return Storage::disk('local')->delete($path);
    }

    /**
     * @param  array<string, string|null>  $values
     * @return array{old: array<string, string|null>, new: array<string, string|null>}
     */
    public function update(array $values, AuditService $audit, User $actor): array
    {
        $unknownKeys = array_diff(array_keys($values), self::MANAGED_KEYS);

        if ($unknownKeys !== []) {
            throw new InvalidArgumentException('The settings update contains keys that are not managed by the store settings service.');
        }

        foreach (array_values(self::ASSET_SETTING_KEYS) as $assetKey) {
            if (array_key_exists($assetKey, $values)
                && $values[$assetKey] !== null
                && (! $this->isBrandAssetPath($values[$assetKey]) || ! Storage::disk('public')->exists($values[$assetKey]))) {
                throw new InvalidArgumentException('Brand asset settings must reference files inside the public brand directory.');
            }
        }

        foreach (['invoice.logo_path', 'invoice.alternate_logo_path', 'invoice.signature_path', 'invoice.stamp_path'] as $assetKey) {
            if (array_key_exists($assetKey, $values)
                && $values[$assetKey] !== null
                && (! is_string($values[$assetKey])
                    || ! str_starts_with($values[$assetKey], 'invoice-assets/')
                    || str_contains($values[$assetKey], '..')
                    || str_contains($values[$assetKey], '\\')
                    || ! Storage::disk('local')->exists($values[$assetKey]))) {
                throw new InvalidArgumentException('Invoice assets must reference existing files inside the private invoice-assets directory.');
            }
        }

        $this->publicSettings = null;
        $this->managedSettings = [];
        $this->loadedManagedKeys = [];

        return DB::transaction(function () use ($values, $audit, $actor): array {
            $existingSettings = Setting::query()
                ->whereIn('key', array_keys($values))
                ->get()
                ->keyBy('key');
            $oldValues = [];
            $newValues = [];

            foreach ($values as $key => $value) {
                $existingSetting = $existingSettings->get($key);
                $existingValue = $existingSetting?->value;
                $group = self::SETTING_GROUPS[$key];
                $isPublic = in_array($key, self::PUBLIC_KEYS, true);

                if ($existingSetting !== null
                    && $existingSetting->value === $value
                    && $existingSetting->type === 'string'
                    && $existingSetting->group === $group
                    && $existingSetting->is_public === $isPublic) {
                    continue;
                }

                Setting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => $value, 'type' => 'string', 'group' => $group, 'is_public' => $isPublic],
                );

                if ($existingValue !== $value) {
                    $oldValues[$key] = $existingValue;
                    $isAssetKey = in_array($key, array_values(self::ASSET_SETTING_KEYS), true)
                        || in_array($key, self::PRIVATE_ASSET_SETTING_KEYS, true);
                    $newValues[$key] = $isAssetKey && $value !== null
                        ? '[asset]'
                        : $value;

                    if ($isAssetKey && $existingValue !== null) {
                        $oldValues[$key] = '[asset]';
                    }
                }
            }

            if ($newValues !== []) {
                $audit->record(
                    'settings.updated',
                    null,
                    $actor,
                    oldValues: $oldValues,
                    newValues: $newValues,
                    request: request(),
                );
            }

            return ['old' => $oldValues, 'new' => $newValues];
        });
    }

    private function isBrandAssetPath(mixed $path): bool
    {
        return is_string($path)
            && str_starts_with($path, 'brand/')
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\');
    }
}

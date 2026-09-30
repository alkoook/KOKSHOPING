<?php

namespace App\Livewire\Admin\Settings;

use App\Models\Setting;
use App\Services\AuditService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Index extends Component
{
    /** @var array<string, string> */
    private const STOREFRONT_KEYS = [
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
        'sham_cash_destination' => 'storefront.sham_cash_destination',
        'sham_cash_instructions' => 'storefront.sham_cash_instructions',
        'page_about' => 'storefront.page.about',
        'page_delivery' => 'storefront.page.delivery',
        'page_returns' => 'storefront.page.returns',
        'page_privacy' => 'storefront.page.privacy',
        'page_terms' => 'storefront.page.terms',
        'page_contact' => 'storefront.page.contact',
    ];

    public string $storeName = 'KOKSHOPING';

    public string $currency = 'USD';

    public string $defaultLocale = 'ar';

    public string $salesPrefix = 'SI';

    public string $purchasePrefix = 'PI';

    public string $preferredLocale = 'ar';

    public string $preferredTheme = 'system';

    /** @var array<string, string> */
    public array $storefront = [];

    public function mount(): void
    {
        $keys = array_merge(['store.name', 'currency.default', 'locale.default', 'invoice.sales_prefix', 'invoice.purchase_prefix'], array_values(self::STOREFRONT_KEYS));
        $values = Setting::query()->whereIn('key', $keys)->pluck('value', 'key');
        $this->storeName = $values->get('store.name', 'KOKSHOPING');
        $this->currency = $values->get('currency.default', 'USD');
        $this->defaultLocale = $values->get('locale.default', 'ar');
        $this->salesPrefix = $values->get('invoice.sales_prefix', 'SI');
        $this->purchasePrefix = $values->get('invoice.purchase_prefix', 'PI');
        $this->preferredLocale = auth()->user()->locale;
        $this->preferredTheme = auth()->user()->theme;
        foreach (self::STOREFRONT_KEYS as $property => $key) {
            $this->storefront[$property] = (string) $values->get($key, '');
        }
    }

    public function save(AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $validated = $this->validate([
            'storeName' => ['required', 'string', 'max:255'], 'currency' => ['required', 'string', 'size:3'],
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
            'storefront.sham_cash_destination' => ['nullable', 'string', 'max:100'],
            'storefront.sham_cash_instructions' => ['nullable', 'string', 'max:1000'],
            'storefront.page_about' => ['nullable', 'string', 'max:10000'],
            'storefront.page_delivery' => ['nullable', 'string', 'max:10000'],
            'storefront.page_returns' => ['nullable', 'string', 'max:10000'],
            'storefront.page_privacy' => ['nullable', 'string', 'max:10000'],
            'storefront.page_terms' => ['nullable', 'string', 'max:10000'],
            'storefront.page_contact' => ['nullable', 'string', 'max:10000'],
        ]);

        DB::transaction(function () use ($validated, $audit): void {
            $oldValues = Setting::query()->whereIn('key', ['store.name', 'currency.default', 'locale.default', 'invoice.sales_prefix', 'invoice.purchase_prefix'])->pluck('value', 'key')->all();
            foreach ([
                ['key' => 'store.name', 'value' => $validated['storeName'], 'group' => 'company', 'is_public' => true],
                ['key' => 'currency.default', 'value' => strtoupper($validated['currency']), 'group' => 'finance', 'is_public' => true],
                ['key' => 'locale.default', 'value' => $validated['defaultLocale'], 'group' => 'localization', 'is_public' => true],
                ['key' => 'invoice.sales_prefix', 'value' => strtoupper($validated['salesPrefix']), 'group' => 'numbering', 'is_public' => false],
                ['key' => 'invoice.purchase_prefix', 'value' => strtoupper($validated['purchasePrefix']), 'group' => 'numbering', 'is_public' => false],
            ] as $setting) {
                Setting::query()->updateOrCreate(['key' => $setting['key']], $setting + ['type' => 'string']);
            }

            foreach (self::STOREFRONT_KEYS as $property => $key) {
                Setting::query()->updateOrCreate(
                    ['key' => $key],
                    ['value' => trim($validated['storefront'][$property] ?? ''), 'type' => 'string', 'group' => 'storefront', 'is_public' => true],
                );
            }

            auth()->user()->update(['locale' => $validated['preferredLocale'], 'theme' => $validated['preferredTheme']]);
            $audit->record('settings.updated', null, auth()->user(), $oldValues, [
                'store.name' => $validated['storeName'], 'currency.default' => strtoupper($validated['currency']),
                'locale.default' => $validated['defaultLocale'], 'invoice.sales_prefix' => strtoupper($validated['salesPrefix']),
                'invoice.purchase_prefix' => strtoupper($validated['purchasePrefix']), 'user.locale' => $validated['preferredLocale'],
                'user.theme' => $validated['preferredTheme'],
                'storefront' => $validated['storefront'],
            ], request: request());
        });

        session()->flash('success', 'تم حفظ الإعدادات.');
        $this->redirectRoute('admin.settings.index', navigate: true);
    }

    public function render(): View
    {
        return view('livewire.admin.settings.index')->layout('layouts.app', ['title' => 'الإعدادات']);
    }
}

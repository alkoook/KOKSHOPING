<?php

namespace Database\Seeders;

use App\Enums\AttributeType;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\ExpenseCategory;
use App\Models\Setting;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;

class ReferenceDataSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        foreach ([
            ['name' => 'قطعة', 'symbol' => 'pc', 'decimal_places' => 0],
            ['name' => 'كيلوغرام', 'symbol' => 'kg', 'decimal_places' => 3],
            ['name' => 'غرام', 'symbol' => 'g', 'decimal_places' => 0],
            ['name' => 'لتر', 'symbol' => 'L', 'decimal_places' => 3],
            ['name' => 'متر مربع', 'symbol' => 'm²', 'decimal_places' => 2],
            ['name' => 'خدمة', 'symbol' => 'service', 'decimal_places' => 0],
        ] as $unit) {
            Unit::query()->updateOrCreate(['symbol' => $unit['symbol']], $unit + ['is_active' => true]);
        }

        Warehouse::query()->updateOrCreate(
            ['code' => 'MAIN'],
            ['name' => 'المستودع الرئيسي', 'is_active' => true],
        );

        $categories = [
            'groceries' => 'بقالة ومواد غذائية',
            'food-beverage' => 'طعام ومشروبات',
            'fashion' => 'أزياء وملابس',
            'electronics' => 'إلكترونيات',
            'home' => 'المنزل والمعيشة',
            'services' => 'خدمات',
            'real-estate' => 'عقارات',
            'vehicles' => 'سيارات ومركبات',
            'other' => 'أخرى',
        ];

        foreach ($categories as $slug => $name) {
            Category::query()->updateOrCreate(['slug' => $slug], ['name' => $name, 'is_active' => true]);
        }

        $attributeDefinitions = [
            ['name' => 'اللون', 'code' => 'color', 'type' => AttributeType::Select, 'is_filterable' => true, 'is_variant_axis' => true],
            ['name' => 'المقاس', 'code' => 'size', 'type' => AttributeType::Select, 'is_filterable' => true, 'is_variant_axis' => true],
            ['name' => 'المادة', 'code' => 'material', 'type' => AttributeType::Text, 'is_filterable' => true],
            ['name' => 'الوزن', 'code' => 'weight', 'type' => AttributeType::Number, 'is_filterable' => true],
            ['name' => 'الماركة المصنعة', 'code' => 'vehicle_make', 'type' => AttributeType::Text, 'is_filterable' => true],
            ['name' => 'الموديل', 'code' => 'vehicle_model', 'type' => AttributeType::Text, 'is_filterable' => true],
            ['name' => 'السنة', 'code' => 'year', 'type' => AttributeType::Number, 'is_filterable' => true],
            ['name' => 'المساحة', 'code' => 'area', 'type' => AttributeType::Number, 'is_filterable' => true],
            ['name' => 'عدد الغرف', 'code' => 'rooms', 'type' => AttributeType::Number, 'is_filterable' => true],
        ];

        foreach ($attributeDefinitions as $definition) {
            Attribute::query()->updateOrCreate(['code' => $definition['code']], $definition);
        }

        foreach (['تشغيل', 'شحن وتوصيل', 'تسويق', 'صيانة', 'إيجار', 'رواتب', 'أخرى'] as $sortOrder => $name) {
            ExpenseCategory::query()->updateOrCreate(['name' => $name], ['is_active' => true, 'sort_order' => $sortOrder]);
        }

        foreach ([
            ['key' => 'store.name', 'value' => 'KOKSHOPING', 'group' => 'company', 'is_public' => true],
            ['key' => 'currency.default', 'value' => 'USD', 'group' => 'finance', 'is_public' => true],
            ['key' => 'locale.default', 'value' => 'ar', 'group' => 'localization', 'is_public' => true],
            ['key' => 'invoice.sales_prefix', 'value' => 'SI', 'group' => 'numbering', 'is_public' => false],
            ['key' => 'invoice.purchase_prefix', 'value' => 'PI', 'group' => 'numbering', 'is_public' => false],
            ['key' => 'storefront.hero_headline', 'value' => 'اختيارات يومية، بتجربة شراء أوضح', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.hero_subtitle', 'value' => 'تصفّح المنتجات المتاحة فعلياً، اختر التفاصيل المناسبة، وأكمل طلبك بخطوات قصيرة وآمنة.', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.announcement', 'value' => '', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.footer_text', 'value' => 'متجر متكامل بتجربة عربية واضحة من التصفح حتى متابعة الطلب.', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.contact_phone', 'value' => '', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.contact_address', 'value' => '', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.delivery_summary', 'value' => 'تظهر تفاصيل التوصيل بوضوح، ويمكنك متابعة حالة طلبك من المتجر.', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.trust_summary', 'value' => 'نراجع الدفع والمخزون قبل تأكيد الطلب، ونحفظ كل انتقال في سجل الطلب.', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.seo_title', 'value' => 'KOKSHOPING | المتجر الإلكتروني', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.seo_description', 'value' => 'تسوّق المنتجات المنشورة والمتاحة وتتبع طلبك بسهولة.', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.sham_cash_destination', 'value' => (string) config('kokshoping.storefront.sham_cash_destination'), 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.sham_cash_instructions', 'value' => 'حوّل المبلغ كاملاً ثم أدخل رقم عملية التحويل. سيبقى الطلب بانتظار المراجعة حتى يتأكد فريق المتجر من وصول الدفعة.', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.page.about', 'value' => '', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.page.delivery', 'value' => '', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.page.returns', 'value' => '', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.page.privacy', 'value' => '', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.page.terms', 'value' => '', 'group' => 'storefront', 'is_public' => true],
            ['key' => 'storefront.page.contact', 'value' => '', 'group' => 'storefront', 'is_public' => true],
        ] as $setting) {
            Setting::query()->updateOrCreate(['key' => $setting['key']], $setting + ['type' => 'string']);
        }
    }
}

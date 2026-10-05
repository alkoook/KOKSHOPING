<?php

namespace Database\Seeders;

use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class StorefrontDemoSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            $category = Category::query()->where('slug', 'fashion')->firstOrFail();
            $unit = Unit::query()->where('symbol', 'pc')->firstOrFail();
            $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
            $brand = Brand::withTrashed()->updateOrCreate(
                ['slug' => 'kok-essentials'],
                ['name' => 'KOK Essentials', 'description' => 'تشكيلة تجريبية مخصصة للتحقق من واجهة المتجر.', 'is_active' => true],
            );
            $brand->restore();

            $color = Attribute::query()->where('code', 'color')->firstOrFail();
            $size = Attribute::query()->where('code', 'size')->firstOrFail();
            $material = Attribute::query()->where('code', 'material')->firstOrFail();

            $category->attributes()->syncWithoutDetaching([
                $color->id => ['is_required' => true, 'is_filterable' => true, 'is_variant_axis' => true, 'sort_order' => 1],
                $size->id => ['is_required' => true, 'is_filterable' => true, 'is_variant_axis' => true, 'sort_order' => 2],
                $material->id => ['is_required' => false, 'is_filterable' => true, 'is_variant_axis' => false, 'sort_order' => 3],
            ]);

            $options = collect([
                [$color, 'black', 'أسود', 1],
                [$color, 'sand', 'رملي', 2],
                [$size, 's', 'S', 1],
                [$size, 'm', 'M', 2],
                [$size, 'l', 'L', 3],
            ])->mapWithKeys(function (array $definition): array {
                [$attribute, $code, $label, $sortOrder] = $definition;
                $option = AttributeOption::query()->updateOrCreate(
                    ['attribute_id' => $attribute->id, 'code' => $code],
                    ['label' => $label, 'sort_order' => $sortOrder, 'is_active' => true],
                );

                return [$attribute->code.'.'.$code => $option];
            });

            $offerTag = Tag::query()->updateOrCreate(['slug' => 'offers'], ['name' => 'عروض', 'is_active' => true]);
            $newTag = Tag::query()->updateOrCreate(['slug' => 'new-arrivals'], ['name' => 'وصل حديثاً', 'is_active' => true]);

            $shirt = Product::withTrashed()->updateOrCreate(
                ['slug' => 'essential-cotton-shirt'],
                [
                    'category_id' => $category->id,
                    'brand_id' => $brand->id,
                    'unit_id' => $unit->id,
                    'name' => 'قميص قطني أساسي',
                    'sku_base' => 'DEMO-SHIRT',
                    'type' => ProductType::Physical,
                    'status' => ProductStatus::Active,
                    'short_description' => 'قميص يومي بقصة مريحة وخيارات لون ومقاس واضحة.',
                    'description' => 'منتج تجريبي للتحقق من اختيار المتغيرات، المخزون، السلة، والدفع في رحلة المتجر الكاملة.',
                    'cost' => '16.0000',
                    'price' => '29.0000',
                    'compare_at_price' => '36.0000',
                    'track_inventory' => true,
                    'is_featured' => true,
                    'published_at' => now()->subDay(),
                    'seo_title' => 'قميص قطني أساسي',
                    'seo_description' => 'قميص قطني تجريبي بخيارات لون ومقاس متعددة.',
                ],
            );
            $shirt->restore();
            $shirt->tags()->sync([$offerTag->id, $newTag->id]);
            ProductAttributeValue::query()->updateOrCreate(
                ['product_id' => $shirt->id, 'attribute_id' => $material->id],
                ['value_string' => 'قطن'],
            );

            foreach ([
                ['black', 's', 'DEMO-SHIRT-BLK-S', '29.0000', '18.0000'],
                ['black', 'm', 'DEMO-SHIRT-BLK-M', '29.0000', '25.0000'],
                ['sand', 'm', 'DEMO-SHIRT-SND-M', '31.0000', '14.0000'],
                ['sand', 'l', 'DEMO-SHIRT-SND-L', '31.0000', '9.0000'],
            ] as [$colorCode, $sizeCode, $sku, $price, $quantity]) {
                $signature = 'color:'.$colorCode.'|size:'.$sizeCode;
                $variant = ProductVariant::withTrashed()->updateOrCreate(
                    ['sku' => $sku],
                    [
                        'product_id' => $shirt->id,
                        'name' => $options[$color->code.'.'.$colorCode]->label.' / '.$options[$size->code.'.'.$sizeCode]->label,
                        'option_signature' => $signature,
                        'cost' => '16.0000',
                        'price' => $price,
                        'track_inventory' => true,
                        'is_active' => true,
                    ],
                );
                $variant->restore();
                $variant->options()->sync([$options[$color->code.'.'.$colorCode]->id, $options[$size->code.'.'.$sizeCode]->id]);
                InventoryLevel::query()->firstOrCreate(
                    ['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id],
                    ['quantity' => $quantity, 'reserved_quantity' => '0.0000', 'reorder_point' => '3.0000'],
                );
            }

            $bag = Product::withTrashed()->updateOrCreate(
                ['slug' => 'minimal-everyday-bag'],
                [
                    'category_id' => $category->id,
                    'brand_id' => $brand->id,
                    'unit_id' => $unit->id,
                    'name' => 'حقيبة يومية بسيطة',
                    'sku_base' => 'DEMO-BAG',
                    'type' => ProductType::Physical,
                    'status' => ProductStatus::Active,
                    'short_description' => 'حقيبة عملية خفيفة للاستخدام اليومي.',
                    'description' => 'منتج تجريبي بخيار واحد يثبت أن المتجر يتعامل أيضاً مع المنتجات البسيطة.',
                    'cost' => '18.0000',
                    'price' => '34.0000',
                    'compare_at_price' => null,
                    'track_inventory' => true,
                    'is_featured' => true,
                    'published_at' => now()->subHours(6),
                    'seo_title' => 'حقيبة يومية بسيطة',
                    'seo_description' => 'حقيبة عملية خفيفة بتصميم بسيط.',
                ],
            );
            $bag->restore();
            $bag->tags()->sync([$newTag->id]);
            ProductAttributeValue::query()->updateOrCreate(
                ['product_id' => $bag->id, 'attribute_id' => $material->id],
                ['value_string' => 'قماش متين'],
            );
            $bagVariant = ProductVariant::withTrashed()->updateOrCreate(
                ['sku' => 'DEMO-BAG-DEFAULT'],
                ['product_id' => $bag->id, 'name' => 'الخيار الأساسي', 'option_signature' => 'default', 'cost' => '18.0000', 'price' => '34.0000', 'track_inventory' => true, 'is_active' => true],
            );
            $bagVariant->restore();
            $bagVariant->options()->sync([]);
            InventoryLevel::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'product_variant_id' => $bagVariant->id],
                ['quantity' => '20.0000', 'reserved_quantity' => '0.0000', 'reorder_point' => '3.0000'],
            );

            $groceryCategory = Category::query()->where('slug', 'groceries')->firstOrFail();
            $weight = Attribute::query()->where('code', 'weight')->firstOrFail();
            $groceryCategory->attributes()->syncWithoutDetaching([
                $weight->id => ['is_required' => true, 'is_filterable' => true, 'is_variant_axis' => false, 'sort_order' => 1],
            ]);
            $coffee = Product::withTrashed()->updateOrCreate(
                ['slug' => 'demo-arabic-coffee'],
                [
                    'category_id' => $groceryCategory->id,
                    'brand_id' => $brand->id,
                    'unit_id' => $unit->id,
                    'name' => 'قهوة عربية محمصة',
                    'sku_base' => 'DEMO-COFFEE',
                    'type' => ProductType::Physical,
                    'status' => ProductStatus::Active,
                    'short_description' => 'عبوة تجريبية بوزن واضح لاختبار خصائص المنتجات الغذائية.',
                    'description' => 'منتج تجريبي يوضح عرض الوزن والعبوة ضمن نظام السمات المرن.',
                    'cost' => '5.0000',
                    'price' => '8.5000',
                    'compare_at_price' => '10.0000',
                    'track_inventory' => true,
                    'is_featured' => false,
                    'published_at' => now()->subHours(4),
                ],
            );
            $coffee->restore();
            $coffee->tags()->sync([$offerTag->id]);
            ProductAttributeValue::query()->updateOrCreate(
                ['product_id' => $coffee->id, 'attribute_id' => $weight->id],
                ['value_number' => '500.000000'],
            );
            $coffeeVariant = ProductVariant::withTrashed()->updateOrCreate(
                ['sku' => 'DEMO-COFFEE-500G'],
                ['product_id' => $coffee->id, 'name' => 'عبوة 500 غرام', 'option_signature' => 'default', 'cost' => '5.0000', 'price' => '8.5000', 'track_inventory' => true, 'is_active' => true],
            );
            $coffeeVariant->restore();
            $coffeeVariant->options()->sync([]);
            InventoryLevel::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'product_variant_id' => $coffeeVariant->id],
                ['quantity' => '35.0000', 'reserved_quantity' => '0.0000', 'reorder_point' => '5.0000'],
            );

            $electronicsCategory = Category::query()->where('slug', 'electronics')->firstOrFail();
            $headphones = Product::withTrashed()->updateOrCreate(
                ['slug' => 'demo-wireless-headphones'],
                [
                    'category_id' => $electronicsCategory->id,
                    'brand_id' => $brand->id,
                    'unit_id' => $unit->id,
                    'name' => 'سماعات لاسلكية يومية',
                    'sku_base' => 'DEMO-HEADPHONES',
                    'type' => ProductType::Physical,
                    'status' => ProductStatus::Active,
                    'short_description' => 'سماعات تجريبية لاختبار منتجات الإلكترونيات العامة.',
                    'description' => 'منتج تجريبي بخيار واحد، وسعر ومخزون مستقلين على مستوى المتغير.',
                    'cost' => '21.0000',
                    'price' => '39.0000',
                    'compare_at_price' => null,
                    'track_inventory' => true,
                    'is_featured' => true,
                    'published_at' => now()->subHours(2),
                ],
            );
            $headphones->restore();
            $headphones->tags()->sync([$newTag->id]);
            $headphonesVariant = ProductVariant::withTrashed()->updateOrCreate(
                ['sku' => 'DEMO-HEADPHONES-DEFAULT'],
                ['product_id' => $headphones->id, 'name' => 'الخيار الأساسي', 'option_signature' => 'default', 'cost' => '21.0000', 'price' => '39.0000', 'track_inventory' => true, 'is_active' => true],
            );
            $headphonesVariant->restore();
            $headphonesVariant->options()->sync([]);
            InventoryLevel::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'product_variant_id' => $headphonesVariant->id],
                ['quantity' => '16.0000', 'reserved_quantity' => '0.0000', 'reorder_point' => '3.0000'],
            );

            foreach ([
                'storefront.announcement' => 'بيانات العرض الحالية تجريبية ويمكن تعديلها من إعدادات الإدارة.',
                'storefront.sham_cash_destination' => 'DEMO-SHAM-CASH-ACCOUNT',
                'storefront.contact_phone' => '+963 900 000 000',
                'storefront.contact_address' => 'عنوان تجريبي — حدّثه من لوحة الإدارة',
                'storefront.page.delivery' => "تحدد مدة وتكلفة التوصيل بعد مراجعة عنوان الطلب.\nتظهر حالة الطلب دائماً في صفحة التتبع.",
                'storefront.page.returns' => 'هذه سياسة تجريبية. حدّث شروط الإرجاع الفعلية من إعدادات الإدارة قبل الإطلاق.',
                'storefront.page.privacy' => 'تُستخدم بيانات العميل لتجهيز الطلب وتوصيله ومتابعته فقط وفق سياسة المتجر المعتمدة.',
                'storefront.page.terms' => 'هذه شروط تجريبية. استبدلها بالشروط القانونية المعتمدة قبل الإطلاق.',
                'storefront.page.about' => 'KOKSHOPING منصة تجارة إلكترونية عربية متكاملة مرتبطة مباشرة بالمخزون والطلبات والإدارة.',
                'storefront.page.contact' => 'يمكن التواصل عبر بيانات الهاتف والعنوان الظاهرة في تذييل المتجر.',
            ] as $key => $value) {
                Setting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
            }
        });
    }
}

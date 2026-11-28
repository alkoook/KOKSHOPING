<?php

namespace Database\Seeders;

use App\Enums\AttributeType;
use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Tag;
use App\Models\Unit;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use LogicException;

class DemoMarketplaceSeeder extends Seeder
{
    /**
     * Seed a deterministic, development-only commerce catalogue.
     */
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('DemoMarketplaceSeeder may only run in local or testing environments.');
        }

        $this->publishMedia();

        DB::transaction(function (): void {
            $categories = $this->seedCategories();
            $brands = $this->seedBrands();
            [$attributes, $options] = $this->seedAttributes($categories);
            $tags = $this->seedTags();
            $unit = Unit::query()->where('symbol', 'pc')->firstOrFail();
            $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();
            $publishedAt = CarbonImmutable::parse('2026-09-15 09:00:00');

            foreach ($this->catalogue() as $index => $definition) {
                $product = Product::withTrashed()->updateOrCreate(
                    ['slug' => $definition['slug']],
                    [
                        'category_id' => $categories[$definition['category']]->id,
                        'brand_id' => $brands[$definition['brand']]->id,
                        'unit_id' => $unit->id,
                        'name' => $definition['name'],
                        'sku_base' => $definition['sku'],
                        'type' => ProductType::Physical,
                        'status' => ProductStatus::Active,
                        'short_description' => $definition['summary'],
                        'description' => $definition['description'],
                        'cost' => number_format($definition['price'] * 0.64, 4, '.', ''),
                        'price' => number_format($definition['price'], 4, '.', ''),
                        'compare_at_price' => isset($definition['compare_at']) ? number_format($definition['compare_at'], 4, '.', '') : null,
                        'track_inventory' => true,
                        'is_featured' => $definition['featured'] ?? false,
                        'published_at' => $publishedAt->addMinutes($index * 37),
                        'seo_title' => $definition['name'].' | KOKSHOPING',
                        'seo_description' => $definition['summary'],
                    ],
                );
                $product->restore();

                $productTagIds = [$tags['demo-marketplace']->id, $tags[$definition['tag'] ?? 'everyday']->id];
                if (isset($definition['compare_at'])) {
                    $productTagIds[] = $tags['offers']->id;
                }
                if ($index < 16) {
                    $productTagIds[] = $tags['new-arrivals']->id;
                }
                $product->tags()->sync(array_values(array_unique($productTagIds)));

                $this->seedAttributeValues($product, $definition['specs'] ?? [], $attributes);
                $this->seedVariants($product, $definition, $options, $warehouse);
                $this->seedImages($product, $definition);
            }
        });
    }

    /**
     * @return array<string, Category>
     */
    private function seedCategories(): array
    {
        $parents = Category::query()->whereIn('slug', [
            'electronics', 'fashion', 'home', 'groceries', 'other', 'vehicles', 'real-estate', 'food-beverage',
        ])->get()->keyBy('slug');

        $definitions = [
            ['electronics', 'phones', 'الموبايلات والأجهزة الذكية', 'هواتف يومية ورائدة مع خيارات تخزين واضحة.'],
            ['electronics', 'audio', 'الصوتيات والسماعات', 'سماعات ومكبرات صوت للاستخدام اليومي والعمل.'],
            ['electronics', 'gaming', 'الألعاب الإلكترونية', 'أجهزة وإكسسوارات ألعاب مختارة.'],
            ['fashion', 'mens-fashion', 'أزياء رجالية', 'قطع عملية بخامات ومقاسات متنوعة.'],
            ['fashion', 'womens-fashion', 'أزياء نسائية', 'اختيارات يومية بتفاصيل بسيطة وألوان هادئة.'],
            ['fashion', 'shoes', 'أحذية', 'أحذية يومية ورياضية بمقاسات متعددة.'],
            ['home', 'home-kitchen', 'المنزل والمطبخ', 'أجهزة وأدوات تساعد في تفاصيل البيت اليومية.'],
            ['home', 'home-living', 'الأثاث والمعيشة', 'قطع للمعيشة والتنظيم والإضاءة.'],
            ['groceries', 'pantry', 'مؤونة ومستلزمات يومية', 'قهوة وحبوب ومنتجات أساسية بأحجام مختلفة.'],
            ['other', 'personal-care', 'العناية الشخصية', 'منتجات عملية للعناية اليومية.'],
            ['vehicles', 'cars', 'سيارات', 'مركبات مع سنة الصنع والموديل بوضوح.'],
            ['real-estate', 'apartments', 'شقق وعقارات', 'عروض عقارية تجريبية بمساحات ومواصفات واضحة.'],
            ['food-beverage', 'beverages', 'مشروبات وضيافة', 'قهوة وشاي ومشروبات للاستخدام اليومي.'],
        ];

        $categories = [];
        foreach ($definitions as $sortOrder => [$parentSlug, $slug, $name, $description]) {
            $parent = $parents->get($parentSlug) ?? throw new LogicException("Missing parent category [$parentSlug]. Run ReferenceDataSeeder first.");
            $category = Category::withTrashed()->updateOrCreate(
                ['slug' => $slug],
                ['parent_id' => $parent->id, 'name' => $name, 'description' => $description, 'is_active' => true, 'sort_order' => $sortOrder + 1],
            );
            $category->restore();
            $categories[$slug] = $category;
        }

        foreach ($parents as $slug => $category) {
            $categories[$slug] = $category;
        }

        return $categories;
    }

    /**
     * @return array<string, Brand>
     */
    private function seedBrands(): array
    {
        $definitions = [
            'samsung' => 'Samsung', 'xiaomi' => 'Xiaomi', 'apple' => 'Apple', 'oneplus' => 'OnePlus',
            'sony' => 'Sony', 'anker' => 'Anker', 'jbl' => 'JBL', 'xbox' => 'Xbox',
            'levis' => "Levi's", 'adidas' => 'Adidas', 'nike' => 'Nike', 'puma' => 'Puma',
            'hm' => 'H&M', 'zara' => 'Zara', 'kok-essentials' => 'KOK Essentials',
            'philips' => 'Philips', 'tefal' => 'Tefal', 'ikea' => 'IKEA', 'bosch' => 'Bosch',
            'nescafe' => 'Nescafé', 'lavazza' => 'Lavazza', 'kok-local' => 'KOK Local',
            'nivea' => 'Nivea', 'cerave' => 'CeraVe', 'the-ordinary' => 'The Ordinary', 'dove' => 'Dove', 'oral-b' => 'Oral-B',
            'toyota' => 'Toyota', 'hyundai' => 'Hyundai', 'kia' => 'Kia',
        ];

        $brands = [];
        foreach ($definitions as $slug => $name) {
            $brand = Brand::withTrashed()->updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'description' => 'علامة مستخدمة ضمن بيانات العرض التجريبية فقط، من دون ادعاء شراكة أو اعتماد رسمي.', 'is_active' => true],
            );
            $brand->restore();
            $brands[$slug] = $brand;
        }

        return $brands;
    }

    /**
     * @param  array<string, Category>  $categories
     * @return array{0: array<string, Attribute>, 1: array<string, AttributeOption>}
     */
    private function seedAttributes(array $categories): array
    {
        $attributes = Attribute::query()->whereIn('code', ['color', 'size', 'material', 'weight', 'vehicle_make', 'vehicle_model', 'year', 'area', 'rooms'])->get()->keyBy('code')->all();

        foreach ([
            ['storage', 'سعة التخزين', AttributeType::Select, true, true],
            ['pack_size', 'حجم العبوة', AttributeType::Select, true, true],
            ['condition', 'الحالة', AttributeType::Select, true, false],
        ] as [$code, $name, $type, $filterable, $variantAxis]) {
            $attributes[$code] = Attribute::query()->updateOrCreate(
                ['code' => $code],
                ['name' => $name, 'type' => $type, 'is_filterable' => $filterable, 'is_variant_axis' => $variantAxis, 'is_required_by_default' => false],
            );
        }

        $optionDefinitions = [
            'color' => ['graphite' => 'غرافيتي', 'sand' => 'رملي', 'black' => 'أسود', 'white' => 'أبيض', 'blue' => 'أزرق', 'olive' => 'زيتي', 'rose' => 'وردي هادئ'],
            'size' => ['s' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL', '38' => '38', '39' => '39', '40' => '40', '41' => '41', '42' => '42', '43' => '43'],
            'storage' => ['128gb' => '128 GB', '256gb' => '256 GB', '512gb' => '512 GB'],
            'pack_size' => ['250g' => '250 غ', '500g' => '500 غ', '1kg' => '1 كغ', 'single' => 'قطعة واحدة', 'double' => 'عبوتان'],
            'condition' => ['new' => 'جديد', 'excellent' => 'مستعمل بحالة ممتازة'],
        ];

        $options = [];
        foreach ($optionDefinitions as $attributeCode => $definitions) {
            foreach ($definitions as $sortOrder => $label) {
                $code = (string) $sortOrder;
                $option = AttributeOption::query()->updateOrCreate(
                    ['attribute_id' => $attributes[$attributeCode]->id, 'code' => $code],
                    ['label' => $label, 'sort_order' => count($options) + 1, 'is_active' => true],
                );
                $options[$attributeCode.'.'.$code] = $option;
            }
        }

        $categoryAxes = [
            'phones' => ['color', 'storage'], 'audio' => ['color'], 'gaming' => ['storage'],
            'mens-fashion' => ['color', 'size', 'material'], 'womens-fashion' => ['color', 'size', 'material'],
            'shoes' => ['color', 'size', 'material'], 'pantry' => ['pack_size', 'weight'],
            'personal-care' => ['pack_size'], 'cars' => ['condition', 'vehicle_make', 'vehicle_model', 'year'],
            'apartments' => ['area', 'rooms'],
        ];

        foreach ($categoryAxes as $categorySlug => $codes) {
            foreach ($codes as $sortOrder => $code) {
                $attribute = $attributes[$code];
                $categories[$categorySlug]->attributes()->syncWithoutDetaching([
                    $attribute->id => [
                        'is_required' => false,
                        'is_filterable' => $attribute->is_filterable,
                        'is_variant_axis' => $attribute->is_variant_axis,
                        'sort_order' => $sortOrder + 1,
                    ],
                ]);
            }
        }

        return [$attributes, $options];
    }

    /**
     * @return array<string, Tag>
     */
    private function seedTags(): array
    {
        $definitions = [
            'demo-marketplace' => 'كتالوج العرض', 'offers' => 'عروض', 'new-arrivals' => 'وصل حديثًا',
            'everyday' => 'اختيارات يومية', 'premium-picks' => 'اختيارات مميزة', 'limited-stock' => 'كمية محدودة',
        ];

        $tags = [];
        foreach ($definitions as $slug => $name) {
            $tags[$slug] = Tag::query()->updateOrCreate(['slug' => $slug], ['name' => $name, 'is_active' => true]);
        }

        return $tags;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, AttributeOption>  $options
     */
    private function seedVariants(Product $product, array $definition, array $options, Warehouse $warehouse): void
    {
        $variants = $definition['variants'] ?? [[
            'name' => 'الخيار الأساسي', 'suffix' => 'DEFAULT', 'stock' => $definition['stock'], 'options' => [],
        ]];

        foreach ($variants as $variantDefinition) {
            $variantOptions = collect($variantDefinition['options'])
                ->map(fn (string $optionCode, string $attributeCode): AttributeOption => $options[$attributeCode.'.'.$optionCode]);
            $signature = $variantOptions->isEmpty()
                ? 'default'
                : $variantOptions->sortBy(fn (AttributeOption $option): int => $option->attribute_id)
                    ->map(fn (AttributeOption $option): string => $option->attribute->code.':'.$option->code)->implode('|');
            $price = $variantDefinition['price'] ?? $definition['price'];
            $variant = ProductVariant::withTrashed()->updateOrCreate(
                ['sku' => $definition['sku'].'-'.$variantDefinition['suffix']],
                [
                    'product_id' => $product->id,
                    'name' => $variantDefinition['name'],
                    'option_signature' => $signature,
                    'cost' => number_format($price * 0.64, 4, '.', ''),
                    'price' => number_format($price, 4, '.', ''),
                    'track_inventory' => true,
                    'is_active' => true,
                ],
            );
            $variant->restore();
            $variant->options()->sync($variantOptions->pluck('id')->all());

            $inventory = InventoryLevel::query()->firstOrNew(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id]);
            if (! $inventory->exists) {
                $inventory->reserved_quantity = '0.0000';
            }
            $inventory->quantity = number_format(max((float) $variantDefinition['stock'], (float) $inventory->reserved_quantity), 4, '.', '');
            $inventory->reorder_point = $variantDefinition['stock'] > 3 ? '3.0000' : '1.0000';
            $inventory->save();
        }
    }

    /**
     * @param  array<string, string|int|float>  $specifications
     * @param  array<string, Attribute>  $attributes
     */
    private function seedAttributeValues(Product $product, array $specifications, array $attributes): void
    {
        foreach ($specifications as $code => $value) {
            $values = is_numeric($value)
                ? ['value_number' => number_format((float) $value, 6, '.', ''), 'value_string' => null]
                : ['value_string' => (string) $value, 'value_number' => null];
            ProductAttributeValue::query()->updateOrCreate(
                ['product_id' => $product->id, 'attribute_id' => $attributes[$code]->id],
                $values,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function seedImages(Product $product, array $definition): void
    {
        $paths = collect($definition['images'] ?? [])->map(fn (string $file): string => 'demo-marketplace/'.$file);
        $staleImages = $product->images()->where('disk', 'public')->where('path', 'like', 'demo-marketplace/%');

        if ($paths->isEmpty()) {
            $staleImages->delete();
        } else {
            $staleImages->whereNotIn('path', $paths)->delete();
        }

        foreach ($definition['images'] ?? [] as $sortOrder => $file) {
            ProductImage::query()->updateOrCreate(
                ['product_id' => $product->id, 'path' => 'demo-marketplace/'.$file],
                [
                    'product_variant_id' => null,
                    'disk' => 'public',
                    'alt_text' => $product->name.' — صورة عرض تجريبية مولدة محليًا',
                    'is_primary' => $sortOrder === 0,
                    'sort_order' => $sortOrder,
                ],
            );
        }
    }

    private function publishMedia(): void
    {
        foreach (File::files(database_path('seeders/assets/demo-marketplace')) as $file) {
            Storage::disk('public')->put('demo-marketplace/'.$file->getFilename(), File::get($file->getPathname()));
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function catalogue(): array
    {
        $selectedSlugs = [
            'samsung-galaxy-s24-256',
            'sony-wh-1000xm5-headphones',
            'xbox-series-s-512',
            'levis-501-straight-jeans',
            'adidas-ultraboost-running-shoes',
            'hm-linen-shirt',
            'philips-air-fryer-62l',
            'lavazza-medium-roast-beans',
            'cerave-gentle-face-cleanser',
            'foldable-electric-scooter',
        ];

        $products = [
            ['phones', 'samsung', 'هاتف Samsung Galaxy S24 سعة 256GB', 'samsung-galaxy-s24-256', 'DM-PHN-S24', 799, 879, 18, ['smartphone.jpg', 'smartphone-alt.jpg'], 'هاتف رائد بشاشة واضحة وأداء سريع للاستخدام اليومي.', ['material' => 'ألمنيوم وزجاج'], true, 'premium-picks'],
            ['phones', 'xiaomi', 'هاتف Xiaomi Redmi Note 13', 'xiaomi-redmi-note-13', 'DM-PHN-RN13', 249, 279, 28, ['smartphone.jpg'], 'هاتف متوسط متوازن للاتصال والتصوير والتطبيقات اليومية.', ['material' => 'زجاج وبولي كربونيت'], true, 'offers'],
            ['phones', 'apple', 'هاتف Apple iPhone 15 سعة 128GB', 'apple-iphone-15-128', 'DM-PHN-IP15', 899, null, 9, ['smartphone-alt.jpg'], 'هاتف ذكي بتصميم متين وتجربة استخدام سلسة.', ['material' => 'ألمنيوم وزجاج'], true, 'limited-stock'],
            ['phones', 'oneplus', 'هاتف OnePlus Nord 3 سعة 256GB', 'oneplus-nord-3-256', 'DM-PHN-NORD3', 429, 469, 15, ['smartphone.jpg'], 'خيار عملي بشحن سريع وسعة مناسبة للعمل والترفيه.', ['material' => 'زجاج وبولي كربونيت'], false, 'everyday'],
            ['audio', 'sony', 'سماعات Sony WH-1000XM5 اللاسلكية', 'sony-wh-1000xm5-headphones', 'DM-AUD-XM5', 349, 399, 11, ['headphones.jpg'], 'سماعات رأس مريحة للاستماع والعمل والتنقل.', ['material' => 'معدن وبولي كربونيت'], true, 'premium-picks'],
            ['audio', 'anker', 'سماعات Anker Soundcore Q45', 'anker-soundcore-q45', 'DM-AUD-Q45', 129, 149, 22, ['headphones.jpg'], 'سماعات لاسلكية ببطارية طويلة وتصميم عملي.', ['material' => 'بولي كربونيت ونسيج'], false, 'offers'],
            ['audio', 'jbl', 'مكبر صوت JBL Flip 6 المحمول', 'jbl-flip-6-speaker', 'DM-AUD-FLIP6', 119, null, 17, ['speaker.jpg'], 'مكبر صوت محمول مناسب للمنزل والرحلات القصيرة.', ['material' => 'نسيج وبولي كربونيت'], false, 'everyday'],
            ['gaming', 'xbox', 'جهاز Xbox Series S سعة 512GB', 'xbox-series-s-512', 'DM-GAM-XSS', 329, 359, 7, ['gaming.jpg'], 'جهاز ألعاب رقمي بحجم مدمج وسعة تخزين عملية.', ['material' => 'بولي كربونيت'], true, 'limited-stock'],

            ['mens-fashion', 'levis', "بنطال Levi's 501 بقصة مستقيمة", 'levis-501-straight-jeans', 'DM-FSH-L501', 79, 95, 26, ['fashion.jpg'], 'بنطال جينز يومي بقصة مستقيمة ومقاسات متعددة.', ['material' => 'دينم قطني'], true, 'everyday'],
            ['shoes', 'adidas', 'حذاء Adidas Ultraboost للجري', 'adidas-ultraboost-running-shoes', 'DM-SHO-ULTRA', 159, 189, 20, ['sneakers.jpg', 'sneakers-alt.jpg'], 'حذاء رياضي مبطن للمشي والتمارين اليومية.', ['material' => 'نسيج ومطاط'], true, 'premium-picks'],
            ['shoes', 'nike', 'حذاء Nike Revolution اليومي', 'nike-revolution-everyday-shoes', 'DM-SHO-REV', 69, 79, 31, ['sneakers-alt.jpg'], 'حذاء خفيف للمشي والاستخدام اليومي.', ['material' => 'نسيج شبكي ومطاط'], false, 'offers'],
            ['mens-fashion', 'puma', 'هودي Puma قطني بسحاب', 'puma-cotton-zip-hoodie', 'DM-FSH-PUMA-H', 58, null, 23, ['fashion.jpg'], 'هودي عملي بطبقة داخلية ناعمة للطقس المعتدل.', ['material' => 'قطن وبوليستر'], false, 'everyday'],
            ['mens-fashion', 'hm', 'قميص H&M كتاني بأكمام طويلة', 'hm-linen-shirt', 'DM-FSH-HM-LN', 42, 49, 34, ['fashion.jpg'], 'قميص خفيف بقصة مريحة وألوان حيادية.', ['material' => 'كتان وقطن'], true, 'offers'],
            ['womens-fashion', 'zara', 'بليزر Zara بقصة مريحة', 'zara-relaxed-blazer', 'DM-FSH-ZR-BL', 89, null, 14, ['fashion.jpg'], 'بليزر يومي منظم بقصة مريحة للاستخدام المتعدد.', ['material' => 'فيسكوز وبوليستر'], false, 'premium-picks'],
            ['womens-fashion', 'kok-essentials', 'وشاح قطني خفيف بلون رملي', 'light-cotton-sand-scarf', 'DM-FSH-SCARF', 18, 24, 42, ['fashion.jpg'], 'وشاح ناعم وخفيف بتفاصيل بسيطة للاستخدام اليومي.', ['material' => 'قطن'], false, 'offers'],
            ['womens-fashion', 'kok-essentials', 'حقيبة يد جلدية عملية', 'everyday-leather-tote', 'DM-FSH-TOTE', 64, null, 19, ['fashion.jpg'], 'حقيبة واسعة بتقسيم داخلي بسيط ومقابض مريحة.', ['material' => 'جلد صناعي'], true, 'everyday'],

            ['home-kitchen', 'philips', 'قلاية Philips الهوائية سعة 6.2 لتر', 'philips-air-fryer-62l', 'DM-HOM-AF62', 169, 199, 13, ['home-kitchen.jpg'], 'قلاية هوائية بسعة عائلية وتحكم مباشر وسهل.', ['material' => 'معدن وبولي كربونيت'], true, 'offers'],
            ['home-kitchen', 'tefal', 'طقم أواني Tefal من 7 قطع', 'tefal-seven-piece-cookware', 'DM-HOM-TF7', 139, 159, 16, ['home-kitchen.jpg'], 'طقم أواني متدرج الأحجام للطبخ اليومي.', ['material' => 'ألمنيوم مطلي'], true, 'premium-picks'],
            ['home-living', 'ikea', 'مصباح طاولة IKEA بإضاءة دافئة', 'ikea-warm-table-lamp', 'DM-HOM-LAMP', 34, null, 27, ['home-kitchen.jpg'], 'مصباح صغير بإضاءة دافئة لطاولة العمل أو غرفة النوم.', ['material' => 'معدن وقماش'], false, 'everyday'],
            ['home-kitchen', 'philips', 'آلة قهوة Philips بالتنقيط', 'philips-drip-coffee-maker', 'DM-HOM-COFFEE', 74, 89, 12, ['home-kitchen.jpg'], 'آلة قهوة بسيطة لتحضير عدة أكواب بسهولة.', ['material' => 'زجاج وبولي كربونيت'], false, 'offers'],
            ['home-kitchen', 'bosch', 'مكنسة Bosch لاسلكية خفيفة', 'bosch-cordless-vacuum', 'DM-HOM-VAC', 219, null, 8, ['home-kitchen.jpg'], 'مكنسة لاسلكية للتنظيف السريع اليومي.', ['material' => 'ألمنيوم وبولي كربونيت'], true, 'limited-stock'],
            ['home-living', 'kok-essentials', 'طقم أغطية سرير قطنية', 'cotton-bedding-set', 'DM-HOM-BED', 52, 65, 24, ['property.jpg'], 'طقم أغطية ناعم بألوان هادئة لغرفة نوم مرتبة.', ['material' => 'قطن'], false, 'offers'],
            ['home-living', 'kok-essentials', 'منظم مدخل خشبي بثلاثة رفوف', 'wood-entryway-organizer', 'DM-HOM-ORG', 86, null, 6, ['property.jpg'], 'قطعة تنظيم مدمجة للأحذية والأغراض اليومية.', ['material' => 'خشب طبيعي'], false, 'limited-stock'],

            ['pantry', 'nescafe', 'قهوة Nescafé Gold سريعة التحضير', 'nescafe-gold-instant-coffee', 'DM-GRC-NES', 11.5, 13, 48, ['pantry.jpg'], 'قهوة سريعة التحضير بعبوة مناسبة للاستخدام المنزلي.', ['weight' => 200], false, 'offers'],
            ['pantry', 'lavazza', 'حبوب قهوة Lavazza متوسطة التحميص', 'lavazza-medium-roast-beans', 'DM-GRC-LAV', 18.5, null, 33, ['pantry.jpg'], 'حبوب قهوة متوسطة التحميص لماكينة القهوة أو المطحنة.', ['weight' => 500], true, 'premium-picks'],
            ['pantry', 'kok-local', 'عسل زهور طبيعي عبوة 500 غ', 'natural-flower-honey-500g', 'DM-GRC-HNY', 12, 15, 41, ['pantry.jpg'], 'عسل زهور بعبوة زجاجية محكمة للاستخدام اليومي.', ['weight' => 500], false, 'offers'],
            ['pantry', 'kok-local', 'زيت زيتون بكر عبوة 750 مل', 'extra-virgin-olive-oil-750ml', 'DM-GRC-OIL', 14, null, 29, ['pantry.jpg'], 'زيت زيتون للاستخدام في السلطات والطهي اليومي.', ['weight' => 750], true, 'everyday'],
            ['pantry', 'kok-local', 'أرز بسمتي طويل الحبة', 'long-grain-basmati-rice', 'DM-GRC-RICE', 7.5, 9, 55, ['pantry.jpg'], 'أرز طويل الحبة بعبوة عملية للمؤونة المنزلية.', ['weight' => 1000], false, 'offers'],
            ['pantry', 'kok-local', 'شاي أخضر بأوراق كاملة', 'whole-leaf-green-tea', 'DM-GRC-TEA', 6.5, null, 37, ['pantry.jpg'], 'شاي أخضر بأوراق كاملة في عبوة قابلة للإغلاق.', ['weight' => 250], false, 'everyday'],
            ['pantry', 'kok-local', 'تمر مختار عبوة 500 غ', 'selected-dates-500g', 'DM-GRC-DATE', 8, 10, 44, ['pantry.jpg'], 'تمر مختار بعبوة مناسبة للضيافة والاستخدام اليومي.', ['weight' => 500], false, 'offers'],
            ['pantry', 'kok-local', 'مكسرات مشكلة محمصة', 'roasted-mixed-nuts', 'DM-GRC-NUTS', 13.5, null, 21, ['pantry.jpg'], 'تشكيلة مكسرات محمصة بعبوة محكمة.', ['weight' => 500], false, 'premium-picks'],

            ['personal-care', 'nivea', 'لوشن Nivea للجسم 400 مل', 'nivea-body-lotion-400ml', 'DM-PCR-NIV', 9.5, 11, 38, ['personal-care.jpg'], 'لوشن يومي بقوام خفيف في عبوة عملية.', ['weight' => 400], false, 'offers'],
            ['personal-care', 'cerave', 'غسول CeraVe لطيف للوجه', 'cerave-gentle-face-cleanser', 'DM-PCR-CER', 17, null, 25, ['personal-care.jpg'], 'غسول لطيف للاستخدام اليومي ضمن روتين بسيط.', ['weight' => 236], true, 'premium-picks'],
            ['personal-care', 'the-ordinary', 'سيروم The Ordinary للعناية اليومية', 'the-ordinary-daily-serum', 'DM-PCR-ORD', 14, 16, 18, ['personal-care.jpg'], 'سيروم خفيف ضمن روتين العناية اليومي.', ['weight' => 30], false, 'offers'],
            ['personal-care', 'dove', 'شامبو Dove للعناية اليومية', 'dove-daily-care-shampoo', 'DM-PCR-DOV', 7.5, null, 46, ['personal-care.jpg'], 'شامبو بعبوة عائلية للاستخدام المعتاد.', ['weight' => 400], false, 'everyday'],
            ['personal-care', 'oral-b', 'فرشاة أسنان Oral-B ناعمة', 'oral-b-soft-toothbrush', 'DM-PCR-ORB', 4.5, 6, 63, ['personal-care.jpg'], 'فرشاة أسنان ناعمة للاستخدام اليومي.', ['weight' => 25], false, 'offers'],

            ['cars', 'toyota', 'Toyota Corolla 2021 بحالة ممتازة', 'toyota-corolla-2021-excellent', 'DM-VEH-COR21', 18400, null, 1, ['vehicle.jpg'], 'سيارة سيدان مستعملة بحالة عرض ممتازة ومواصفات واضحة.', ['vehicle_make' => 'Toyota', 'vehicle_model' => 'Corolla', 'year' => 2021], true, 'limited-stock'],
            ['cars', 'hyundai', 'Hyundai Tucson 2022 دفع أمامي', 'hyundai-tucson-2022-fwd', 'DM-VEH-TUC22', 26900, 27900, 1, ['vehicle.jpg'], 'سيارة كروس أوفر مستعملة بحالة جيدة للاستخدام العائلي.', ['vehicle_make' => 'Hyundai', 'vehicle_model' => 'Tucson', 'year' => 2022], true, 'offers'],
            ['cars', 'kia', 'Kia Sportage 2020 أوتوماتيك', 'kia-sportage-2020-automatic', 'DM-VEH-SP20', 22100, null, 1, ['vehicle.jpg'], 'سيارة عائلية مستعملة مع ناقل حركة أوتوماتيكي.', ['vehicle_make' => 'Kia', 'vehicle_model' => 'Sportage', 'year' => 2020], false, 'limited-stock'],
            ['vehicles', 'kok-essentials', 'سكوتر كهربائي قابل للطي', 'foldable-electric-scooter', 'DM-VEH-SCOOT', 549, 599, 5, ['vehicle.jpg'], 'سكوتر خفيف للمشاوير القصيرة مع تصميم قابل للطي.', ['material' => 'ألمنيوم'], false, 'offers'],

            ['apartments', 'kok-local', 'شقة مفروشة غرفتان في وسط المدينة', 'furnished-two-bedroom-city-apartment', 'DM-REA-APT2', 68500, null, 1, ['property.jpg'], 'شقة عرض تجريبية مفروشة بإضاءة طبيعية وتوزيع عملي.', ['area' => 112, 'rooms' => 2], true, 'premium-picks'],
            ['apartments', 'kok-local', 'شقة عائلية ثلاث غرف مع شرفة', 'family-three-bedroom-apartment', 'DM-REA-APT3', 92000, 96500, 1, ['property.jpg'], 'شقة عائلية تجريبية بمساحة مريحة وشرفة خارجية.', ['area' => 148, 'rooms' => 3], true, 'offers'],
            ['real-estate', 'kok-local', 'مكتب تجاري جاهز للاستخدام', 'ready-commercial-office', 'DM-REA-OFF', 54000, null, 1, ['property.jpg'], 'مكتب تجاري تجريبي بتقسيم مرن ومدخل مستقل.', ['area' => 86, 'rooms' => 3], false, 'limited-stock'],
            ['real-estate', 'kok-local', 'أرض سكنية ضمن مخطط منظم', 'residential-land-organized-plan', 'DM-REA-LAND', 31000, null, 1, [], 'عرض عقاري تجريبي لأرض سكنية ببيانات مساحة واضحة.', ['area' => 420, 'rooms' => 0], false, 'limited-stock'],

            ['beverages', 'lavazza', 'قهوة Lavazza مطحونة 250 غ', 'lavazza-ground-coffee-250g', 'DM-BEV-LAVG', 9, 11, 36, ['pantry.jpg'], 'قهوة مطحونة بعبوة صغيرة مناسبة للتجربة.', ['weight' => 250], false, 'offers'],
            ['beverages', 'kok-local', 'عصير برتقال طبيعي 1 لتر', 'natural-orange-juice-1l', 'DM-BEV-OJ', 4.25, null, 50, ['pantry.jpg'], 'عصير برتقال ضمن عبوة مبردة للاستخدام اليومي.', ['weight' => 1000], false, 'everyday'],
            ['food-beverage', 'kok-local', 'شوكولا داكنة مع اللوز', 'dark-chocolate-with-almonds', 'DM-BEV-CHO', 5.5, 6.5, 32, ['pantry.jpg'], 'لوح شوكولا داكنة مع قطع لوز محمصة.', ['weight' => 100], false, 'offers'],
            ['beverages', 'kok-local', 'مياه غازية بنكهة الليمون', 'lemon-sparkling-water', 'DM-BEV-SPR', 2.25, null, 72, ['pantry.jpg'], 'مياه غازية خفيفة بنكهة الليمون في عبوة فردية.', ['weight' => 330], false, 'everyday'],
        ];

        $variantDefinitions = [
            'samsung-galaxy-s24-256' => [
                ['name' => '256 GB / غرافيتي', 'suffix' => '256-GRA', 'stock' => 10, 'options' => ['storage' => '256gb', 'color' => 'graphite']],
                ['name' => '256 GB / رملي', 'suffix' => '256-SND', 'stock' => 8, 'options' => ['storage' => '256gb', 'color' => 'sand']],
            ],
            'xiaomi-redmi-note-13' => [
                ['name' => '128 GB / أسود', 'suffix' => '128-BLK', 'stock' => 17, 'options' => ['storage' => '128gb', 'color' => 'black']],
                ['name' => '256 GB / أزرق', 'suffix' => '256-BLU', 'price' => 279, 'stock' => 11, 'options' => ['storage' => '256gb', 'color' => 'blue']],
            ],
            'apple-iphone-15-128' => [
                ['name' => '128 GB / أسود', 'suffix' => '128-BLK', 'stock' => 6, 'options' => ['storage' => '128gb', 'color' => 'black']],
                ['name' => '256 GB / أزرق', 'suffix' => '256-BLU', 'price' => 999, 'stock' => 3, 'options' => ['storage' => '256gb', 'color' => 'blue']],
            ],
            'levis-501-straight-jeans' => $this->sizedVariants([['m', 'M', 10], ['l', 'L', 9], ['xl', 'XL', 7]]),
            'adidas-ultraboost-running-shoes' => $this->sizedVariants([['40', '40', 6], ['41', '41', 8], ['42', '42', 6]]),
            'nike-revolution-everyday-shoes' => $this->sizedVariants([['39', '39', 10], ['40', '40', 11], ['41', '41', 10]]),
            'hm-linen-shirt' => $this->sizedVariants([['s', 'S', 12], ['m', 'M', 13], ['l', 'L', 9]]),
            'long-grain-basmati-rice' => [
                ['name' => 'عبوة 500 غ', 'suffix' => '500G', 'price' => 4.25, 'stock' => 24, 'options' => ['pack_size' => '500g']],
                ['name' => 'عبوة 1 كغ', 'suffix' => '1KG', 'stock' => 31, 'options' => ['pack_size' => '1kg']],
            ],
        ];

        return collect($products)
            ->filter(fn (array $row): bool => in_array($row[3], $selectedSlugs, true))
            ->map(function (array $row) use ($variantDefinitions): array {
                [$category, $brand, $name, $slug, $sku, $price, $compareAt, $stock, $images, $summary, $specs, $featured, $tag] = $row;
                $definition = compact('category', 'brand', 'name', 'slug', 'sku', 'price', 'stock', 'images', 'summary', 'specs', 'featured', 'tag');
                $definition['description'] = $summary.' هذا المنتج جزء من كتالوج تطوير محلي لاختبار التصفح، المتغيرات، المخزون، السلة والدفع، ولا يتضمن تقييمات أو ادعاءات غير متحقق منها.';
                if ($compareAt !== null) {
                    $definition['compare_at'] = $compareAt;
                }
                if (isset($variantDefinitions[$slug])) {
                    $definition['variants'] = $variantDefinitions[$slug];
                }

                return $definition;
            })->values()->all();
    }

    /**
     * @param  list<array{0: string, 1: string, 2: int}>  $sizes
     * @return list<array{name: string, suffix: string, stock: int, options: array{size: string}}>
     */
    private function sizedVariants(array $sizes): array
    {
        return collect($sizes)->map(fn (array $size): array => [
            'name' => 'مقاس '.$size[1],
            'suffix' => strtoupper($size[0]),
            'stock' => $size[2],
            'options' => ['size' => $size[0]],
        ])->all();
    }
}

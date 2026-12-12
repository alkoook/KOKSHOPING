<?php

namespace Database\Seeders;

use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Models\Category;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class BrowserVisualFixtureSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Browser fixtures are restricted to local and testing environments.');
        }

        foreach (['demo-marketplace/vehicle.jpg', 'demo-marketplace/sneakers.jpg'] as $imagePath) {
            if (! Storage::disk('public')->exists($imagePath)) {
                throw new RuntimeException('Read-only browser fixture image is missing: '.$imagePath);
            }
        }

        DB::transaction(function (): void {
            $category = Category::query()->firstOrFail();
            $unit = Unit::query()->firstOrFail();
            $warehouse = Warehouse::query()->where('code', 'MAIN')->firstOrFail();

            foreach ([
                ['slug' => 'browser-fixture-vehicle', 'name' => 'منتج اختبار العرض الأفقي', 'image' => 'demo-marketplace/vehicle.jpg', 'featured' => true, 'price' => '95.0000', 'compare' => null],
                ['slug' => 'browser-fixture-sneakers', 'name' => 'منتج اختبار العرض العمودي', 'image' => 'demo-marketplace/sneakers.jpg', 'featured' => false, 'price' => '45.0000', 'compare' => '55.0000'],
            ] as $definition) {
                $product = Product::query()->firstOrCreate(['slug' => $definition['slug']], [
                    'category_id' => $category->id,
                    'unit_id' => $unit->id,
                    'name' => $definition['name'],
                    'sku_base' => strtoupper($definition['slug']),
                    'type' => ProductType::Physical,
                    'status' => ProductStatus::Active,
                    'price' => $definition['price'],
                    'compare_at_price' => $definition['compare'],
                    'cost' => '20.0000',
                    'track_inventory' => true,
                    'is_featured' => $definition['featured'],
                    'published_at' => now()->subDay(),
                ]);
                $variant = ProductVariant::query()->firstOrCreate(['sku' => strtoupper($definition['slug']).'-DEFAULT'], [
                    'product_id' => $product->id,
                    'name' => 'الافتراضي',
                    'option_signature' => 'default',
                    'price' => $definition['price'],
                    'track_inventory' => true,
                    'is_active' => true,
                ]);
                InventoryLevel::query()->firstOrCreate(
                    ['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id],
                    ['quantity' => '10.0000', 'reserved_quantity' => '0.0000'],
                );
                ProductImage::query()->firstOrCreate(
                    ['product_id' => $product->id, 'disk' => 'public', 'path' => $definition['image']],
                    ['alt_text' => $definition['name'], 'is_primary' => true, 'sort_order' => 0],
                );
            }

            Promotion::query()->firstOrCreate(['title' => 'عرض المعاينة البصرية'], [
                'description' => 'معاينة شكل العرض على مختلف الشاشات.',
                'badge' => 'عرض خاص',
                'image_path' => 'demo-marketplace/sneakers.jpg',
                'scope' => 'product',
                'product_id' => Product::query()->where('slug', 'browser-fixture-sneakers')->value('id'),
                'discount_type' => 'percentage',
                'value' => '10.0000',
                'minimum_quantity' => 1,
                'is_active' => true,
                'show_on_home' => true,
                'created_by' => User::query()->firstOrFail()->id,
            ]);
        });
    }
}

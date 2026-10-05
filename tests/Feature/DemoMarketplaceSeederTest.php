<?php

use App\Livewire\Storefront\ProductShow;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Tag;
use Database\Seeders\DemoMarketplaceSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('the development marketplace seeder is deterministic and idempotent', function () {
    Storage::fake('public');
    $this->seed(ReferenceDataSeeder::class);
    $this->seed(DemoMarketplaceSeeder::class);

    $snapshot = function (): array {
        $tag = Tag::query()->where('slug', 'demo-marketplace')->firstOrFail();
        $productIds = $tag->products()->pluck('products.id');
        $variantIds = ProductVariant::query()->whereIn('product_id', $productIds)->pluck('id');

        return [
            'products' => $productIds->count(),
            'variants' => $variantIds->count(),
            'images' => ProductImage::query()->whereIn('product_id', $productIds)->count(),
            'inventory' => InventoryLevel::query()->whereIn('product_variant_id', $variantIds)->count(),
            'tag_links' => DB::table('product_tag')->whereIn('product_id', $productIds)->count(),
            'stored_media' => count(Storage::disk('public')->files('demo-marketplace')),
        ];
    };

    $firstRun = $snapshot();
    $this->seed(DemoMarketplaceSeeder::class);
    $secondRun = $snapshot();

    expect($firstRun)->toBe([
        'products' => 48,
        'variants' => 60,
        'images' => 49,
        'inventory' => 60,
        'tag_links' => 119,
        'stored_media' => 13,
    ])->and($secondRun)->toBe($firstRun)
        ->and(Product::query()->whereHas('tags', fn ($query) => $query->where('tags.slug', 'demo-marketplace'))->doesntHave('images')->count())->toBe(1)
        ->and(Product::query()->whereHas('tags', fn ($query) => $query->where('tags.slug', 'demo-marketplace'))->has('images', '>=', 2)->count())->toBe(2);

    $phone = Product::query()->where('slug', 'samsung-galaxy-s24-256')->firstOrFail();
    $color = Attribute::query()->where('code', 'color')->firstOrFail();
    $sand = AttributeOption::query()->whereBelongsTo($color)->where('code', 'sand')->firstOrFail();
    $sandVariant = $phone->variants()->whereHas('options', fn ($query) => $query->whereKey($sand))->firstOrFail();

    Livewire::test(ProductShow::class, ['product' => $phone])
        ->call('selectOption', $color->id, $sand->id)
        ->assertSet('selectedOptions.'.$color->id, $sand->id)
        ->assertSet('selectedVariantId', $sandVariant->id);
});

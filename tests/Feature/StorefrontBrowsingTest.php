<?php

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

function browsingProduct(array $overrides = []): Product
{
    $product = Product::factory()->create($overrides);
    $variant = ProductVariant::factory()->for($product)->create(['price' => '22.5000']);
    $warehouse = Warehouse::factory()->create();
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '8.0000',
        'reserved_quantity' => '0.0000',
    ]);

    return $product;
}

test('guests can browse the public home category and published product', function () {
    $product = browsingProduct(['name' => 'Public Linen Shirt', 'published_at' => now()->subMinute()]);

    $this->get(route('storefront.home'))->assertOk()->assertSee('Public Linen Shirt');
    $this->get(route('storefront.categories.show', $product->category))->assertOk()->assertSee('Public Linen Shirt');
    $this->get(route('storefront.products.show', $product))->assertOk()->assertSee('Public Linen Shirt');
});

test('mobile storefront navigation and filter sheets render closed and checkout hides bottom navigation', function () {
    $product = browsingProduct(['published_at' => now()->subMinute()]);

    $this->get(route('storefront.home'))
        ->assertOk()
        ->assertSee('id="store-mobile-menu"', false)
        ->assertSee('x-cloak x-show="menuOpen"', false)
        ->assertSee('class="store-bottom-nav"', false)
        ->assertSee('id="store-search-overlay"', false);

    $this->get(route('storefront.categories.show', $product->category))
        ->assertOk()
        ->assertSee('id="store-filter-sheet"', false)
        ->assertSee('x-cloak x-show="filtersOpen"', false)
        ->assertSee('aria-modal="true"', false);

    $this->withSession(['storefront.cart' => [$product->variants()->value('id') => 1]])
        ->get(route('storefront.checkout'))
        ->assertOk()
        ->assertSee('id="store-checkout-form"', false)
        ->assertDontSee('class="store-bottom-nav"', false)
        ->assertSee('class="store-checkout-mobile-bar"', false);
});

test('draft future scheduled and inactive-category products are not public', function () {
    $draft = browsingProduct(['status' => ProductStatus::Draft, 'name' => 'Private Draft Product']);
    $future = browsingProduct(['status' => ProductStatus::Scheduled, 'published_at' => now()->addDay(), 'name' => 'Future Scheduled Product']);
    $inactiveCategory = Category::factory()->create(['is_active' => false]);
    $inactive = browsingProduct(['category_id' => $inactiveCategory->id, 'name' => 'Inactive Category Product']);

    $this->get(route('storefront.products.show', $draft))->assertNotFound();
    $this->get(route('storefront.products.show', $future))->assertNotFound();
    $this->get(route('storefront.products.show', $inactive))->assertNotFound();
    $this->get(route('storefront.search', ['q' => 'Product']))
        ->assertOk()
        ->assertDontSee('Private Draft Product')
        ->assertDontSee('Future Scheduled Product')
        ->assertDontSee('Inactive Category Product');
});

test('scheduled products become public after their publication time', function () {
    $product = browsingProduct([
        'status' => ProductStatus::Scheduled,
        'published_at' => now()->subSecond(),
        'name' => 'Released Scheduled Product',
    ]);

    $this->get(route('storefront.products.show', $product))->assertOk()->assertSee('Released Scheduled Product');
});

test('home product cards do not reload each variant parent product', function () {
    $product = browsingProduct([
        'is_featured' => true,
        'name' => 'Lazy Loading Regression Product',
        'price' => '19.5000',
    ]);
    $product->variants()->update(['price' => null]);

    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->get(route('storefront.home'))
        ->assertOk()
        ->assertSee('Lazy Loading Regression Product')
        ->assertSee('19.50');

    $variantParentQueries = collect($queries)->filter(
        fn (string $sql): bool => preg_match('/where\s+["`]?products["`]?\s*\.\s*["`]?id["`]?\s*=\s*\?/i', $sql) === 1,
    );

    expect($variantParentQueries)->toBeEmpty();
});

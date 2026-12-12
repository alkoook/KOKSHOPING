<?php

use App\Livewire\Admin\Products\Form as ProductForm;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function productImageAdmin(): User
{
    $user = User::factory()->create(['is_active' => true]);
    $user->assignRole('Super Admin');

    return $user;
}

it('shows the next-step choices after a product was created', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    $admin = productImageAdmin();
    $product = Product::factory()->create();
    session()->flash('product_created', true);

    $this->actingAs($admin)->get(route('admin.products.edit', $product))
        ->assertOk()
        ->assertSee('إكمال الصور والخيارات')
        ->assertSee('إضافة منتج آخر')
        ->assertSee('العودة للمنتجات');
});

it('replaces the main image and serves the saved image on the storefront', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    Storage::fake('local');
    Storage::fake('public');
    $admin = productImageAdmin();
    $product = Product::factory()->create(['published_at' => now(), 'is_featured' => false]);
    $component = Livewire::actingAs($admin)->test(ProductForm::class, ['product' => $product]);

    $component->set('primaryImage', UploadedFile::fake()->image('main-first.png'))
        ->call('uploadPrimaryImage')
        ->assertHasNoErrors();

    $firstImage = ProductImage::query()->where('product_id', $product->id)->where('is_primary', true)->sole();
    Storage::disk('public')->assertExists($firstImage->path);

    $component->set('primaryImage', UploadedFile::fake()->image('main-second.png'))
        ->call('uploadPrimaryImage')
        ->assertHasNoErrors();

    $mainImage = ProductImage::query()->where('product_id', $product->id)->where('is_primary', true)->sole();
    expect($mainImage->path)->not->toBe($firstImage->path);
    Storage::disk('public')->assertMissing($firstImage->path);
    Storage::disk('public')->assertExists($mainImage->path);

    $component->set('newImage', UploadedFile::fake()->image('gallery.png'))
        ->call('uploadGalleryImage')
        ->assertHasNoErrors();
    $galleryImage = ProductImage::query()->where('product_id', $product->id)->where('is_primary', false)->sole();

    $variant = ProductVariant::factory()->for($product)->create();
    $warehouse = Warehouse::factory()->create();
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '5.0000',
        'reserved_quantity' => '0.0000',
    ]);

    $this->get(route('storefront.products.show', $product))
        ->assertOk()
        ->assertSeeInOrder([$mainImage->path, $galleryImage->path])
        ->assertSee('store-gallery-thumb', false);
});

it('uploads eleven images one at a time, promotes the first to main, and rejects the twelfth', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    Storage::fake('local');
    Storage::fake('public');
    $admin = productImageAdmin();
    $product = Product::factory()->create(['is_featured' => false]);
    $component = Livewire::actingAs($admin)->test(ProductForm::class, ['product' => $product]);
    foreach (range(1, 11) as $number) {
        $component->set('newImage', UploadedFile::fake()->image("gallery-{$number}.png"))
            ->call('uploadGalleryImage')
            ->assertHasNoErrors();
    }

    $images = ProductImage::query()->where('product_id', $product->id)->orderBy('sort_order')->get();
    expect($images)->toHaveCount(11)
        ->and($images->where('is_primary', true))->toHaveCount(1)
        ->and($images->first()->is_primary)->toBeTrue()
        ->and($images->where('is_primary', false))->toHaveCount(10);

    $component->set('newImage', UploadedFile::fake()->image('gallery-over-limit.png'))
        ->call('uploadGalleryImage')
        ->assertHasErrors(['newImage']);

    expect(ProductImage::query()->where('product_id', $product->id)->count())->toBe(11);
});

it('rejects unsupported image formats and oversized images with specific validation messages', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    Storage::fake('local');
    Storage::fake('public');
    $admin = productImageAdmin();
    $product = Product::factory()->create(['is_featured' => false]);

    $component = Livewire::actingAs($admin)->test(ProductForm::class, ['product' => $product]);
    $component->set('newImage', UploadedFile::fake()->create('unsafe.svg', 10, 'image/svg+xml'))
        ->call('uploadGalleryImage')
        ->assertHasErrors(['newImage' => 'mimes'])
        ->assertSee('صيغة الصورة يجب أن تكون JPG أو JPEG أو PNG أو WebP.');

    Livewire::actingAs($admin)->test(ProductForm::class, ['product' => $product])
        ->set('newImage', UploadedFile::fake()->image('too-large.png')->size(10241))
        ->assertHasErrors(['newImage'])
        ->assertSee('يجب ألا يتجاوز حجم الصورة 10 ميغابايت.');

    expect(ProductImage::query()->where('product_id', $product->id)->count())->toBe(0);
    expect(Storage::disk('public')->allFiles())->toBeEmpty();
});

it('switches the main image atomically and promotes the next image when deleting it', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    Storage::fake('local');
    Storage::fake('public');
    $admin = productImageAdmin();
    $product = Product::factory()->create(['is_featured' => false]);
    $component = Livewire::actingAs($admin)->test(ProductForm::class, ['product' => $product]);

    foreach (['first', 'second', 'third'] as $name) {
        $component->set('newImage', UploadedFile::fake()->image("{$name}.jpg"))->call('uploadGalleryImage')->assertHasNoErrors();
    }

    $images = ProductImage::query()->where('product_id', $product->id)->orderBy('sort_order')->get();
    $first = $images[0];
    $second = $images[1];
    $third = $images[2];
    expect($first->is_primary)->toBeTrue();

    $component->call('setPrimaryImage', $second->id)->assertHasNoErrors();
    expect(ProductImage::query()->where('product_id', $product->id)->where('is_primary', true)->value('id'))->toBe($second->id);

    $component->call('deleteImage', $second->id)->assertHasNoErrors();
    expect(ProductImage::query()->where('product_id', $product->id)->where('is_primary', true)->value('id'))->toBe($first->id);
    Storage::disk('public')->assertMissing($second->path);

    $component->call('deleteImage', $first->id)->assertHasNoErrors();
    expect(ProductImage::query()->where('product_id', $product->id)->where('is_primary', true)->value('id'))->toBe($third->id);
    Storage::disk('public')->assertMissing($first->path);
});

it('renders the storefront drawer with a body teleport target', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    $this->get(route('storefront.home'))
        ->assertOk()
        ->assertSee('x-teleport="body"', false)
        ->assertSee('id="store-mobile-menu"', false)
        ->assertSee('x-cloak x-show="menuOpen"', false)
        ->assertDontSee('store-announcement', false);
});

it('renders the fixed-layout admin top header and sidebar controls', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    $admin = productImageAdmin();

    $this->actingAs($admin)
        ->get(route('admin.products.create'))
        ->assertOk()
        ->assertSee('<header class="admin-topbar">', false)
        ->assertSee('admin-topbar-inner', false)
        ->assertSee('admin-command-field', false)
        ->assertSee('تفضيلات الحساب')
        ->assertSee('تسجيل الخروج');
});

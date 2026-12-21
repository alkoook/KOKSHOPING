<?php

namespace App\Livewire\Admin\Products;

use App\Enums\AttributeType;
use App\Enums\FulfillmentMode;
use App\Enums\ProductStatus;
use App\Enums\ProductType;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Currency;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoiceItem;
use App\Models\ShippingMethod;
use App\Models\Supplier;
use App\Models\Tag;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\AuditService;
use App\Services\SupplierFulfillmentService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

class Form extends Component
{
    use WithFileUploads {
        _uploadErrored as private throwDefaultUploadError;
    }

    public ?int $productId = null;

    public string $name = '';

    public string $slug = '';

    public string $sku = '';

    public ?int $categoryId = null;

    public ?int $brandId = null;

    public ?int $unitId = null;

    public string $type = 'physical';

    public string $status = 'draft';

    public string $cost = '0.0000';

    public string $price = '0.0000';

    public ?string $priceSyp = null;

    public ?string $compareAtPrice = null;

    public string $shortDescription = '';

    public string $description = '';

    public string $seoTitle = '';

    public string $seoDescription = '';

    public bool $trackInventory = true;

    public string $fulfillmentMode = 'stock_owned';

    /** @var array<int, array<string, mixed>> */
    public array $availabilityInputs = [];

    public bool $isFeatured = false;

    public string $publishAt = '';

    /** @var array<int, mixed> */
    public array $attributeValues = [];

    /** @var list<int|string> */
    public array $selectedTagIds = [];

    /** @var list<int|string> */
    public array $freeShippingMethodIds = [];

    public ?TemporaryUploadedFile $newImage = null;

    public ?TemporaryUploadedFile $primaryImage = null;

    public string $variantName = '';

    public string $variantSku = '';

    public string $defaultVariantBarcode = '';

    /** @var array<int, string> */
    public array $variantBarcodes = [];

    public string $variantBarcode = '';

    public string $variantCost = '';

    public string $variantPrice = '';

    public string $variantPriceSyp = '';

    /** @var array<int, array{usd:string,syp:string}> */
    public array $variantPrices = [];

    /** @var list<int|string> */
    public array $variantOptionIds = [];

    public function mount(?Product $product = null): void
    {
        if (! $product?->exists) {
            return;
        }

        $product->load(['variants.supplierAvailability.supplier', 'variants.supplierAvailability.verifier', 'attributeValues.attribute', 'tags:id', 'freeShippingMethods:id']);
        $defaultVariant = $product->variants->firstWhere('option_signature', 'default') ?? $product->variants->first();
        $this->productId = $product->id;
        $this->name = $product->name;
        $this->slug = $product->slug;
        $this->sku = $defaultVariant?->sku ?? $product->sku_base ?? '';
        $this->defaultVariantBarcode = $defaultVariant?->barcode ?? '';
        $this->categoryId = $product->category_id;
        $this->brandId = $product->brand_id;
        $this->unitId = $product->unit_id;
        $this->type = $product->type->value;
        $this->status = $product->status->value;
        $this->cost = $product->cost;
        $this->price = $product->price;
        $this->priceSyp = $product->price_syp;
        $this->compareAtPrice = $product->compare_at_price;
        $this->shortDescription = $product->short_description ?? '';
        $this->description = $product->description ?? '';
        $this->seoTitle = $product->seo_title ?? '';
        $this->seoDescription = $product->seo_description ?? '';
        $this->trackInventory = $product->track_inventory;
        $this->fulfillmentMode = $product->fulfillment_mode?->value ?? FulfillmentMode::StockOwned->value;
        $this->isFeatured = $product->is_featured;
        $this->publishAt = $product->published_at?->format('Y-m-d\TH:i') ?? '';
        $this->selectedTagIds = $product->tags->pluck('id')->all();
        $this->freeShippingMethodIds = $product->freeShippingMethods->pluck('id')->all();

        foreach ($product->variants as $variant) {
            $this->variantPrices[$variant->id] = ['usd' => $variant->price ?? '', 'syp' => $variant->price_syp ?? ''];
            $this->variantBarcodes[$variant->id] = $variant->barcode ?? '';
            $availability = $variant->supplierAvailability;
            $validityHours = $availability?->verified_at !== null && $availability->expires_at !== null
                ? max(1, (int) $availability->verified_at->diffInHours($availability->expires_at))
                : 24;
            $this->availabilityInputs[$variant->id] = [
                'quantity' => $availability?->confirmed_quantity ?? '',
                'validity_hours' => $validityHours,
                'supplier_id' => $availability?->supplier_id ?? '',
                'estimated_unit_cost' => $availability?->estimated_unit_cost ?? '',
                'estimated_currency' => $availability?->estimated_currency ?? '',
                'reference' => $availability?->supplier_reference ?? '',
                'note' => $availability?->verification_note ?? '',
            ];
        }

        foreach ($product->attributeValues as $value) {
            $this->attributeValues[$value->attribute_id] = match ($value->attribute->type) {
                AttributeType::Number => $value->value_number,
                AttributeType::Boolean => $value->value_boolean,
                AttributeType::Date => $value->value_date?->format('Y-m-d'),
                AttributeType::Select => $value->attribute_option_id,
                AttributeType::MultiSelect => $value->value_json ?? [],
                default => $value->value_string,
            };
        }
    }

    public function updatedType(string $value): void
    {
        $this->trackInventory = ProductType::tryFrom($value)?->tracksInventoryByDefault() ?? false;
    }

    public function save(AuditService $audit): void
    {
        abort_unless(auth()->user()->can($this->productId ? 'products.update' : 'products.create'), 403);
        $this->slug = $this->slug !== '' ? Str::slug($this->slug) : Str::slug($this->name);
        $product = $this->productId ? Product::query()->with('variants')->findOrFail($this->productId) : null;
        $defaultVariant = $product?->variants->firstWhere('option_signature', 'default') ?? $product?->variants->first();
        $oldValues = $product?->only(['category_id', 'brand_id', 'name', 'slug', 'type', 'status', 'cost', 'price', 'track_inventory', 'fulfillment_mode', 'is_featured']);
        $rules = $this->productRules($defaultVariant?->id);
        $categoryAttributes = $this->categoryAttributes();

        foreach ($categoryAttributes as $attribute) {
            $rules['attributeValues.'.$attribute->id] = $this->attributeRule($attribute);

            if ($attribute->type === AttributeType::MultiSelect) {
                $rules['attributeValues.'.$attribute->id.'.*'] = [
                    'integer', 'distinct', Rule::exists('attribute_options', 'id')->where('attribute_id', $attribute->id),
                ];
            }
        }

        $validated = $this->validate($rules, $this->arabicValidationMessages(), $this->arabicValidationAttributes());

        if ($product !== null) {
            try {
                $product->assertCanChangeFulfillmentMode(FulfillmentMode::from($validated['fulfillmentMode']));
            } catch (DomainException $exception) {
                $this->addError('fulfillmentMode', UserFacingMessage::fromException($exception));

                return;
            }
        }

        $savedProduct = DB::transaction(function () use ($validated, $product, $defaultVariant, $categoryAttributes, $audit, $oldValues): Product {
            $savedProduct = Product::query()->updateOrCreate(
                ['id' => $product?->id],
                [
                    'category_id' => $validated['categoryId'], 'brand_id' => $validated['brandId'], 'unit_id' => $validated['unitId'],
                    'name' => $validated['name'], 'slug' => $validated['slug'], 'sku_base' => $validated['sku'],
                    'type' => $validated['type'], 'status' => $validated['status'], 'cost' => $product?->cost ?? '0.0000', 'price' => $validated['price'], 'price_syp' => $validated['priceSyp'] ?: null,
                    'compare_at_price' => $validated['compareAtPrice'], 'fulfillment_mode' => $validated['fulfillmentMode'], 'short_description' => $validated['shortDescription'] ?: null,
                    'description' => $validated['description'] ?: null, 'track_inventory' => $validated['trackInventory'],
                    'is_featured' => $validated['isFeatured'], 'seo_title' => $validated['seoTitle'] ?: null,
                    'seo_description' => $validated['seoDescription'] ?: null,
                    'published_at' => match ($validated['status']) {
                        ProductStatus::Active->value => $product?->published_at ?? now(),
                        ProductStatus::Scheduled->value => $validated['publishAt'],
                        default => null,
                    },
                ],
            );

            $variantValues = ['name' => 'Default', 'sku' => $validated['sku'], 'barcode' => $validated['defaultVariantBarcode'] ?: null, 'option_signature' => 'default', 'cost' => null, 'price' => null, 'price_syp' => null, 'track_inventory' => $validated['trackInventory'], 'is_active' => true, 'deleted_at' => null];
            $variant = $defaultVariant;

            if ($variant !== null) {
                $variant->restore();
                $variant->update($variantValues);
            } else {
                $variant = $savedProduct->variants()->create($variantValues);
            }

            if ($validated['fulfillmentMode'] !== FulfillmentMode::SupplierSourced->value) {
                foreach (Warehouse::query()->where('is_active', true)->pluck('id') as $warehouseId) {
                    InventoryLevel::query()->firstOrCreate(['warehouse_id' => $warehouseId, 'product_variant_id' => $variant->id]);
                }
            }

            $this->syncAttributeValues($savedProduct, $categoryAttributes);
            $savedProduct->tags()->sync($validated['selectedTagIds']);
            $savedProduct->freeShippingMethods()->sync($validated['freeShippingMethodIds']);
            $audit->record($product ? 'product.updated' : 'product.created', $savedProduct, auth()->user(), $oldValues, $savedProduct->only(['category_id', 'brand_id', 'name', 'slug', 'type', 'status', 'cost', 'price', 'track_inventory', 'fulfillment_mode', 'is_featured']), request: request());

            return $savedProduct;
        }, attempts: 3);

        session()->flash('success', $this->productId ? 'تم تحديث المنتج.' : 'تم إنشاء المنتج.');
        if ($product === null) {
            session()->flash('product_created', true);
        }
        $this->dispatch('kok-toast', type: 'success', message: $this->productId ? 'تم تحديث المنتج.' : 'تم إنشاء المنتج.');
        $this->redirectRoute('admin.products.edit', ['product' => $savedProduct], navigate: true);
    }

    public function _uploadErrored($name, $errorsInJson, $isMultiple): void
    {
        if (! in_array($name, ['newImage', 'primaryImage'], true)) {
            $this->throwDefaultUploadError($name, $errorsInJson, $isMultiple);

            return;
        }

        $uploadErrors = json_decode((string) $errorsInJson, true)['errors'] ?? [];
        $uploadMessage = collect($uploadErrors)->flatten()->implode(' ');
        $message = match (true) {
            str_contains($uploadMessage, '10240'), str_contains($uploadMessage, 'kilobyte') => 'يجب ألا يتجاوز حجم الصورة 10 ميغابايت.',
            str_contains($uploadMessage, 'mimes'), str_contains($uploadMessage, 'image') => 'صيغة الصورة يجب أن تكون JPG أو JPEG أو PNG أو WebP.',
            default => 'تعذر رفع الصورة. تحقق من حدّ PHP لحجم الملف والطلب (upload_max_filesize وpost_max_size)، ثم أعد المحاولة.',
        };

        throw ValidationException::withMessages([$name => $message]);
    }

    public function uploadGalleryImage(): void
    {
        abort_unless($this->productId && auth()->user()->can('products.update'), 403);
        $product = Product::query()->findOrFail($this->productId);
        $validated = $this->validate([
            'newImage' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'newImage.required' => 'اختر صورة للمعرض.',
            'newImage.uploaded' => 'تعذر رفع الصورة. تحقق من حدّ PHP لحجم الملف والطلب (upload_max_filesize وpost_max_size)، ثم أعد المحاولة.',
            'newImage.image' => 'يجب أن يكون الملف صورة صالحة.',
            'newImage.mimes' => 'صيغة الصورة يجب أن تكون JPG أو JPEG أو PNG أو WebP.',
            'newImage.max' => 'يجب ألا يتجاوز حجم الصورة 10 ميغابايت.',
        ]);

        $path = $validated['newImage']->store("products/{$product->id}", 'public');

        if (! is_string($path)) {
            throw ValidationException::withMessages(['newImage' => 'تعذر حفظ الصورة. تحقق من مساحة التخزين ثم أعد المحاولة.']);
        }

        try {
            DB::transaction(function () use ($path, $product): void {
                $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
                $imageCount = $lockedProduct->images()->count();

                if ($imageCount >= 11) {
                    throw ValidationException::withMessages(['newImage' => 'الحد الأقصى هو 11 صورة للمنتج: صورة رئيسية و10 صور للمعرض. احذف صورة قبل المتابعة.']);
                }

                $currentPrimary = $lockedProduct->images()->where('is_primary', true)->orderBy('id')->first();
                $becomesPrimary = $imageCount === 0;

                if ($currentPrimary === null && $imageCount > 0) {
                    $currentPrimary = $lockedProduct->images()->orderBy('sort_order')->orderBy('id')->first();
                }

                if ($currentPrimary !== null) {
                    $lockedProduct->images()->whereKeyNot($currentPrimary->id)->update(['is_primary' => false]);
                    $currentPrimary->update(['is_primary' => true]);
                }

                $lockedProduct->images()->create([
                    'disk' => 'public', 'path' => $path, 'alt_text' => $lockedProduct->name,
                    'is_primary' => $becomesPrimary, 'sort_order' => (int) $lockedProduct->images()->max('sort_order') + 1,
                ]);
            }, attempts: 3);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($path);

            throw $exception;
        }

        $this->reset('newImage');
        session()->flash('success', 'تم رفع صورة المنتج.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم رفع صورة المنتج.');
    }

    public function uploadPrimaryImage(): void
    {
        abort_unless($this->productId && auth()->user()->can('products.update'), 403);
        $validated = $this->validate([
            'primaryImage' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ], [
            'primaryImage.required' => 'اختر صورة رئيسية للمنتج.',
            'primaryImage.uploaded' => 'تعذر رفع الصورة الرئيسية. تحقق من حدّ PHP لحجم الملف والطلب (upload_max_filesize وpost_max_size)، ثم أعد المحاولة.',
            'primaryImage.image' => 'يجب أن يكون الملف صورة صالحة.',
            'primaryImage.mimes' => 'صيغة الصورة يجب أن تكون JPG أو JPEG أو PNG أو WebP.',
            'primaryImage.max' => 'يجب ألا يتجاوز حجم الصورة 10 ميغابايت.',
        ]);

        $product = Product::query()->findOrFail($this->productId);
        $newPath = $validated['primaryImage']->store("products/{$product->id}", 'public');

        if (! is_string($newPath)) {
            throw ValidationException::withMessages(['primaryImage' => 'تعذر حفظ الصورة الرئيسية. تحقق من مساحة التخزين ثم أعد المحاولة.']);
        }

        try {
            [$oldDisk, $oldPath] = DB::transaction(function () use ($product, $newPath): array {
                $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
                $lockedPrimary = $lockedProduct->images()->where('is_primary', true)->first();

                if ($lockedPrimary) {
                    $oldDisk = $lockedPrimary->disk;
                    $oldPath = $lockedPrimary->path;
                    $lockedProduct->images()->whereKeyNot($lockedPrimary->id)->update(['is_primary' => false]);
                    $lockedPrimary->update(['disk' => 'public', 'path' => $newPath, 'alt_text' => $lockedProduct->name, 'is_primary' => true]);

                    return [$oldDisk, $oldPath];
                }

                if ($lockedProduct->images()->count() >= 11) {
                    throw ValidationException::withMessages(['primaryImage' => 'الحد الأقصى هو 11 صورة للمنتج. احذف صورة قبل تعيين صورة رئيسية جديدة.']);
                }

                $lockedProduct->images()->create([
                    'disk' => 'public', 'path' => $newPath, 'alt_text' => $lockedProduct->name,
                    'is_primary' => true, 'sort_order' => 0,
                ]);

                return [null, null];
            }, attempts: 3);
        } catch (\Throwable $exception) {
            Storage::disk('public')->delete($newPath);

            throw $exception;
        }

        if ($oldPath && $oldDisk && ! ProductImage::query()->where('disk', $oldDisk)->where('path', $oldPath)->exists()) {
            Storage::disk($oldDisk)->delete($oldPath);
        }

        $this->reset('primaryImage');
        session()->flash('success', 'تم تحديث الصورة الرئيسية للمنتج.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم تحديث الصورة الرئيسية للمنتج.');
    }

    public function setPrimaryImage(int $imageId): void
    {
        abort_unless($this->productId && auth()->user()->can('products.update'), 403);
        DB::transaction(function () use ($imageId): void {
            $product = Product::query()->lockForUpdate()->findOrFail($this->productId);
            $image = $product->images()->whereKey($imageId)->firstOrFail();

            $product->images()->update(['is_primary' => false]);
            $image->update(['is_primary' => true]);
        });
    }

    public function deleteImage(int $imageId): void
    {
        abort_unless($this->productId && auth()->user()->can('products.update'), 403);
        [$disk, $path, $wasPrimary, $remaining] = DB::transaction(function () use ($imageId): array {
            $product = Product::query()->lockForUpdate()->findOrFail($this->productId);
            $image = $product->images()->whereKey($imageId)->firstOrFail();
            $wasPrimary = $image->is_primary;
            $path = $image->path;
            $disk = $image->disk;
            $image->delete();

            $remainingImages = ProductImage::query()->where('product_id', $product->id)->orderBy('sort_order')->orderBy('id')->get();

            if ($remainingImages->isNotEmpty()) {
                $primaryImage = $wasPrimary
                    ? $remainingImages->first()
                    : ($remainingImages->firstWhere('is_primary', true) ?? $remainingImages->first());

                $product->images()->update(['is_primary' => false]);
                $primaryImage->update(['is_primary' => true]);
            }

            return [$disk, $path, $wasPrimary, $product->images()->count() + 1];
        });

        $this->dispatch('product-image-deleted', primary: $wasPrimary, remaining: $remaining);

        if (! ProductImage::query()->where('disk', $disk)->where('path', $path)->exists()) {
            Storage::disk($disk)->delete($path);
        }
    }

    public function addVariant(): void
    {
        abort_unless($this->productId && auth()->user()->can('products.update'), 403);
        $validated = $this->validate([
            'variantName' => ['required', 'string', 'max:255'],
            'variantSku' => ['required', 'string', 'max:255', 'unique:product_variants,sku'],
            'variantBarcode' => ['nullable', 'string', 'max:255', 'unique:product_variants,barcode'],
            'variantPrice' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'variantPriceSyp' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'variantOptionIds' => ['required', 'array', 'min:1'],
            'variantOptionIds.*' => ['integer', 'distinct', 'exists:attribute_options,id'],
        ], $this->arabicValidationMessages(), $this->arabicValidationAttributes());
        $product = Product::query()->findOrFail($this->productId);
        $options = AttributeOption::query()->with('attribute')->whereIn('id', $validated['variantOptionIds'])->get();

        if ($options->count() !== count($validated['variantOptionIds']) || $options->pluck('attribute_id')->duplicates()->isNotEmpty()) {
            $this->addError('variantOptionIds', 'اختر خيارًا واحدًا فقط من كل خاصية.');

            return;
        }

        $allowedAttributeIds = $product->category->attributes()->wherePivot('is_variant_axis', true)->pluck('attributes.id');

        if ($options->pluck('attribute_id')->diff($allowedAttributeIds)->isNotEmpty()) {
            $this->addError('variantOptionIds', 'أحد الخيارات لا ينتمي لمحاور متغيرات هذا التصنيف.');

            return;
        }

        $signature = $options->pluck('id')->sort()->implode('-');
        $variant = DB::transaction(function () use ($product, $validated, $options, $signature): ProductVariant {
            $variant = $product->variants()->create([
                'name' => $validated['variantName'], 'sku' => $validated['variantSku'], 'barcode' => $validated['variantBarcode'] ?: null,
                'option_signature' => $signature, 'cost' => null, 'price' => $validated['variantPrice'] ?: null, 'price_syp' => $validated['variantPriceSyp'] ?: null,
                'track_inventory' => $product->track_inventory, 'is_active' => true,
            ]);
            $variant->options()->sync($options->pluck('id'));

            if ($product->fulfillment_mode !== FulfillmentMode::SupplierSourced) {
                foreach (Warehouse::query()->where('is_active', true)->pluck('id') as $warehouseId) {
                    InventoryLevel::query()->firstOrCreate(['warehouse_id' => $warehouseId, 'product_variant_id' => $variant->id]);
                }
            }

            return $variant;
        });
        $this->reset(['variantName', 'variantSku', 'variantBarcode', 'variantPrice', 'variantPriceSyp', 'variantOptionIds']);
        session()->flash('success', "تم إنشاء المتغير {$variant->sku}.");
        $this->dispatch('kok-toast', type: 'success', message: "تم إنشاء المتغير {$variant->sku}.");
    }

    public function toggleVariant(int $variantId): void
    {
        abort_unless($this->productId && auth()->user()->can('products.update'), 403);
        $variant = ProductVariant::query()->where('product_id', $this->productId)->where('option_signature', '!=', 'default')->findOrFail($variantId);
        $variant->update(['is_active' => ! $variant->is_active]);
    }

    public function saveVariantBarcode(int $variantId, AuditService $audit): void
    {
        abort_unless($this->productId && auth()->user()->can('products.update'), 403);
        $variant = ProductVariant::query()->where('product_id', $this->productId)->findOrFail($variantId);
        $validated = validator(['barcode' => $this->variantBarcodes[$variantId] ?? ''], [
            'barcode' => ['nullable', 'string', 'max:255', Rule::unique('product_variants', 'barcode')->ignore($variant->id)],
        ])->validate();
        $next = trim((string) ($validated['barcode'] ?? '')) ?: null;

        DB::transaction(function () use ($variant, $next, $audit): void {
            $lockedVariant = ProductVariant::query()->where('product_id', $this->productId)->lockForUpdate()->findOrFail($variant->id);
            $previous = $lockedVariant->barcode;

            if ($previous === $next) {
                return;
            }

            $lockedVariant->update(['barcode' => $next]);
            $audit->record('product_variant.barcode_updated', $lockedVariant, auth()->user(),
                oldValues: ['barcode' => $previous],
                newValues: ['barcode' => $next],
                request: request(),
            );
        }, attempts: 3);
    }

    public function saveVariantPrices(int $variantId, AuditService $audit): void
    {
        abort_unless($this->productId && auth()->user()->can('products.update'), 403);
        $validated = validator($this->variantPrices[$variantId] ?? [], [
            'usd' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'syp' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
        ], $this->arabicValidationMessages(), ['usd' => 'سعر الدولار', 'syp' => 'سعر الليرة'])->validate();

        DB::transaction(function () use ($variantId, $validated, $audit): void {
            $variant = ProductVariant::query()->where('product_id', $this->productId)->lockForUpdate()->findOrFail($variantId);
            if ($variant->option_signature === 'default') {
                throw ValidationException::withMessages(['variantPrices' => 'سعر الخيار الأساسي يُعدّل من حقول سعر المنتج أعلاه.']);
            }
            $before = $variant->only(['price', 'price_syp']);
            $variant->update(['price' => $validated['usd'] ?: null, 'price_syp' => $validated['syp'] ?: null]);
            $audit->record('product_variant.prices_updated', $variant, auth()->user(), oldValues: $before,
                newValues: $variant->only(['price', 'price_syp']), request: request());
        }, attempts: 3);

        $this->dispatch('kok-toast', type: 'success', message: 'تم حفظ أسعار الخيار.');
    }

    public function confirmAvailability(int $variantId, SupplierFulfillmentService $fulfillment): void
    {
        abort_unless($this->productId && auth()->user()->can('supplier_availability.manage'), 403);
        $input = $this->availabilityInputs[$variantId] ?? [];
        $validated = validator($input, [
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'validity_hours' => ['required', 'integer', 'between:1,720'],
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->whereNull('deleted_at')],
            'estimated_unit_cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,4', 'required_with:estimated_currency'],
            'estimated_currency' => ['nullable', 'string', 'size:3', 'required_with:estimated_unit_cost', Rule::exists('currencies', 'code')->where('is_active', true)],
            'reference' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:2000'],
        ])->validate();

        try {
            $fulfillment->approveAvailability(
                ProductVariant::query()->findOrFail($variantId), auth()->user(), (string) $validated['quantity'],
                (int) $validated['validity_hours'], isset($validated['supplier_id']) ? Supplier::query()->findOrFail($validated['supplier_id']) : null,
                isset($validated['estimated_unit_cost']) ? (string) $validated['estimated_unit_cost'] : null,
                $validated['estimated_currency'] ?? null, $validated['reference'] ?? null, $validated['note'] ?? null,
            );
            session()->flash('success', 'تم تأكيد توفر الكمية لدى المورد.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تأكيد توفر الكمية لدى المورد.');
        } catch (DomainException $exception) {
            $this->addError('availabilityInputs.'.$variantId, UserFacingMessage::fromException($exception));
        }
    }

    public function markUnavailable(int $variantId, SupplierFulfillmentService $fulfillment): void
    {
        abort_unless($this->productId && auth()->user()->can('supplier_availability.manage'), 403);

        try {
            $fulfillment->markUnavailable(ProductVariant::query()->findOrFail($variantId), auth()->user());
            session()->flash('success', 'تم إيقاف إتاحة الطلب لهذا المتغير.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم إيقاف إتاحة الطلب لهذا المتغير.');
        } catch (DomainException $exception) {
            $this->addError('availabilityInputs.'.$variantId, UserFacingMessage::fromException($exception));
        }
    }

    public function render(): View
    {
        $categoryAttributes = $this->categoryAttributes();
        $product = $this->productId
            ? Product::query()->with(['images', 'variants.options.attribute', 'variants.supplierAvailability.supplier', 'variants.supplierAvailability.verifier'])->findOrFail($this->productId)
            : null;
        $purchaseHistory = $product === null ? collect() : PurchaseInvoiceItem::query()
            ->whereIn('product_variant_id', $product->variants->pluck('id'))
            ->whereHas('invoice', fn ($query) => $query->where('status', 'posted'))
            ->with('invoice:id,invoice_number,invoice_date,currency,syp_denomination')
            ->latest('id')->limit(20)->get();

        return view('livewire.admin.products.form', [
            'product' => $product,
            'purchaseHistory' => $purchaseHistory,
            'categories' => Category::query()->orderBy('name')->limit(500)->get(['id', 'name']),
            'brands' => Brand::query()->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name']),
            'units' => Unit::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'symbol']),
            'types' => ProductType::cases(), 'statuses' => ProductStatus::cases(), 'categoryAttributes' => $categoryAttributes,
            'tags' => Tag::query()->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'name']),
            'variantAttributes' => $categoryAttributes->where('pivot.is_variant_axis', true),
            'fulfillmentModes' => FulfillmentMode::cases(),
            'suppliers' => Supplier::query()->where('status', 'active')->orderBy('name')->get(['id', 'name']),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name']),
            'shippingMethods' => ShippingMethod::query()->orderBy('name')->get(['id', 'name', 'is_active']),
        ])->layout('layouts.app', ['title' => $this->productId ? 'تعديل المنتج' : 'منتج جديد']);
    }

    /** @return array<string, mixed> */
    private function productRules(?int $defaultVariantId): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', Rule::unique('products', 'slug')->ignore($this->productId)],
            'sku' => ['required', 'string', 'max:255', Rule::unique('product_variants', 'sku')->ignore($defaultVariantId)],
            'defaultVariantBarcode' => ['nullable', 'string', 'max:255', Rule::unique('product_variants', 'barcode')->ignore($defaultVariantId)],
            'categoryId' => ['required', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'brandId' => ['nullable', Rule::exists('brands', 'id')->whereNull('deleted_at')],
            'unitId' => ['nullable', 'exists:units,id'], 'type' => ['required', Rule::enum(ProductType::class)],
            'status' => ['required', Rule::enum(ProductStatus::class)],
            'price' => ['required', 'numeric', 'min:0', 'decimal:0,4'], 'priceSyp' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'], 'compareAtPrice' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'shortDescription' => ['nullable', 'string', 'max:1000'], 'description' => ['nullable', 'string', 'max:20000'],
            'seoTitle' => ['nullable', 'string', 'max:255'], 'seoDescription' => ['nullable', 'string', 'max:1000'],
            'trackInventory' => ['boolean'], 'fulfillmentMode' => ['required', Rule::enum(FulfillmentMode::class)], 'isFeatured' => ['boolean'],
            'publishAt' => $this->status === ProductStatus::Scheduled->value
                ? ['required', 'date', 'after:now']
                : ['nullable', 'date'],
            'selectedTagIds' => ['array', 'max:50'],
            'selectedTagIds.*' => ['integer', 'distinct', Rule::exists('tags', 'id')->where('is_active', true)],
            'freeShippingMethodIds' => ['array'],
            'freeShippingMethodIds.*' => ['integer', 'distinct', Rule::exists('shipping_methods', 'id')],
        ];
    }

    /** @return array<string, string> */
    private function arabicValidationMessages(): array
    {
        return [
            'required' => 'حقل :attribute مطلوب.',
            'required_if' => 'حقل :attribute مطلوب.',
            'string' => 'يجب أن يكون :attribute نصاً.',
            'numeric' => 'يجب أن يكون :attribute رقماً.',
            'integer' => 'يجب أن يكون :attribute عدداً صحيحاً.',
            'min' => 'قيمة :attribute أقل من الحد المسموح.',
            'max' => 'قيمة :attribute تتجاوز الحد المسموح.',
            'decimal' => 'صيغة :attribute العشرية غير صحيحة.',
            'unique' => ':attribute مستخدم مسبقاً.',
            'exists' => ':attribute المحدد غير موجود.',
            'enum' => 'الخيار المحدد لـ :attribute غير صالح.',
            'array' => 'قيمة :attribute غير صالحة.',
            'distinct' => 'لا تكرر :attribute.',
            'date' => 'تاريخ :attribute غير صالح.',
            'after' => 'يجب أن يكون :attribute في موعد لاحق.',
            'gte' => 'يجب ألا يقل :attribute عن سعر البيع.',
        ];
    }

    /** @return array<string, string> */
    private function arabicValidationAttributes(): array
    {
        return [
            'name' => 'اسم المنتج', 'slug' => 'الرابط المختصر', 'sku' => 'رمز المنتج',
            'categoryId' => 'التصنيف', 'brandId' => 'العلامة التجارية', 'unitId' => 'الوحدة',
            'type' => 'النوع', 'status' => 'الحالة', 'price' => 'سعر البيع بالدولار', 'priceSyp' => 'سعر البيع بالليرة',
            'compareAtPrice' => 'سعر المقارنة', 'publishAt' => 'موعد النشر',
            'fulfillmentMode' => 'طريقة تلبية الطلب', 'variantName' => 'اسم الخيار',
            'variantSku' => 'رمز الخيار', 'variantBarcode' => 'الباركود',
            'variantPrice' => 'سعر الخيار بالدولار', 'variantPriceSyp' => 'سعر الخيار بالليرة',
            'variantOptionIds' => 'خيارات المنتج', 'freeShippingMethodIds' => 'طرق الشحن المجاني',
        ];
    }

    /** @return list<mixed> */
    private function attributeRule(Attribute $attribute): array
    {
        $rules = $attribute->pivot->is_required ? ['required'] : ['nullable'];

        return [...$rules, ...match ($attribute->type) {
            AttributeType::Number => ['numeric'],
            AttributeType::Boolean => ['boolean'],
            AttributeType::Date => ['date'],
            AttributeType::Select => ['integer', Rule::exists('attribute_options', 'id')->where('attribute_id', $attribute->id)],
            AttributeType::MultiSelect => ['array'],
            default => ['string', 'max:2000'],
        }];
    }

    private function categoryAttributes()
    {
        return $this->categoryId
            ? Category::query()->find($this->categoryId)?->attributes()->with('options')->get() ?? collect()
            : collect();
    }

    private function syncAttributeValues(Product $product, $attributes): void
    {
        $allowedIds = $attributes->pluck('id');
        ProductAttributeValue::query()->whereBelongsTo($product)->whereNotIn('attribute_id', $allowedIds)->delete();

        foreach ($attributes as $attribute) {
            $value = $this->attributeValues[$attribute->id] ?? null;

            if ($value === null || $value === '' || $value === []) {
                ProductAttributeValue::query()->whereBelongsTo($product)->where('attribute_id', $attribute->id)->delete();

                continue;
            }

            $columns = ['attribute_option_id' => null, 'value_string' => null, 'value_number' => null, 'value_boolean' => null, 'value_date' => null, 'value_json' => null];
            $columns[match ($attribute->type) {
                AttributeType::Number => 'value_number', AttributeType::Boolean => 'value_boolean', AttributeType::Date => 'value_date',
                AttributeType::Select => 'attribute_option_id', AttributeType::MultiSelect => 'value_json', default => 'value_string',
            }] = $value;
            ProductAttributeValue::query()->updateOrCreate(['product_id' => $product->id, 'attribute_id' => $attribute->id], $columns);
        }
    }
}

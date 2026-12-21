<?php

namespace App\Livewire\Admin\Promotions;

use App\Models\Category;
use App\Models\Currency;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Services\AuditService;
use App\Services\StorefrontSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Index extends Component
{
    use WithFileUploads, WithPagination;

    public ?int $editingId = null;

    public string $title = '';

    public string $description = '';

    public string $badge = '';

    public string $scope = 'product';

    public ?int $productId = null;

    public ?int $variantId = null;

    public ?int $categoryId = null;

    /** @var list<int> */
    public array $multiProductIds = [];

    /** @var list<int> */
    public array $multiVariantIds = [];

    public string $discountType = 'percentage';

    public string $value = '';

    public string $tierLines = '';

    public string $overflowStrategy = '';

    public string $currencyCode = 'USD';

    public int $minimumQuantity = 1;

    public ?int $usageLimit = null;

    public int $priority = 0;

    public string $startsAt = '';

    public string $endsAt = '';

    public bool $isActive = false;

    public bool $showOnHome = false;

    public bool $showForm = false;

    public $image = null;

    public string $search = '';

    public ?int $deleteId = null;

    public function mount(StorefrontSettings $settings): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $this->currencyCode = $settings->get('currency.default', 'USD') ?: 'USD';
    }

    public function create(): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $promotionId): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $promotion = Promotion::query()->findOrFail($promotionId);
        $this->editingId = $promotion->id;
        $this->title = $promotion->title;
        $this->description = $promotion->description ?? '';
        $this->badge = $promotion->badge ?? '';
        $this->scope = $promotion->scope;
        $this->discountType = $promotion->discount_type;
        $this->value = (string) $promotion->value;
        $this->tierLines = collect($promotion->quantity_tiers ?? [])->map(fn ($price, $quantity): string => $quantity.' = '.$price)->implode("\n");
        $this->overflowStrategy = $promotion->overflow_strategy ?? '';
        $this->currencyCode = $promotion->currency_code ?? $this->currencyCode;
        $this->minimumQuantity = $promotion->minimum_quantity;
        $this->usageLimit = $promotion->usage_limit;
        $this->priority = $promotion->priority;
        $this->isActive = $promotion->is_active;
        $this->showOnHome = $promotion->show_on_home;
        $this->productId = $promotion->product_id;
        $this->variantId = $promotion->product_variant_id;
        $this->categoryId = $promotion->category_id;
        $this->multiProductIds = $promotion->products()->pluck('products.id')->map(fn ($id): int => (int) $id)->all();
        $this->multiVariantIds = $promotion->variants()->pluck('product_variants.id')->map(fn ($id): int => (int) $id)->all();
        $this->startsAt = $promotion->starts_at?->timezone(config('app.business_timezone'))->format('Y-m-d\TH:i') ?? '';
        $this->endsAt = $promotion->ends_at?->timezone(config('app.business_timezone'))->format('Y-m-d\TH:i') ?? '';
        $this->showForm = true;
    }

    public function save(AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $data = $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'badge' => ['nullable', 'string', 'max:80'],
            'scope' => ['required', 'in:product,variant,category,multi'],
            'productId' => ['nullable', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'variantId' => ['nullable', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'categoryId' => ['nullable', 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at')],
            'multiProductIds' => ['array', 'max:200'],
            'multiProductIds.*' => ['integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'multiVariantIds' => ['array', 'max:200'],
            'multiVariantIds.*' => ['integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'discountType' => ['required', 'in:fixed_price,percentage,fixed_amount,quantity_price,mixed_quantity_total'],
            'value' => [Rule::excludeIf($this->discountType === 'mixed_quantity_total'), 'required', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/', 'gt:0'],
            'tierLines' => [Rule::requiredIf($this->discountType === 'mixed_quantity_total'), 'string', 'max:2000'],
            'overflowStrategy' => [Rule::requiredIf($this->discountType === 'mixed_quantity_total'), Rule::in(['exact', 'repeat'])],
            'currencyCode' => [Rule::excludeIf($this->discountType === 'percentage'), 'required', Rule::exists('currencies', 'code')->where('is_active', true)],
            'minimumQuantity' => ['required', 'integer', 'min:1', 'max:99'],
            'usageLimit' => ['nullable', 'integer', 'min:1'],
            'priority' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'startsAt' => ['nullable', 'required_with:endsAt', 'date'],
            'endsAt' => ['nullable', 'date', 'after:startsAt'],
            'isActive' => ['boolean'],
            'showOnHome' => ['boolean'],
            'image' => ['nullable', 'image', 'max:3072'],
        ], [
            'required' => 'هذا الحقل مطلوب.',
            'required_with' => 'يلزم تحديد بداية العرض عند تحديد نهايته.',
            'exists' => 'الاختيار غير متاح حالياً.',
            'in' => 'القيمة المختارة غير صالحة.',
            'regex' => 'أدخل رقماً موجباً بأربع منازل عشرية كحد أقصى.',
            'gt' => 'يجب أن تكون القيمة أكبر من صفر.',
            'min' => 'القيمة أقل من الحد المسموح.',
            'max' => 'القيمة أكبر من الحد المسموح.',
            'integer' => 'أدخل عدداً صحيحاً.',
            'date' => 'أدخل تاريخاً صالحاً.',
            'after' => 'يجب أن تأتي النهاية بعد البداية.',
            'image' => 'اختر ملف صورة صالحاً.',
            'boolean' => 'القيمة غير صالحة.',
            'string' => 'أدخل نصاً صالحاً.',
        ]);
        if (($data['scope'] === 'product' && ! $data['productId'])
            || ($data['scope'] === 'variant' && ! $data['variantId'])
            || ($data['scope'] === 'category' && ! $data['categoryId'])
            || ($data['scope'] === 'multi' && $data['multiProductIds'] === [] && $data['multiVariantIds'] === [])) {
            $this->addError('scope', 'اختر هدف العرض المطلوب.');

            return;
        }
        if ($data['discountType'] === 'percentage' && (float) $data['value'] > 100) {
            $this->addError('value', 'النسبة المئوية لا تتجاوز 100%.');

            return;
        }
        if ($data['discountType'] === 'quantity_price' && $data['minimumQuantity'] < 2) {
            $this->addError('minimumQuantity', 'عرض الكمية يبدأ من قطعتين على الأقل.');

            return;
        }
        $tiers = null;
        if ($data['discountType'] === 'mixed_quantity_total') {
            $tiers = [];
            foreach (preg_split('/\R/u', trim($data['tierLines'])) as $line) {
                if (! preg_match('/^\s*([2-9]|[1-9][0-9])\s*=\s*(\d{1,10}(?:\.\d{1,4})?)\s*$/', $line, $matches)
                    || isset($tiers[$matches[1] ?? '']) || bccomp($matches[2] ?? '0', '0', 4) <= 0) {
                    $this->addError('tierLines', 'اكتب كل شريحة مرة واحدة بصيغة: الكمية = السعر، مثل 2 = 1800.');

                    return;
                }
                $tiers[$matches[1]] = $matches[2];
            }
        }
        $path = $this->image?->store('promotions', 'public');
        $timezone = config('app.business_timezone');
        $values = [
            'title' => trim($data['title']),
            'description' => $data['description'] ?: null,
            'badge' => $data['badge'] ?: null,
            'scope' => $data['scope'],
            'product_id' => $data['scope'] === 'product' ? $data['productId'] : null,
            'product_variant_id' => $data['scope'] === 'variant' ? $data['variantId'] : null,
            'category_id' => $data['scope'] === 'category' ? $data['categoryId'] : null,
            'discount_type' => $data['discountType'],
            'value' => $data['value'] ?? '0.0000',
            'quantity_tiers' => $tiers,
            'overflow_strategy' => $data['discountType'] === 'mixed_quantity_total' ? $data['overflowStrategy'] : null,
            'currency_code' => $data['discountType'] === 'percentage' ? null : $data['currencyCode'],
            'minimum_quantity' => $data['minimumQuantity'],
            'usage_limit' => $data['usageLimit'],
            'priority' => $data['priority'],
            'is_active' => $data['isActive'],
            'show_on_home' => $data['showOnHome'],
            'starts_at' => $data['startsAt'] ? CarbonImmutable::parse($data['startsAt'], $timezone)->utc() : null,
            'ends_at' => $data['endsAt'] ? CarbonImmutable::parse($data['endsAt'], $timezone)->utc() : null,
        ];
        if ($path) {
            $values['image_path'] = $path;
        }
        DB::transaction(function () use ($values, $audit, $data): void {
            $promotion = $this->editingId
                ? Promotion::query()->findOrFail($this->editingId)
                : new Promotion(['created_by' => auth()->id()]);
            $promotion->fill($values)->save();
            if ($data['scope'] === 'multi') {
                $promotion->products()->sync($data['multiProductIds']);
                $promotion->variants()->sync($data['multiVariantIds']);
            } else {
                $promotion->products()->sync([]);
                $promotion->variants()->sync([]);
            }
            $audit->record($this->editingId ? 'promotion.updated' : 'promotion.created', $promotion, auth()->user(), newValues: $values, request: request());
        });
        $this->resetForm();
        $this->dispatch('kok-toast', type: 'success', message: 'حُفظ العرض بنجاح.');
    }

    public function toggle(int $promotionId, AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $promotion = Promotion::query()->findOrFail($promotionId);
        DB::transaction(function () use ($promotion, $audit): void {
            $promotion->update(['is_active' => ! $promotion->is_active]);
            $audit->record('promotion.toggled', $promotion, auth()->user(), newValues: ['is_active' => $promotion->is_active], request: request());
        });
        $this->dispatch('kok-toast', type: 'success', message: $promotion->is_active ? 'فُعّل العرض.' : 'أُوقف العرض.');
    }

    public function delete(int $promotionId, AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        abort_unless($this->deleteId === $promotionId, 422);
        DB::transaction(function () use ($promotionId, $audit): void {
            $promotion = Promotion::query()->findOrFail($promotionId);
            $promotion->delete();
            $audit->record('promotion.deleted', $promotion, auth()->user(), request: request());
        });
        $this->deleteId = null;
        $this->dispatch('kok-toast', type: 'success', message: 'أُزيل العرض من المتجر مع حفظ تاريخ الطلبات.');
    }

    public function askDelete(int $promotionId): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $this->deleteId = Promotion::query()->findOrFail($promotionId)->id;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);

        return view('livewire.admin.promotions.index', [
            'promotions' => Promotion::query()->with(['product:id,name', 'variant:id,product_id,sku', 'category:id,name'])
                ->withCount(['products', 'variants'])
                ->when($this->search !== '', fn ($query) => $query->where('title', 'like', '%'.$this->search.'%'))
                ->latest('id')->paginate(15),
            'products' => Product::query()->orderBy('name')->limit(500)->get(['id', 'name']),
            'variants' => ProductVariant::query()->with('product:id,name')->orderBy('id')->limit(500)->get(['id', 'product_id', 'sku']),
            'categories' => Category::query()->orderBy('name')->limit(500)->get(['id', 'name']),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code']),
        ])->layout('layouts.app', ['title' => 'العروض']);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'title', 'description', 'badge', 'productId', 'variantId', 'categoryId', 'multiProductIds', 'multiVariantIds', 'value', 'minimumQuantity', 'usageLimit', 'priority', 'startsAt', 'endsAt', 'isActive', 'showOnHome', 'image', 'showForm']);
        $this->scope = 'product';
        $this->discountType = 'percentage';
        $this->tierLines = '';
        $this->overflowStrategy = '';
        $this->minimumQuantity = 1;
        $this->resetValidation();
    }
}

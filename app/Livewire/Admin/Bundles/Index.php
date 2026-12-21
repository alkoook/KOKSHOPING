<?php

namespace App\Livewire\Admin\Bundles;

use App\Models\Bundle;
use App\Models\BundleItem;
use App\Models\ProductVariant;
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

    public string $name = '';

    public string $description = '';

    public string $bundleCurrency = 'SYP';

    public string $bundlePrice = '';

    public bool $isActive = false;

    public bool $showOnHome = false;

    public ?int $usageLimit = null;

    public string $startsAt = '';

    public string $endsAt = '';

    public bool $showForm = false;

    public $image = null;

    public string $search = '';

    public ?int $deleteId = null;

    /** @var list<array{product_variant_id:?int,quantity:string}> */
    public array $items = [];

    public function mount(): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
    }

    public function create(StorefrontSettings $settings): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $this->resetForm();
        $this->bundleCurrency = $settings->get('currency.default', 'SYP') === 'USD' ? 'USD' : 'SYP';
        $this->items = [['product_variant_id' => null, 'quantity' => '1']];
        $this->showForm = true;
    }

    public function edit(int $bundleId): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $bundle = Bundle::query()->with('items')->findOrFail($bundleId);
        $this->editingId = $bundle->id;
        $this->name = $bundle->name;
        $this->description = $bundle->description ?? '';
        $preferredCurrency = app(StorefrontSettings::class)->get('currency.default', 'SYP');
        $this->bundleCurrency = $preferredCurrency === 'USD' && bccomp((string) $bundle->price_usd, '0', 4) > 0 ? 'USD' : (bccomp((string) $bundle->price_syp, '0', 4) > 0 ? 'SYP' : 'USD');
        $this->bundlePrice = $bundle->price($this->bundleCurrency);
        $this->isActive = $bundle->is_active;
        $this->showOnHome = $bundle->show_on_home;
        $this->usageLimit = $bundle->usage_limit;
        $this->startsAt = $bundle->starts_at?->timezone(config('app.business_timezone'))->format('Y-m-d\TH:i') ?? '';
        $this->endsAt = $bundle->ends_at?->timezone(config('app.business_timezone'))->format('Y-m-d\TH:i') ?? '';
        $this->items = $bundle->items->map(fn (BundleItem $item): array => [
            'product_variant_id' => $item->product_variant_id,
            'quantity' => (string) $item->quantity,
        ])->values()->all();
        $this->showForm = true;
    }

    public function addItem(): void
    {
        $this->items[] = ['product_variant_id' => null, 'quantity' => '1'];
    }

    public function updatedBundleCurrency(): void
    {
        $this->bundlePrice = $this->editingId
            ? Bundle::query()->findOrFail($this->editingId)->price($this->bundleCurrency)
            : '';
    }

    public function removeItem(int $index): void
    {
        unset($this->items[$index]);
        $this->items = array_values($this->items);
    }

    public function save(AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $data = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'bundleCurrency' => ['required', 'in:USD,SYP'],
            'bundlePrice' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/'],
            'usageLimit' => ['nullable', 'integer', 'min:1'],
            'startsAt' => ['nullable', 'required_with:endsAt', 'date'],
            'endsAt' => ['nullable', 'date', 'after:startsAt'],
            'isActive' => ['boolean'],
            'showOnHome' => ['boolean'],
            'image' => ['nullable', 'image', 'max:3072'],
            'items' => ['required', 'array', 'min:'.($this->editingId ? 1 : 2), 'max:50'],
            'items.*.product_variant_id' => ['required', 'integer', Rule::exists('product_variants', 'id')->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/', 'gt:0'],
        ], [
            'name.required' => 'أدخل اسم الباقة.',
            'bundlePrice.required' => 'أدخل السعر النهائي للباقة.',
            'bundleCurrency.in' => 'اختر عملة الباقة المدعومة.',
            'items.required' => 'أضف منتجين أو خيارين مختلفين على الأقل للباقة.',
            'items.min' => 'أضف منتجين أو خيارين مختلفين على الأقل للباقة.',
            'items.*.product_variant_id.required' => 'اختر خيار المنتج.',
            'items.*.quantity.required' => 'أدخل كمية المكوّن.',
            'items.*.quantity.gt' => 'يجب أن تكون كمية المكوّن أكبر من صفر.',
            'exists' => 'الاختيار غير متاح حالياً.',
            'after' => 'يجب أن تأتي النهاية بعد البداية.',
            'image' => 'اختر ملف صورة صالحاً.',
        ]);

        if (bccomp($data['bundlePrice'], '0', 4) <= 0) {
            $this->addError('bundlePrice', 'يجب أن يكون السعر النهائي للباقة أكبر من صفر.');

            return;
        }
        $variantIds = array_column($data['items'], 'product_variant_id');
        if (count($variantIds) !== count(array_unique($variantIds))) {
            $this->addError('items', 'لا تكرر خيار المنتج في الباقة؛ عدّل كميته في السطر نفسه.');

            return;
        }

        $path = $this->image?->store('bundles', 'public');
        $timezone = config('app.business_timezone');
        $existing = $this->editingId ? Bundle::query()->findOrFail($this->editingId) : null;
        $values = [
            'name' => trim($data['name']),
            'description' => $data['description'] ?: null,
            'price_usd' => $data['bundleCurrency'] === 'USD' ? $data['bundlePrice'] : ($existing?->price_usd ?? '0.0000'),
            'price_syp' => $data['bundleCurrency'] === 'SYP' ? $data['bundlePrice'] : ($existing?->price_syp ?? '0.0000'),
            'usage_limit' => $data['usageLimit'],
            'is_active' => $data['isActive'],
            'show_on_home' => $data['showOnHome'],
            'starts_at' => $data['startsAt'] ? CarbonImmutable::parse($data['startsAt'], $timezone)->utc() : null,
            'ends_at' => $data['endsAt'] ? CarbonImmutable::parse($data['endsAt'], $timezone)->utc() : null,
        ];
        if ($path) {
            $values['image_path'] = $path;
        }

        DB::transaction(function () use ($values, $data, $audit): void {
            $bundle = $this->editingId
                ? Bundle::query()->findOrFail($this->editingId)
                : new Bundle(['created_by' => auth()->id()]);
            $bundle->fill($values)->save();
            $bundle->items()->delete();
            foreach ($data['items'] as $index => $item) {
                $bundle->items()->create([
                    'product_variant_id' => $item['product_variant_id'],
                    'quantity' => $item['quantity'],
                    'sort_order' => $index,
                ]);
            }
            $audit->record($this->editingId ? 'bundle.updated' : 'bundle.created', $bundle, auth()->user(), newValues: $values, request: request());
        });

        $this->resetForm();
        $this->dispatch('kok-toast', type: 'success', message: 'حُفظت الباقة بنجاح.');
    }

    public function toggle(int $bundleId, AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $bundle = Bundle::query()->findOrFail($bundleId);
        $bundle->update(['is_active' => ! $bundle->is_active]);
        $audit->record('bundle.toggled', $bundle, auth()->user(), newValues: ['is_active' => $bundle->is_active], request: request());
        $this->dispatch('kok-toast', type: 'success', message: $bundle->is_active ? 'فُعّلت الباقة.' : 'أُوقفت الباقة.');
    }

    public function askDelete(int $bundleId): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        $this->deleteId = Bundle::query()->findOrFail($bundleId)->id;
    }

    public function delete(int $bundleId, AuditService $audit): void
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);
        abort_unless($this->deleteId === $bundleId, 422);
        $bundle = Bundle::query()->findOrFail($bundleId);
        $bundle->delete();
        $audit->record('bundle.deleted', $bundle, auth()->user(), request: request());
        $this->deleteId = null;
        $this->dispatch('kok-toast', type: 'success', message: 'أُزيلت الباقة من المتجر مع حفظ سجلات الطلبات السابقة.');
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('promotions.manage'), 403);

        return view('livewire.admin.bundles.index', [
            'bundles' => Bundle::query()->withCount('items')
                ->when($this->search !== '', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%'))
                ->latest('id')->paginate(15),
            'variants' => ProductVariant::query()->with('product:id,name')->orderBy('id')->limit(500)->get(['id', 'product_id', 'sku']),
        ])->layout('layouts.app', ['title' => 'الباقات']);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'description', 'bundleCurrency', 'bundlePrice', 'usageLimit', 'startsAt', 'endsAt', 'isActive', 'showOnHome', 'image', 'items', 'showForm']);
        $this->resetValidation();
    }
}

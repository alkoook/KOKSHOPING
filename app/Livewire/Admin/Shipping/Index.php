<?php

namespace App\Livewire\Admin\Shipping;

use App\Models\Currency;
use App\Models\Order;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Services\AuditService;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Index extends Component
{
    public ?int $methodId = null;

    public string $methodName = '';

    public ?int $freeQuantityThreshold = null;

    public bool $methodActive = true;

    public ?int $areaId = null;

    public ?int $areaMethodId = null;

    public string $areaName = '';

    public string $areaPrice = '0.0000';

    public string $areaCurrency = 'USD';

    public bool $areaActive = true;

    public function mount(StorefrontSettings $settings): void
    {
        $this->areaCurrency = $settings->get('currency.default', 'USD') ?: 'USD';
    }

    public function editMethod(int $id): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $method = ShippingMethod::query()->findOrFail($id);
        $this->methodId = $method->id;
        $this->methodName = $method->name;
        $this->freeQuantityThreshold = $method->free_quantity_threshold;
        $this->methodActive = $method->is_active;
    }

    public function newMethod(): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $this->reset('methodId', 'methodName', 'freeQuantityThreshold');
        $this->methodActive = true;
    }

    public function saveMethod(AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $validated = $this->validate([
            'methodName' => ['required', 'string', 'max:120'],
            'freeQuantityThreshold' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'methodActive' => ['boolean'],
        ], $this->validationMessages(), ['methodName' => 'اسم الطريقة', 'freeQuantityThreshold' => 'حدّ القطع']);
        $method = ShippingMethod::query()->updateOrCreate(['id' => $this->methodId], [
            'name' => $validated['methodName'],
            'free_quantity_threshold' => $validated['freeQuantityThreshold'],
            'is_active' => $validated['methodActive'],
        ]);
        $audit->record('shipping.method_saved', $method, auth()->user(), newValues: $method->only(['name', 'free_quantity_threshold', 'is_active']), request: request());
        $this->newMethod();
        $this->dispatch('kok-toast', type: 'success', message: 'تم حفظ طريقة الشحن.');
    }

    public function editArea(int $id): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $area = ShippingArea::query()->findOrFail($id);
        $this->areaId = $area->id;
        $this->areaMethodId = $area->shipping_method_id;
        $this->areaName = $area->name;
        $this->areaPrice = $area->price;
        $this->areaCurrency = $area->currency_code;
        $this->areaActive = $area->is_active;
    }

    public function newArea(): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $this->reset('areaId', 'areaMethodId', 'areaName');
        $this->areaPrice = '0.0000';
        $this->areaCurrency = app(StorefrontSettings::class)->get('currency.default', 'USD') ?: 'USD';
        $this->areaActive = true;
    }

    public function saveArea(AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $validated = $this->validate([
            'areaMethodId' => ['required', Rule::exists('shipping_methods', 'id')],
            'areaName' => ['required', 'string', 'max:120', Rule::unique('shipping_areas', 'name')->where('shipping_method_id', $this->areaMethodId)->ignore($this->areaId)],
            'areaPrice' => ['required', 'numeric', 'min:0', 'decimal:0,4'],
            'areaCurrency' => ['required', Rule::exists('currencies', 'code')->where('is_active', true)],
            'areaActive' => ['boolean'],
        ], $this->validationMessages(), ['areaMethodId' => 'طريقة الشحن', 'areaName' => 'اسم المنطقة', 'areaPrice' => 'رسوم التوصيل', 'areaCurrency' => 'عملة الرسوم']);
        $area = ShippingArea::query()->updateOrCreate(['id' => $this->areaId], [
            'shipping_method_id' => $validated['areaMethodId'],
            'name' => $validated['areaName'],
            'price' => $validated['areaPrice'],
            'currency_code' => $validated['areaCurrency'],
            'is_active' => $validated['areaActive'],
        ]);
        $audit->record('shipping.area_saved', $area, auth()->user(), newValues: $area->only(['shipping_method_id', 'name', 'price', 'is_active']), request: request());
        $this->newArea();
        $this->dispatch('kok-toast', type: 'success', message: 'تم حفظ منطقة التوصيل.');
    }

    public function deleteArea(int $id, AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $area = ShippingArea::query()->findOrFail($id);
        if (Order::query()->where('shipping_area_id', $id)->exists()) {
            $this->addError('shipping', 'لا يمكن حذف منطقة مرتبطة بطلب سابق. أوقف تفعيلها بدلاً من ذلك.');

            return;
        }
        $audit->record('shipping.area_deleted', $area, auth()->user(), oldValues: $area->only(['name', 'price']), request: request());
        $area->delete();
        $this->dispatch('kok-toast', type: 'success', message: 'تم حذف المنطقة.');
    }

    public function deleteMethod(int $id, AuditService $audit): void
    {
        abort_unless(auth()->user()->can('settings.manage'), 403);
        $method = ShippingMethod::query()->findOrFail($id);
        if ($method->areas()->exists() || $method->freeShippingProducts()->exists() || Order::query()->where('shipping_method_id', $id)->exists()) {
            $this->addError('shipping', 'لا يمكن حذف طريقة مستخدمة. أوقف تفعيلها أو احذف مناطقها غير المرتبطة بطلبات.');

            return;
        }
        $audit->record('shipping.method_deleted', $method, auth()->user(), oldValues: $method->only(['name']), request: request());
        $method->delete();
        $this->dispatch('kok-toast', type: 'success', message: 'تم حذف طريقة الشحن.');
    }

    public function render(): View
    {
        return view('livewire.admin.shipping.index', [
            'methods' => ShippingMethod::query()->with('areas')->orderBy('name')->get(),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name']),
        ])->layout('layouts.app', ['title' => 'طرق الشحن']);
    }

    /** @return array<string, string> */
    private function validationMessages(): array
    {
        return [
            'required' => 'حقل :attribute مطلوب.',
            'string' => 'يجب أن يكون :attribute نصاً.',
            'max' => 'قيمة :attribute تتجاوز الحد المسموح.',
            'min' => 'قيمة :attribute أقل من الحد المسموح.',
            'integer' => 'يجب أن يكون :attribute عدداً صحيحاً.',
            'numeric' => 'يجب أن يكون :attribute رقماً.',
            'decimal' => 'صيغة :attribute العشرية غير صحيحة.',
            'unique' => ':attribute مستخدم مسبقاً لهذه الطريقة.',
            'exists' => ':attribute المحددة غير موجودة.',
        ];
    }
}

<?php

namespace App\Livewire\Admin\MerchantPlans;

use App\Enums\MerchantPlanStatus;
use App\Enums\SypDenomination;
use App\Models\Currency;
use App\Models\MerchantPlan;
use App\Services\MerchantPlanService;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public bool $showForm = false;

    public ?int $editingId = null;

    public string $name = '';

    public string $description = '';

    public string $price = '';

    public string $currencyCode = 'USD';

    public string $sypDenomination = '';

    public int $durationDays = 30;

    public int $maxPublishedListings = 1;

    public int $sortOrder = 0;

    public bool $hasPromotionalVisibility = false;

    public string $promotionalEntitlements = '';

    public string $status = 'active';

    public function edit(?int $planId = null): void
    {
        $this->authorizeAction();
        $this->resetForm();
        if ($planId !== null) {
            $plan = MerchantPlan::query()->findOrFail($planId);
            $this->editingId = $plan->id;
            $this->name = $plan->name;
            $this->description = $plan->description ?? '';
            $this->price = $plan->price;
            $this->currencyCode = $plan->currency_code;
            $this->sypDenomination = $plan->syp_denomination?->value ?? '';
            $this->durationDays = $plan->duration_days;
            $this->maxPublishedListings = $plan->max_published_listings;
            $this->sortOrder = $plan->sort_order;
            $this->hasPromotionalVisibility = $plan->has_promotional_visibility;
            $this->promotionalEntitlements = implode("\n", $plan->promotional_entitlements ?? []);
            $this->status = $plan->status->value;
        }
        $this->showForm = true;
    }

    public function save(MerchantPlanService $service): void
    {
        $this->authorizeAction();
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['required', 'decimal:0,4', 'min:0'], 'currencyCode' => ['required', Rule::in(['USD', 'SYP']), Rule::exists('currencies', 'code')->where('is_active', true)],
            'sypDenomination' => [Rule::requiredIf($this->currencyCode === 'SYP'), 'nullable', Rule::enum(SypDenomination::class)],
            'durationDays' => ['required', 'integer', 'min:1', 'max:3650'], 'maxPublishedListings' => ['required', 'integer', 'min:1'],
            'sortOrder' => ['required', 'integer', 'min:0'], 'hasPromotionalVisibility' => ['boolean'],
            'promotionalEntitlements' => ['nullable', 'string', 'max:3000'], 'status' => ['required', Rule::enum(MerchantPlanStatus::class)],
        ]);
        $plan = $this->editingId ? MerchantPlan::query()->findOrFail($this->editingId) : null;
        $service->save([
            'name' => $validated['name'], 'description' => $validated['description'] ?: null, 'price' => $validated['price'],
            'currency_code' => $validated['currencyCode'], 'syp_denomination' => $validated['currencyCode'] === 'SYP' ? $validated['sypDenomination'] : null,
            'duration_days' => $validated['durationDays'], 'max_published_listings' => $validated['maxPublishedListings'], 'sort_order' => $validated['sortOrder'],
            'has_promotional_visibility' => $validated['hasPromotionalVisibility'],
            'promotional_entitlements' => $validated['hasPromotionalVisibility'] ? array_values(array_filter(array_map('trim', preg_split('/\R/', $validated['promotionalEntitlements']) ?: []))) : null,
            'status' => $validated['status'],
        ], auth()->user(), $plan);
        session()->flash('success', $plan ? 'تم تحديث الخطة دون المساس بلقطات الاشتراكات السابقة.' : 'تم إنشاء الخطة.');
        $this->dispatch('kok-toast', type: 'success', message: $plan ? 'تم تحديث الخطة دون المساس بلقطات الاشتراكات السابقة.' : 'تم إنشاء الخطة.');
        $this->resetForm();
    }

    public function changeStatus(int $planId, string $status, MerchantPlanService $service): void
    {
        $this->authorizeAction();
        $service->changeStatus(MerchantPlan::query()->findOrFail($planId), MerchantPlanStatus::from($status), auth()->user());
        session()->flash('success', 'تم تحديث حالة الخطة.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم تحديث حالة الخطة.');
    }

    public function render(): View
    {
        $plans = MerchantPlan::query()->withCount('subscriptions')->when($this->search !== '', fn ($query) => $query->where('name', 'like', '%'.$this->search.'%'))->orderBy('sort_order')->orderBy('id')->paginate(20);

        return view('livewire.admin.merchant-plans.index', ['plans' => $plans, 'currencies' => Currency::query()->whereIn('code', ['USD', 'SYP'])->where('is_active', true)->orderBy('code')->get(), 'statuses' => MerchantPlanStatus::cases()])->layout('layouts.app', ['title' => 'خطط التجار']);
    }

    private function authorizeAction(): void
    {
        abort_unless(auth()->user()->can('merchant_plans.manage'), 403);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'description', 'price', 'sypDenomination', 'promotionalEntitlements', 'showForm']);
        $this->currencyCode = 'USD';
        $this->durationDays = 30;
        $this->maxPublishedListings = 1;
        $this->sortOrder = 0;
        $this->status = 'active';
        $this->hasPromotionalVisibility = false;
        $this->resetValidation();
    }
}

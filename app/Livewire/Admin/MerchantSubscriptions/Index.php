<?php

namespace App\Livewire\Admin\MerchantSubscriptions;

use App\Models\Merchant;
use App\Models\MerchantPlan;
use App\Models\MerchantSubscription;
use App\Services\MerchantSubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $statusFilter = '';

    public bool $showForm = false;

    public ?int $merchantId = null;

    public ?int $planId = null;

    public string $startsOn = '';

    public string $graceEndsOn = '';

    public bool $activateAdministratively = false;

    public string $activationNote = '';

    public function create(): void
    {
        $this->authorizeAction();
        $this->resetForm();
        $this->startsOn = now(config('app.timezone'))->toDateString();
        $this->showForm = true;
    }

    public function save(MerchantSubscriptionService $service): void
    {
        $this->authorizeAction();
        $validated = $this->validate([
            'merchantId' => ['required', 'integer', Rule::exists('merchants', 'id')->whereNot('status', 'archived')],
            'planId' => ['required', 'integer', Rule::exists('merchant_plans', 'id')->where('status', 'active')],
            'startsOn' => ['required', 'date'], 'graceEndsOn' => ['nullable', 'date', 'after_or_equal:startsOn'],
            'activateAdministratively' => ['boolean'], 'activationNote' => [Rule::requiredIf($this->activateAdministratively), 'nullable', 'string', 'max:1000'],
        ]);
        $service->assign(Merchant::query()->findOrFail($validated['merchantId']), MerchantPlan::query()->findOrFail($validated['planId']), $validated['startsOn'], $validated['graceEndsOn'] ?: null, auth()->user(), activateAdministratively: $validated['activateAdministratively'], activationNote: $validated['activationNote'] ?: null);
        session()->flash('success', 'تم إنشاء الاشتراك دون تسجيل دفعة أو قيد مالي.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء الاشتراك دون تسجيل دفعة أو قيد مالي.');
        $this->resetForm();
    }

    public function activate(int $subscriptionId, MerchantSubscriptionService $service): void
    {
        $this->authorizeAction();
        $service->activate(MerchantSubscription::query()->findOrFail($subscriptionId), auth()->user(), 'تفعيل إداري من شاشة الاشتراكات دون إثبات دفع');
    }

    public function suspend(int $subscriptionId, MerchantSubscriptionService $service): void
    {
        $this->authorizeAction();
        $service->suspend(MerchantSubscription::query()->findOrFail($subscriptionId), auth()->user(), 'إيقاف إداري');
    }

    public function cancel(int $subscriptionId, MerchantSubscriptionService $service): void
    {
        $this->authorizeAction();
        $service->cancel(MerchantSubscription::query()->findOrFail($subscriptionId), auth()->user(), 'إلغاء إداري');
    }

    public function renew(int $subscriptionId, MerchantSubscriptionService $service): void
    {
        $this->authorizeAction();
        $subscription = MerchantSubscription::query()->with(['merchant', 'plan'])->findOrFail($subscriptionId);
        $service->renew($subscription, $subscription->plan, auth()->user());
        session()->flash('success', 'تم إنشاء التجديد كسجل مستقل مرتبط بالاشتراك السابق.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء التجديد كسجل مستقل مرتبط بالاشتراك السابق.');
    }

    public function expireDue(MerchantSubscriptionService $service): void
    {
        $this->authorizeAction();
        $count = $service->expireDue(CarbonImmutable::now(config('app.timezone'))->startOfDay(), auth()->user());
        session()->flash('success', "تم تحديث {$count} اشتراك منتهي حسب المنطقة الزمنية للتطبيق.");
        $this->dispatch('kok-toast', type: 'success', message: "تم تحديث {$count} اشتراك منتهي حسب المنطقة الزمنية للتطبيق.");
    }

    public function render(): View
    {
        $subscriptions = MerchantSubscription::query()->with(['merchant:id,business_name', 'plan:id,name'])
            ->when($this->search !== '', fn ($query) => $query->whereHas('merchant', fn ($query) => $query->where('business_name', 'like', '%'.$this->search.'%')))
            ->when($this->statusFilter !== '', fn ($query) => $query->where('status', $this->statusFilter))
            ->orderByDesc('starts_on')->orderByDesc('id')->paginate(20);

        return view('livewire.admin.merchant-subscriptions.index', [
            'subscriptions' => $subscriptions,
            'merchants' => Merchant::query()->whereNot('status', 'archived')->orderBy('business_name')->get(['id', 'business_name']),
            'plans' => MerchantPlan::query()->where('status', 'active')->orderBy('sort_order')->get(['id', 'name', 'duration_days', 'currency_code', 'price']),
        ])->layout('layouts.app', ['title' => 'اشتراكات التجار']);
    }

    private function authorizeAction(): void
    {
        abort_unless(auth()->user()->can('merchant_subscriptions.manage'), 403);
    }

    private function resetForm(): void
    {
        $this->reset(['merchantId', 'planId', 'startsOn', 'graceEndsOn', 'activateAdministratively', 'activationNote', 'showForm']);
        $this->resetValidation();
    }
}

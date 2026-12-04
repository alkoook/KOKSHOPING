<?php

namespace App\Livewire\Admin\Merchants;

use App\Enums\MerchantStatus;
use App\Models\Merchant;
use App\Services\MerchantService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Index extends Component
{
    use WithFileUploads, WithPagination;

    public string $search = '';

    public string $statusFilter = '';

    public bool $showForm = false;

    public ?int $editingId = null;

    public string $businessName = '';

    public string $slug = '';

    public string $businessCategory = '';

    public string $description = '';

    public string $governorate = '';

    public string $cityArea = '';

    public string $address = '';

    public string $phone = '';

    public string $whatsapp = '';

    public string $businessHours = '';

    public mixed $logo = null;

    public mixed $cover = null;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function create(): void
    {
        $this->authorizeAction();
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $merchantId): void
    {
        $this->authorizeAction();
        $merchant = Merchant::query()->findOrFail($merchantId);
        $this->editingId = $merchant->id;
        $this->businessName = $merchant->business_name;
        $this->slug = $merchant->slug;
        $this->businessCategory = $merchant->business_category;
        $this->description = $merchant->description ?? '';
        $this->governorate = $merchant->governorate;
        $this->cityArea = $merchant->city_area;
        $this->address = $merchant->address ?? '';
        $this->phone = $merchant->phone;
        $this->whatsapp = $merchant->whatsapp ?? '';
        $this->businessHours = $merchant->business_hours ?? '';
        $this->showForm = true;
    }

    public function save(MerchantService $service): void
    {
        $this->authorizeAction();
        $this->slug = Str::slug($this->slug !== '' ? $this->slug : $this->businessName);
        $validated = $this->validate([
            'businessName' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'alpha_dash:ascii', 'max:255', Rule::unique('merchants', 'slug')->ignore($this->editingId)],
            'businessCategory' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:5000'],
            'governorate' => ['required', 'string', 'max:120'],
            'cityArea' => ['required', 'string', 'max:180'],
            'address' => ['nullable', 'string', 'max:1000'],
            'phone' => ['required', 'regex:/^\+?[0-9][0-9\s\-]{6,38}$/'],
            'whatsapp' => ['nullable', 'regex:/^\+?[0-9][0-9\s\-]{6,38}$/'],
            'businessHours' => ['nullable', 'string', 'max:2000'],
            'logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'cover' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ]);
        $merchant = $this->editingId ? Merchant::query()->findOrFail($this->editingId) : null;
        $attributes = [
            'business_name' => $validated['businessName'], 'slug' => $validated['slug'], 'business_category' => $validated['businessCategory'],
            'description' => $validated['description'] ?: null, 'governorate' => $validated['governorate'], 'city_area' => $validated['cityArea'],
            'address' => $validated['address'] ?: null, 'phone' => $validated['phone'], 'whatsapp' => $validated['whatsapp'] ?: null,
            'business_hours' => $validated['businessHours'] ?: null,
        ];

        if ($this->logo) {
            $attributes['logo_path'] = $this->logo->store('merchants/logos', 'public');
        }
        if ($this->cover) {
            $attributes['cover_path'] = $this->cover->store('merchants/covers', 'public');
        }

        $service->save($attributes, auth()->user(), $merchant);
        session()->flash('success', $merchant ? 'تم تحديث بيانات التاجر.' : 'تم إنشاء التاجر.');
        $this->dispatch('kok-toast', type: 'success', message: $merchant ? 'تم تحديث بيانات التاجر.' : 'تم إنشاء التاجر.');
        $this->resetForm();
    }

    public function changeStatus(int $merchantId, string $status, MerchantService $service): void
    {
        $this->authorizeAction();
        $service->changeStatus(Merchant::query()->findOrFail($merchantId), MerchantStatus::from($status), auth()->user(), $status === 'suspended' ? 'إيقاف إداري' : null);
        session()->flash('success', 'تم تحديث حالة التاجر مع حفظ سجل التدقيق.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم تحديث حالة التاجر مع حفظ سجل التدقيق.');
    }

    public function render(): View
    {
        $merchants = Merchant::query()
            ->withCount('subscriptions')
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('business_name', 'like', '%'.$this->search.'%')->orWhere('phone', 'like', '%'.$this->search.'%')->orWhere('slug', 'like', '%'.$this->search.'%')))
            ->when($this->statusFilter !== '', fn ($query) => $query->where('status', $this->statusFilter))
            ->orderByDesc('id')->paginate(20);

        return view('livewire.admin.merchants.index', ['merchants' => $merchants, 'statuses' => MerchantStatus::cases()])->layout('layouts.app', ['title' => 'إدارة التجار والإعلانات']);
    }

    private function authorizeAction(): void
    {
        abort_unless(auth()->user()->can('merchants.manage'), 403);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'businessName', 'slug', 'businessCategory', 'description', 'governorate', 'cityArea', 'address', 'phone', 'whatsapp', 'businessHours', 'logo', 'cover', 'showForm']);
        $this->resetValidation();
    }
}

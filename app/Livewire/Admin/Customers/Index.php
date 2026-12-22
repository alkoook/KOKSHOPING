<?php

namespace App\Livewire\Admin\Customers;

use App\Enums\PartyStatus;
use App\Models\Customer;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public ?int $editingId = null;

    public string $name = '';

    public string $phone = '';

    public string $email = '';

    public string $status = 'active';

    public string $notes = '';

    public bool $showForm = false;

    public function edit(?int $id = null): void
    {
        abort_unless(auth()->user()->can('customers.manage'), 403);
        $this->resetForm();

        if ($id !== null) {
            $customer = Customer::query()->findOrFail($id);
            $this->editingId = $customer->id;
            $this->name = $customer->name;
            $this->phone = $customer->phone ?? '';
            $this->email = $customer->email ?? '';
            $this->status = $customer->status->value;
            $this->notes = $customer->notes ?? '';
        }

        $this->showForm = true;
    }

    public function save(): void
    {
        abort_unless(auth()->user()->can('customers.manage'), 403);
        $validated = $this->validate([
            'name' => ['required', 'string', 'min:2', 'max:255'], 'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'], 'status' => ['required', Rule::enum(PartyStatus::class)], 'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        Customer::query()->updateOrCreate(['id' => $this->editingId], ['name' => $validated['name'], 'phone' => $validated['phone'] ?: null, 'email' => $validated['email'] ?: null, 'status' => $validated['status'], 'notes' => $validated['notes'] ?: null]);
        session()->flash('success', $this->editingId ? 'تم تحديث العميل.' : 'تم إنشاء العميل.');
        $this->dispatch('kok-toast', type: 'success', message: $this->editingId ? 'تم تحديث العميل.' : 'تم إنشاء العميل.');
        $this->resetForm();
    }

    public function render(): View
    {
        $customers = Customer::query()->withCount(['orders', 'salesInvoices'])
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$this->search.'%')->orWhere('phone', 'like', '%'.$this->search.'%')->orWhere('email', 'like', '%'.$this->search.'%')))
            ->orderBy('name')->paginate(20);

        return view('livewire.admin.customers.index', ['customers' => $customers, 'statuses' => PartyStatus::cases()])->layout('layouts.app', ['title' => 'العملاء']);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'phone', 'email', 'notes', 'showForm']);
        $this->status = PartyStatus::Active->value;
        $this->resetValidation();
    }
}

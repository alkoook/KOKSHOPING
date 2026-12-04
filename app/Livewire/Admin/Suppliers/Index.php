<?php

namespace App\Livewire\Admin\Suppliers;

use App\Enums\PartyStatus;
use App\Models\Supplier;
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

    public string $contactPerson = '';

    public string $phone = '';

    public string $email = '';

    public string $status = 'active';

    public bool $showForm = false;

    public function edit(?int $id = null): void
    {
        abort_unless(auth()->user()->can('suppliers.manage'), 403);
        $this->resetForm();

        if ($id !== null) {
            $supplier = Supplier::query()->findOrFail($id);
            $this->editingId = $supplier->id;
            $this->name = $supplier->name;
            $this->contactPerson = $supplier->contact_person ?? '';
            $this->phone = $supplier->phone ?? '';
            $this->email = $supplier->email ?? '';
            $this->status = $supplier->status->value;
        }

        $this->showForm = true;
    }

    public function save(): void
    {
        abort_unless(auth()->user()->can('suppliers.manage'), 403);
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'], 'contactPerson' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:255'], 'status' => ['required', Rule::enum(PartyStatus::class)],
        ]);
        Supplier::query()->updateOrCreate(['id' => $this->editingId], ['name' => $validated['name'], 'contact_person' => $validated['contactPerson'] ?: null, 'phone' => $validated['phone'] ?: null, 'email' => $validated['email'] ?: null, 'status' => $validated['status']]);
        session()->flash('success', $this->editingId ? 'تم تحديث المورد.' : 'تم إنشاء المورد.');
        $this->dispatch('kok-toast', type: 'success', message: $this->editingId ? 'تم تحديث المورد.' : 'تم إنشاء المورد.');
        $this->resetForm();
    }

    public function render(): View
    {
        $suppliers = Supplier::query()->withCount('purchaseInvoices')
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$this->search.'%')->orWhere('phone', 'like', '%'.$this->search.'%')->orWhere('email', 'like', '%'.$this->search.'%')))
            ->orderBy('name')->paginate(20);

        return view('livewire.admin.suppliers.index', ['suppliers' => $suppliers, 'statuses' => PartyStatus::cases()])->layout('layouts.app', ['title' => 'الموردون']);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'contactPerson', 'phone', 'email', 'showForm']);
        $this->status = PartyStatus::Active->value;
        $this->resetValidation();
    }
}

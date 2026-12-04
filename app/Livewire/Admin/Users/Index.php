<?php

namespace App\Livewire\Admin\Users;

use App\Models\User;
use App\Services\AdminNotificationService;
use App\Services\AuditService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;
use Spatie\Permission\Models\Role;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public ?int $editingId = null;

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public bool $isActive = true;

    public string $role = '';

    public bool $showForm = false;

    public function edit(?int $id = null): void
    {
        abort_unless(auth()->user()->can('users.manage'), 403);
        $this->resetForm();

        if ($id !== null) {
            $user = User::query()->with('roles')->findOrFail($id);
            $this->editingId = $user->id;
            $this->name = $user->name;
            $this->email = $user->email;
            $this->isActive = $user->is_active;
            $this->role = $user->roles->first()?->name ?? '';
        }

        $this->showForm = true;
    }

    public function save(AuditService $audit): void
    {
        abort_unless(auth()->user()->can('users.manage'), 403);
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->editingId)],
            'password' => [$this->editingId ? 'nullable' : 'required', 'string', 'min:12'],
            'isActive' => ['boolean'],
            'role' => ['required', 'exists:roles,name'],
        ]);

        DB::transaction(function () use ($validated, $audit): void {
            $user = $this->editingId ? User::query()->findOrFail($this->editingId) : new User;
            $oldValues = $user->exists ? ['name' => $user->name, 'email' => $user->email, 'is_active' => $user->is_active, 'roles' => $user->roles()->pluck('name')->all()] : null;
            $values = ['name' => $validated['name'], 'email' => $validated['email']];

            if ($user->isNot(auth()->user())) {
                $values['is_active'] = $validated['isActive'];
            }

            if ($validated['password'] !== '') {
                $values['password'] = $validated['password'];
            }

            $user->fill($values)->save();

            if ($user->isNot(auth()->user())) {
                $user->syncRoles([$validated['role']]);
            }

            $audit->record($oldValues ? 'user.updated' : 'user.created', $user, auth()->user(), $oldValues, ['name' => $user->name, 'email' => $user->email, 'is_active' => $user->is_active, 'roles' => $user->roles()->pluck('name')->all()], request: request());
        });

        app(AdminNotificationService::class)->publish('admin.user:'.now()->format('Uu'), 'general', 'تحديث إداري', 'تم حفظ بيانات مستخدم في لوحة الإدارة.', null, null, 'administrative');

        session()->flash('success', $this->editingId ? 'تم تحديث المستخدم.' : 'تم إنشاء المستخدم.');
        $this->dispatch('kok-toast', type: 'success', message: $this->editingId ? 'تم تحديث المستخدم.' : 'تم إنشاء المستخدم.');
        $this->resetForm();
    }

    public function render(): View
    {
        $users = User::query()->with('roles:id,name')
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$this->search.'%')->orWhere('email', 'like', '%'.$this->search.'%')))
            ->orderBy('name')->paginate(20);

        return view('livewire.admin.users.index', ['users' => $users, 'roles' => Role::query()->orderBy('name')->get(['id', 'name'])])->layout('layouts.app', ['title' => 'المستخدمون']);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'email', 'password', 'role', 'showForm']);
        $this->isActive = true;
        $this->resetValidation();
    }
}

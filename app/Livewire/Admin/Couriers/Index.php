<?php

namespace App\Livewire\Admin\Couriers;

use App\Enums\AccountType;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\TreasuryAccountType;
use App\Models\Courier;
use App\Models\Currency;
use App\Models\ShippingArea;
use App\Models\User;
use App\Services\AccountService;
use App\Services\AuditService;
use App\Services\TreasuryService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Index extends Component
{
    use WithFileUploads;
    use WithPagination;

    public ?int $courierId = null;

    public string $name = '';

    public string $phone = '';

    public string $whatsapp = '';

    public string $kind = 'internal';

    public bool $isActive = true;

    public string $notes = '';

    public ?int $userId = null;

    public bool $createLogin = false;

    public string $loginEmail = '';

    public string $loginPassword = '';

    public string $loginPasswordConfirmation = '';

    /** @var list<int> */
    public array $areaIds = [];

    public $photo = null;

    public function updatedCreateLogin(bool $enabled): void
    {
        if ($enabled) {
            $this->userId = null;
        }
    }

    public function edit(int $id): void
    {
        abort_unless(auth()->user()->can('delivery.couriers.manage'), 403);
        $courier = Courier::query()->with('areas')->findOrFail($id);
        $this->courierId = $courier->id;
        $this->name = $courier->name;
        $this->phone = $courier->phone;
        $this->whatsapp = $courier->whatsapp ?? '';
        $this->kind = $courier->kind;
        $this->isActive = $courier->is_active;
        $this->notes = $courier->notes ?? '';
        $this->userId = $courier->user_id;
        $this->areaIds = $courier->areas->pluck('id')->all();
    }

    public function resetForm(): void
    {
        $this->reset('courierId', 'name', 'phone', 'whatsapp', 'notes', 'userId', 'createLogin', 'loginEmail', 'loginPassword', 'loginPasswordConfirmation', 'areaIds', 'photo');
        $this->kind = 'internal';
        $this->isActive = true;
    }

    public function save(AuditService $audit, AccountService $accounts, TreasuryService $treasury): void
    {
        abort_unless(auth()->user()->can('delivery.couriers.manage'), 403);
        $data = $this->validate([
            'name' => ['required', 'string', 'min:3', 'max:150'], 'phone' => ['required', 'string', 'min:7', 'max:40'],
            'whatsapp' => ['nullable', 'string', 'max:40'], 'kind' => ['required', Rule::in(['internal', 'external'])],
            'isActive' => ['boolean'], 'notes' => ['nullable', 'string', 'max:2000'],
            'userId' => ['nullable', 'integer', Rule::exists('users', 'id'), Rule::unique('couriers', 'user_id')->ignore($this->courierId)],
            'createLogin' => ['boolean'],
            'loginEmail' => [$this->createLogin ? 'required' : 'nullable', 'email', 'max:255', Rule::unique('users', 'email')],
            'loginPassword' => [$this->createLogin ? 'required' : 'nullable', 'string', 'min:12', 'same:loginPasswordConfirmation'],
            'loginPasswordConfirmation' => [$this->createLogin ? 'required' : 'nullable', 'string'],
            'areaIds' => ['array'], 'areaIds.*' => ['integer', Rule::exists('shipping_areas', 'id')],
            'photo' => ['nullable', 'image', 'max:4096'],
        ], [
            'required' => 'هذا الحقل مطلوب.',
            'min' => 'القيمة أقصر من الحد المسموح.',
            'max' => 'القيمة تتجاوز الحد المسموح.',
            'email' => 'أدخل بريداً إلكترونياً صالحاً.',
            'unique' => 'هذه القيمة مستخدمة مسبقاً.',
            'same' => 'تأكيد كلمة المرور غير مطابق.',
            'exists' => 'الخيار المحدد غير موجود.',
            'image' => 'اختر ملف صورة صالحاً.',
        ]);
        try {
            DB::transaction(function () use ($data, $audit, $accounts, $treasury): void {
                if ($data['createLogin'] && ! empty($data['userId'])) {
                    throw new DomainException('اختر حساب دخول موجوداً أو أنشئ حساباً جديداً، وليس كليهما.');
                }
                $user = isset($data['userId']) ? User::query()->findOrFail($data['userId']) : null;
                if ($data['createLogin']) {
                    $user = User::query()->create([
                        'name' => trim($data['name']), 'email' => mb_strtolower(trim($data['loginEmail'])),
                        'phone' => trim($data['phone']), 'password' => $data['loginPassword'], 'is_active' => true,
                    ]);
                    $audit->record('delivery.courier_login_created', $user, auth()->user(), newValues: $user->only(['name', 'email', 'phone', 'is_active']), request: request());
                }
                if ($user && ($user->roles()->where('name', '!=', 'Courier')->exists() || $user->permissions()->exists())) {
                    throw new DomainException('لا يمكن ربط حساب إداري بصلاحيات موسعة بحساب مندوب.');
                }
                $courier = $this->courierId ? Courier::query()->lockForUpdate()->findOrFail($this->courierId) : new Courier;
                $courier->fill([
                    'name' => trim($data['name']), 'phone' => trim($data['phone']), 'whatsapp' => trim($data['whatsapp'] ?? '') ?: null,
                    'kind' => $data['kind'], 'is_active' => $data['isActive'], 'notes' => trim($data['notes'] ?? '') ?: null, 'user_id' => $user?->id,
                ]);
                if ($this->photo) {
                    $courier->photo_path = $this->photo->store('courier-photos', 'public');
                }
                $courier->save();
                $courier->areas()->sync($data['areaIds'] ?? []);
                $currencies = Currency::query()->where('is_active', true)->orderBy('code')->pluck('code');
                if ($currencies->isEmpty()) {
                    throw new DomainException('فعّل عملة واحدة على الأقل قبل إضافة المندوب.');
                }
                $existingCurrencies = $courier->treasuryAccounts()->pluck('courier_treasury_accounts.currency_code')->all();
                foreach ($currencies as $currency) {
                    if (in_array($currency, $existingCurrencies, true)) {
                        continue;
                    }
                    $ledger = $accounts->create('CRR-'.$courier->id.'-'.$currency, 'عهدة '.$courier->name.' · '.$currency,
                        AccountType::Asset, NormalBalance::Debit, auth()->user(), allowsPosting: false, isControlAccount: true);
                    $account = $treasury->createAccount('عهدة '.$courier->name.' · '.$currency, TreasuryAccountType::Courier,
                        FundOwnership::Platform, $currency, $ledger, auth()->user());
                    $courier->treasuryAccounts()->attach($account->id, ['currency_code' => $currency]);
                }
                $user?->assignRole('Courier');
                $audit->record('delivery.courier_saved', $courier, auth()->user(), newValues: $courier->only(['name', 'phone', 'kind', 'is_active', 'user_id']), request: request());
            });
            $this->resetForm();
            $this->dispatch('kok-toast', type: 'success', message: 'تم حفظ بيانات المندوب.');
        } catch (DomainException $exception) {
            $this->addError('courier', $exception->getMessage());
        }
    }

    public function deactivate(int $id, AuditService $audit): void
    {
        abort_unless(auth()->user()->can('delivery.couriers.manage'), 403);
        $courier = Courier::query()->findOrFail($id);
        if ($courier->assignments()->whereIn('status', ['prepared', 'dispatched', 'reported'])->exists()) {
            $this->addError('courier', 'أعد تكليف الطلبات النشطة قبل إيقاف المندوب.');

            return;
        }
        $courier->update(['is_active' => false]);
        $audit->record('delivery.courier_deactivated', $courier, auth()->user(), request: request());
        $this->dispatch('kok-toast', type: 'success', message: 'تم إيقاف المندوب دون حذف سجله.');
    }

    public function delete(int $id, AuditService $audit): void
    {
        abort_unless(auth()->user()->can('delivery.couriers.manage'), 403);
        try {
            DB::transaction(function () use ($id, $audit): void {
                $courier = Courier::query()->lockForUpdate()->findOrFail($id);
                if ($courier->assignments()->exists() || $courier->batches()->exists() || $courier->settlements()->exists() || $courier->treasuryAccounts()->whereHas('movements')->exists()) {
                    throw new DomainException('للمندوب سجل توصيل أو حركة عهدة؛ أوقفه بدلاً من حذفه.');
                }
                $audit->record('delivery.courier_deleted', $courier, auth()->user(), request: request());
                $courier->areas()->detach();
                $courier->treasuryAccounts()->detach();
                $courier->delete();
            });
            $this->dispatch('kok-toast', type: 'success', message: 'تم حذف المندوب غير المستخدم.');
        } catch (DomainException $exception) {
            $this->addError('courier', $exception->getMessage());
        }
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('delivery.couriers.manage'), 403);

        return view('livewire.admin.couriers.index', [
            'couriers' => Courier::query()->with(['areas', 'treasuryAccounts'])->withCount([
                'assignments', 'batches',
                'assignments as delivered_count' => fn ($query) => $query->where('status', 'confirmed'),
                'assignments as failed_count' => fn ($query) => $query->where('status', 'failed'),
                'assignments as pending_count' => fn ($query) => $query->whereIn('status', ['prepared', 'dispatched', 'reported']),
            ])->orderBy('name')->paginate(20),
            'areas' => ShippingArea::query()->with('method:id,name')->where('is_active', true)->orderBy('shipping_method_id')->orderBy('name')->get(),
            'users' => User::query()->where('is_active', true)->whereDoesntHave('roles', fn ($query) => $query->where('name', '!=', 'Courier'))->orderBy('name')->get(['id', 'name']),
        ])->layout('layouts.app', ['title' => 'المندوبون']);
    }
}

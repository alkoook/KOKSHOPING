<?php

namespace App\Livewire\Admin\Accounting;

use App\Enums\AccountType;
use App\Enums\FinancialPeriodStatus;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountingConfiguration as AccountingConfigurationModel;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\FinancialPeriod;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingConfigurationService;
use App\Services\AccountService;
use App\Services\FinancialPeriodService;
use DomainException;
use Livewire\Component;

class Configuration extends Component
{
    /** @var array<string, string> */
    public array $accountSelections = [];

    public string $functionalCurrencyCode = '';

    public string $newAccountCode = '';

    public string $newAccountName = '';

    public string $newAccountType = 'asset';

    public string $newAccountBalance = 'debit';

    public bool $newAccountControl = false;

    public string $periodName = '';

    public string $periodStartsOn = '';

    public string $periodEndsOn = '';

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->functionalCurrencyCode = AccountingConfigurationModel::query()->where('singleton_key', 1)->value('functional_currency_code') ?? '';

        foreach (app(AccountingAccountMappingService::class)->overview() as $mapping) {
            $this->accountSelections[$mapping['purpose']] = (string) ($mapping['account']?->id ?? '');
        }
    }

    public function saveMapping(string $purpose): void
    {
        $this->validate(['accountSelections.'.$purpose => ['required', 'integer', 'exists:accounts,id']]);

        try {
            app(AccountingAccountMappingService::class)->configure($purpose, (int) $this->accountSelections[$purpose], auth()->user());
            session()->flash('success', 'تم حفظ ربط الحساب بنجاح.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم حفظ ربط الحساب بنجاح.');
        } catch (DomainException $exception) {
            $this->addError('accountSelections.'.$purpose, $exception->getMessage());
        }
    }

    public function createAccount(): void
    {
        abort_unless(auth()->user()?->can('accounting.accounts.manage'), 403);
        $data = $this->validate([
            'newAccountCode' => ['required', 'string', 'max:40', 'unique:accounts,code'],
            'newAccountName' => ['required', 'string', 'max:255'],
            'newAccountType' => ['required', 'in:asset,liability,equity,revenue,expense'],
            'newAccountBalance' => ['required', 'in:debit,credit'],
            'newAccountControl' => ['boolean'],
        ]);

        try {
            app(AccountService::class)->create(
                $data['newAccountCode'], $data['newAccountName'], AccountType::from($data['newAccountType']),
                NormalBalance::from($data['newAccountBalance']), auth()->user(),
                allowsPosting: ! $data['newAccountControl'], isControlAccount: $data['newAccountControl'],
            );
            $this->reset(['newAccountCode', 'newAccountName', 'newAccountControl']);
            $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء الحساب المحاسبي. اربطه بالغرض المطلوب قبل الترحيل.');
        } catch (DomainException $exception) {
            $this->addError('newAccountCode', $exception->getMessage());
        }
    }

    public function createPeriod(): void
    {
        abort_unless(auth()->user()?->can('accounting.periods.manage'), 403);
        $data = $this->validate([
            'periodName' => ['required', 'string', 'max:255'],
            'periodStartsOn' => ['required', 'date'],
            'periodEndsOn' => ['required', 'date', 'after_or_equal:periodStartsOn'],
        ]);

        try {
            app(FinancialPeriodService::class)->create($data['periodName'], $data['periodStartsOn'], $data['periodEndsOn'], auth()->user());
            $this->reset(['periodName', 'periodStartsOn', 'periodEndsOn']);
            $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء الفترة المالية دون أرصدة افتتاحية.');
        } catch (DomainException $exception) {
            $this->addError('periodStartsOn', $exception->getMessage());
        }
    }

    public function changePeriodStatus(int $periodId, string $status): void
    {
        abort_unless(auth()->user()?->can('accounting.periods.manage'), 403);
        $nextStatus = FinancialPeriodStatus::tryFrom($status);
        abort_unless($nextStatus !== null, 422);

        try {
            app(FinancialPeriodService::class)->changeStatus(FinancialPeriod::query()->findOrFail($periodId), $nextStatus, auth()->user(), 'تغيير معتمد من لوحة الإدارة');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تحديث حالة الفترة المالية.');
        } catch (DomainException $exception) {
            $this->addError('periodStatus', $exception->getMessage());
        }
    }

    public function saveFunctionalCurrency(): void
    {
        $this->validate(['functionalCurrencyCode' => ['required', 'string', 'exists:currencies,code']]);

        try {
            app(AccountingConfigurationService::class)->setFunctionalCurrency($this->functionalCurrencyCode, auth()->user());
            session()->flash('success', 'تم حفظ العملة الوظيفية. لم يتم تفعيل المحاسبة تلقائياً.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم حفظ العملة الوظيفية. لم يتم تفعيل المحاسبة تلقائياً.');
        } catch (DomainException $exception) {
            $this->addError('functionalCurrencyCode', $exception->getMessage());
        }
    }

    public function activateAccounting(): void
    {
        try {
            app(AccountingConfigurationService::class)->activate(auth()->user());
            session()->flash('success', 'تم تفعيل المحاسبة صراحةً.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تفعيل المحاسبة صراحةً.');
        } catch (DomainException $exception) {
            $this->addError('functionalCurrencyCode', $exception->getMessage());
        }
    }

    public function render()
    {
        $this->authorizeAccess();
        $mappings = app(AccountingAccountMappingService::class)->overview();
        $accounts = Account::query()->with('children')->orderBy('code')->get();
        $history = AuditLog::query()
            ->with('actor')
            ->whereIn('event', ['accounting.account_mapping.created', 'accounting.account_mapping.updated', 'accounting.control_mapping.created', 'accounting.control_mapping.updated', 'accounting.functional_currency.changed', 'accounting.configuration.activated'])
            ->latest('id')
            ->limit(20)
            ->get();
        $configuration = AccountingConfigurationModel::query()->where('singleton_key', 1)->first();
        $currencies = Currency::query()->where('is_active', true)->orderBy('code')->get();
        $periods = FinancialPeriod::query()->orderByDesc('starts_on')->limit(20)->get();

        return view('livewire.admin.accounting.configuration', compact('mappings', 'accounts', 'history', 'configuration', 'currencies', 'periods'))
            ->layout('layouts.app', ['title' => 'إعداد المحاسبة']);
    }

    private function authorizeAccess(): void
    {
        abort_unless(auth()->user()?->canAny(['accounting.accounts.manage', 'accounting.periods.manage', 'accounting.treasury.configure', 'accounting.configuration.manage']), 403);
    }
}

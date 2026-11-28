<?php

namespace App\Livewire\Admin\Accounting;

use App\Models\Account;
use App\Models\AccountingConfiguration as AccountingConfigurationModel;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingConfigurationService;
use DomainException;
use Livewire\Component;

class Configuration extends Component
{
    /** @var array<string, string> */
    public array $accountSelections = [];

    public string $functionalCurrencyCode = '';

    public function mount(): void
    {
        abort_unless(auth()->user()?->can('accounting.accounts.manage'), 403);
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
        } catch (DomainException $exception) {
            $this->addError('accountSelections.'.$purpose, $exception->getMessage());
        }
    }

    public function saveFunctionalCurrency(): void
    {
        $this->validate(['functionalCurrencyCode' => ['required', 'string', 'exists:currencies,code']]);

        try {
            app(AccountingConfigurationService::class)->setFunctionalCurrency($this->functionalCurrencyCode, auth()->user());
            session()->flash('success', 'تم حفظ العملة الوظيفية. لم يتم تفعيل المحاسبة تلقائياً.');
        } catch (DomainException $exception) {
            $this->addError('functionalCurrencyCode', $exception->getMessage());
        }
    }

    public function activateAccounting(): void
    {
        try {
            app(AccountingConfigurationService::class)->activate(auth()->user());
            session()->flash('success', 'تم تفعيل المحاسبة صراحةً.');
        } catch (DomainException $exception) {
            $this->addError('functionalCurrencyCode', $exception->getMessage());
        }
    }

    public function render()
    {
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

        return view('livewire.admin.accounting.configuration', compact('mappings', 'accounts', 'history', 'configuration', 'currencies'))
            ->layout('layouts.app', ['title' => 'إعداد المحاسبة']);
    }
}

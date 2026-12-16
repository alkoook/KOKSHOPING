<?php

namespace App\Livewire\Admin\Setup;

use App\Enums\AccountType;
use App\Enums\FinancialPeriodStatus;
use App\Enums\NormalBalance;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FinancialPeriod;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Services\AccountingConfigurationService;
use App\Services\CommercialInitializationService;
use App\Services\FinancialPeriodService;
use App\Services\StorefrontTreasurySetupService;
use App\Services\TreasuryService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;

class Wizard extends Component
{
    public int $step = 1;

    public bool $confirmStandard = false;

    public string $functionalCurrencyCode = '';

    public bool $confirmCurrency = false;

    public string $periodName = '';

    public string $existingPeriodId = '';

    public string $periodStartsOn = '';

    public string $periodEndsOn = '';

    public bool $confirmPeriod = false;

    public string $treasuryCurrency = '';

    public string $treasuryType = '';

    public string $existingTreasuryId = '';

    public bool $confirmTreasury = false;

    public string $openingTreasuryId = '';

    public string $openingOffsetAccountId = '';

    public string $openingAmount = '';

    public string $openingDate = '';

    public string $openingDenomination = '';

    public string $openingExchangeRateId = '';

    public string $openingRequestKey = '';

    public bool $confirmOpening = false;

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->openingRequestKey = (string) Str::uuid();
    }

    public function initializeStandard(CommercialInitializationService $initialization): void
    {
        $this->authorizeAccess();
        abort_unless($this->step === 1, 403);
        $this->validate(['confirmStandard' => ['accepted']]);

        try {
            $initialization->initialize(auth()->user());
            $this->step = 2;
            $this->notify('standard');
        } catch (DomainException $exception) {
            $this->addError('standard', UserFacingMessage::fromException($exception));
        }
    }

    public function saveCurrency(AccountingConfigurationService $configuration): void
    {
        $this->authorizeAccess();
        abort_unless($this->step === 2, 403);
        $validated = $this->validate([
            'functionalCurrencyCode' => ['required', Rule::exists('currencies', 'code')->where('is_active', true)],
            'confirmCurrency' => ['accepted'],
        ]);

        try {
            DB::transaction(function () use ($configuration, $validated): void {
                $existing = AccountingConfiguration::query()->where('singleton_key', 1)->lockForUpdate()->first();
                if ($existing !== null && $existing->functional_currency_code !== $validated['functionalCurrencyCode']) {
                    throw new DomainException(__('setup.errors.currency_conflict'));
                }
                $configuration->setFunctionalCurrency($validated['functionalCurrencyCode'], auth()->user());
                $configuration->activate(auth()->user());
            }, attempts: 3);
            $this->step = 3;
            $this->notify('currency');
        } catch (DomainException $exception) {
            $this->addError('functionalCurrencyCode', $exception->getMessage() === __('setup.errors.currency_conflict')
                ? UserFacingMessage::fromException($exception) : __('setup.errors.currency_failed'));
        }
    }

    public function savePeriod(FinancialPeriodService $periods): void
    {
        $this->authorizeAccess();
        abort_unless($this->step === 3, 403);
        $validated = $this->validate([
            'existingPeriodId' => ['nullable', 'integer', Rule::exists('financial_periods', 'id')],
            'periodName' => [blank($this->existingPeriodId) ? 'required' : 'nullable', 'string', 'max:255'],
            'periodStartsOn' => [blank($this->existingPeriodId) ? 'required' : 'nullable', 'date'],
            'periodEndsOn' => [blank($this->existingPeriodId) ? 'required' : 'nullable', 'date', 'after_or_equal:periodStartsOn'],
            'confirmPeriod' => ['accepted'],
        ], [], [
            'existingPeriodId' => __('setup.fields.existing_period'),
            'periodName' => __('setup.fields.period_name'),
            'periodStartsOn' => __('setup.fields.starts_on'),
            'periodEndsOn' => __('setup.fields.ends_on'),
            'confirmPeriod' => __('setup.confirm.period'),
        ]);

        if (! AccountingConfiguration::query()->where('singleton_key', 1)->whereNotNull('activated_at')->exists()) {
            $this->addError('periodName', __('setup.errors.period_currency_required'));

            return;
        }

        try {
            DB::transaction(function () use ($periods, $validated): void {
                if (filled($validated['existingPeriodId'] ?? null)) {
                    $existing = FinancialPeriod::query()->lockForUpdate()->findOrFail((int) $validated['existingPeriodId']);
                    if ($existing->status !== FinancialPeriodStatus::Open) {
                        throw new DomainException(__('setup.errors.period_not_open'));
                    }
                    if ($existing->starts_on->toDateString() > today()->toDateString()
                        || $existing->ends_on->toDateString() < today()->toDateString()) {
                        throw new DomainException(__('setup.errors.period_not_current'));
                    }

                    return;
                }

                $overlap = FinancialPeriod::query()
                    ->whereDate('starts_on', '<=', $validated['periodEndsOn'])
                    ->whereDate('ends_on', '>=', $validated['periodStartsOn'])
                    ->lockForUpdate()->first();
                if ($overlap !== null) {
                    if ($overlap->status === FinancialPeriodStatus::Open
                        && $overlap->name === trim($validated['periodName'])
                        && $overlap->starts_on->toDateString() === $validated['periodStartsOn']
                        && $overlap->ends_on->toDateString() === $validated['periodEndsOn']) {
                        return;
                    }
                    throw new DomainException(__('setup.errors.period_overlap', ['name' => $overlap->name]));
                }
                $periods->create($validated['periodName'], $validated['periodStartsOn'], $validated['periodEndsOn'], auth()->user());
            }, attempts: 3);
            $this->step = 4;
            $this->notify('period');
        } catch (DomainException $exception) {
            $message = $exception->getMessage();
            $specific = in_array($message, [__('setup.errors.period_not_open'), __('setup.errors.period_not_current')], true)
                || str_starts_with($message, explode(':name', __('setup.errors.period_overlap'))[0]);
            $this->addError(filled($validated['existingPeriodId'] ?? null) ? 'existingPeriodId' : 'periodStartsOn',
                $specific ? $message : __('setup.errors.period_failed'));
        }
    }

    public function enableTreasury(StorefrontTreasurySetupService $setup): void
    {
        $this->authorizeAccess();
        abort_unless($this->step === 4, 403);
        $validated = $this->validate([
            'treasuryCurrency' => ['required', 'exists:currencies,code'],
            'treasuryType' => ['required', Rule::in(['cashbox', 'wallet', 'bank'])],
            'existingTreasuryId' => ['nullable', 'integer', 'exists:treasury_accounts,id'],
            'confirmTreasury' => ['accepted'],
        ]);

        if (! AccountingConfiguration::query()->where('singleton_key', 1)->whereNotNull('activated_at')->exists()
            || ! FinancialPeriod::query()->where('status', 'open')->exists()) {
            $this->addError('treasuryCurrency', __('setup.errors.period_failed'));

            return;
        }

        try {
            $setup->enable($validated['treasuryCurrency'], TreasuryAccountType::from($validated['treasuryType']), auth()->user(),
                filled($validated['existingTreasuryId'] ?? null) ? (int) $validated['existingTreasuryId'] : null);
            $this->step = 5;
            $this->notify('treasury');
        } catch (DomainException $exception) {
            $this->addError('existingTreasuryId', UserFacingMessage::fromException($exception));
        }
    }

    public function saveOpening(TreasuryService $treasury): void
    {
        $this->authorizeAccess();
        abort_unless($this->step === 5, 403);
        $validated = $this->validate([
            'openingTreasuryId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'openingOffsetAccountId' => ['required', 'integer', 'exists:accounts,id'],
            'openingAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'openingDate' => ['required', 'date'],
            'openingDenomination' => ['nullable', Rule::in(['old', 'new'])],
            'openingExchangeRateId' => ['nullable', 'integer', 'exists:exchange_rates,id'],
            'openingRequestKey' => ['required', 'uuid'],
            'confirmOpening' => ['accepted'],
        ]);

        try {
            DB::transaction(function () use ($treasury, $validated): void {
                if (TreasuryMovement::query()->where('idempotency_key', $validated['openingRequestKey'])->exists()) {
                    return;
                }
                $account = TreasuryAccount::query()->lockForUpdate()->findOrFail((int) $validated['openingTreasuryId']);
                if (! $account->is_active || $account->type === TreasuryAccountType::Courier || $account->movements()->exists()) {
                    throw new DomainException(__('setup.errors.opening_used'));
                }
                $offset = Account::query()->findOrFail((int) $validated['openingOffsetAccountId']);
                if (! $offset->is_active || ! $offset->allows_posting || $offset->id === $account->ledger_account_id) {
                    throw new DomainException(__('setup.errors.opening_offset'));
                }
                $functional = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
                $rate = filled($validated['openingExchangeRateId'] ?? null)
                    ? ExchangeRate::query()->findOrFail((int) $validated['openingExchangeRateId']) : null;
                if ($account->currency_code !== $functional && $rate === null) {
                    throw new DomainException(__('setup.errors.opening_rate'));
                }
                if ($account->currency_code === 'SYP' && blank($validated['openingDenomination'] ?? null)) {
                    throw new DomainException(__('validation.required', ['attribute' => __('setup.fields.opening_denomination')]));
                }
                $treasury->deposit($account, (string) $validated['openingAmount'], $validated['openingDate'], $offset,
                    auth()->user(), $validated['openingRequestKey'], $rate,
                    $account->currency_code === 'SYP' ? SypDenomination::from($validated['openingDenomination']) : null,
                    __('setup.fields.opening_amount'));
            }, attempts: 3);
            $this->step = 6;
            $this->notify('opening');
        } catch (DomainException $exception) {
            $this->addError('openingAmount', UserFacingMessage::fromException($exception));
        }
    }

    public function skipOpening(): void
    {
        $this->authorizeAccess();
        abort_unless($this->step === 5, 403);
        $this->step = 6;
    }

    public function goBack(): void
    {
        $this->authorizeAccess();
        $this->step = max(1, $this->step - 1);
    }

    public function render(): View
    {
        $this->authorizeAccess();
        $currencies = Currency::query()->orderBy('code')->get();
        $treasuries = TreasuryAccount::query()->where('type', '!=', TreasuryAccountType::Courier->value)
            ->where('fund_ownership', 'platform')->orderBy('name')->get();
        $offsetAccounts = Account::query()->where('is_active', true)->where('allows_posting', true)
            ->where('type', AccountType::Equity)->where('normal_balance', NormalBalance::Credit)->orderBy('code')->get();
        $rates = ExchangeRate::query()->orderByDesc('effective_on')->limit(100)->get();
        $openPeriods = FinancialPeriod::query()->where('status', FinancialPeriodStatus::Open)
            ->whereDate('starts_on', '<=', today()->toDateString())
            ->whereDate('ends_on', '>=', today()->toDateString())
            ->orderByDesc('starts_on')->get();

        return view('livewire.admin.setup.wizard', compact('currencies', 'treasuries', 'offsetAccounts', 'rates', 'openPeriods'))
            ->layout('layouts.app', ['title' => __('setup.wizard_title')]);
    }

    private function authorizeAccess(): void
    {
        abort_unless(auth()->user()?->is_active && auth()->user()?->hasRole('Super Admin')
            && auth()->user()?->can('accounting.configuration.manage'), 403);
    }

    private function notify(string $key): void
    {
        $this->dispatch('kok-toast', type: 'success', message: __('setup.success.'.$key));
    }
}

<?php

namespace App\Livewire\Admin\Treasury;

use App\Enums\AccountType;
use App\Enums\ExchangeRateType;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Services\TreasuryService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $accountName = '';

    public string $accountType = 'cashbox';

    public string $ownership = 'platform';

    public string $accountCurrency = 'USD';

    public string $ledgerAccountId = '';

    public string $movementType = 'deposit';

    public string $sourceId = '';

    public string $destinationId = '';

    public string $offsetAccountId = '';

    public string $amount = '';

    public string $destinationAmount = '';

    public string $movementDate = '';

    public string $denomination = 'new';

    public string $destinationDenomination = 'new';

    public string $exchangeRateId = '';

    public string $description = '';

    public string $requestKey = '';

    public string $reconciliationAccountId = '';

    /** @var array<string, mixed> */
    public array $reconciliation = [];

    public function reconcile(TreasuryService $treasury): void
    {
        abort_unless(auth()->user()?->can('accounting.treasury.manage'), 403);
        $validated = $this->validate(['reconciliationAccountId' => ['required', 'integer', 'exists:treasury_accounts,id']]);
        $account = TreasuryAccount::query()->findOrFail($validated['reconciliationAccountId']);
        $this->reconciliation = $treasury->reconcile($account);
    }

    public function mount(): void
    {
        $this->authorizeAccess();
        $this->movementDate = now()->toDateString();
        $this->requestKey = (string) Str::uuid();
    }

    public function prepareCapitalContribution(): void
    {
        abort_unless(auth()->user()?->can('accounting.treasury.manage'), 403);
        $capitalAccounts = Account::query()->where('name', 'رأس المال')->where('type', AccountType::Equity)
            ->where('normal_balance', NormalBalance::Credit)->where('is_active', true)
            ->where('allows_posting', true)->where('is_control_account', false)->limit(2)->get();
        if ($capitalAccounts->count() !== 1) {
            $this->addError('offsetAccountId', $capitalAccounts->isEmpty()
                ? 'جهّز حساب رأس المال أولاً من إعداد المحاسبة.'
                : 'توجد عدة حسابات رأس مال؛ اختر الحساب المقابل المناسب يدوياً بعد مراجعته.');

            return;
        }

        $this->movementType = 'deposit';
        $this->offsetAccountId = (string) $capitalAccounts->first()->id;
        $this->description = 'مساهمة رأس مال من المالك';
        $this->dispatch('kok-toast', type: 'info', message: 'حدد الخزينة والمبلغ والتاريخ، ثم راجع الحركة واعتمدها. لم يُسجَّل أي مبلغ بعد.');
    }

    public function createAccount(TreasuryService $treasury): void
    {
        abort_unless(auth()->user()?->can('accounting.treasury.configure'), 403);
        $data = $this->validate([
            'accountName' => ['required', 'string', 'max:255'],
            'accountType' => ['required', Rule::in(['cashbox', 'bank', 'wallet'])],
            'ownership' => ['required', Rule::enum(FundOwnership::class)],
            'accountCurrency' => ['required', 'exists:currencies,code'],
            'ledgerAccountId' => ['required', 'integer', 'exists:accounts,id'],
        ]);

        try {
            $treasury->createAccount($data['accountName'], TreasuryAccountType::from($data['accountType']), FundOwnership::from($data['ownership']), $data['accountCurrency'], Account::query()->findOrFail($data['ledgerAccountId']), auth()->user());
            $this->reset(['accountName', 'ledgerAccountId']);
            $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء حساب الخزينة برصيد صفري. سجّل الرصيد الافتتاحي بقيد موثّق عند الحاجة.');
        } catch (DomainException $exception) {
            $this->addError('ledgerAccountId', UserFacingMessage::fromException($exception));
        }
    }

    public function recordMovement(TreasuryService $treasury): void
    {
        abort_unless(auth()->user()?->can('accounting.treasury.manage'), 403);
        $data = $this->validate([
            'movementType' => ['required', 'in:deposit,withdrawal,transfer,exchange'],
            'sourceId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'destinationId' => ['nullable', 'integer', 'different:sourceId', 'exists:treasury_accounts,id'],
            'offsetAccountId' => ['nullable', 'integer', 'exists:accounts,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'destinationAmount' => [Rule::requiredIf(fn (): bool => $this->movementType === 'exchange'), 'nullable', 'numeric', 'gt:0', 'decimal:0,4'],
            'movementDate' => ['required', 'date'],
            'denomination' => ['required', Rule::enum(SypDenomination::class)],
            'destinationDenomination' => ['required', Rule::enum(SypDenomination::class)],
            'exchangeRateId' => ['nullable', 'integer', 'exists:exchange_rates,id'],
            'description' => ['required', 'string', 'min:5', 'max:255'],
            'requestKey' => ['required', 'uuid'],
        ]);

        try {
            $source = TreasuryAccount::query()->findOrFail($data['sourceId']);
            $denomination = $source->currency_code === 'SYP' ? SypDenomination::from($data['denomination']) : null;

            if (in_array($data['movementType'], ['transfer', 'exchange'], true)) {
                if (empty($data['destinationId'])) {
                    $this->addError('destinationId', 'حدد حساب الخزينة المستلم للتحويل.');

                    return;
                }

                $destination = TreasuryAccount::query()->findOrFail($data['destinationId']);
                if ($data['movementType'] === 'transfer') {
                    $treasury->transfer($source, $destination, $data['amount'], $data['movementDate'], auth()->user(), $data['requestKey'], $data['description']);
                } else {
                    $rate = empty($data['exchangeRateId']) ? null : ExchangeRate::query()->findOrFail($data['exchangeRateId']);
                    $treasury->exchange(
                        $source, $destination, $data['amount'], $data['destinationAmount'], $data['movementDate'],
                        auth()->user(), $data['requestKey'], $rate, $denomination,
                        $destination->currency_code === 'SYP' ? SypDenomination::from($data['destinationDenomination']) : null,
                    );
                }
            } else {
                if (empty($data['offsetAccountId'])) {
                    $this->addError('offsetAccountId', 'حدد الحساب المقابل للحركة ولا تفترض مصدر الأموال أو وجهتها.');

                    return;
                }

                $offset = Account::query()->findOrFail($data['offsetAccountId']);

                if ($data['movementType'] === 'deposit') {
                    $rate = empty($data['exchangeRateId']) ? null : ExchangeRate::query()->findOrFail($data['exchangeRateId']);
                    $treasury->deposit($source, $data['amount'], $data['movementDate'], $offset, auth()->user(), $data['requestKey'], $rate, $denomination, $data['description']);
                } else {
                    $treasury->withdraw($source, $data['amount'], $data['movementDate'], $offset, auth()->user(), $data['requestKey'], $denomination, $data['description']);
                }
            }

            $this->reset(['amount', 'destinationAmount', 'description', 'exchangeRateId']);
            $this->requestKey = (string) Str::uuid();
            $this->dispatch('kok-toast', type: 'success', message: 'تم ترحيل حركة الخزينة وقيدها المحاسبي بنجاح.');
        } catch (DomainException $exception) {
            $this->addError('amount', UserFacingMessage::fromException($exception));
        }
    }

    public function render(): View
    {
        $this->authorizeAccess();
        $accounts = TreasuryAccount::query()->where('type', '!=', TreasuryAccountType::Courier->value)->with('ledgerAccount:id,code,name')->orderBy('name')->get();
        $ledgerAccounts = Account::query()->where('is_active', true)->where('type', AccountType::Asset)->where('is_control_account', true)
            ->where('allows_posting', false)->whereNotIn('id', TreasuryAccount::query()->where('type', TreasuryAccountType::Courier)->select('ledger_account_id'))
            ->orderBy('code')->get();
        $offsetAccounts = Account::query()->where('is_active', true)->where('allows_posting', true)->orderBy('code')->get();
        $currencies = Currency::query()->where('is_active', true)->orderBy('code')->get();
        $rates = ExchangeRate::query()->where('rate_type', ExchangeRateType::Accounting)->orderByDesc('effective_on')->limit(100)->get();
        $movements = TreasuryMovement::query()->whereHas('treasuryAccount', fn ($query) => $query->where('type', '!=', TreasuryAccountType::Courier->value))
            ->with(['treasuryAccount:id,name,currency_code', 'journalEntry:id,entry_number', 'createdBy:id,name'])->latest('id')->paginate(20);

        return view('livewire.admin.treasury.index', compact('accounts', 'ledgerAccounts', 'offsetAccounts', 'currencies', 'rates', 'movements'))
            ->layout('layouts.app', ['title' => 'إدارة الخزينة']);
    }

    private function authorizeAccess(): void
    {
        abort_unless(auth()->user()?->canAny(['accounting.treasury.configure', 'accounting.treasury.manage']), 403);
    }
}

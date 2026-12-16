<?php

namespace App\Livewire\Admin\Expenses;

use App\Enums\AccountType;
use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Models\Account;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Services\CurrencyConversionService;
use App\Services\ExpenseDraftService;
use App\Services\ExpensePostingService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class Index extends Component
{
    use WithFileUploads;
    use WithPagination;

    public string $search = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public ?int $categoryId = null;

    public string $expenseDate = '';

    public string $currency = 'USD';

    public string $amount = '';

    public string $paymentMethod = 'cash';

    public string $supplierId = '';

    public string $sypDenomination = '';

    public string $postingTreasuryAccountId = '';

    public string $accrualExchangeRateId = '';

    public string $settlementExpenseId = '';

    public string $settlementTreasuryId = '';

    public string $settlementAmount = '';

    public string $settlementDate = '';

    public string $settlementExchangeRateId = '';

    public string $settlementKey = '';

    public string $mappingCategoryId = '';

    public string $mappingAccountId = '';

    public string $description = '';

    public string $notes = '';

    public bool $showForm = false;

    public string $requestKey = '';

    /** @var array<int, mixed> */
    public array $attachments = [];

    public function mount(): void
    {
        $this->dateFrom = now()->startOfMonth()->toDateString();
        $this->dateTo = now()->toDateString();
        $this->expenseDate = now()->toDateString();
        $this->requestKey = (string) Str::uuid();
        $this->settlementDate = today()->toDateString();
    }

    public function save(ExpenseDraftService $expenses): void
    {
        abort_unless(auth()->user()->can('expenses.manage'), 403);
        $validated = $this->validate([
            'categoryId' => ['required', 'exists:expense_categories,id'], 'expenseDate' => ['required', 'date'],
            'currency' => ['required', 'string', 'size:3', 'exists:currencies,code'], 'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'paymentMethod' => ['required', Rule::enum(PaymentMethod::class)], 'description' => ['required', 'string', 'max:255'], 'notes' => ['nullable', 'string', 'max:5000'],
            'supplierId' => [Rule::requiredIf(fn (): bool => $this->paymentMethod === PaymentMethod::Credit->value), 'nullable', 'integer', 'exists:suppliers,id'],
            'sypDenomination' => [Rule::requiredIf(fn (): bool => strtoupper($this->currency) === 'SYP'), 'nullable', Rule::enum(SypDenomination::class)],
            'attachments' => ['array', 'max:10'],
            'attachments.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240'],
        ]);
        try {
            $expenses->create([
                'category_id' => (int) $validated['categoryId'],
                'expense_date' => $validated['expenseDate'],
                'currency' => Str::upper($validated['currency']),
                'amount' => (string) $validated['amount'],
                'payment_method' => PaymentMethod::from($validated['paymentMethod']),
                'supplier_id' => $validated['paymentMethod'] === PaymentMethod::Credit->value ? (int) $validated['supplierId'] : null,
                'syp_denomination' => strtoupper($validated['currency']) === 'SYP' ? SypDenomination::from($validated['sypDenomination']) : null,
                'description' => $validated['description'],
                'notes' => $validated['notes'] ?: null,
            ], $validated['attachments'] ?? [], auth()->user(), $this->requestKey);
        } catch (DomainException $exception) {
            $this->addError('amount', UserFacingMessage::fromException($exception));

            return;
        }
        $this->reset(['categoryId', 'amount', 'description', 'notes', 'attachments', 'showForm', 'sypDenomination', 'supplierId']);
        $this->requestKey = (string) Str::uuid();
        $this->dispatch('kok-toast', type: 'success', message: 'حُفظ المصروف كمسودة غير مرحّلة؛ لم تُسجل دفعة أو حركة خزينة.');
    }

    public function configureCategory(ExpensePostingService $posting): void
    {
        abort_unless(auth()->user()->can('expenses.manage') && auth()->user()->can('accounting.accounts.manage'), 403);
        $validated = $this->validate([
            'mappingCategoryId' => ['required', 'integer', 'exists:expense_categories,id'],
            'mappingAccountId' => ['required', 'integer', 'exists:accounts,id'],
        ]);

        try {
            $posting->configureCategory(
                ExpenseCategory::query()->findOrFail($validated['mappingCategoryId']),
                Account::query()->findOrFail($validated['mappingAccountId']),
                auth()->user(),
            );
            $this->dispatch('kok-toast', type: 'success', message: 'حُفظ ربط تصنيف المصروف بحساب الدفتر.');
        } catch (DomainException $exception) {
            $this->addError('mappingAccountId', UserFacingMessage::fromException($exception));
        }
    }

    public function postCash(int $expenseId, ExpensePostingService $posting): void
    {
        abort_unless(auth()->user()->can('expenses.manage') && auth()->user()->can('accounting.treasury.manage'), 403);
        $validated = $this->validate(['postingTreasuryAccountId' => ['required', 'integer', 'exists:treasury_accounts,id']]);

        try {
            $posting->postCash(
                Expense::query()->findOrFail($expenseId),
                TreasuryAccount::query()->findOrFail($validated['postingTreasuryAccountId']),
                auth()->user(),
            );
            $this->dispatch('kok-toast', type: 'success', message: 'رُحّل المصروف ودُفع من الخزينة بقيد محاسبي متوازن.');
        } catch (DomainException $exception) {
            $this->addError('postingTreasuryAccountId', UserFacingMessage::fromException($exception));
        }
    }

    public function postAccrued(int $expenseId, ExpensePostingService $posting): void
    {
        abort_unless(auth()->user()->can('expenses.manage') && auth()->user()->can('accounting.open-items.create') && auth()->user()->can('accounting.control-accounts.post'), 403);
        $this->validate(['accrualExchangeRateId' => ['nullable', 'integer', 'exists:exchange_rates,id']]);
        try {
            $posting->postAccrued(
                Expense::query()->findOrFail($expenseId), auth()->user(),
                $this->accrualExchangeRateId === '' ? null : ExchangeRate::query()->findOrFail($this->accrualExchangeRateId),
            );
            $this->dispatch('kok-toast', type: 'success', message: 'رُحّل المصروف الآجل مع ذمة المورد دون سحب من الخزينة.');
        } catch (DomainException $exception) {
            $this->addError('accrualExchangeRateId', UserFacingMessage::fromException($exception));
        }
    }

    public function openSettlement(int $expenseId): void
    {
        abort_unless(auth()->user()->can('expenses.manage') && auth()->user()->can('accounting.payments.manage'), 403);
        $expense = Expense::query()->with('openItem')->findOrFail($expenseId);
        if ($expense->openItem === null) {
            $this->addError('settlementExpenseId', 'هذا المصروف لا يملك ذمة مورد مرحّلة.');

            return;
        }
        $this->settlementExpenseId = (string) $expenseId;
        $this->settlementAmount = $expense->currency === 'SYP' && $expense->syp_denomination === SypDenomination::Old
            ? bcmul((string) $expense->openItem->outstanding_amount, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4)
            : (string) $expense->openItem->outstanding_amount;
        $this->settlementTreasuryId = '';
        $this->settlementExchangeRateId = '';
        $this->settlementDate = today()->toDateString();
        $this->settlementKey = (string) Str::uuid();
    }

    public function settleAccrued(ExpensePostingService $posting): void
    {
        abort_unless(auth()->user()->can('expenses.manage') && auth()->user()->can('accounting.payments.manage'), 403);
        $validated = $this->validate([
            'settlementExpenseId' => ['required', 'integer', 'exists:expenses,id'],
            'settlementTreasuryId' => ['required', 'integer', 'exists:treasury_accounts,id'],
            'settlementAmount' => ['required', 'numeric', 'gt:0', 'decimal:0,4'],
            'settlementDate' => ['required', 'date_format:Y-m-d'],
            'settlementExchangeRateId' => ['nullable', 'integer', 'exists:exchange_rates,id'],
            'settlementKey' => ['required', 'uuid'],
        ]);
        try {
            $posting->settleAccrued(
                Expense::query()->findOrFail($validated['settlementExpenseId']),
                TreasuryAccount::query()->findOrFail($validated['settlementTreasuryId']),
                (string) $validated['settlementAmount'], $validated['settlementDate'], auth()->user(), $validated['settlementKey'],
                $this->settlementExchangeRateId === '' ? null : ExchangeRate::query()->findOrFail($this->settlementExchangeRateId),
            );
            $this->reset(['settlementExpenseId', 'settlementTreasuryId', 'settlementAmount', 'settlementExchangeRateId', 'settlementKey']);
            $this->dispatch('kok-toast', type: 'success', message: 'سُويت دفعة المورد وربطت بذمة المصروف دون تجاوز رصيدها.');
        } catch (DomainException $exception) {
            $this->addError('settlementAmount', UserFacingMessage::fromException($exception));
        }
    }

    public function render(): View
    {
        $query = Expense::query()->with(['category:id,name', 'creator:id,name', 'supplier:id,name', 'openItem:id,outstanding_amount,currency_code', 'attachments:id,expense_id,original_name'])
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('expense_number', 'like', '%'.$this->search.'%')->orWhere('description', 'like', '%'.$this->search.'%')))
            ->when($this->dateFrom !== '', fn ($query) => $query->whereDate('expense_date', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn ($query) => $query->whereDate('expense_date', '<=', $this->dateTo));
        $expenses = $query->latest('expense_date')->latest('id')->paginate(20);

        return view('livewire.admin.expenses.index', [
            'expenses' => $expenses,
            'categories' => ExpenseCategory::query()->with('ledgerAccount:id,code')->where('is_active', true)->orderBy('sort_order')->get(),
            'methods' => PaymentMethod::cases(),
            'expenseAccounts' => Account::query()->where('type', AccountType::Expense)->where('is_active', true)->where('allows_posting', true)->where('is_control_account', false)->whereDoesntHave('children')->orderBy('code')->get(),
            'treasuryAccounts' => TreasuryAccount::query()->where('fund_ownership', FundOwnership::Platform)->where('is_active', true)->orderBy('name')->get(),
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'exchangeRates' => ExchangeRate::query()->where('rate_type', 'accounting')->orderByDesc('effective_on')->limit(100)->get(),
        ])
            ->layout('layouts.app', ['title' => 'المصروفات']);
    }
}

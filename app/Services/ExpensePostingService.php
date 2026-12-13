<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\OpenItemType;
use App\Enums\PaymentMethod;
use App\Enums\SettlementDirection;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\CourierFinancialAdjustment;
use App\Models\DeliveryCompanySettlement;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\OpenItem;
use App\Models\PaymentAllocation;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class ExpensePostingService
{
    public function __construct(private TreasuryService $treasury, private AuditService $audit, private OpenItemService $openItems, private PaymentAllocationService $allocations, private CurrencyConversionService $conversion, private AccountingPostingService $posting, private AccountingControlAccountService $controls) {}

    public function postDeliveryCompanyFee(Expense $expense, DeliveryCompanySettlement $settlement, User $actor, ?ExchangeRate $rate = null): Expense
    {
        if (! $actor->can('delivery.settle') || ! $actor->can('expenses.manage') || ! $actor->can('accounting.control-accounts.post')) {
            throw new DomainException('خصم أجر شركة التوصيل يتطلب صلاحيات التسوية والمصروفات والترحيل الرقابي.');
        }

        return DB::transaction(function () use ($expense, $settlement, $actor, $rate): Expense {
            $locked = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            $companySettlement = DeliveryCompanySettlement::query()->lockForUpdate()->findOrFail($settlement->id);
            if ($locked->status === DocumentStatus::Posted) {
                if ($companySettlement->fee_expense_id !== $locked->id || $locked->journal_entry_id === null) {
                    throw new DomainException('أجر شركة التوصيل المرحّل لا يطابق هذه التسوية.');
                }

                return $locked;
            }
            $category = ExpenseCategory::query()->with('ledgerAccount')->findOrFail($locked->expense_category_id);
            $account = $category->ledgerAccount;
            if ($locked->status !== DocumentStatus::Draft || $locked->journal_entry_id !== null || $locked->treasury_movement_id !== null
                || ! $category->is_active || $account === null || ! $account->is_active || $account->type !== AccountType::Expense
                || $account->normal_balance !== NormalBalance::Debit || ! $account->allows_posting || $account->is_control_account
                || $account->children()->exists() || $locked->currency !== $companySettlement->currency_code
                || $locked->syp_denomination !== $companySettlement->syp_denomination) {
                throw new DomainException('أجر شركة التوصيل يتطلب مسودة مصروف وتصنيفاً وحساباً صالحين بنفس عملة التسوية وفئتها.');
            }
            $companyAccount = $this->controls->account(ControlAccountPurpose::DeliveryCompanyReceivables);
            $line = function (int $accountId, bool $debit) use ($locked, $rate): array {
                $row = ['account_id' => $accountId, 'transaction_currency_code' => $locked->currency,
                    'transaction_debit' => $debit ? (string) $locked->amount : '0',
                    'transaction_credit' => $debit ? '0' : (string) $locked->amount];
                if ($locked->currency === 'SYP') {
                    $row['syp_denomination'] = $locked->syp_denomination->value;
                }
                if ($rate !== null) {
                    $row['exchange_rate_id'] = $rate->id;
                }

                return $row;
            };
            $entry = $this->posting->post($locked, 'delivery_company.fee', $locked->expense_date->toDateString(),
                'أجر شركة التوصيل للتسوية '.$companySettlement->reference,
                [$line($account->id, true), $line($companyAccount->id, false)], $actor,
                Uuid::uuid5(Uuid::NAMESPACE_DNS, 'delivery-company-fee:'.$locked->id)->toString(), allowControlAccountPosting: true);
            $locked->update(['status' => DocumentStatus::Posted, 'journal_entry_id' => $entry->id,
                'posted_by' => $actor->id, 'posted_at' => now()]);
            $this->audit->record('expense.posted_delivery_company_fee', $locked, $actor,
                newValues: ['delivery_company_settlement_id' => $companySettlement->id, 'journal_entry_id' => $entry->id], request: request());

            return $locked->refresh();
        }, attempts: 3);
    }

    public function configureCategory(ExpenseCategory $category, Account $account, User $actor): ExpenseCategory
    {
        if (! $actor->can('expenses.manage') || ! $actor->can('accounting.accounts.manage')) {
            throw new DomainException('لا تملك صلاحية ربط تصنيف المصروف بحساب دفتر.');
        }

        return DB::transaction(function () use ($category, $account, $actor): ExpenseCategory {
            $lockedCategory = ExpenseCategory::query()->lockForUpdate()->findOrFail($category->id);
            $lockedAccount = Account::query()->lockForUpdate()->findOrFail($account->id);

            if (! $lockedCategory->is_active || ! $lockedAccount->is_active
                || $lockedAccount->type !== AccountType::Expense
                || $lockedAccount->normal_balance !== NormalBalance::Debit
                || ! $lockedAccount->allows_posting || $lockedAccount->is_control_account
                || $lockedAccount->children()->exists()) {
                throw new DomainException('يلزم حساب مصروف نشط قابل للترحيل وغير ضابط لتصنيف المصروف.');
            }

            $previousAccountId = $lockedCategory->ledger_account_id;
            $lockedCategory->update(['ledger_account_id' => $lockedAccount->id]);
            $this->audit->record('expense_category.account_configured', $lockedCategory, $actor, oldValues: ['ledger_account_id' => $previousAccountId], newValues: ['ledger_account_id' => $lockedAccount->id], request: request());

            return $lockedCategory->refresh();
        }, attempts: 3);
    }

    public function postCash(Expense $expense, TreasuryAccount $treasuryAccount, User $actor): Expense
    {
        if (! $actor->can('expenses.manage') || ! $actor->can('accounting.treasury.manage')) {
            throw new DomainException('يلزم تفويض المصروف والخزينة لاعتماد دفع المصروف.');
        }

        return DB::transaction(function () use ($expense, $treasuryAccount, $actor): Expense {
            $lockedExpense = Expense::query()->lockForUpdate()->findOrFail($expense->id);

            if ($lockedExpense->status === DocumentStatus::Posted) {
                if ($lockedExpense->treasury_movement_id === null || $lockedExpense->journal_entry_id === null
                    || $lockedExpense->treasuryMovement?->source_type !== $lockedExpense->getMorphClass()
                    || (string) $lockedExpense->treasuryMovement?->source_id !== (string) $lockedExpense->id
                    || $lockedExpense->treasuryMovement?->journal_entry_id !== $lockedExpense->journal_entry_id) {
                    throw new DomainException('المصروف المرحّل لا يملك روابط مالية سليمة؛ يلزم فحصه قبل إعادة المحاولة.');
                }

                return $lockedExpense;
            }

            if ($lockedExpense->status !== DocumentStatus::Draft || in_array($lockedExpense->payment_method, [PaymentMethod::Credit, PaymentMethod::Other], true)) {
                throw new DomainException('يمكن اعتماد دفع نقدي لمسودة مصروف غير آجل فقط.');
            }

            if ($lockedExpense->journal_entry_id !== null || $lockedExpense->treasury_movement_id !== null
                || bccomp((string) $lockedExpense->amount, '0', 4) <= 0) {
                throw new DomainException('بيانات مسودة المصروف غير صالحة أو مرتبطة بترحيل سابق.');
            }

            $category = ExpenseCategory::query()->lockForUpdate()->findOrFail($lockedExpense->expense_category_id);
            $account = $category->ledger_account_id === null ? null : Account::query()->lockForUpdate()->find($category->ledger_account_id);

            if (! $category->is_active || $account === null || ! $account->is_active
                || $account->type !== AccountType::Expense || $account->normal_balance !== NormalBalance::Debit
                || ! $account->allows_posting || $account->is_control_account || $account->children()->exists()) {
                throw new DomainException('صنّف المصروف واربطه بحساب مصروف صالح قبل الاعتماد.');
            }

            $treasury = TreasuryAccount::query()->lockForUpdate()->findOrFail($treasuryAccount->id);
            $functionalCurrency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');

            if ($functionalCurrency === null || $lockedExpense->currency !== $functionalCurrency
                || $treasury->currency_code !== $lockedExpense->currency
                || $treasury->fund_ownership !== FundOwnership::Platform || ! $treasury->is_active) {
                throw new DomainException('اعتماد المصروف النقدي يتطلب خزينة شركة نشطة وعملة تطابق العملة الوظيفية؛ تسوية العملات الأخرى لها مسار مستقل.');
            }

            $requiredTreasuryType = match ($lockedExpense->payment_method) {
                PaymentMethod::Cash => TreasuryAccountType::Cashbox,
                PaymentMethod::BankTransfer, PaymentMethod::Card => TreasuryAccountType::Bank,
                PaymentMethod::Wallet, PaymentMethod::ShamCash => TreasuryAccountType::Wallet,
                default => null,
            };

            if ($requiredTreasuryType === null || $treasury->type !== $requiredTreasuryType) {
                throw new DomainException('نوع الخزينة لا يطابق طريقة دفع المصروف.');
            }

            if ($lockedExpense->currency === 'SYP' && $lockedExpense->syp_denomination === null) {
                throw new DomainException('حدد تسمية الليرة السورية قبل اعتماد المصروف.');
            }

            $movement = $this->treasury->withdraw(
                $treasury,
                (string) $lockedExpense->amount,
                $lockedExpense->expense_date->toDateString(),
                $account,
                $actor,
                Uuid::uuid5(Uuid::NAMESPACE_DNS, 'expense-cash:'.$lockedExpense->id)->toString(),
                $lockedExpense->syp_denomination,
                'مصروف '.$lockedExpense->expense_number.': '.$lockedExpense->description,
                $lockedExpense,
            );

            $lockedExpense->update([
                'status' => DocumentStatus::Posted,
                'treasury_movement_id' => $movement->id,
                'journal_entry_id' => $movement->journal_entry_id,
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            $this->audit->record('expense.posted_cash', $lockedExpense, $actor, newValues: [
                'treasury_movement_id' => $movement->id,
                'journal_entry_id' => $movement->journal_entry_id,
                'amount' => $lockedExpense->amount,
                'currency' => $lockedExpense->currency,
            ], request: request());

            return $lockedExpense->refresh();
        }, attempts: 3);
    }

    public function postCourierFee(Expense $expense, TreasuryAccount $custody, CourierFinancialAdjustment $adjustment, User $actor): Expense
    {
        if (! $actor->can('delivery.settle') || ! $actor->can('expenses.manage') || ! $actor->can('accounting.treasury.manage')) {
            throw new DomainException('اعتماد أجر المندوب يتطلب صلاحيات التسوية والمصروفات والخزينة.');
        }

        return DB::transaction(function () use ($expense, $custody, $adjustment, $actor): Expense {
            $locked = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            $fee = CourierFinancialAdjustment::query()->lockForUpdate()->findOrFail($adjustment->id);
            if ($fee->kind !== 'fee' || $fee->status !== 'pending' || $fee->expense_category_id !== $locked->expense_category_id
                || $fee->currency_code !== $locked->currency || $fee->syp_denomination !== $locked->syp_denomination?->value
                || bccomp((string) $fee->amount, (string) $locked->amount, 4) !== 0
                || ! DB::table('courier_treasury_accounts')->where('courier_id', $fee->courier_id)->where('treasury_account_id', $custody->id)->exists()) {
                throw new DomainException('مسودة أجر المندوب لا تطابق تعديل الدفعة المعتمد للمراجعة.');
            }
            if ($locked->status === DocumentStatus::Posted) {
                if ($locked->treasury_movement_id === null || $locked->journal_entry_id === null
                    || $locked->treasuryMovement?->treasury_account_id !== $custody->id) {
                    throw new DomainException('مستند أجر المندوب المرحّل يفتقد روابطه المالية.');
                }

                return $locked;
            }
            $category = ExpenseCategory::query()->lockForUpdate()->findOrFail($locked->expense_category_id);
            $account = $category->ledger_account_id === null ? null : Account::query()->lockForUpdate()->find($category->ledger_account_id);
            $source = TreasuryAccount::query()->lockForUpdate()->findOrFail($custody->id);
            if ($locked->status !== DocumentStatus::Draft || $locked->journal_entry_id !== null || $locked->treasury_movement_id !== null
                || ! $category->is_active || $account === null || ! $account->is_active || $account->type !== AccountType::Expense
                || $account->normal_balance !== NormalBalance::Debit || ! $account->allows_posting || $account->is_control_account || $account->children()->exists()
                || ! $source->is_active || $source->type !== TreasuryAccountType::Courier || $source->fund_ownership !== FundOwnership::Platform
                || $source->currency_code !== $locked->currency || bccomp((string) $locked->amount, '0', 4) <= 0) {
                throw new DomainException('أجر المندوب يتطلب مسودة صحيحة وتصنيف مصروف مرتبطاً وحساب عهدة نشطاً بنفس العملة.');
            }
            $movement = $this->treasury->withdraw($source, (string) $locked->amount, $locked->expense_date->toDateString(), $account, $actor,
                Uuid::uuid5(Uuid::NAMESPACE_DNS, 'courier-fee-expense:'.$locked->id)->toString(), $locked->syp_denomination,
                'أجر مندوب '.$locked->expense_number, $locked);
            $locked->update(['status' => DocumentStatus::Posted, 'treasury_movement_id' => $movement->id,
                'journal_entry_id' => $movement->journal_entry_id, 'posted_by' => $actor->id, 'posted_at' => now()]);
            $this->audit->record('expense.posted_courier_fee', $locked, $actor, newValues: ['treasury_movement_id' => $movement->id, 'amount' => $locked->amount], request: request());

            return $locked->refresh();
        }, attempts: 3);
    }

    public function postAccrued(Expense $expense, User $actor, ?ExchangeRate $exchangeRate = null): Expense
    {
        if (! $actor->can('expenses.manage') || ! $actor->can('accounting.open-items.create') || ! $actor->can('accounting.control-accounts.post')) {
            throw new DomainException('يلزم تفويض المصروف وإنشاء الذمم لترحيل المصروف الآجل.');
        }

        return DB::transaction(function () use ($expense, $actor, $exchangeRate): Expense {
            $lockedExpense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            if ($lockedExpense->status === DocumentStatus::Posted) {
                if ($lockedExpense->payment_method !== PaymentMethod::Credit || $lockedExpense->open_item_id === null
                    || $lockedExpense->openItem?->source_type !== $lockedExpense->getMorphClass()
                    || (string) $lockedExpense->openItem?->source_id !== (string) $lockedExpense->id
                    || $lockedExpense->openItem?->recognition_journal_entry_id !== $lockedExpense->journal_entry_id) {
                    throw new DomainException('المصروف الآجل المرحّل لا يملك روابط ذمم سليمة.');
                }

                return $lockedExpense;
            }

            if ($lockedExpense->status !== DocumentStatus::Draft || $lockedExpense->payment_method !== PaymentMethod::Credit
                || $lockedExpense->supplier_id === null || $lockedExpense->journal_entry_id !== null || $lockedExpense->open_item_id !== null) {
                throw new DomainException('لا يمكن ترحيل هذا المستند كمصروف آجل.');
            }

            $category = ExpenseCategory::query()->lockForUpdate()->findOrFail($lockedExpense->expense_category_id);
            $account = $category->ledger_account_id === null ? null : Account::query()->lockForUpdate()->find($category->ledger_account_id);
            if (! $category->is_active || $account === null || ! $account->is_active
                || $account->type !== AccountType::Expense || $account->normal_balance !== NormalBalance::Debit
                || ! $account->allows_posting || $account->is_control_account || $account->children()->exists()) {
                throw new DomainException('اربط تصنيف المصروف الآجل بحساب مصروف صالح قبل الاعتماد.');
            }

            $supplier = Supplier::query()->lockForUpdate()->findOrFail($lockedExpense->supplier_id);
            $item = $this->openItems->recognize(
                OpenItemType::Payable, $supplier, $lockedExpense->currency, (string) $lockedExpense->amount,
                $lockedExpense->expense_date->toDateString(), $account, $actor,
                Uuid::uuid5(Uuid::NAMESPACE_DNS, 'expense-accrual:'.$lockedExpense->id)->toString(),
                $exchangeRate, $lockedExpense->syp_denomination, $lockedExpense,
            );
            $lockedExpense->update([
                'status' => DocumentStatus::Posted,
                'open_item_id' => $item->id,
                'journal_entry_id' => $item->recognition_journal_entry_id,
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            $this->audit->record('expense.posted_accrued', $lockedExpense, $actor, newValues: [
                'supplier_id' => $supplier->id, 'open_item_id' => $item->id, 'journal_entry_id' => $item->recognition_journal_entry_id,
            ], request: request());

            return $lockedExpense->refresh();
        }, attempts: 3);
    }

    public function settleAccrued(Expense $expense, TreasuryAccount $treasuryAccount, string $amount, string $paidOn, User $actor, string $requestKey, ?ExchangeRate $exchangeRate = null): PaymentAllocation
    {
        if (! $actor->can('expenses.manage') || ! $actor->can('accounting.payments.manage')) {
            throw new DomainException('يلزم تفويض المصروف والمدفوعات لتسوية المصروف الآجل.');
        }

        return DB::transaction(function () use ($expense, $treasuryAccount, $amount, $paidOn, $actor, $requestKey, $exchangeRate): PaymentAllocation {
            $lockedExpense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            $openItem = $lockedExpense->open_item_id === null ? null : OpenItem::query()->lockForUpdate()->find($lockedExpense->open_item_id);
            $treasury = TreasuryAccount::query()->lockForUpdate()->findOrFail($treasuryAccount->id);
            if ($lockedExpense->status !== DocumentStatus::Posted || $lockedExpense->payment_method !== PaymentMethod::Credit
                || $openItem === null || $openItem->type !== OpenItemType::Payable
                || $openItem->source_type !== $lockedExpense->getMorphClass() || (string) $openItem->source_id !== (string) $lockedExpense->id
                || $treasury->currency_code !== $lockedExpense->currency || $treasury->fund_ownership !== FundOwnership::Platform) {
                throw new DomainException('تتطلب التسوية مصروفاً آجلاً مرحّلاً وخزينة شركة بنفس عملة الذمة.');
            }

            $normalized = $lockedExpense->currency === 'SYP'
                ? $this->conversion->normalizeSyp($this->conversion->amount($amount), $lockedExpense->syp_denomination)
                : $this->conversion->amount($amount);
            $supplier = Supplier::query()->findOrFail($lockedExpense->supplier_id);
            $payment = $this->allocations->recordPayment(
                SettlementDirection::Disbursement, $supplier, $treasury, $amount, $paidOn, $actor,
                $requestKey, $exchangeRate, $lockedExpense->syp_denomination,
                'تسوية مصروف آجل '.$lockedExpense->expense_number,
            );

            return $this->allocations->allocate(
                $payment, $openItem, $normalized, $normalized, $paidOn, $actor,
                Uuid::uuid5(Uuid::NAMESPACE_DNS, 'expense-settlement-allocation:'.$requestKey)->toString(),
            );
        }, attempts: 3);
    }
}

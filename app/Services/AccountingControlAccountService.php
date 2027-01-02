<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingControlAccount;
use App\Models\JournalEntryLine;
use App\Models\TreasuryAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class AccountingControlAccountService
{
    public function __construct(private AuditService $audit) {}

    public function configure(ControlAccountPurpose $purpose, Account $account, User $actor): AccountingControlAccount
    {
        if (! $actor->can('accounting.treasury.configure')) {
            throw new DomainException('The user is not authorized to configure treasury accounting.');
        }

        return DB::transaction(function () use ($purpose, $account, $actor): AccountingControlAccount {
            $lockedAccount = Account::query()->with('children')->lockForUpdate()->findOrFail($account->id);
            $this->validateAccount($purpose, $lockedAccount);
            if (TreasuryAccount::query()->where('ledger_account_id', $lockedAccount->id)->exists()) {
                throw new DomainException('الحساب مرتبط بخزينة مستقلة؛ لا يمكن استخدامه لغرض رقابي آخر.');
            }

            if (AccountingAccountMapping::query()->where('account_id', $lockedAccount->id)->exists()) {
                throw new DomainException('This account is already assigned to a non-control accounting purpose.');
            }

            $existing = AccountingControlAccount::query()
                ->where('purpose', $purpose->value)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->account_id === $lockedAccount->id) {
                return $existing->load('account');
            }

            if (AccountingControlAccount::query()->where('account_id', $lockedAccount->id)->where('purpose', '!=', $purpose->value)->exists()) {
                throw new DomainException('This account is already assigned to another control-account purpose.');
            }

            $oldAccount = $existing?->account;
            if ($oldAccount !== null) {
                Account::query()->whereKey($oldAccount->id)->lockForUpdate()->firstOrFail();
                if (JournalEntryLine::query()->where('account_id', $oldAccount->id)->whereHas('entry', fn ($query) => $query->whereIn('status', ['posted', 'reversed']))->exists()) {
                    throw new DomainException('لا يمكن تغيير حساب رقابي سبق الترحيل إليه؛ يلزم نقل محاسبي معتمد ومطابقة الأرصدة أولاً.');
                }
            }

            if ($existing === null) {
                $existing = AccountingControlAccount::query()->create([
                    'purpose' => $purpose,
                    'account_id' => $lockedAccount->id,
                    'configured_by' => $actor->id,
                ]);
            } else {
                $existing->update(['account_id' => $lockedAccount->id, 'configured_by' => $actor->id]);
            }

            $this->audit->record(
                $oldAccount === null ? 'accounting.control_mapping.created' : 'accounting.control_mapping.updated',
                $existing,
                $actor,
                oldValues: $oldAccount === null ? null : ['purpose' => $purpose->value, 'account_id' => $oldAccount->id, 'account_code' => $oldAccount->code],
                newValues: ['purpose' => $purpose->value, 'account_id' => $lockedAccount->id, 'account_code' => $lockedAccount->code],
                request: request(),
            );

            return $existing->refresh()->load('account');
        }, attempts: 3);
    }

    public function account(ControlAccountPurpose $purpose): Account
    {
        $mapping = AccountingControlAccount::query()->with('account')->where('purpose', $purpose->value)
            ->when(DB::transactionLevel() > 0, fn ($query) => $query->lockForUpdate())->first();

        if ($mapping === null) {
            throw new DomainException("The {$purpose->value} control account is not configured.");
        }

        return $mapping->account;
    }

    /** @return list<string> */
    public function validationErrors(ControlAccountPurpose $purpose, Account $account): array
    {
        $errors = [];

        if (! $account->is_active) {
            $errors[] = 'الحساب غير نشط.';
        }

        if ($account->type !== $purpose->accountType()) {
            $errors[] = 'تصنيف الحساب لا يتوافق مع الغرض.';
        }

        if ($account->normal_balance !== $purpose->normalBalance()) {
            $errors[] = 'الرصيد الطبيعي لا يتوافق مع الغرض.';
        }

        if (! $account->is_control_account || $account->allows_posting) {
            $errors[] = 'الغرض يتطلب حساب تحكم محمياً من الترحيل اليدوي.';
        }

        if ($account->children->isNotEmpty()) {
            $errors[] = 'لا يمكن الترحيل مباشرة إلى حساب أب أو تجميعي.';
        }

        return $errors;
    }

    private function validateAccount(ControlAccountPurpose $purpose, Account $account): void
    {
        $errors = $this->validationErrors($purpose, $account);

        if ($errors !== []) {
            throw new DomainException(implode(' ', $errors));
        }
    }
}

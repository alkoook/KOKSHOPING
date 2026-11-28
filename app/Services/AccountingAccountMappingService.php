<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingControlAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class AccountingAccountMappingService
{
    public function __construct(
        private AccountingControlAccountService $controlAccounts,
        private AuditService $audit,
    ) {}

    /** @return list<array<string, mixed>> */
    public function overview(): array
    {
        $controlMappings = AccountingControlAccount::query()->with(['account.children', 'configuredBy'])->get()->keyBy(fn (AccountingControlAccount $mapping): string => $mapping->purpose->value);
        $financialMappings = AccountingAccountMapping::query()->with(['account.children', 'configuredBy'])->get()->keyBy(fn (AccountingAccountMapping $mapping): string => $mapping->purpose->value);
        $controlAccountIds = $controlMappings->pluck('account_id')->filter()->flip();
        $financialAccountIds = $financialMappings->pluck('account_id')->filter()->flip();
        $rows = [];

        foreach (ControlAccountPurpose::cases() as $purpose) {
            $mapping = $controlMappings->get($purpose->value);
            $account = $mapping?->account;
            $errors = $account === null ? [] : $this->controlAccounts->validationErrors($purpose, $account);

            if ($account !== null && isset($financialAccountIds[$account->id])) {
                $errors[] = 'الحساب مستخدم أيضاً في خريطة مالية أخرى.';
            }

            $rows[] = [
                'purpose' => $purpose->value,
                'label' => $purpose->label(),
                'account_type' => $purpose->accountType()->value,
                'normal_balance' => $purpose->normalBalance()->value,
                'required' => $purpose->isRequired(),
                'kind' => 'control',
                'account' => $account,
                'configured_by' => $mapping?->configuredBy,
                'errors' => $errors,
                'status' => $account === null ? 'missing' : ($errors === [] ? 'valid' : 'invalid'),
            ];
        }

        foreach (FinancialAccountPurpose::cases() as $purpose) {
            $mapping = $financialMappings->get($purpose->value);
            $account = $mapping?->account;
            $errors = $account === null ? [] : $this->financialValidationErrors($purpose, $account);

            if ($account !== null && isset($controlAccountIds[$account->id])) {
                $errors[] = 'الحساب مستخدم أيضاً في خريطة تحكم محاسبية.';
            }

            $rows[] = [
                'purpose' => $purpose->value,
                'label' => $purpose->label(),
                'account_type' => $purpose->accountType()->value,
                'normal_balance' => $purpose->normalBalance()->value,
                'required' => $purpose->isRequired(),
                'kind' => 'financial',
                'account' => $account,
                'configured_by' => $mapping?->configuredBy,
                'errors' => $errors,
                'status' => $account === null ? 'missing' : ($errors === [] ? 'valid' : 'invalid'),
            ];
        }

        return $rows;
    }

    public function configure(string $purposeValue, int $accountId, User $actor): Account
    {
        $controlPurpose = ControlAccountPurpose::tryFrom($purposeValue);

        if ($controlPurpose !== null) {
            return $this->controlAccounts->configure($controlPurpose, Account::query()->findOrFail($accountId), $actor)->account;
        }

        $purpose = FinancialAccountPurpose::tryFrom($purposeValue);

        if ($purpose === null) {
            throw new DomainException('غرض ربط الحساب غير معروف.');
        }

        if (! $actor->can('accounting.accounts.manage')) {
            throw new DomainException('ليس لديك صلاحية إدارة ربط الحسابات.');
        }

        return DB::transaction(function () use ($purpose, $accountId, $actor): Account {
            $account = Account::query()->with('children')->lockForUpdate()->findOrFail($accountId);
            $errors = $this->financialValidationErrors($purpose, $account);

            if ($errors !== []) {
                throw new DomainException(implode(' ', $errors));
            }

            if (AccountingControlAccount::query()->where('account_id', $account->id)->exists()) {
                throw new DomainException('هذا الحساب مستخدم في خريطة حساب تحكم أخرى.');
            }

            $mapping = AccountingAccountMapping::query()->where('purpose', $purpose->value)->lockForUpdate()->first();

            if (AccountingAccountMapping::query()->where('account_id', $account->id)->where('purpose', '!=', $purpose->value)->exists()) {
                throw new DomainException('هذا الحساب مستخدم لغرض مالي آخر.');
            }

            if ($mapping?->account_id === $account->id) {
                return $account;
            }

            $oldAccount = $mapping?->account;

            if ($mapping === null) {
                $mapping = AccountingAccountMapping::query()->create([
                    'purpose' => $purpose,
                    'account_id' => $account->id,
                    'configured_by' => $actor->id,
                ]);
            } else {
                $mapping->update(['account_id' => $account->id, 'configured_by' => $actor->id]);
            }

            $this->audit->record(
                $oldAccount === null ? 'accounting.account_mapping.created' : 'accounting.account_mapping.updated',
                $mapping,
                $actor,
                oldValues: $oldAccount === null ? null : ['purpose' => $purpose->value, 'account_id' => $oldAccount->id, 'account_code' => $oldAccount->code],
                newValues: ['purpose' => $purpose->value, 'account_id' => $account->id, 'account_code' => $account->code],
                request: request(),
            );

            return $account;
        }, attempts: 3);
    }

    /** @return list<string> */
    public function financialValidationErrors(FinancialAccountPurpose $purpose, Account $account): array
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

        if (! $account->allows_posting || $account->is_control_account) {
            $errors[] = 'هذا الغرض يتطلب حساب ترحيل مباشر غير رقابي.';
        }

        if ($account->children->isNotEmpty()) {
            $errors[] = 'لا يمكن الترحيل مباشرة إلى حساب أب أو تجميعي.';
        }

        return $errors;
    }
}

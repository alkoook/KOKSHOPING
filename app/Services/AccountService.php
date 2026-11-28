<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class AccountService
{
    public function create(
        string $code,
        string $name,
        AccountType $type,
        NormalBalance $normalBalance,
        User $actor,
        ?Account $parent = null,
        bool $allowsPosting = true,
        bool $isControlAccount = false,
        ?string $description = null,
    ): Account {
        if (! $actor->can('accounting.accounts.manage')) {
            throw new DomainException('The user is not authorized to manage the chart of accounts.');
        }

        $normalizedCode = mb_strtoupper(trim($code));
        $normalizedName = trim($name);

        if ($normalizedCode === '' || mb_strlen($normalizedCode) > 40 || $normalizedName === '') {
            throw new DomainException('Account code and name are required.');
        }

        if ($isControlAccount && $allowsPosting) {
            throw new DomainException('Control accounts cannot allow direct posting.');
        }

        return DB::transaction(function () use ($normalizedCode, $normalizedName, $type, $normalBalance, $parent, $allowsPosting, $isControlAccount, $description): Account {
            $lockedParent = $parent === null
                ? null
                : Account::query()->lockForUpdate()->findOrFail($parent->id);

            if ($lockedParent !== null) {
                if (! $lockedParent->is_active || $lockedParent->type !== $type) {
                    throw new DomainException('A child account requires an active parent of the same classification.');
                }

                if ($lockedParent->journalLines()->exists()) {
                    throw new DomainException('An account with journal activity cannot become a parent account.');
                }

                if ($lockedParent->allows_posting) {
                    $lockedParent->update(['allows_posting' => false]);
                }
            }

            return Account::query()->create([
                'parent_id' => $lockedParent?->id,
                'code' => $normalizedCode,
                'name' => $normalizedName,
                'type' => $type,
                'normal_balance' => $normalBalance,
                'is_active' => true,
                'allows_posting' => $allowsPosting,
                'is_control_account' => $isControlAccount,
                'description' => $description,
            ]);
        }, attempts: 3);
    }
}

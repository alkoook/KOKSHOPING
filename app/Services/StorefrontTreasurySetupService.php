<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\AccountingControlAccount;
use App\Models\Currency;
use App\Models\TreasuryAccount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class StorefrontTreasurySetupService
{
    public function __construct(
        private AccountService $accounts,
        private TreasuryService $treasury,
        private StorefrontSettings $settings,
        private AuditService $audit,
    ) {}

    public function enable(string $currencyCode, TreasuryAccountType $type, User $actor, ?int $existingTreasuryId = null): TreasuryAccount
    {
        if (! $actor->is_active || ! $actor->hasRole('Super Admin') || ! $actor->can('accounting.treasury.configure')) {
            throw new DomainException(__('setup.errors.unauthorized'));
        }

        if ($type === TreasuryAccountType::Courier) {
            throw new DomainException(__('setup.errors.courier_treasury'));
        }

        $currencyCode = strtoupper(trim($currencyCode));

        return DB::transaction(function () use ($currencyCode, $type, $actor, $existingTreasuryId): TreasuryAccount {
            $currency = Currency::query()->lockForUpdate()->find($currencyCode);
            if ($currency === null || ($type === TreasuryAccountType::Wallet && ! in_array($currencyCode, ['USD', 'SYP'], true))) {
                throw new DomainException(__('setup.errors.currency_unavailable'));
            }
            if (! $currency->is_active) {
                $currency->update(['is_active' => true]);
            }

            $candidates = TreasuryAccount::query()
                ->where('type', $type)
                ->where('fund_ownership', FundOwnership::Platform)
                ->where('currency_code', $currencyCode)
                ->lockForUpdate()->get();

            if ($existingTreasuryId !== null) {
                $selected = $candidates->firstWhere('id', $existingTreasuryId);
                if ($selected === null) {
                    throw new DomainException(__('setup.errors.treasury_selection'));
                }
            } elseif ($candidates->count() > 1) {
                throw new DomainException(__('setup.errors.multiple_treasuries'));
            } else {
                $selected = $candidates->first();
            }

            if ($selected !== null) {
                if ($type === TreasuryAccountType::Wallet && $existingTreasuryId === null
                    && (int) $this->settings->getManaged('storefront.sham_cash_treasury_account_id_'.strtolower($currencyCode)) !== $selected->id) {
                    throw new DomainException(__('setup.errors.treasury_selection'));
                }
                $ledger = $selected->ledgerAccount;
                if (! $selected->is_active || $ledger === null || ! $ledger->is_active || $ledger->type !== AccountType::Asset
                    || ! $ledger->is_control_account || $ledger->allows_posting || $ledger->children()->exists()) {
                    throw new DomainException(__('setup.errors.treasury_conflict'));
                }
                $treasury = $selected;
            } else {
                $suffix = match ($type) {
                    TreasuryAccountType::Cashbox => 'CASH',
                    TreasuryAccountType::Wallet => 'SHAM',
                    TreasuryAccountType::Bank => 'BANK',
                    TreasuryAccountType::Courier => throw new DomainException(__('setup.errors.courier_treasury')),
                };
                $code = "KOK-T-{$suffix}-{$currencyCode}";
                $name = __('setup.treasury_names.'.$type->value, ['currency' => $currencyCode]);
                $ledger = Account::query()->where('code', $code)->lockForUpdate()->first();
                if ($ledger !== null && ($ledger->type !== AccountType::Asset || $ledger->normal_balance !== NormalBalance::Debit
                    || ! $ledger->is_active || ! $ledger->is_control_account || $ledger->allows_posting
                    || $ledger->children()->exists() || TreasuryAccount::query()->where('ledger_account_id', $ledger->id)->exists())) {
                    throw new DomainException(__('setup.errors.ledger_conflict', ['code' => $code]));
                }
                $ledger ??= $this->accounts->create($code, $name, AccountType::Asset, NormalBalance::Debit, $actor,
                    allowsPosting: false, isControlAccount: true);
                if (TreasuryAccount::query()->where('name', $name)->exists()) {
                    throw new DomainException(__('setup.errors.name_conflict', ['name' => $name]));
                }
                $treasury = $this->treasury->createAccount($name, $type, FundOwnership::Platform, $currencyCode, $ledger, $actor);
            }

            $updates = [];
            if ($type === TreasuryAccountType::Cashbox) {
                $updates['storefront.payment.cod_enabled'] = '1';
            }
            if ($type === TreasuryAccountType::Wallet) {
                $settingKey = 'storefront.sham_cash_treasury_account_id_'.strtolower($currencyCode);
                $current = $this->settings->getManaged($settingKey);
                if (filled($current) && (int) $current !== $treasury->id) {
                    throw new DomainException(__('setup.errors.sham_cash_conflict'));
                }
                $advance = AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::CustomerAdvances)->first();
                if ($advance === null) {
                    throw new DomainException(__('setup.errors.advance_mapping'));
                }
                $currentAdvance = $this->settings->getManaged('storefront.customer_advances_account_id');
                if (filled($currentAdvance) && (int) $currentAdvance !== $advance->account_id) {
                    throw new DomainException(__('setup.errors.advance_conflict'));
                }
                $updates[$settingKey] = (string) $treasury->id;
                $updates['storefront.customer_advances_account_id'] = (string) $advance->account_id;
                $updates['storefront.payment.sham_cash_enabled'] = '1';
            }
            if ($updates !== []) {
                $this->settings->update($updates, $this->audit, $actor);
            }

            return $treasury;
        }, attempts: 3);
    }
}

<?php

namespace App\Services;

use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class AccountingConfigurationService
{
    public function __construct(private AuditService $audit) {}

    public function setFunctionalCurrency(string $currencyCode, User $actor): AccountingConfiguration
    {
        if (! $actor->can('accounting.configuration.manage')) {
            throw new DomainException('The user is not authorized to configure accounting.');
        }

        return DB::transaction(function () use ($currencyCode, $actor): AccountingConfiguration {
            $currency = $this->activeCurrency($currencyCode);
            $configuration = AccountingConfiguration::query()
                ->where('singleton_key', 1)
                ->lockForUpdate()
                ->first();

            if ($configuration === null) {
                if (JournalEntry::query()->whereNotNull('posted_at')->exists()) {
                    throw new DomainException('A functional currency cannot be configured after accounting postings exist.');
                }

                $configuration = AccountingConfiguration::query()->create([
                    'singleton_key' => 1,
                    'functional_currency_code' => $currency->code,
                ]);
                $this->audit->record(
                    'accounting.functional_currency.changed',
                    $configuration,
                    $actor,
                    newValues: ['functional_currency_code' => $currency->code],
                    request: request(),
                );

                return $configuration;
            }

            if ($configuration->functional_currency_code === $currency->code) {
                return $configuration;
            }

            if ($configuration->activated_at !== null || JournalEntry::query()->whereNotNull('posted_at')->exists()) {
                throw new DomainException('The functional currency cannot change after accounting postings exist.');
            }

            $oldCurrency = $configuration->functional_currency_code;
            $configuration->update(['functional_currency_code' => $currency->code]);
            $this->audit->record(
                'accounting.functional_currency.changed',
                $configuration,
                $actor,
                oldValues: ['functional_currency_code' => $oldCurrency],
                newValues: ['functional_currency_code' => $currency->code],
                request: request(),
            );

            return $configuration->refresh();
        }, attempts: 3);
    }

    public function activate(User $actor): AccountingConfiguration
    {
        if (! $actor->can('accounting.configuration.manage')) {
            throw new DomainException('The user is not authorized to activate accounting.');
        }

        return DB::transaction(function () use ($actor): AccountingConfiguration {
            $configuration = AccountingConfiguration::query()
                ->where('singleton_key', 1)
                ->lockForUpdate()
                ->first();

            if ($configuration === null) {
                throw new DomainException('Choose and save a functional currency before activating accounting.');
            }

            $this->activeCurrency($configuration->functional_currency_code);

            if ($configuration->activated_at !== null) {
                return $configuration;
            }

            if (JournalEntry::query()->whereNotNull('posted_at')->exists()) {
                throw new DomainException('Accounting cannot be activated with existing postings and no activation record.');
            }

            $configuration->update(['activated_at' => now(), 'activated_by' => $actor->id]);
            $this->audit->record(
                'accounting.configuration.activated',
                $configuration,
                $actor,
                newValues: ['functional_currency_code' => $configuration->functional_currency_code, 'activated_explicitly' => true],
                request: request(),
            );

            return $configuration->refresh();
        }, attempts: 3);
    }

    public function activateForPosting(User $actor): AccountingConfiguration
    {
        $configuration = AccountingConfiguration::query()
            ->where('singleton_key', 1)
            ->lockForUpdate()
            ->first();

        if ($configuration === null || $configuration->activated_at === null) {
            throw new DomainException('Accounting must be explicitly configured and activated before posting.');
        }

        $this->activeCurrency($configuration->functional_currency_code);

        return $configuration;
    }

    private function activeCurrency(string $currencyCode): Currency
    {
        $normalizedCode = strtoupper(trim($currencyCode));
        $currency = Currency::query()->whereKey($normalizedCode)->where('is_active', true)->first();

        if ($currency === null) {
            throw new DomainException('The functional currency must be an active configured currency.');
        }

        return $currency;
    }
}

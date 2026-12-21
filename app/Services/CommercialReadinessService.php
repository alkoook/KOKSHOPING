<?php

namespace App\Services;

use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\TreasuryAccountType;
use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\FinancialPeriod;
use App\Models\ShippingMethod;
use App\Models\TreasuryAccount;
use App\Models\Warehouse;

class CommercialReadinessService
{
    public function __construct(
        private AccountingAccountMappingService $mappings,
        private FinancialReadinessService $financial,
        private StorefrontSettings $settings,
        private StorefrontPaymentAvailability $payments,
    ) {}

    /** @return array{technical:list<array<string,mixed>>,financial:list<array<string,mixed>>,commercial:list<array<string,mixed>>} */
    public function incomplete(): array
    {
        $items = ['technical' => [], 'financial' => [], 'commercial' => []];
        $add = static function (array &$group, string $key, string $route, bool $checkout = false, ?string $method = null): void {
            $group[] = [
                'key' => $key,
                'title' => __('setup.readiness.'.$key.'.title'),
                'why' => __('setup.readiness.'.$key.'.why'),
                'blocked' => __('setup.readiness.'.$key.'.blocked'),
                'url' => route($route),
                'checkout' => $checkout,
                'method' => $method,
            ];
        };

        if (blank(config('app.key'))) {
            $add($items['technical'], 'app_key', 'admin.setup.index', false);
        }

        foreach ($this->mappings->overview() as $mapping) {
            if ($mapping['status'] === 'valid') {
                continue;
            }

            $items['financial'][] = [
                'key' => 'mapping_'.$mapping['purpose'],
                'title' => $mapping['label'],
                'why' => __('setup.readiness.mapping.why'),
                'blocked' => __('setup.readiness.mapping.blocked'),
                'url' => route('admin.accounting.configuration'),
                'checkout' => false,
                'method' => null,
                'details' => $mapping['status'] === 'missing'
                    ? [__('setup.readiness.mapping.missing')]
                    : $mapping['errors'],
            ];
        }

        $configuration = AccountingConfiguration::query()->where('singleton_key', 1)->first();
        if ($configuration === null || $configuration->activated_at === null) {
            $add($items['financial'], 'functional_currency', 'admin.setup.index');
        }

        if (! FinancialPeriod::query()->where('status', FinancialPeriodStatus::Open)
            ->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today())->exists()) {
            $add($items['financial'], 'period', 'admin.setup.index');
        }

        $currency = $this->settings->get('currency.default', 'USD') ?: 'USD';
        if (! Currency::query()->whereKey($currency)->where('is_active', true)->exists()) {
            $add($items['financial'], 'store_currency', 'admin.settings.index', true);
        } elseif ($configuration?->activated_at !== null && $currency !== $configuration->functional_currency_code) {
            $assessment = $this->financial->assess('storefront_delivery', today()->toDateString(), $currency);
            if (collect($assessment['missing_configuration'])->contains(fn (string $message): bool => str_contains($message, 'سعر محاسبي'))) {
                $add($items['financial'], 'exchange_rate', 'admin.accounting.exchange-rates');
            }
        }

        if (! Warehouse::query()->where('is_active', true)->exists()) {
            $add($items['commercial'], 'warehouse', 'admin.catalog.master-data');
        }

        if (! ShippingMethod::query()->where('is_active', true)
            ->whereHas('areas', fn ($query) => $query->where('is_active', true)->when(filled($currency), fn ($query) => $query->where('currency_code', $currency)))
            ->exists()) {
            $add($items['commercial'], 'shipping', 'admin.shipping.index', true);
        }

        $codEnabled = $this->settings->getManaged('storefront.payment.cod_enabled', '1') === '1';
        $shamEnabled = $this->settings->getManaged('storefront.payment.sham_cash_enabled', '1') === '1';
        if (! $codEnabled && ! $shamEnabled) {
            $add($items['commercial'], 'payment_method', 'admin.settings.index', true);
        }

        if ($codEnabled && filled($currency) && ! TreasuryAccount::query()->where('type', TreasuryAccountType::Cashbox)
            ->where('fund_ownership', FundOwnership::Platform)->where('currency_code', $currency)->where('is_active', true)->exists()) {
            $add($items['financial'], 'cashbox', 'admin.setup.index', false, PaymentMethod::CashOnDelivery->value);
        }

        if ($shamEnabled) {
            if (blank($this->settings->get('storefront.sham_cash_destination'))) {
                $add($items['commercial'], 'sham_destination', 'admin.settings.index', true, PaymentMethod::ShamCash->value);
            }
            $key = 'storefront.sham_cash_treasury_account_id_'.strtolower((string) $currency);
            $treasuryId = $this->settings->getManaged($key);
            if (filled($currency) && (! is_numeric($treasuryId) || ! TreasuryAccount::query()->whereKey((int) $treasuryId)
                ->where('type', TreasuryAccountType::Wallet)->where('fund_ownership', FundOwnership::Platform)
                ->where('currency_code', $currency)->where('is_active', true)->exists())) {
                $add($items['financial'], 'sham_treasury', 'admin.setup.index', false, PaymentMethod::ShamCash->value);
            }
            if (blank($this->settings->getManaged('storefront.customer_advances_account_id'))) {
                $add($items['financial'], 'advances', 'admin.setup.index', false, PaymentMethod::ShamCash->value);
            }
        }

        return $items;
    }

    /** @return list<string> */
    public function checkoutBlockers(PaymentMethod $method, ?string $transactionCurrency = null): array
    {
        $currency = $transactionCurrency ?? ($this->settings->get('currency.default', 'USD') ?: 'USD');
        $missing = [];

        if (! Currency::query()->whereKey($currency)->where('is_active', true)->exists()) {
            $missing[] = __('setup.readiness.store_currency.title');
        }

        if (! ShippingMethod::query()->where('is_active', true)
            ->whereHas('areas', fn ($query) => $query->where('is_active', true)->where('currency_code', $currency))->exists()) {
            $missing[] = __('setup.readiness.shipping.title');
        }

        if (! $this->payments->available($method, $currency)) {
            $missing[] = $method === PaymentMethod::ShamCash
                ? __('setup.readiness.sham_destination.title')
                : __('setup.readiness.payment_method.title');
        }

        return $missing;
    }
}

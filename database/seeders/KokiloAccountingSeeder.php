<?php

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\FinancialPeriod;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingControlAccountService;
use App\Services\AuditService;
use App\Services\StorefrontSettings;
use App\Services\TreasuryService;
use DomainException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * KOKILO local accounting setup. Adds configuration only, never balances,
 * exchange rates, inventory valuations, permissions or journal entries.
 * Run independently, not automatically in DatabaseSeeder.
 */
class KokiloAccountingSeeder extends Seeder
{
    private array $warnings = [];

    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('هذا السيدر مخصص لبيئة التطوير المحلية فقط.');
        }

        $actor = User::query()->where('email', config('kokshoping.admin.email'))->first();
        if ($actor === null) {
            throw new RuntimeException('لم يُعثر على المدير المحدد في إعدادات التطبيق.');
        }

        $this->initialize($actor, getenv('KOKILO_ACTIVATE_USD') === '1');
    }

    public function initialize(User $actor, bool $activateUsd = false): void
    {
        $this->warnings = [];

        foreach (['accounting.configuration.manage', 'accounting.accounts.manage', 'accounting.treasury.configure'] as $permission) {
            if (! $actor->can($permission)) {
                throw new RuntimeException('المدير لا يملك الصلاحية: '.$permission.' — لم تُغيّر الصلاحيات.');
            }
        }

        foreach (['USD', 'SYP'] as $currency) {
            if (! Currency::query()->whereKey($currency)->where('is_active', true)->exists()) {
                throw new RuntimeException('العملة غير موجودة أو غير نشطة: '.$currency.' — فعّلها من إعدادات المحاسبة أولاً.');
            }
        }

        DB::transaction(function () use ($actor, $activateUsd): void {
            $roots = [
                'asset' => $this->account('1000', 'الأصول', AccountType::Asset, NormalBalance::Debit, false, false),
                'liability' => $this->account('2000', 'الخصوم', AccountType::Liability, NormalBalance::Credit, false, false),
                'equity' => $this->account('3000', 'حقوق الملكية', AccountType::Equity, NormalBalance::Credit, false, false),
                'revenue' => $this->account('4000', 'الإيرادات', AccountType::Revenue, NormalBalance::Credit, false, false),
                'expense' => $this->account('5000', 'المصروفات والتكاليف', AccountType::Expense, NormalBalance::Debit, false, false),
            ];
            $cashRoot = $this->account('1100', 'النقد والخزائن وعهد التحصيل', AccountType::Asset, NormalBalance::Debit, false, false, $roots['asset']);
            $this->account('3100', 'رأس المال', AccountType::Equity, NormalBalance::Credit, false, true, $roots['equity']);
            $this->account('3200', 'الأرباح المحتجزة', AccountType::Equity, NormalBalance::Credit, false, true, $roots['equity']);

            $this->periods();
            $this->configureMappings($actor, $roots);
            $this->configureTreasuries($actor, $cashRoot);
            $this->configureCurrency($actor, $activateUsd);
        });

        foreach (array_unique($this->warnings) as $warning) {
            $this->command?->warn($warning);
        }
        $this->command?->info('انتهت تهيئة الحسابات والخزائن المحلية. لم تُنشأ أرصدة أو قيود أو أسعار صرف.');
        $this->command?->info('راجع التنبيهات وصفحة جاهزية المحاسبة قبل تنفيذ معاملات فعلية.');
    }

    private function account(string $code, string $name, AccountType $type, NormalBalance $normal, bool $control, bool $posting, ?Account $parent = null): Account
    {
        $existing = Account::query()->where('code', $code)->first();
        if ($existing !== null) {
            if ($existing->type !== $type || $existing->normal_balance !== $normal
                || (bool) $existing->is_control_account !== $control
                || (bool) $existing->allows_posting !== $posting || ! $existing->is_active
                || (($control || $posting) && $existing->children()->exists())) {
                throw new DomainException('الحساب '.$code.' موجود بمواصفات غير متوافقة. لم يتم تعديله.');
            }
            // Existing account codes may belong to a different business chart.
            // Never silently repurpose an existing account solely because its code matches.
            if ($existing->name !== $name) {
                throw new DomainException('الرمز '.$code.' مستخدم لحساب باسم مختلف: '.$existing->name.' — راجع دليل الحسابات.');
            }

            return $existing;
        }

        $account = new Account;
        $account->forceFill([
            'parent_id' => $parent?->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normal,
            'is_active' => true,
            'allows_posting' => $posting,
            'is_control_account' => $control,
        ]);
        $account->save();

        return $account;
    }

    private function periods(): void
    {
        $year = (int) now()->format('Y');
        foreach ([$year, $year + 1] as $y) {
            $start = "$y-01-01";
            $end = "$y-12-31";
            $overlap = FinancialPeriod::query()->whereDate('starts_on', '<=', $end)
                ->whereDate('ends_on', '>=', $start)->get();
            if ($overlap->isNotEmpty()) {
                $this->warnings[] = "توجد فترات ضمن سنة {$y}؛ تم الحفاظ عليها دون فتح أو إغلاق أو إنشاء فترة متداخلة.";

                continue;
            }
            FinancialPeriod::query()->create([
                'name' => 'السنة المالية '.$y,
                'starts_on' => $start,
                'ends_on' => $end,
                'status' => FinancialPeriodStatus::Open,
            ]);
        }
    }

    private function configureMappings(User $actor, array $roots): void
    {
        $mappings = app(AccountingAccountMappingService::class);
        $controls = app(AccountingControlAccountService::class);

        // The exact cases in these two maps are confirmed in the supplied code.
        // Additional cases are reported rather than silently guessed.
        // [code, Arabic name, account type, normal balance]
        $controlDefinitions = [
            'Receivables' => ['1200', 'ذمم العملاء', 'asset', 'debit'],
            'SupplierAdvances' => ['1300', 'دفعات مقدمة للموردين', 'asset', 'debit'],
            'InventoryAsset' => ['1400', 'المخزون المملوك', 'asset', 'debit'],
            'RecoverablePurchaseTax' => ['1500', 'ضرائب شراء قابلة للاسترداد', 'asset', 'debit'],
            'Payables' => ['2100', 'ذمم الموردين', 'liability', 'credit'],
            'CustomerAdvances' => ['2200', 'دفعات مقدمة من العملاء', 'liability', 'credit'],
            'GoodsReceivedNotInvoiced' => ['2300', 'بضاعة مستلمة غير مفوترة', 'liability', 'credit'],
            'CustomerRefundsPayable' => ['2400', 'مبالغ مستحقة الرد للعملاء', 'liability', 'credit'],
            'SalesTaxPayable' => ['2500', 'ضرائب مبيعات مستحقة', 'liability', 'credit'],
            'ThirdPartyFunds' => ['2600', 'أموال الغير المستحقة', 'liability', 'credit'],
            'RealizedFxGain' => ['4900', 'أرباح فروقات العملة المحققة', 'revenue', 'credit'],
            'RealizedFxLoss' => ['5900', 'خسائر فروقات العملة المحققة', 'expense', 'debit'],
        ];
        $financialDefinitions = [
            'ProductSalesRevenue' => ['4100', 'إيرادات المبيعات', 'revenue', 'credit'],
            'ShippingRevenue' => ['4200', 'إيرادات الشحن', 'revenue', 'credit'],
            'SalesReturnsAndAllowances' => ['4300', 'مردودات ومسموحات المبيعات', 'revenue', 'debit'],
            'CostOfGoodsSold' => ['5100', 'تكلفة البضاعة المباعة', 'expense', 'debit'],
            'OperatingExpenses' => ['5200', 'المصروفات التشغيلية', 'expense', 'debit'],
        ];

        $overview = collect($mappings->overview())->keyBy('purpose');
        foreach ([ControlAccountPurpose::cases(), FinancialAccountPurpose::cases()] as $cases) {
            foreach ($cases as $purpose) {
                $entry = $overview->get($purpose->value);
                if ($entry !== null && ($entry['account'] ?? null) !== null) {
                    if (($entry['status'] ?? null) !== 'valid') {
                        $this->warnings[] = 'ربط موجود يحتاج مراجعة: '.$purpose->value;
                    }

                    continue;
                }
                $isControl = $purpose instanceof ControlAccountPurpose;
                $table = $isControl ? 'accounting_control_accounts' : 'accounting_account_mappings';
                if (DB::table($table)->where('purpose', $purpose->value)->exists()) {
                    $this->warnings[] = 'ربط سابق لا يظهر بحساب صالح: '.$purpose->value.' — لم يُستبدل.';

                    continue;
                }
                $definition = ($isControl ? $controlDefinitions : $financialDefinitions)[$purpose->name] ?? null;
                if ($definition === null) {
                    $this->warnings[] = 'غرض محاسبي غير مهيأ: '.$purpose->name.' ('.$purpose->value.') — '.$purpose->label();

                    continue;
                }
                try {
                    DB::transaction(function () use ($definition, $isControl, $purpose, $roots, $controls, $mappings, $actor): void {
                        [$code, $name, $type, $normal] = $definition;
                        $account = $this->account($code, $name, AccountType::from($type), NormalBalance::from($normal), $isControl, ! $isControl, $roots[$type]);
                        if (TreasuryAccount::query()->where('ledger_account_id', $account->id)->exists()
                            || DB::table('accounting_control_accounts')->where('account_id', $account->id)->exists()
                            || DB::table('accounting_account_mappings')->where('account_id', $account->id)->exists()) {
                            throw new DomainException('الحساب مرتبط مسبقاً بغرض آخر.');
                        }
                        if ($isControl) {
                            $controls->configure($purpose, $account, $actor);
                        } else {
                            $mappings->configure($purpose->value, $account->id, $actor);
                        }
                    });
                } catch (DomainException $e) {
                    $this->warnings[] = 'تعذر ربط '.$purpose->value.': '.$e->getMessage();
                }
            }
        }
    }

    private function configureTreasuries(User $actor, Account $parent): void
    {
        $settings = app(StorefrontSettings::class);
        $treasury = app(TreasuryService::class);
        $changes = [];

        foreach (['USD' => ['دولار', '1110', '1130', '1150'], 'SYP' => ['ليرة', '1120', '1140', '1160']] as $currency => [$label, $walletCode, $cashCode, $courierCode]) {
            $settingKey = 'storefront.sham_cash_treasury_account_id_'.strtolower($currency);
            $configuredId = $settings->getManaged($settingKey);
            if (filled($configuredId)) {
                $wallet = TreasuryAccount::query()->find($configuredId);
                if (! $this->validTreasury($wallet, $currency, [TreasuryAccountType::Wallet, TreasuryAccountType::Cashbox])) {
                    $this->warnings[] = 'ربط شام كاش '.$currency.' موجود لكنه يحتاج مراجعة؛ لم يُستبدل.';
                }
            } else {
                $wallet = $this->ensureTreasury($treasury, $actor, $parent, $walletCode, 'صندوق شام كاش - '.$label, 'شام كاش - '.$label, TreasuryAccountType::Wallet, $currency, true);
                if ($wallet !== null) {
                    $changes[$settingKey] = (string) $wallet->id;
                }
            }

            $this->ensureTreasury($treasury, $actor, $parent, $cashCode, 'صندوق النقد - '.$label, 'صندوق النقد - '.$label, TreasuryAccountType::Cashbox, $currency);

            // Reuse the user's existing active SYP courier (or any equivalent valid custody account).
            $existingCouriers = TreasuryAccount::query()->where('type', TreasuryAccountType::Courier)
                ->where('fund_ownership', FundOwnership::Platform)->where('currency_code', $currency)
                ->where('is_active', true)->get();
            if (! $existingCouriers->contains(fn (TreasuryAccount $a): bool => $this->validTreasury($a, $currency, [TreasuryAccountType::Courier]))) {
                $this->ensureTreasury($treasury, $actor, $parent, $courierCode, 'عهدة مندوبي التوصيل - '.$label, 'عهدة مندوبي التوصيل - '.$label, TreasuryAccountType::Courier, $currency);
            }
        }

        try {
            $advance = app(AccountingControlAccountService::class)->account(ControlAccountPurpose::CustomerAdvances);
            $existingAdvance = $settings->getManaged('storefront.customer_advances_account_id');
            if (blank($existingAdvance)) {
                $changes['storefront.customer_advances_account_id'] = (string) $advance->id;
            } elseif ((string) $existingAdvance !== (string) $advance->id) {
                $this->warnings[] = 'ربط مقدمات العملاء في المتجر يختلف عن الربط المحاسبي؛ لم يُستبدل.';
            }
        } catch (DomainException $e) {
            $this->warnings[] = 'تعذر ربط مقدمات العملاء بالمتجر: '.$e->getMessage();
        }

        if ($changes !== []) {
            $settings->update($changes, app(AuditService::class), $actor);
        }
    }

    private function ensureTreasury(TreasuryService $service, User $actor, Account $parent, string $code, string $ledgerName, string $name, TreasuryAccountType $type, string $currency, bool $acceptLegacyCashbox = false): ?TreasuryAccount
    {
        try {
            return DB::transaction(function () use ($service, $actor, $parent, $code, $ledgerName, $name, $type, $currency, $acceptLegacyCashbox): TreasuryAccount {
                $ledger = $this->account($code, $ledgerName, AccountType::Asset, NormalBalance::Debit, true, false, $parent);
                $existing = TreasuryAccount::query()->where('ledger_account_id', $ledger->id)->first();
                if ($existing !== null) {
                    $allowedTypes = $acceptLegacyCashbox ? [$type, TreasuryAccountType::Cashbox] : [$type];
                    if (! $this->validTreasury($existing, $currency, $allowedTypes)) {
                        throw new DomainException('الحساب الرقابي مرتبط بخزينة غير متوافقة: '.$existing->name);
                    }

                    return $existing;
                }
                if (DB::table('accounting_control_accounts')->where('account_id', $ledger->id)->exists()
                    || DB::table('accounting_account_mappings')->where('account_id', $ledger->id)->exists()) {
                    throw new DomainException('الحساب الرقابي مرتبط بغرض محاسبي آخر.');
                }

                return $service->createAccount($name, $type, FundOwnership::Platform, $currency, $ledger, $actor);
            });
        } catch (DomainException $e) {
            $this->warnings[] = 'تعذر تجهيز '.$name.': '.$e->getMessage();

            return null;
        }
    }

    private function validTreasury(?TreasuryAccount $treasury, string $currency, array $types): bool
    {
        if ($treasury === null || ! $treasury->is_active || $treasury->currency_code !== $currency
            || $treasury->fund_ownership !== FundOwnership::Platform || ! in_array($treasury->type, $types, true)) {
            return false;
        }
        $ledger = Account::query()->find($treasury->ledger_account_id);

        return $ledger !== null && $ledger->type === AccountType::Asset && $ledger->is_active
            && $ledger->is_control_account && ! $ledger->children()->exists();
    }

    private function configureCurrency(User $actor, bool $activateUsd): void
    {
        $existing = AccountingConfiguration::query()->where('singleton_key', 1)->first();
        if ($existing?->activated_at !== null) {
            $this->command?->info('المحاسبة مفعلة سابقاً؛ تم الحفاظ على العملة الوظيفية '.$existing->functional_currency_code.'.');

            return;
        }

        // USD activation requires explicit opt-in; storefront currency alone is not consent.
        if (! $activateUsd) {
            $this->warnings[] = 'لم يتم تفعيل المحاسبة تلقائياً؛ اعتمد العملة الوظيفية وفعّلها من الإعدادات بعد المراجعة.';

            return;
        }
        if ($existing !== null && $existing->functional_currency_code !== 'USD') {
            $this->warnings[] = 'توجد عملة وظيفية مختلفة؛ لم يتم تغييرها أو تفعيل USD.';

            return;
        }
        if (DB::table('journal_entries')->whereNotNull('posted_at')->exists()) {
            $this->warnings[] = 'توجد قيود تاريخية؛ لا يجوز تفعيل المحاسبة تلقائياً قبل مراجعتها.';

            return;
        }
        if ($this->warnings !== []) {
            // Existing periods are normal on reruns, but any unresolved mappings must be reviewed.
            $blocking = array_filter($this->warnings, fn (string $w): bool => ! str_starts_with($w, 'توجد فترات ضمن سنة'));
            if ($blocking !== []) {
                $this->warnings[] = 'لم يُفعّل USD بسبب التنبيهات أعلاه؛ راجع الإعدادات أولاً.';

                return;
            }
        }
        $configuration = app(AccountingConfigurationService::class);
        if ($existing === null) {
            $configuration->setFunctionalCurrency('USD', $actor);
        }
        $configuration->activate($actor);
    }
}

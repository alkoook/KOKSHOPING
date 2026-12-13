<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class StandardChartSetupService
{
    public function __construct(
        private AccountService $accounts,
        private AccountingAccountMappingService $mappings,
    ) {}

    /** @return array{created:int, existing:int, skipped:int} */
    public function provision(User $actor, ?ControlAccountPurpose $onlyControlPurpose = null): array
    {
        if (! $actor->can('accounting.accounts.manage') || ! $actor->can('accounting.treasury.configure')) {
            throw new DomainException('لا تملك صلاحية تجهيز الحسابات والربط المحاسبي.');
        }

        return DB::transaction(function () use ($actor, $onlyControlPurpose): array {
            $overview = collect($this->mappings->overview())->keyBy('purpose');
            $created = 0;
            $existing = 0;
            $skipped = 0;

            foreach ($onlyControlPurpose === null ? [...ControlAccountPurpose::cases(), ...FinancialAccountPurpose::cases()] : [$onlyControlPurpose] as $purpose) {
                $row = $overview->get($purpose->value);
                if ($row['status'] === 'valid') {
                    $existing++;

                    continue;
                }
                if ($row['status'] === 'invalid' || $row['account'] !== null) {
                    $skipped++;

                    continue;
                }

                $isControl = $purpose instanceof ControlAccountPurpose;
                $mappingTable = $isControl ? 'accounting_control_accounts' : 'accounting_account_mappings';
                if (DB::table($mappingTable)->where('purpose', $purpose->value)->exists()) {
                    throw new DomainException('يوجد ربط سابق غير مكتمل يحتاج مراجعة: '.$purpose->label());
                }
                $code = 'KOK-'.($isControl ? 'C' : 'F').'-'.mb_strtoupper(substr(hash('sha256', $purpose->value), 0, 8));
                $account = Account::query()->where('code', $code)->first();
                if ($account !== null && ($account->name !== $purpose->label() || $account->journalLines()->exists())) {
                    throw new DomainException('رمز حساب قياسي مستخدم أو له قيود سابقة: '.$code);
                }
                $account ??= $this->accounts->create($code, $purpose->label(), $purpose->accountType(), $purpose->normalBalance(),
                    $actor, allowsPosting: ! $isControl, isControlAccount: $isControl);
                $this->mappings->configure($purpose->value, $account->id, $actor);
                $created++;
            }

            if ($onlyControlPurpose !== null) {
                return compact('created', 'existing', 'skipped');
            }

            $capital = Account::query()->where('name', 'رأس المال')->where('type', AccountType::Equity)
                ->where('normal_balance', NormalBalance::Credit)->where('is_active', true)
                ->where('allows_posting', true)->where('is_control_account', false)->first();
            if ($capital !== null) {
                $existing++;
            } else {
                $capital = Account::query()->where('code', 'KOK-E-CAPITAL')->first();
                if ($capital !== null) {
                    throw new DomainException('حساب رأس المال القياسي موجود بإعداد غير صالح؛ راجعه يدوياً.');
                }
                $this->accounts->create('KOK-E-CAPITAL', 'رأس المال', AccountType::Equity, NormalBalance::Credit, $actor);
                $created++;
            }

            return compact('created', 'existing', 'skipped');
        }, attempts: 3);
    }
}

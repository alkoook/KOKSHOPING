<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\OpenItemType;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\DeliveryCompany;
use App\Models\ExchangeRate;
use App\Models\FinancialPeriod;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\PurchaseReturn;
use App\Models\SalesReturn;
use App\Models\SettlementPayment;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class MonetaryRevaluationService
{
    public function __construct(
        private AccountingPostingService $posting,
        private AccountingControlAccountService $controls,
        private ExchangeRateService $rates,
        private CurrencyConversionService $conversion,
        private AuditService $audit,
    ) {}

    public function revalue(FinancialPeriod $period, User $actor): ?JournalEntry
    {
        if (! $actor->can('accounting.periods.manage') || ! $actor->can('accounting.periods.override')) {
            throw new DomainException('إعادة تقييم الفترة تتطلب صلاحية إدارة الفترات وتجاوز الإغلاق المبدئي.');
        }

        return DB::transaction(function () use ($period, $actor): ?JournalEntry {
            $period = FinancialPeriod::query()->lockForUpdate()->findOrFail($period->id);
            if ($period->status !== FinancialPeriodStatus::SoftClosed) {
                throw new DomainException('أغلق الفترة مبدئياً قبل إعادة تقييم أرصدتها النقدية.');
            }
            $functional = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
            if ($functional === null) {
                throw new DomainException('العملة الوظيفية غير مهيأة.');
            }
            $date = $period->ends_on->toDateString();
            $this->assertHistoricalCutoff($functional, $date);
            $this->assertNoUnsupportedForeignBalances($functional);
            $lastPostingId = JournalEntry::query()->where('financial_period_id', $period->id)->max('id');
            $rateVersion = (int) (ExchangeRate::query()->where('rate_type', ExchangeRateType::Accounting->value)->whereDate('effective_on', '<=', $date)->max('id') ?? 0);
            if ($period->revalued_at !== null && (int) $period->revaluation_rate_version_id === $rateVersion
                && ($lastPostingId === null || (int) $lastPostingId === (int) $period->revaluation_journal_entry_id)) {
                return $period->revaluation_journal_entry_id === null ? null : JournalEntry::query()->findOrFail($period->revaluation_journal_entry_id);
            }

            $gainAccount = AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::UnrealizedFxGain)->first()?->account_id;
            $lossAccount = AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::UnrealizedFxLoss)->first()?->account_id;
            $lines = [];
            $treasuryUpdates = [];
            $itemUpdates = [];
            foreach (TreasuryAccount::query()->where('currency_code', '!=', $functional)->where('fund_ownership', FundOwnership::Platform)->where('balance', '!=', 0)->orderBy('id')->lockForUpdate()->get() as $treasury) {
                $rate = $this->rates->effectiveRate($treasury->currency_code, $functional, ExchangeRateType::Accounting, $date);
                $newValue = $this->conversion->convert((string) $treasury->balance, (string) $rate->rate);
                $delta = bcsub($newValue, (string) $treasury->functional_balance, 4);
                $this->appendAdjustment($lines, $treasury->ledger_account_id, $delta, false, $gainAccount, $lossAccount);
                $treasuryUpdates[] = [$treasury, $newValue];
            }
            foreach (OpenItem::query()->where('currency_code', '!=', $functional)->whereIn('type', [OpenItemType::Receivable, OpenItemType::Payable])
                ->where('outstanding_amount', '>', 0)->whereDate('recognized_on', '<=', $date)->orderBy('id')->lockForUpdate()->get() as $item) {
                if ($item->recognition_journal_entry_id === null || ! in_array($item->status, ['open', 'partially_settled'], true)) {
                    throw new DomainException('ذمة أجنبية بلا اعتراف محاسبي صالح؛ طابقها قبل إعادة التقييم.');
                }
                $rate = $this->rates->effectiveRate($item->currency_code, $functional, ExchangeRateType::Accounting, $date);
                $newValue = $this->conversion->convert((string) $item->outstanding_amount, (string) $rate->rate);
                $delta = bcsub($newValue, (string) $item->outstanding_functional_amount, 4);
                $purpose = match (true) {
                    $item->type === OpenItemType::Payable => ControlAccountPurpose::Payables,
                    $item->party_type === (new DeliveryCompany)->getMorphClass() => ControlAccountPurpose::DeliveryCompanyReceivables,
                    default => ControlAccountPurpose::Receivables,
                };
                $control = $this->controls->account($purpose);
                $this->appendAdjustment($lines, $control->id, $delta, $item->type === OpenItemType::Payable, $gainAccount, $lossAccount);
                $itemUpdates[] = [$item, $newValue];
            }

            $entry = null;
            if ($lines !== []) {
                $postingType = 'period.fx_revaluation.'.($lastPostingId ?? 0).'.'.$rateVersion;
                $key = Uuid::uuid5(Uuid::NAMESPACE_DNS, "period-revaluation:{$period->id}:{$lastPostingId}:{$rateVersion}")->toString();
                $entry = $this->posting->post($period, $postingType, $date, 'إعادة تقييم الأرصدة النقدية في نهاية الفترة', $lines, $actor, $key, allowControlAccountPosting: true);
            }
            foreach ($treasuryUpdates as [$treasury, $newValue]) {
                $treasury->update(['functional_balance' => $newValue]);
            }
            foreach ($itemUpdates as [$item, $newValue]) {
                $item->update(['outstanding_functional_amount' => $newValue]);
            }
            $period->update(['revalued_at' => now(), 'revalued_by' => $actor->id, 'revaluation_journal_entry_id' => $entry?->id, 'revaluation_rate_version_id' => $rateVersion]);
            $this->audit->record('financial_period.monetary_revalued', $period, $actor,
                newValues: ['journal_entry_id' => $entry?->id, 'treasury_accounts' => count($treasuryUpdates), 'open_items' => count($itemUpdates)], request: request());

            return $entry;
        }, attempts: 3);
    }

    public function requiresRevaluation(string $functional): bool
    {
        return TreasuryAccount::query()->where('currency_code', '!=', $functional)->where('balance', '!=', 0)->exists()
            || OpenItem::query()->where('currency_code', '!=', $functional)->where('outstanding_amount', '>', 0)->exists()
            || SettlementPayment::query()->where('currency_code', '!=', $functional)->where('unapplied_amount', '>', 0)->exists()
            || SalesReturn::query()->join('sales_invoices', 'sales_invoices.id', '=', 'sales_returns.sales_invoice_id')
                ->where('sales_invoices.currency', '!=', $functional)->whereRaw('sales_returns.refund_liability > sales_returns.refund_total')->exists()
            || PurchaseReturn::query()->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_returns.purchase_invoice_id')
                ->where('purchase_invoices.currency', '!=', $functional)->whereRaw('purchase_returns.reimbursement_due > purchase_returns.reimbursed_total')->exists();
    }

    /** @param list<array<string, mixed>> $lines */
    private function appendAdjustment(array &$lines, int $accountId, string $delta, bool $liability, ?int $gainAccount, ?int $lossAccount): void
    {
        if (bccomp($delta, '0', 4) === 0) {
            return;
        }
        if ($gainAccount === null || $lossAccount === null) {
            throw new DomainException('اربط حسابي ربح وخسارة فروق الصرف غير المحققة قبل إعادة التقييم.');
        }
        $positive = bccomp($delta, '0', 4) > 0;
        $value = $positive ? $delta : bcmul($delta, '-1', 4);
        $debitExposure = $positive !== $liability;
        $lines[] = ['account_id' => $accountId, $debitExposure ? 'debit' : 'credit' => $value];
        $lines[] = ['account_id' => $debitExposure ? $gainAccount : $lossAccount, $debitExposure ? 'credit' : 'debit' => $value];
    }

    private function assertNoUnsupportedForeignBalances(string $functional): void
    {
        if (TreasuryAccount::query()->where('currency_code', '!=', $functional)->where('fund_ownership', FundOwnership::ThirdParty)->where('balance', '!=', 0)->exists()
            || SettlementPayment::query()->where('currency_code', '!=', $functional)->where('unapplied_amount', '>', 0)->exists()
            || SalesReturn::query()->join('sales_invoices', 'sales_invoices.id', '=', 'sales_returns.sales_invoice_id')->where('sales_invoices.currency', '!=', $functional)->whereRaw('sales_returns.refund_liability > sales_returns.refund_total')->exists()
            || PurchaseReturn::query()->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_returns.purchase_invoice_id')->where('purchase_invoices.currency', '!=', $functional)->whereRaw('purchase_returns.reimbursement_due > purchase_returns.reimbursed_total')->exists()) {
            throw new DomainException('توجد أرصدة نقدية أجنبية أخرى لا يغطيها هذا المسار؛ طابق المقدمات وحقوق الرد وأموال الغير قبل إقفال الفترة.');
        }
    }

    private function assertHistoricalCutoff(string $functional, string $date): void
    {
        if (TreasuryMovement::query()->whereDate('occurred_on', '>', $date)
            ->whereHas('treasuryAccount', fn ($query) => $query->where('currency_code', '!=', $functional))->exists()
            || OpenItem::query()->where('currency_code', '!=', $functional)
                ->whereHas('allocations', fn ($query) => $query->whereDate('allocated_on', '>', $date))->exists()
            || DB::table('delivery_company_collections as collection')
                ->join('journal_entries as entry', 'entry.id', '=', 'collection.journal_entry_id')
                ->where('collection.currency_code', '!=', $functional)
                ->whereDate('entry.entry_date', '>', $date)->exists()
            || DB::table('delivery_company_settlement_allocations as allocation')
                ->join('delivery_company_collections as collection', 'collection.id', '=', 'allocation.delivery_company_collection_id')
                ->join('delivery_company_settlements as settlement', 'settlement.id', '=', 'allocation.delivery_company_settlement_id')
                ->join('treasury_movements as movement', 'movement.id', '=', 'settlement.treasury_movement_id')
                ->where('collection.currency_code', '!=', $functional)
                ->whereDate('movement.occurred_on', '>', $date)->exists()
            || SalesReturn::query()->join('sales_invoices', 'sales_invoices.id', '=', 'sales_returns.sales_invoice_id')
                ->where('sales_invoices.currency', '!=', $functional)->whereDate('sales_returns.return_date', '>', $date)->exists()
            || PurchaseReturn::query()->join('purchase_invoices', 'purchase_invoices.id', '=', 'purchase_returns.purchase_invoice_id')
                ->where('purchase_invoices.currency', '!=', $functional)->whereDate('purchase_returns.return_date', '>', $date)->exists()) {
            throw new DomainException('لا يمكن إعادة تقييم فترة تاريخية ببيانات رصيد حالي تغيرت بعد نهايتها؛ يلزم إعادة بناء اللقطة التاريخية أولاً.');
        }
    }
}

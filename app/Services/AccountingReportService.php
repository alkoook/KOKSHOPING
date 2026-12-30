<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\JournalEntryStatus;
use App\Enums\OpenItemType;
use App\Enums\TreasuryMovementType;
use App\Models\Account;
use App\Models\AccountingControlAccount;
use App\Models\JournalEntryLine;
use App\Models\OpenItem;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceDiscount;
use App\Models\SalesReturn;
use App\Models\TreasuryMovement;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountingReportService
{
    public function __construct(private CurrencyConversionService $conversion) {}

    /** @return array<string, array{receipts:string,disbursements:string,net:string}> */
    public function classifiedCashFlow(string $from, string $to): array
    {
        $result = [];
        foreach (['operating', 'investing', 'financing', 'unclassified'] as $category) {
            $result[$category] = ['receipts' => '0.0000', 'disbursements' => '0.0000', 'net' => '0.0000'];
        }
        $operatingControls = AccountingControlAccount::query()->whereIn('purpose', [
            ControlAccountPurpose::Receivables->value, ControlAccountPurpose::Payables->value,
            ControlAccountPurpose::DeliveryCompanyReceivables->value,
            ControlAccountPurpose::CustomerAdvances->value, ControlAccountPurpose::SupplierAdvances->value,
            ControlAccountPurpose::CustomerRefundsPayable->value, ControlAccountPurpose::InventoryAsset->value,
        ])->pluck('account_id')->all();
        $fxControls = AccountingControlAccount::query()->whereIn('purpose', [ControlAccountPurpose::RealizedFxGain->value, ControlAccountPurpose::RealizedFxLoss->value])->pluck('account_id')->all();
        TreasuryMovement::query()->where('status', 'posted')->whereBetween('occurred_on', [$from, $to])
            ->whereIn('type', [TreasuryMovementType::Deposit, TreasuryMovementType::Withdrawal, TreasuryMovementType::PaymentReceipt, TreasuryMovementType::PaymentDisbursement, TreasuryMovementType::Reversal])
            ->whereHas('treasuryAccount', fn ($query) => $query->where('fund_ownership', 'platform'))
            ->with(['treasuryAccount:id,ledger_account_id', 'journalEntry.lines.account:id,type'])
            ->orderBy('id')->chunkById(500, function ($movements) use (&$result, $operatingControls, $fxControls): void {
                foreach ($movements as $movement) {
                    $otherLines = $movement->journalEntry?->lines->reject(fn ($line): bool => $line->account_id === $movement->treasuryAccount->ledger_account_id) ?? collect();
                    $counterparts = $otherLines->reject(fn ($line): bool => in_array($line->account_id, $fxControls, true));
                    $counterpart = $counterparts->count() === 1 ? $counterparts->first() : null;
                    $category = match (true) {
                        in_array($movement->type, [TreasuryMovementType::PaymentReceipt, TreasuryMovementType::PaymentDisbursement], true) => 'operating',
                        $counterpart === null => 'unclassified',
                        in_array($counterpart->account_id, $operatingControls, true) => 'operating',
                        in_array($counterpart->account?->type, [AccountType::Revenue, AccountType::Expense], true) => 'operating',
                        $counterpart->account?->type === AccountType::Equity => 'financing',
                        $counterpart->account?->type === AccountType::Asset => 'investing',
                        default => 'unclassified',
                    };
                    $field = $movement->direction === 'in' ? 'receipts' : 'disbursements';
                    $result[$category][$field] = bcadd($result[$category][$field], (string) $movement->functional_amount, 4);
                }
            });
        foreach ($result as &$row) {
            $row['net'] = bcsub($row['receipts'], $row['disbursements'], 4);
        }
        unset($row);

        return $result;
    }

    /** @return array<string, array{currency:string,receipts:string,disbursements:string,net:string,functional_receipts:string,functional_disbursements:string,functional_net:string}> */
    public function cashMovements(string $from, string $to): array
    {
        $movements = TreasuryMovement::query()
            ->join('treasury_accounts as accounts', 'accounts.id', '=', 'treasury_movements.treasury_account_id')
            ->where('treasury_movements.status', 'posted')
            ->where('accounts.fund_ownership', 'platform')
            ->whereBetween('treasury_movements.occurred_on', [$from, $to])
            ->whereIn('treasury_movements.type', [
                TreasuryMovementType::Deposit->value,
                TreasuryMovementType::Withdrawal->value,
                TreasuryMovementType::PaymentReceipt->value,
                TreasuryMovementType::PaymentDisbursement->value,
                TreasuryMovementType::Reversal->value,
            ])
            ->selectRaw('accounts.currency_code, treasury_movements.direction, SUM(treasury_movements.normalized_amount) original_total, SUM(treasury_movements.functional_amount) functional_total')
            ->groupBy('accounts.currency_code', 'treasury_movements.direction')
            ->orderBy('accounts.currency_code')
            ->get();

        $result = [];
        foreach ($movements as $movement) {
            $currency = $movement->currency_code;
            $result[$currency] ??= [
                'currency' => $currency, 'receipts' => '0.0000', 'disbursements' => '0.0000',
                'net' => '0.0000', 'functional_receipts' => '0.0000',
                'functional_disbursements' => '0.0000', 'functional_net' => '0.0000',
            ];
            $isReceipt = $movement->direction === 'in';
            $result[$currency][$isReceipt ? 'receipts' : 'disbursements'] = bcadd((string) $movement->original_total, '0', 4);
            $result[$currency][$isReceipt ? 'functional_receipts' : 'functional_disbursements'] = bcadd((string) $movement->functional_total, '0', 4);
        }
        foreach ($result as &$row) {
            $row['net'] = bcsub($row['receipts'], $row['disbursements'], 4);
            $row['functional_net'] = bcsub($row['functional_receipts'], $row['functional_disbursements'], 4);
        }
        unset($row);

        return $result;
    }

    /** @return array<string, array{type:string,currency:string,not_due:string,days_1_30:string,days_31_60:string,days_61_90:string,days_over_90:string,total:string}> */
    public function currentAging(): array
    {
        return $this->agingAsOf(CarbonImmutable::today()->toDateString());
    }

    /** @return array<string, array{type:string,currency:string,not_due:string,days_1_30:string,days_31_60:string,days_61_90:string,days_over_90:string,total:string}> */
    public function agingAsOf(string $date): array
    {
        $asOf = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        if ($asOf === false || $asOf->toDateString() !== $date) {
            throw new \DomainException('تاريخ أعمار الذمم غير صالح.');
        }
        $result = [];
        OpenItem::query()->whereIn('type', [OpenItemType::Receivable->value, OpenItemType::Payable->value])
            ->whereNotNull('recognition_journal_entry_id')
            ->whereDate('recognized_on', '<=', $asOf->toDateString())
            ->with([
                'allocations' => fn ($query) => $query->where('status', 'posted')->whereDate('allocated_on', '<=', $date),
                'recognitionJournalEntry.reversal',
            ])
            ->select(['id', 'type', 'source_type', 'source_id', 'currency_code', 'normalized_amount', 'due_date', 'recognition_journal_entry_id'])
            ->chunkById(500, function ($items) use (&$result, $asOf): void {
                $saleType = (new SalesInvoice)->getMorphClass();
                $purchaseType = (new PurchaseInvoice)->getMorphClass();
                $saleIds = $items->where('source_type', $saleType)->pluck('source_id')->all();
                $purchaseIds = $items->where('source_type', $purchaseType)->pluck('source_id')->all();
                $sales = SalesInvoice::query()->whereIn('id', $saleIds)->get(['id', 'currency', 'syp_denomination'])->keyBy('id');
                $purchases = PurchaseInvoice::query()->whereIn('id', $purchaseIds)->get(['id', 'currency', 'syp_denomination'])->keyBy('id');
                $discounts = SalesInvoiceDiscount::query()->whereIn('sales_invoice_id', $saleIds)
                    ->where('status', DocumentStatus::Posted)->with('journalEntry.reversal')->get()->groupBy('sales_invoice_id');
                $saleCredits = SalesReturn::query()->whereIn('sales_invoice_id', $saleIds)
                    ->where('status', DocumentStatus::Posted)->whereDate('return_date', '<=', $asOf->toDateString())
                    ->get()->groupBy('sales_invoice_id');
                $purchaseDebits = PurchaseReturn::query()->whereIn('purchase_invoice_id', $purchaseIds)
                    ->where('status', DocumentStatus::Posted)->whereDate('return_date', '<=', $asOf->toDateString())
                    ->get()->groupBy('purchase_invoice_id');
                // Company collections transfer a customer exposure, not a second sale.
                // Reconstruct both sides at the report date using posted document dates.
                $itemIds = $items->pluck('id')->all();
                $companyTransfers = DB::table('delivery_company_collections as collection')
                    ->join('journal_entries as entry', 'entry.id', '=', 'collection.journal_entry_id')
                    ->whereIn('collection.customer_open_item_id', $itemIds)
                    ->where('entry.status', JournalEntryStatus::Posted->value)
                    ->whereDate('entry.entry_date', '<=', $asOf->toDateString())
                    ->groupBy('collection.customer_open_item_id')
                    ->selectRaw('collection.customer_open_item_id, SUM(collection.normalized_amount) as total')
                    ->pluck('total', 'customer_open_item_id');
                $companySettlements = DB::table('delivery_company_settlement_allocations as allocation')
                    ->join('delivery_company_collections as collection', 'collection.id', '=', 'allocation.delivery_company_collection_id')
                    ->join('delivery_company_settlements as settlement', 'settlement.id', '=', 'allocation.delivery_company_settlement_id')
                    ->join('treasury_movements as movement', 'movement.id', '=', 'settlement.treasury_movement_id')
                    ->whereIn('collection.company_open_item_id', $itemIds)
                    ->where('movement.status', 'posted')
                    ->whereDate('movement.occurred_on', '<=', $asOf->toDateString())
                    ->groupBy('collection.company_open_item_id')
                    ->selectRaw('collection.company_open_item_id, SUM(allocation.normalized_amount) as total')
                    ->pluck('total', 'company_open_item_id');
                foreach ($items as $item) {
                    $reversal = $item->recognitionJournalEntry?->reversal;
                    if ($reversal?->status === JournalEntryStatus::Posted && $reversal->entry_date->toDateString() <= $asOf->toDateString()) {
                        continue;
                    }
                    $remaining = bcsub((string) $item->normalized_amount, (string) ($companyTransfers->get($item->id) ?? '0'), 4);
                    $remaining = bcsub($remaining, (string) ($companySettlements->get($item->id) ?? '0'), 4);
                    foreach ($item->allocations as $allocation) {
                        $remaining = bcsub($remaining, (string) $allocation->document_amount, 4);
                    }
                    $invoice = $item->source_type === $saleType ? $sales->get($item->source_id)
                        : ($item->source_type === $purchaseType ? $purchases->get($item->source_id) : null);
                    foreach ($discounts->get($item->source_id, collect()) as $discount) {
                        if ($item->source_type !== $saleType) {
                            break;
                        }
                        $entry = $discount->journalEntry;
                        if ($entry === null || $entry->status !== JournalEntryStatus::Posted
                            || $entry->source_type !== $discount->getMorphClass() || $entry->source_id !== $discount->id
                            || $entry->posting_type !== 'sales_invoice.discount_credit_note') {
                            throw new \DomainException('تعذر إعداد أعمار الذمم لوجود قيد خصم غير مطابق.');
                        }
                        if ($entry->entry_date->isAfter($asOf) || ($entry->reversal?->status === JournalEntryStatus::Posted && ! $entry->reversal->entry_date->isAfter($asOf))) {
                            continue;
                        }
                        $remaining = bcsub($remaining, $this->normalizedDocumentAmount($invoice, (string) $discount->amount), 4);
                    }
                    $notes = $item->source_type === $saleType ? $saleCredits->get($item->source_id, collect())
                        : ($item->source_type === $purchaseType ? $purchaseDebits->get($item->source_id, collect()) : collect());
                    foreach ($notes as $note) {
                        $total = $this->normalizedDocumentAmount($invoice, (string) $note->total);
                        $offset = $note instanceof SalesReturn
                            ? bcsub($total, (string) $note->refund_liability, 4)
                            : bcsub($total, (string) $note->reimbursement_due, 4);
                        $remaining = bcsub($remaining, $offset, 4);
                    }
                    if (bccomp($remaining, '0', 4) <= 0) {
                        continue;
                    }
                    $type = $item->type->value;
                    $key = $type.':'.$item->currency_code;
                    $result[$key] ??= [
                        'type' => $type, 'currency' => $item->currency_code,
                        'not_due' => '0.0000', 'days_1_30' => '0.0000',
                        'days_31_60' => '0.0000', 'days_61_90' => '0.0000',
                        'days_over_90' => '0.0000', 'total' => '0.0000',
                    ];
                    $days = $item->due_date === null || $item->due_date->isAfter($asOf)
                        ? 0 : $item->due_date->diffInDays($asOf);
                    $bucket = match (true) {
                        $days <= 0 => 'not_due',
                        $days <= 30 => 'days_1_30',
                        $days <= 60 => 'days_31_60',
                        $days <= 90 => 'days_61_90',
                        default => 'days_over_90',
                    };
                    $result[$key][$bucket] = bcadd($result[$key][$bucket], $remaining, 4);
                    $result[$key]['total'] = bcadd($result[$key]['total'], $remaining, 4);
                }
            });
        ksort($result);

        return $result;
    }

    private function normalizedDocumentAmount(SalesInvoice|PurchaseInvoice|null $invoice, string $amount): string
    {
        if ($invoice === null || ($invoice->currency === 'SYP' && $invoice->syp_denomination === null)) {
            throw new \DomainException('تعذر إعداد أعمار الذمم لعدم اكتمال بيانات عملة الفاتورة.');
        }

        return $invoice->currency === 'SYP'
            ? $this->conversion->normalizeSyp($amount, $invoice->syp_denomination)
            : bcadd($amount, '0', 4);
    }

    /** @return array{accounts:Collection, period_debit:string, period_credit:string, closing_debit:string, closing_credit:string} */
    public function trialBalance(string $from, string $to, string $functionalCurrency): array
    {
        $exclusiveEnd = CarbonImmutable::parse($to)->addDay()->toDateString();
        $totals = JournalEntryLine::query()
            ->join('journal_entries as entries', 'entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('entries.status', JournalEntryStatus::Posted->value)
            ->where('entries.functional_currency_code', $functionalCurrency)
            ->where('entries.entry_date', '<', $exclusiveEnd)
            ->selectRaw('journal_entry_lines.account_id, SUM(CASE WHEN entries.entry_date < ? THEN journal_entry_lines.debit - journal_entry_lines.credit ELSE 0 END) opening, SUM(CASE WHEN entries.entry_date >= ? THEN journal_entry_lines.debit ELSE 0 END) debit, SUM(CASE WHEN entries.entry_date >= ? THEN journal_entry_lines.credit ELSE 0 END) credit', [$from, $from, $from])
            ->groupBy('journal_entry_lines.account_id')
            ->get()
            ->keyBy('account_id');

        $rows = Account::query()->whereKey($totals->keys())->orderBy('code')->get()->map(function (Account $account) use ($totals): array {
            $values = $totals->get($account->id);
            $opening = bcadd((string) $values->opening, '0', 4);
            $debit = bcadd((string) $values->debit, '0', 4);
            $credit = bcadd((string) $values->credit, '0', 4);
            $closing = bcsub(bcadd($opening, $debit, 4), $credit, 4);

            return [
                'account' => $account,
                'opening_debit' => bccomp($opening, '0', 4) > 0 ? $opening : '0.0000',
                'opening_credit' => bccomp($opening, '0', 4) < 0 ? bcmul($opening, '-1', 4) : '0.0000',
                'debit' => $debit,
                'credit' => $credit,
                'closing_debit' => bccomp($closing, '0', 4) > 0 ? $closing : '0.0000',
                'closing_credit' => bccomp($closing, '0', 4) < 0 ? bcmul($closing, '-1', 4) : '0.0000',
            ];
        });

        return [
            'accounts' => $rows,
            'period_debit' => $rows->reduce(fn (string $carry, array $row): string => bcadd($carry, $row['debit'], 4), '0.0000'),
            'period_credit' => $rows->reduce(fn (string $carry, array $row): string => bcadd($carry, $row['credit'], 4), '0.0000'),
            'closing_debit' => $rows->reduce(fn (string $carry, array $row): string => bcadd($carry, $row['closing_debit'], 4), '0.0000'),
            'closing_credit' => $rows->reduce(fn (string $carry, array $row): string => bcadd($carry, $row['closing_credit'], 4), '0.0000'),
        ];
    }

    public function ledger(int $accountId, string $from, string $to, string $functionalCurrency): LengthAwarePaginator
    {
        $exclusiveEnd = CarbonImmutable::parse($to)->addDay()->toDateString();

        return JournalEntryLine::query()
            ->with(['entry:id,entry_number,entry_date,description,posting_type,source_type,source_id,reversal_of_id'])
            ->where('journal_entry_lines.account_id', $accountId)
            ->whereHas('entry', fn ($query) => $query
                ->where('status', JournalEntryStatus::Posted)
                ->where('functional_currency_code', $functionalCurrency)
                ->where('entry_date', '>=', $from)
                ->where('entry_date', '<', $exclusiveEnd))
            ->join('journal_entries as entries', 'entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->select('journal_entry_lines.*')
            ->orderBy('entries.entry_date')
            ->orderBy('entries.id')
            ->orderBy('journal_entry_lines.id')
            ->paginate(30, pageName: 'ledgerPage');
    }

    /** @return array{revenue:string, expenses:string, net_income:string} */
    public function incomeStatement(array $trialBalance): array
    {
        $revenue = '0.0000';
        $expenses = '0.0000';

        foreach ($trialBalance['accounts'] as $row) {
            if ($row['account']->type === AccountType::Revenue) {
                $revenue = bcadd($revenue, bcsub($row['credit'], $row['debit'], 4), 4);
            } elseif ($row['account']->type === AccountType::Expense) {
                $expenses = bcadd($expenses, bcsub($row['debit'], $row['credit'], 4), 4);
            }
        }

        return ['revenue' => $revenue, 'expenses' => $expenses, 'net_income' => bcsub($revenue, $expenses, 4)];
    }

    /** @return array{assets:string, liabilities:string, equity:string, retained_earnings:string, liabilities_and_equity:string, difference:string} */
    public function balanceSheet(string $asOf, string $functionalCurrency, ?array $asOfTrialBalance = null): array
    {
        $balance = $asOfTrialBalance ?? $this->trialBalance('1900-01-01', $asOf, $functionalCurrency);
        $assets = '0.0000';
        $liabilities = '0.0000';
        $equity = '0.0000';

        foreach ($balance['accounts'] as $row) {
            $netDebit = bcsub($row['closing_debit'], $row['closing_credit'], 4);

            match ($row['account']->type) {
                AccountType::Asset => $assets = bcadd($assets, $netDebit, 4),
                AccountType::Liability => $liabilities = bcsub($liabilities, $netDebit, 4),
                AccountType::Equity => $equity = bcsub($equity, $netDebit, 4),
                default => null,
            };
        }

        $income = $this->incomeStatement($balance)['net_income'];
        $liabilitiesAndEquity = bcadd(bcadd($liabilities, $equity, 4), $income, 4);

        return [
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equity' => $equity,
            'retained_earnings' => $income,
            'liabilities_and_equity' => $liabilitiesAndEquity,
            'difference' => bcsub($assets, $liabilitiesAndEquity, 4),
        ];
    }
}

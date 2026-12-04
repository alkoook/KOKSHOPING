<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\JournalEntryStatus;
use App\Models\Account;
use App\Models\JournalEntryLine;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class AccountingReportService
{
    /** @return array{accounts:Collection, period_debit:string, period_credit:string, closing_debit:string, closing_credit:string} */
    public function trialBalance(string $from, string $to, string $functionalCurrency): array
    {
        $totals = JournalEntryLine::query()
            ->join('journal_entries as entries', 'entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('entries.status', JournalEntryStatus::Posted->value)
            ->where('entries.functional_currency_code', $functionalCurrency)
            ->where('entries.entry_date', '<=', $to)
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
        return JournalEntryLine::query()
            ->with(['entry:id,entry_number,entry_date,description,posting_type,source_type,source_id,reversal_of_id'])
            ->where('journal_entry_lines.account_id', $accountId)
            ->whereHas('entry', fn ($query) => $query
                ->where('status', JournalEntryStatus::Posted)
                ->where('functional_currency_code', $functionalCurrency)
                ->whereBetween('entry_date', [$from, $to]))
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

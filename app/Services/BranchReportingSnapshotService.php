<?php

namespace App\Services;

use App\Enums\FinancialAccountPurpose;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class BranchReportingSnapshotService
{
    public function __construct(private AccountingReportService $accounting) {}

    /** @return array<string, mixed> */
    public function snapshot(string $from, string $to): array
    {
        $currency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
        if (! in_array($currency, ['USD', 'SYP'], true)) {
            throw new DomainException('العملة الوظيفية غير مهيأة للتقارير المركزية.');
        }

        $trial = $this->accounting->trialBalance($from, $to, $currency);
        if (bccomp($trial['closing_debit'], $trial['closing_credit'], 4) !== 0) {
            throw new DomainException('ميزان المراجعة غير متوازن؛ لا يمكن اعتماد التقرير.');
        }
        $income = $this->accounting->incomeStatement($trial);
        $costAccountId = AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::CostOfGoodsSold->value)->value('account_id');
        $cost = null;
        foreach ($trial['accounts'] as $row) {
            if ($costAccountId !== null && (int) $row['account']->id === (int) $costAccountId) {
                $cost = bcsub((string) $row['debit'], (string) $row['credit'], 4);
                break;
            }
        }
        if ($costAccountId !== null && $cost === null) {
            $cost = '0.0000';
        }

        $startUtc = CarbonImmutable::parse($from, config('app.business_timezone'))->startOfDay()->utc()->toDateTimeString();
        $endUtc = CarbonImmutable::parse($to, config('app.business_timezone'))->addDay()->startOfDay()->utc()->toDateTimeString();
        $sales = DB::table('sales_invoices')->where('status', 'posted')->whereBetween('invoice_date', [$from, $to])
            ->selectRaw('currency, syp_denomination, COUNT(*) AS documents, SUM(grand_total) AS amount')
            ->groupBy('currency', 'syp_denomination')->get()->map(fn ($row): array => [
                'currency' => $row->currency,
                'denomination' => $row->currency === 'SYP' ? ($row->syp_denomination ?: 'unspecified') : null,
                'documents' => (int) $row->documents,
                'amount' => bcadd((string) $row->amount, '0', 4),
            ])->all();
        $aging = ['receivables' => [], 'payables' => []];
        foreach ($this->accounting->agingAsOf($to) as $row) {
            $bucket = $row['type'] === 'receivable' ? 'receivables' : 'payables';
            $aging[$bucket][$row['currency']] = (string) $row['total'];
        }
        $treasury = DB::table('treasury_accounts')->where('fund_ownership', 'platform')
            ->selectRaw('currency_code, SUM(balance) AS balance')->groupBy('currency_code')->pluck('balance', 'currency_code')
            ->map(fn ($balance): string => bcadd((string) $balance, '0', 4))->all();
        $stock = DB::table('inventory_levels')->selectRaw('SUM(quantity) AS quantity, SUM(reserved_quantity) AS reserved, SUM(valuation_value) AS value, COUNT(*) AS rows_count, COUNT(valuation_value) AS valued_count, COUNT(DISTINCT valuation_currency_code) AS currency_count, MIN(valuation_currency_code) AS valuation_currency')->first();
        $stockValue = (int) $stock->rows_count === (int) $stock->valued_count
            && ((int) $stock->rows_count === 0 || ((int) $stock->currency_count === 1 && $stock->valuation_currency === $currency))
                ? bcadd((string) ($stock->value ?? '0'), '0', 4)
                : null;

        return [
            'installation' => config('kokshoping.installation'),
            'from' => $from,
            'to' => $to,
            'generated_at' => now()->toIso8601String(),
            'functional_currency' => $currency,
            'sales' => $sales,
            'revenue' => $income['revenue'],
            'cogs' => $cost,
            'gross_profit' => $cost === null ? null : bcsub($income['revenue'], $cost, 4),
            'expenses' => $cost === null ? null : bcsub($income['expenses'], $cost, 4),
            'net_profit' => $income['net_income'],
            'treasury' => $treasury,
            'receivables' => $aging['receivables'],
            'payables' => $aging['payables'],
            'orders' => DB::table('orders')->where('created_at', '>=', $startUtc)->where('created_at', '<', $endUtc)
                ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->map(fn ($total): int => (int) $total)->all(),
            'inventory' => [
                'quantity' => bcadd((string) ($stock->quantity ?? '0'), '0', 4),
                'reserved' => bcadd((string) ($stock->reserved ?? '0'), '0', 4),
                'value' => $stockValue,
                'currency' => $currency,
                'as_of' => now()->toIso8601String(),
            ],
            'warnings' => array_values(array_filter([
                $cost === null ? 'حساب تكلفة البضاعة غير مربوط؛ الربح الإجمالي والمصروفات غير متاحين.' : null,
                $stockValue === null ? 'تقييم المخزون غير مكتمل أو بعملة غير متوافقة.' : null,
            ])),
        ];
    }
}

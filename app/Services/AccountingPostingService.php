<?php

namespace App\Services;

use App\Enums\FinancialPeriodStatus;
use App\Enums\InventoryMovementType;
use App\Enums\JournalEntryStatus;
use App\Enums\SypDenomination;
use App\Models\Account;
use App\Models\Currency;
use App\Models\DeliveryCompanyCollection;
use App\Models\DeliveryCompanySettlement;
use App\Models\ExchangeRate;
use App\Models\Expense;
use App\Models\FinancialPeriod;
use App\Models\InventoryInspection;
use App\Models\JournalEntry;
use App\Models\PaymentAllocation;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceDiscount;
use App\Models\SalesReturn;
use App\Models\SettlementPayment;
use App\Models\StockMovement;
use App\Models\TreasuryMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class AccountingPostingService
{
    public function __construct(
        private DocumentNumberService $numbers,
        private AuditService $audit,
        private AccountingConfigurationService $configuration,
        private CurrencyConversionService $conversion,
    ) {}

    /**
     * @param  list<array{account_id:int, debit?:string, credit?:string, transaction_currency_code?:string, transaction_debit?:string, transaction_credit?:string, syp_denomination?:string, exchange_rate_id?:int, description?:string|null}>  $lines
     */
    public function post(
        Model $source,
        string $postingType,
        string $entryDate,
        string $description,
        array $lines,
        User $actor,
        string $idempotencyKey,
        bool $allowControlAccountPosting = false,
        bool $administrativeSalesInvoicePosting = false,
        bool $administrativePurchaseInvoicePosting = false,
    ): JournalEntry {
        if ($administrativeSalesInvoicePosting
            && (! $source instanceof SalesInvoice || $postingType !== 'sales_invoice.recognition' || ! $actor->can('sales.create'))) {
            throw new DomainException('The system-generated control-account route is restricted to authorized administrative sales invoices.');
        }

        if ($administrativePurchaseInvoicePosting
            && (! $source instanceof PurchaseInvoice || $postingType !== 'purchase_invoice.recognition' || ! $actor->can('purchases.create'))) {
            throw new DomainException('The system-generated control-account route is restricted to authorized administrative purchase invoices.');
        }

        if ($source instanceof PurchaseInvoice && (! $administrativePurchaseInvoicePosting || $postingType !== 'purchase_invoice.recognition')) {
            throw new DomainException('Purchase invoices must use the approved purchase recognition workflow.');
        }

        $this->validateIdentity($source, $postingType, $description, $idempotencyKey);
        $date = $this->parseDate($entryDate);

        try {
            return DB::transaction(
                fn (): JournalEntry => $this->createPostedEntry(
                    $source,
                    $postingType,
                    $date,
                    $description,
                    $lines,
                    $actor,
                    $idempotencyKey,
                    allowControlAccountPosting: $allowControlAccountPosting,
                    administrativeSalesInvoicePosting: $administrativeSalesInvoicePosting,
                    administrativePurchaseInvoicePosting: $administrativePurchaseInvoicePosting,
                ),
                attempts: 3,
            );
        } catch (QueryException $exception) {
            $existing = $this->existingEntry($source, $postingType, $idempotencyKey);

            if ($existing !== null) {
                $this->assertSamePostingRequest($existing, $date, $description, $lines);

                return $existing->load(['lines.account', 'period']);
            }

            throw $exception;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    public function postAdministrativeSalesInvoice(
        SalesInvoice $invoice,
        string $entryDate,
        string $description,
        array $lines,
        User $actor,
        string $idempotencyKey,
    ): JournalEntry {
        if (! $actor->can('sales.create')) {
            throw new DomainException('The user is not authorized to post administrative sales invoices.');
        }

        return $this->post($invoice, 'sales_invoice.recognition', $entryDate, $description, $lines, $actor, $idempotencyKey, allowControlAccountPosting: true, administrativeSalesInvoicePosting: true);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    public function postAdministrativePurchaseInvoice(
        PurchaseInvoice $invoice,
        string $entryDate,
        string $description,
        array $lines,
        User $actor,
        string $idempotencyKey,
    ): JournalEntry {
        if (! $actor->can('purchases.create')) {
            throw new DomainException('The user is not authorized to post administrative purchase invoices.');
        }

        return $this->post($invoice, 'purchase_invoice.recognition', $entryDate, $description, $lines, $actor, $idempotencyKey, allowControlAccountPosting: true, administrativePurchaseInvoicePosting: true);
    }

    public function reverse(
        JournalEntry $entry,
        string $entryDate,
        string $reason,
        User $actor,
        string $idempotencyKey,
        bool $administrativeSalesInvoiceCancellation = false,
        bool $administrativePurchaseInvoiceCancellation = false,
    ): JournalEntry {
        $date = $this->parseDate($entryDate);

        if (trim($reason) === '') {
            throw new DomainException('A documented reversal reason is required.');
        }

        if (! Str::isUuid($idempotencyKey)) {
            throw new DomainException('The journal idempotency key must be a UUID.');
        }

        if ($administrativeSalesInvoiceCancellation) {
            $source = $entry->source;

            if (! $source instanceof SalesInvoice || $entry->posting_type !== 'sales_invoice.recognition' || ! $actor->can('sales.create')) {
                throw new DomainException('The system-generated reversal route is restricted to authorized administrative sales invoice cancellations.');
            }
        } elseif ($administrativePurchaseInvoiceCancellation) {
            $source = $entry->source;

            if (! $source instanceof PurchaseInvoice || $entry->posting_type !== 'purchase_invoice.recognition' || ! $actor->can('purchases.create')) {
                throw new DomainException('The system-generated reversal route is restricted to authorized administrative purchase invoice cancellations.');
            }
        } elseif ($entry->source instanceof PurchaseInvoice && $entry->posting_type === 'purchase_invoice.recognition') {
            throw new DomainException('Purchase invoice recognition reversals must use the controlled purchase cancellation workflow.');
        } elseif (! $actor->can('accounting.accounts.manage') && ! $actor->can('accounting.payments.manage')) {
            throw new DomainException('The user is not authorized to reverse journal entries.');
        }

        return DB::transaction(function () use ($entry, $date, $reason, $actor, $idempotencyKey, $administrativeSalesInvoiceCancellation, $administrativePurchaseInvoiceCancellation): JournalEntry {
            $lockedEntry = JournalEntry::query()->with('lines')->lockForUpdate()->findOrFail($entry->id);

            if ($lockedEntry->status !== JournalEntryStatus::Posted) {
                throw new DomainException('Only posted journal entries can be reversed.');
            }

            $existingReversal = JournalEntry::query()
                ->where('reversal_of_id', $lockedEntry->id)
                ->lockForUpdate()
                ->first();

            if ($existingReversal !== null) {
                if ($existingReversal->idempotency_key !== $idempotencyKey
                    || $existingReversal->entry_date->toDateString() !== $date->toDateString()
                    || $existingReversal->description !== trim($reason)) {
                    throw new DomainException('This journal entry has already been reversed by a different request.');
                }

                return $existingReversal->load(['lines.account', 'period']);
            }

            $lines = $lockedEntry->lines->map(function ($line) use ($lockedEntry): array {
                $reversalLine = [
                    'account_id' => $line->account_id,
                    'debit' => $line->credit,
                    'credit' => $line->debit,
                    'description' => 'Reversal of '.$lockedEntry->entry_number,
                ];

                if ($line->transaction_currency_code !== null) {
                    $reversalLine += [
                        'transaction_currency_code' => $line->transaction_currency_code,
                        'transaction_debit' => $line->transaction_credit,
                        'transaction_credit' => $line->transaction_debit,
                        'syp_denomination' => $line->syp_denomination?->value,
                        'exchange_rate_id' => $line->exchange_rate_id,
                    ];
                }

                return $reversalLine;
            })->all();

            return $this->createPostedEntry(
                $lockedEntry,
                'reversal',
                $date,
                trim($reason),
                $lines,
                $actor,
                $idempotencyKey,
                $lockedEntry,
                administrativeSalesInvoicePosting: $administrativeSalesInvoiceCancellation,
                administrativePurchaseInvoicePosting: $administrativePurchaseInvoiceCancellation,
            );
        }, attempts: 3);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function createPostedEntry(
        Model $source,
        string $postingType,
        CarbonImmutable $entryDate,
        string $description,
        array $lines,
        User $actor,
        string $idempotencyKey,
        ?JournalEntry $reversalOf = null,
        bool $allowControlAccountPosting = false,
        bool $administrativeSalesInvoicePosting = false,
        bool $administrativePurchaseInvoicePosting = false,
    ): JournalEntry {
        $existing = $this->existingEntry($source, $postingType, $idempotencyKey, lock: true);

        if ($existing !== null) {
            $this->assertSamePostingRequest($existing, $entryDate, $description, $lines);

            return $existing->load(['lines.account', 'period']);
        }

        $configuration = $this->configuration->activateForPosting($actor);
        $lines = $this->prepareLines($lines, $configuration->functional_currency_code, $entryDate);
        $period = $this->postingPeriod($entryDate, $actor, trim($description));
        $accounts = $this->postingAccounts(
            $lines,
            $actor,
            $source,
            $postingType,
            $allowControlAccountPosting || $reversalOf !== null,
            $administrativeSalesInvoicePosting,
            $administrativePurchaseInvoicePosting,
        );
        $entry = JournalEntry::query()->create([
            'entry_number' => $this->numbers->next('journal', 'JE'),
            'financial_period_id' => $period->id,
            'entry_date' => $entryDate->toDateString(),
            'functional_currency_code' => $configuration->functional_currency_code,
            'status' => JournalEntryStatus::Draft,
            'posting_type' => $postingType,
            'source_type' => $source->getMorphClass(),
            'source_id' => $source->getKey(),
            'idempotency_key' => $idempotencyKey,
            'reversal_of_id' => $reversalOf?->id,
            'description' => trim($description),
            'posted_by' => $actor->id,
        ]);

        foreach ($lines as $line) {
            $account = $accounts->get($line['account_id']);
            $entry->lines()->create([
                'account_id' => $account->id,
                'debit' => $line['debit'],
                'credit' => $line['credit'],
                'transaction_currency_code' => $line['transaction_currency_code'],
                'transaction_debit' => $line['transaction_debit'],
                'transaction_credit' => $line['transaction_credit'],
                'normalized_transaction_debit' => $line['normalized_transaction_debit'],
                'normalized_transaction_credit' => $line['normalized_transaction_credit'],
                'syp_denomination' => $line['syp_denomination'],
                'denomination_ratio' => $line['denomination_ratio'],
                'exchange_rate_id' => $line['exchange_rate_id'],
                'exchange_rate_snapshot' => $line['exchange_rate_snapshot'],
                'exchange_rate_base_currency_code' => $line['exchange_rate_base_currency_code'],
                'exchange_rate_quote_currency_code' => $line['exchange_rate_quote_currency_code'],
                'exchange_rate_type' => $line['exchange_rate_type'],
                'exchange_rate_effective_on' => $line['exchange_rate_effective_on'],
                'exchange_rate_source' => $line['exchange_rate_source'],
                'description' => $line['description'],
            ]);
        }

        $entry->update([
            'status' => JournalEntryStatus::Posted,
            'posted_at' => now(),
        ]);
        $this->audit->record(
            $reversalOf === null ? 'journal_entry.posted' : 'journal_entry.reversed',
            $entry,
            $actor,
            newValues: [
                'entry_number' => $entry->entry_number,
                'entry_date' => $entryDate->toDateString(),
                'source_type' => $entry->source_type,
                'source_id' => $entry->source_id,
                'posting_type' => $postingType,
                'functional_currency_code' => $configuration->functional_currency_code,
                'reversal_of_id' => $reversalOf?->id,
            ],
            request: request(),
        );

        return $entry->refresh()->load(['lines.account', 'period']);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function prepareLines(array $lines, string $functionalCurrencyCode, CarbonImmutable $entryDate): array
    {
        if (count($lines) < 2) {
            throw new DomainException('A journal entry requires at least two lines.');
        }

        $prepared = [];
        $totalDebit = '0.0000';
        $totalCredit = '0.0000';

        foreach ($lines as $line) {
            if (! isset($line['account_id']) || ! is_int($line['account_id'])) {
                throw new DomainException('Every journal line requires a valid account identifier.');
            }

            $currencyCode = strtoupper(trim((string) ($line['transaction_currency_code'] ?? $functionalCurrencyCode)));
            $currency = Currency::query()->whereKey($currencyCode)->where('is_active', true)->first();

            if ($currency === null) {
                throw new DomainException('Every journal line requires an active transaction currency.');
            }

            $usesExplicitCurrency = array_key_exists('transaction_currency_code', $line);
            $transactionDebit = $this->conversion->amount((string) ($usesExplicitCurrency ? ($line['transaction_debit'] ?? '0') : ($line['debit'] ?? '0')));
            $transactionCredit = $this->conversion->amount((string) ($usesExplicitCurrency ? ($line['transaction_credit'] ?? '0') : ($line['credit'] ?? '0')));

            if ((bccomp($transactionDebit, '0', 4) > 0) === (bccomp($transactionCredit, '0', 4) > 0)) {
                throw new DomainException('Each journal line must contain either a debit or a credit amount.');
            }

            [$denomination, $denominationRatio, $normalizedDebit, $normalizedCredit] = $this->normalizeDenomination(
                $currencyCode,
                $line['syp_denomination'] ?? null,
                $transactionDebit,
                $transactionCredit,
            );
            $rate = $this->postingRate($line, $currencyCode, $functionalCurrencyCode, $entryDate);
            $debit = $rate === null ? $normalizedDebit : $this->conversion->convert($normalizedDebit, $rate->rate);
            $credit = $rate === null ? $normalizedCredit : $this->conversion->convert($normalizedCredit, $rate->rate);

            $prepared[] = [
                'account_id' => $line['account_id'],
                'debit' => $debit,
                'credit' => $credit,
                'transaction_currency_code' => $currencyCode,
                'transaction_debit' => $transactionDebit,
                'transaction_credit' => $transactionCredit,
                'normalized_transaction_debit' => $normalizedDebit,
                'normalized_transaction_credit' => $normalizedCredit,
                'syp_denomination' => $denomination?->value,
                'denomination_ratio' => $denominationRatio,
                'exchange_rate_id' => $rate?->id,
                'exchange_rate_snapshot' => $rate?->rate,
                'exchange_rate_base_currency_code' => $rate?->base_currency_code,
                'exchange_rate_quote_currency_code' => $rate?->quote_currency_code,
                'exchange_rate_type' => $rate?->rate_type->value,
                'exchange_rate_effective_on' => $rate?->effective_on->toDateString(),
                'exchange_rate_source' => $rate?->source,
                'description' => isset($line['description']) ? trim((string) $line['description']) ?: null : null,
            ];
            $totalDebit = bcadd($totalDebit, $debit, 4);
            $totalCredit = bcadd($totalCredit, $credit, 4);
        }

        if (bccomp($totalDebit, $totalCredit, 4) !== 0) {
            throw new DomainException('Journal entry debits and credits must balance exactly.');
        }

        return $prepared;
    }

    /**
     * @return array{0:?SypDenomination, 1:?string, 2:string, 3:string}
     */
    private function normalizeDenomination(string $currencyCode, mixed $value, string $debit, string $credit): array
    {
        if ($currencyCode !== 'SYP') {
            if ($value !== null) {
                throw new DomainException('SYP denomination metadata is only valid for SYP journal amounts.');
            }

            return [null, null, $debit, $credit];
        }

        $denomination = is_string($value) ? SypDenomination::tryFrom($value) : null;

        if ($denomination === null) {
            throw new DomainException('Every SYP journal amount must explicitly identify its old or new denomination.');
        }

        $ratio = $denomination === SypDenomination::Old ? CurrencyConversionService::SYP_OLD_TO_NEW_RATIO : '1.00000000';

        return [
            $denomination,
            $ratio,
            $this->conversion->normalizeSyp($debit, $denomination),
            $this->conversion->normalizeSyp($credit, $denomination),
        ];
    }

    /** @param array<string, mixed> $line */
    private function postingRate(array $line, string $currencyCode, string $functionalCurrencyCode, CarbonImmutable $entryDate): ?ExchangeRate
    {
        if ($currencyCode === $functionalCurrencyCode) {
            if (isset($line['exchange_rate_id'])) {
                throw new DomainException('A same-currency journal line cannot contain an exchange rate.');
            }

            return null;
        }

        if (! isset($line['exchange_rate_id']) || ! is_int($line['exchange_rate_id'])) {
            throw new DomainException('A foreign-currency journal line requires an explicit exchange rate.');
        }

        $rate = ExchangeRate::query()->find($line['exchange_rate_id']);

        if ($rate === null || $rate->base_currency_code !== $currencyCode || $rate->quote_currency_code !== $functionalCurrencyCode) {
            throw new DomainException('The exchange rate direction must convert the transaction currency into the functional currency.');
        }

        if (! in_array($rate->rate_type->value, ['accounting', 'derived'], true)) {
            throw new DomainException('General-ledger postings require an accounting or derived carrying rate.');
        }

        if ($rate->effective_on->isAfter($entryDate)) {
            throw new DomainException('A journal entry cannot use an exchange rate effective after its accounting date.');
        }

        return $rate;
    }

    /**
     * @param  list<array{account_id:int, debit:string, credit:string, description:?string}>  $lines
     * @return Collection<int, Account>
     */
    private function postingAccounts(array $lines, User $actor, Model $source, string $postingType, bool $allowControlAccountPosting, bool $administrativeSalesInvoicePosting = false, bool $administrativePurchaseInvoicePosting = false): Collection
    {
        $accountIds = collect($lines)->pluck('account_id')->unique()->sort()->values();
        $accounts = Account::query()->whereKey($accountIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        if ($accounts->count() !== $accountIds->count()) {
            throw new DomainException('One or more journal accounts do not exist.');
        }

        foreach ($accounts as $account) {
            if (! $account->is_active || $account->children()->exists()) {
                throw new DomainException("Account {$account->code} does not allow direct posting.");
            }

            if ($account->is_control_account) {
                if (! $allowControlAccountPosting || (! $administrativeSalesInvoicePosting && ! $administrativePurchaseInvoicePosting && ! $actor->can('accounting.control-accounts.post') && ! $this->canPostSystemControlSource($source, $postingType, $actor))) {
                    throw new DomainException("Account {$account->code} is a protected control account and does not allow direct posting.");
                }

                continue;
            }

            if (! $account->allows_posting) {
                throw new DomainException("Account {$account->code} does not allow direct posting.");
            }
        }

        return $accounts;
    }

    private function canPostSystemControlSource(Model $source, string $postingType, User $actor): bool
    {
        if ($source instanceof DeliveryCompanyCollection && $postingType === 'delivery_company.collection') {
            return $actor->can('delivery.confirm') && $actor->can('sales.create');
        }

        if ($source instanceof DeliveryCompanySettlement && $postingType === 'delivery_company.realized_fx') {
            return $actor->can('delivery.settle') && $actor->can('accounting.control-accounts.post');
        }

        if ($source instanceof Expense && $postingType === 'delivery_company.fee') {
            return $actor->can('delivery.settle') && $actor->can('expenses.manage') && $actor->can('accounting.control-accounts.post');
        }
        if ($source instanceof FinancialPeriod && str_starts_with($postingType, 'period.fx_revaluation.')) {
            return $actor->can('accounting.periods.manage') && $actor->can('accounting.periods.override');
        }
        if ($source instanceof SalesReturn && $postingType === 'sales_return.credit_note') {
            return $actor->can('sales.refund');
        }

        if ($source instanceof SalesInvoiceDiscount && $postingType === 'sales_invoice.discount_credit_note') {
            return $actor->can('sales.refund');
        }

        if ($source instanceof PurchaseReturn && $postingType === 'purchase_return.debit_note') {
            return $actor->can('purchases.return');
        }

        if ($source instanceof InventoryInspection && in_array($postingType, ['inventory_inspection.release', 'inventory_inspection.write_off'], true)) {
            return $actor->can('inventory.adjust') && $actor->can('sales.refund');
        }

        if ($source instanceof StockMovement && $postingType === 'inventory.write_off'
            && in_array($source->type, [InventoryMovementType::Damage, InventoryMovementType::Loss], true)) {
            return $actor->can('inventory.adjust') && $actor->can('accounting.control-accounts.post');
        }

        if ($source instanceof SettlementPayment && $postingType === 'settlement.payment') {
            return $source->direction->value === 'receipt'
                ? $actor->can('sales.create') || $actor->can('accounting.payments.manage')
                : $actor->can('purchases.create') || $actor->can('accounting.payments.manage');
        }

        if ($source instanceof PaymentAllocation && $postingType === 'settlement.allocation') {
            $direction = $source->payment()->value('direction');

            return $direction === 'receipt'
                ? $actor->can('sales.create') || $actor->can('accounting.payments.manage')
                : $actor->can('purchases.create') || $actor->can('accounting.payments.manage');
        }

        if ($source instanceof TreasuryMovement && in_array($postingType, [
            'treasury.deposit',
            'treasury.withdrawal',
            'treasury.transfer',
            'treasury.exchange',
        ], true)) {
            return $actor->can('accounting.treasury.manage');
        }

        return false;
    }

    private function postingPeriod(CarbonImmutable $entryDate, User $actor, string $description): FinancialPeriod
    {
        $periods = FinancialPeriod::query()
            ->whereDate('starts_on', '<=', $entryDate->toDateString())
            ->whereDate('ends_on', '>=', $entryDate->toDateString())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($periods->count() !== 1) {
            throw new DomainException('The accounting date must belong to exactly one financial period.');
        }

        $period = $periods->first();

        if ($period->status === FinancialPeriodStatus::Closed) {
            throw new DomainException('Posting to a closed financial period is prohibited.');
        }

        if ($period->status === FinancialPeriodStatus::SoftClosed && ! $actor->can('accounting.periods.override')) {
            throw new DomainException('Posting to a soft-closed period requires an override permission.');
        }

        if ($period->status === FinancialPeriodStatus::SoftClosed) {
            $this->audit->record('financial_period.posting_override', $period, $actor,
                newValues: [
                    'entry_date' => $entryDate->toDateString(),
                    'entry_description' => $description,
                    'authorization' => 'accounting.periods.override',
                ],
                request: request());
        }

        return $period;
    }

    private function existingEntry(Model $source, string $postingType, string $idempotencyKey, bool $lock = false): ?JournalEntry
    {
        $idempotencyQuery = JournalEntry::query()->where('idempotency_key', $idempotencyKey);

        if ($lock) {
            $idempotencyQuery->lockForUpdate();
        }

        $idempotentEntry = $idempotencyQuery->first();

        if ($idempotentEntry !== null) {
            if ($idempotentEntry->source_type !== $source->getMorphClass() || (string) $idempotentEntry->source_id !== (string) $source->getKey() || $idempotentEntry->posting_type !== $postingType) {
                throw new DomainException('The journal idempotency key belongs to a different posting.');
            }

            return $idempotentEntry;
        }

        $sourceQuery = JournalEntry::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('posting_type', $postingType);

        if ($lock) {
            $sourceQuery->lockForUpdate();
        }

        return $sourceQuery->first();
    }

    /** @param list<array<string, mixed>> $lines */
    private function assertSamePostingRequest(JournalEntry $entry, CarbonImmutable $entryDate, string $description, array $lines): void
    {
        if ($entry->entry_date->toDateString() !== $entryDate->toDateString() || $entry->description !== trim($description)) {
            throw new DomainException('The journal posting request conflicts with an existing idempotent result.');
        }

        $requested = $this->prepareLines($lines, $entry->functional_currency_code, $entryDate);
        $persisted = $entry->lines()->get()->map(fn ($line): array => [
            'account_id' => (int) $line->account_id,
            'debit' => (string) $line->debit,
            'credit' => (string) $line->credit,
            'transaction_currency_code' => $line->transaction_currency_code,
            'transaction_debit' => (string) $line->transaction_debit,
            'transaction_credit' => (string) $line->transaction_credit,
            'normalized_transaction_debit' => (string) $line->normalized_transaction_debit,
            'normalized_transaction_credit' => (string) $line->normalized_transaction_credit,
            'syp_denomination' => $line->syp_denomination?->value,
            'denomination_ratio' => $line->denomination_ratio === null ? null : (string) $line->denomination_ratio,
            'exchange_rate_id' => $line->exchange_rate_id === null ? null : (int) $line->exchange_rate_id,
            'exchange_rate_snapshot' => $line->exchange_rate_snapshot === null ? null : (string) $line->exchange_rate_snapshot,
            'exchange_rate_base_currency_code' => $line->exchange_rate_base_currency_code,
            'exchange_rate_quote_currency_code' => $line->exchange_rate_quote_currency_code,
            'exchange_rate_type' => $line->exchange_rate_type,
            'exchange_rate_effective_on' => $line->exchange_rate_effective_on?->toDateString(),
            'exchange_rate_source' => $line->exchange_rate_source,
            'description' => $line->description,
        ])->all();

        $normalize = static function (array $items): array {
            $items = array_map(static function (array $line): array {
                foreach (['debit', 'credit', 'transaction_debit', 'transaction_credit', 'normalized_transaction_debit', 'normalized_transaction_credit', 'denomination_ratio', 'exchange_rate_snapshot'] as $key) {
                    if (isset($line[$key])) {
                        $line[$key] = bcadd((string) $line[$key], '0', 12);
                    }
                }

                return $line;
            }, $items);
            usort($items, static fn (array $left, array $right): int => serialize($left) <=> serialize($right));

            return $items;
        };

        if ($normalize($requested) !== $normalize($persisted)) {
            throw new DomainException('The journal idempotency key was reused with different financial lines.');
        }
    }

    private function validateIdentity(Model $source, string $postingType, string $description, string $idempotencyKey): void
    {
        if (! $source->exists || $source->getKey() === null) {
            throw new DomainException('A persisted source document is required for journal posting.');
        }

        if (preg_match('/^[a-z0-9][a-z0-9._:-]{0,79}$/', $postingType) !== 1) {
            throw new DomainException('The journal posting type is invalid.');
        }

        if (trim($description) === '' || mb_strlen($description) > 255) {
            throw new DomainException('A journal description of at most 255 characters is required.');
        }

        if (! Str::isUuid($idempotencyKey)) {
            throw new DomainException('The journal idempotency key must be a UUID.');
        }
    }

    private function parseDate(string $date): CarbonImmutable
    {
        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        } catch (Throwable) {
            throw new DomainException('Accounting dates must use the Y-m-d format.');
        }

        if ($parsed === false || $parsed->toDateString() !== $date) {
            throw new DomainException('Accounting dates must use the Y-m-d format.');
        }

        return $parsed;
    }
}

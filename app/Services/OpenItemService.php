<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\JournalEntryStatus;
use App\Enums\OpenItemType;
use App\Enums\SypDenomination;
use App\Models\Account;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\Supplier;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class OpenItemService
{
    public function __construct(
        private AccountingPostingService $posting,
        private AccountingControlAccountService $controls,
        private CurrencyConversionService $conversion,
        private DocumentNumberService $numbers,
        private AuditService $audit,
    ) {}

    public function recognizeSalesReceivable(
        SalesInvoice $invoice,
        JournalEntry $entry,
        User $actor,
        string $idempotencyKey,
    ): OpenItem {
        if (! $actor->can('sales.create') || $invoice->customer === null) {
            throw new DomainException('An administrative receivable requires an authorized sales user and a customer.');
        }

        return DB::transaction(function () use ($invoice, $entry, $actor, $idempotencyKey): OpenItem {
            $lockedEntry = JournalEntry::query()->with('lines')->lockForUpdate()->findOrFail($entry->id);

            if ($lockedEntry->status !== JournalEntryStatus::Posted
                || $lockedEntry->posting_type !== 'sales_invoice.recognition'
                || $lockedEntry->source_type !== $invoice->getMorphClass()
                || (string) $lockedEntry->source_id !== (string) $invoice->getKey()) {
                throw new DomainException('A customer receivable must reference this invoice recognition journal entry.');
            }

            $currencyCode = strtoupper($invoice->currency);
            $denomination = $currencyCode === 'SYP'
                ? ($invoice->syp_denomination ?? throw new DomainException('SYP sales invoices require an explicit historical denomination.'))
                : null;
            $originalAmount = $this->conversion->amount((string) $invoice->grand_total);
            $normalizedAmount = $currencyCode === 'SYP'
                ? $this->conversion->normalizeSyp($originalAmount, $denomination)
                : $originalAmount;
            $control = $this->controls->account(ControlAccountPurpose::Receivables);
            $controlLines = $lockedEntry->lines->where('account_id', $control->id);

            if ($controlLines->count() !== 1) {
                throw new DomainException('Sales recognition must contain exactly one receivables control-account line.');
            }

            $controlLine = $controlLines->first();

            if ($controlLine->transaction_currency_code !== $currencyCode
                || bccomp((string) $controlLine->transaction_debit, $originalAmount, 4) !== 0
                || bccomp((string) $controlLine->transaction_credit, '0', 4) !== 0
                || bccomp((string) $controlLine->normalized_transaction_debit, $normalizedAmount, 4) !== 0
                || bccomp((string) $controlLine->credit, '0', 4) !== 0
                || $controlLine->syp_denomination !== $denomination) {
                throw new DomainException('The sales invoice receivable line does not match its original currency amount and denomination.');
            }

            $existing = OpenItem::query()
                ->where('idempotency_key', $idempotencyKey)
                ->orWhere(fn ($query) => $query
                    ->where('source_type', $invoice->getMorphClass())
                    ->where('source_id', $invoice->getKey())
                    ->where('type', OpenItemType::Receivable->value))
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $matches = $existing->idempotency_key === $idempotencyKey
                    && $existing->type === OpenItemType::Receivable
                    && $existing->party_type === $invoice->customer->getMorphClass()
                    && (string) $existing->party_id === (string) $invoice->customer_id
                    && $existing->source_type === $invoice->getMorphClass()
                    && (string) $existing->source_id === (string) $invoice->getKey()
                    && $existing->recognition_journal_entry_id === $lockedEntry->id
                    && $existing->due_date?->toDateString() === $invoice->due_date?->toDateString()
                    && $existing->currency_code === $currencyCode
                    && bccomp($existing->original_amount, $originalAmount, 4) === 0
                    && bccomp($existing->normalized_amount, $normalizedAmount, 4) === 0
                    && bccomp($existing->functional_amount, (string) $controlLine->debit, 4) === 0
                    && $existing->syp_denomination === $denomination;

                if (! $matches) {
                    throw new DomainException('A customer receivable already exists with conflicting recognition data.');
                }

                return $existing;
            }

            $item = OpenItem::query()->create([
                'item_number' => $this->numbers->next('open-item', 'OI'),
                'type' => OpenItemType::Receivable,
                'party_type' => $invoice->customer->getMorphClass(),
                'party_id' => $invoice->customer_id,
                'source_type' => $invoice->getMorphClass(),
                'source_id' => $invoice->getKey(),
                'currency_code' => $currencyCode,
                'original_amount' => $originalAmount,
                'normalized_amount' => $normalizedAmount,
                'functional_amount' => $controlLine->debit,
                'outstanding_amount' => $normalizedAmount,
                'outstanding_functional_amount' => $controlLine->debit,
                'syp_denomination' => $denomination,
                'exchange_rate_id' => $controlLine->exchange_rate_id,
                'exchange_rate_snapshot' => $controlLine->exchange_rate_snapshot,
                'recognition_journal_entry_id' => $lockedEntry->id,
                'due_date' => $invoice->due_date,
                'idempotency_key' => $idempotencyKey,
                'recognized_on' => $lockedEntry->entry_date,
                'status' => 'open',
                'created_by' => $actor->id,
            ]);

            $this->audit->record('open_item.recognized_from_sales_invoice', $item, $actor, newValues: [
                'journal_entry_id' => $lockedEntry->id,
                'invoice_id' => $invoice->id,
                'original_amount' => $originalAmount,
                'currency' => $currencyCode,
            ], request: request());

            return $item;
        }, attempts: 3);
    }

    public function recognizeSupplierPayable(
        PurchaseInvoice $invoice,
        JournalEntry $entry,
        User $actor,
        string $idempotencyKey,
    ): OpenItem {
        if (! $actor->can('purchases.create') || $invoice->supplier === null) {
            throw new DomainException('An administrative payable requires an authorized purchase user and a supplier.');
        }

        return DB::transaction(function () use ($invoice, $entry, $actor, $idempotencyKey): OpenItem {
            $lockedEntry = JournalEntry::query()->with('lines')->lockForUpdate()->findOrFail($entry->id);

            if ($lockedEntry->status !== JournalEntryStatus::Posted
                || $lockedEntry->posting_type !== 'purchase_invoice.recognition'
                || $lockedEntry->source_type !== $invoice->getMorphClass()
                || (string) $lockedEntry->source_id !== (string) $invoice->getKey()) {
                throw new DomainException('A supplier payable must reference this invoice recognition journal entry.');
            }

            $currencyCode = strtoupper($invoice->currency);
            $denomination = $currencyCode === 'SYP'
                ? ($invoice->syp_denomination ?? throw new DomainException('SYP purchase invoices require an explicit denomination.'))
                : null;
            $originalAmount = $this->conversion->amount((string) $invoice->grand_total);
            $normalizedAmount = $currencyCode === 'SYP'
                ? $this->conversion->normalizeSyp($originalAmount, $denomination)
                : $originalAmount;
            $control = $this->controls->account(ControlAccountPurpose::Payables);
            $controlLines = $lockedEntry->lines->where('account_id', $control->id);

            if ($controlLines->count() !== 1) {
                throw new DomainException('Purchase recognition must contain exactly one payables control-account line.');
            }

            $controlLine = $controlLines->first();

            if ($controlLine->transaction_currency_code !== $currencyCode
                || bccomp((string) $controlLine->transaction_credit, $originalAmount, 4) !== 0
                || bccomp((string) $controlLine->transaction_debit, '0', 4) !== 0
                || bccomp((string) $controlLine->normalized_transaction_credit, $normalizedAmount, 4) !== 0
                || bccomp((string) $controlLine->debit, '0', 4) !== 0
                || $controlLine->syp_denomination !== $denomination) {
                throw new DomainException('The supplier payable line does not match its original currency amount and denomination.');
            }

            $existing = OpenItem::query()
                ->where('idempotency_key', $idempotencyKey)
                ->orWhere(fn ($query) => $query
                    ->where('source_type', $invoice->getMorphClass())
                    ->where('source_id', $invoice->getKey())
                    ->where('type', OpenItemType::Payable->value))
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                $matches = $existing->idempotency_key === $idempotencyKey
                    && $existing->type === OpenItemType::Payable
                    && $existing->status !== 'cancelled'
                    && $existing->party_type === $invoice->supplier->getMorphClass()
                    && (string) $existing->party_id === (string) $invoice->supplier_id
                    && $existing->source_type === $invoice->getMorphClass()
                    && (string) $existing->source_id === (string) $invoice->getKey()
                    && $existing->recognition_journal_entry_id === $lockedEntry->id
                    && $existing->due_date?->toDateString() === $invoice->due_date?->toDateString()
                    && $existing->currency_code === $currencyCode
                    && bccomp($existing->original_amount, $originalAmount, 4) === 0
                    && bccomp($existing->normalized_amount, $normalizedAmount, 4) === 0
                    && bccomp($existing->functional_amount, (string) $controlLine->credit, 4) === 0
                    && $existing->syp_denomination === $denomination;

                if (! $matches) {
                    throw new DomainException('A supplier payable already exists with conflicting recognition data.');
                }

                return $existing;
            }

            $item = OpenItem::query()->create([
                'item_number' => $this->numbers->next('open-item', 'OI'),
                'type' => OpenItemType::Payable,
                'party_type' => $invoice->supplier->getMorphClass(),
                'party_id' => $invoice->supplier_id,
                'source_type' => $invoice->getMorphClass(),
                'source_id' => $invoice->getKey(),
                'currency_code' => $currencyCode,
                'original_amount' => $originalAmount,
                'normalized_amount' => $normalizedAmount,
                'functional_amount' => $controlLine->credit,
                'outstanding_amount' => $normalizedAmount,
                'outstanding_functional_amount' => $controlLine->credit,
                'syp_denomination' => $denomination,
                'exchange_rate_id' => $controlLine->exchange_rate_id,
                'exchange_rate_snapshot' => $controlLine->exchange_rate_snapshot,
                'recognition_journal_entry_id' => $lockedEntry->id,
                'due_date' => $invoice->due_date,
                'idempotency_key' => $idempotencyKey,
                'recognized_on' => $lockedEntry->entry_date,
                'status' => 'open',
                'created_by' => $actor->id,
            ]);

            $this->audit->record('open_item.recognized_from_purchase_invoice', $item, $actor, newValues: [
                'journal_entry_id' => $lockedEntry->id,
                'invoice_id' => $invoice->id,
                'original_amount' => $originalAmount,
                'currency' => $currencyCode,
            ], request: request());

            return $item;
        }, attempts: 3);
    }

    public function cancelSalesReceivable(OpenItem $item, User $actor, string $reason): void
    {
        if (! $actor->can('sales.create') || trim($reason) === '') {
            throw new DomainException('An authorized cancellation reason is required for the customer receivable.');
        }

        DB::transaction(function () use ($item, $actor, $reason): void {
            $lockedItem = OpenItem::query()->lockForUpdate()->findOrFail($item->id);

            if ($lockedItem->type !== OpenItemType::Receivable || $lockedItem->status !== 'open') {
                throw new DomainException('Only an open sales receivable can be cancelled with its invoice.');
            }

            if ($lockedItem->allocations()->exists()) {
                throw new DomainException('A receivable with payment allocations cannot be cancelled.');
            }

            $lockedItem->update([
                'outstanding_amount' => '0.0000',
                'outstanding_functional_amount' => '0.0000',
                'status' => 'cancelled',
            ]);
            $this->audit->record('open_item.cancelled_with_sales_invoice', $lockedItem, $actor, newValues: ['reason' => trim($reason)], request: request());
        }, attempts: 3);
    }

    public function cancelSupplierPayable(OpenItem $item, User $actor, string $reason): void
    {
        if (! $actor->can('purchases.create') || trim($reason) === '') {
            throw new DomainException('An authorized cancellation reason is required for the supplier payable.');
        }

        DB::transaction(function () use ($item, $actor, $reason): void {
            $lockedItem = OpenItem::query()->lockForUpdate()->findOrFail($item->id);

            if ($lockedItem->type !== OpenItemType::Payable || $lockedItem->status !== 'open') {
                throw new DomainException('Only an open purchase payable can be cancelled with its invoice.');
            }

            if ($lockedItem->allocations()->exists()) {
                throw new DomainException('A payable with payment allocations cannot be cancelled.');
            }

            $lockedItem->update([
                'outstanding_amount' => '0.0000',
                'outstanding_functional_amount' => '0.0000',
                'status' => 'cancelled',
            ]);
            $this->audit->record('open_item.cancelled_with_purchase_invoice', $lockedItem, $actor, newValues: ['reason' => trim($reason)], request: request());
        }, attempts: 3);
    }

    public function recognize(
        OpenItemType $type,
        Model $party,
        string $currencyCode,
        string $amount,
        string $recognizedOn,
        Account $offsetAccount,
        User $actor,
        string $idempotencyKey,
        ?ExchangeRate $exchangeRate = null,
        ?SypDenomination $denomination = null,
        ?Model $source = null,
    ): OpenItem {
        if ($source instanceof PurchaseInvoice && $type === OpenItemType::Payable) {
            throw new DomainException('Purchase invoice payables must reference the invoice recognition journal; a separate payable posting is not allowed.');
        }

        if (! $actor->can('accounting.open-items.create')) {
            throw new DomainException('The user is not authorized to recognize open items.');
        }

        $this->validateParty($type, $party);
        $existing = OpenItem::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            $normalizedCurrency = strtoupper(trim($currencyCode));
            $normalizedOriginal = $this->conversion->amount($amount);
            $normalizedAmount = $normalizedCurrency === 'SYP'
                ? $this->conversion->normalizeSyp($normalizedOriginal, $denomination ?? throw new DomainException('SYP open items require an explicit denomination.'))
                : $normalizedOriginal;
            $sameRequest = $existing->type === $type
                && $existing->party_type === $party->getMorphClass()
                && (string) $existing->party_id === (string) $party->getKey()
                && $existing->source_type === $source?->getMorphClass()
                && (string) $existing->source_id === (string) $source?->getKey()
                && $existing->currency_code === $normalizedCurrency
                && bccomp($existing->original_amount, $normalizedOriginal, 4) === 0
                && bccomp($existing->normalized_amount, $normalizedAmount, 4) === 0
                && $existing->syp_denomination === ($normalizedCurrency === 'SYP' ? $denomination : null)
                && $existing->exchange_rate_id === $exchangeRate?->id
                && ($existing->exchange_rate_snapshot === null ? $exchangeRate === null : ($exchangeRate !== null && bccomp($existing->exchange_rate_snapshot, $exchangeRate->rate, 12) === 0))
                && $existing->recognized_on->toDateString() === $recognizedOn
                && $existing->recognitionJournalEntry?->lines()->where('account_id', $offsetAccount->id)->exists();

            if (! $sameRequest) {
                throw new DomainException('The open-item idempotency key was reused with a different financial request.');
            }

            return $existing;
        }

        return DB::transaction(function () use ($type, $party, $currencyCode, $amount, $recognizedOn, $offsetAccount, $actor, $idempotencyKey, $exchangeRate, $denomination, $source): OpenItem {
            $currencyCode = strtoupper(trim($currencyCode));
            $originalAmount = $this->conversion->amount($amount);
            $normalizedAmount = $currencyCode === 'SYP'
                ? $this->conversion->normalizeSyp($originalAmount, $denomination ?? throw new DomainException('SYP open items require an explicit denomination.'))
                : $originalAmount;

            if ($currencyCode !== 'SYP' && $denomination !== null) {
                throw new DomainException('SYP denomination is only valid for SYP open items.');
            }

            $control = $this->controls->account($type === OpenItemType::Receivable ? ControlAccountPurpose::Receivables : ControlAccountPurpose::Payables);
            $item = OpenItem::query()->create([
                'item_number' => $this->numbers->next('open-item', 'OI'),
                'type' => $type,
                'party_type' => $party->getMorphClass(),
                'party_id' => $party->getKey(),
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'currency_code' => $currencyCode,
                'original_amount' => $originalAmount,
                'normalized_amount' => $normalizedAmount,
                'functional_amount' => '0',
                'outstanding_amount' => $normalizedAmount,
                'outstanding_functional_amount' => '0',
                'syp_denomination' => $currencyCode === 'SYP' ? $denomination : null,
                'exchange_rate_id' => $exchangeRate?->id,
                'exchange_rate_snapshot' => $exchangeRate?->rate,
                'idempotency_key' => $idempotencyKey,
                'recognized_on' => $recognizedOn,
                'status' => 'draft',
                'created_by' => $actor->id,
            ]);
            $controlLine = $this->line($control->id, $currencyCode, $originalAmount, $type === OpenItemType::Receivable, $exchangeRate, $denomination);
            $offsetLine = $this->line($offsetAccount->id, $currencyCode, $originalAmount, $type === OpenItemType::Payable, $exchangeRate, $denomination);
            $entry = $this->posting->post($item, 'open-item.recognition', $recognizedOn, 'Recognized '.$type->value.' '.$item->item_number, [$controlLine, $offsetLine], $actor, $idempotencyKey, allowControlAccountPosting: true);
            $functional = $type === OpenItemType::Receivable
                ? $entry->lines->firstWhere('account_id', $control->id)->debit
                : $entry->lines->firstWhere('account_id', $control->id)->credit;
            $item->update([
                'functional_amount' => $functional,
                'outstanding_functional_amount' => $functional,
                'recognition_journal_entry_id' => $entry->id,
                'status' => 'open',
            ]);
            $this->audit->record('open_item.recognized', $item, $actor, newValues: ['type' => $type->value, 'amount' => $originalAmount, 'currency' => $currencyCode], request: request());

            return $item->refresh();
        }, attempts: 3);
    }

    private function validateParty(OpenItemType $type, Model $party): void
    {
        $valid = ($type === OpenItemType::Receivable && $party instanceof Customer)
            || ($type === OpenItemType::Payable && $party instanceof Supplier);

        if (! $valid || ! $party->exists) {
            throw new DomainException('Receivables require customers and payables require suppliers.');
        }
    }

    /** @return array<string, mixed> */
    private function line(int $accountId, string $currency, string $amount, bool $debit, ?ExchangeRate $rate, ?SypDenomination $denomination): array
    {
        $line = [
            'account_id' => $accountId,
            'transaction_currency_code' => $currency,
            'transaction_debit' => $debit ? $amount : '0',
            'transaction_credit' => $debit ? '0' : $amount,
        ];

        if ($currency === 'SYP') {
            $line['syp_denomination'] = $denomination?->value;
        }

        if ($rate !== null) {
            $line['exchange_rate_id'] = $rate->id;
        }

        return $line;
    }
}

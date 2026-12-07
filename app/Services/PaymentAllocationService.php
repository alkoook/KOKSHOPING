<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FundOwnership;
use App\Enums\OpenItemType;
use App\Enums\PaymentStatus;
use App\Enums\SettlementDirection;
use App\Enums\SypDenomination;
use App\Enums\TreasuryMovementType;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\OpenItem;
use App\Models\PaymentAllocation;
use App\Models\SettlementPayment;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class PaymentAllocationService
{
    public function __construct(
        private AccountingPostingService $posting,
        private AccountingConfigurationService $configuration,
        private AccountingControlAccountService $controls,
        private CurrencyConversionService $conversion,
        private ExchangeRateService $exchangeRates,
        private DocumentNumberService $numbers,
        private AuditService $audit,
    ) {}

    public function recordPayment(
        SettlementDirection $direction,
        Model $party,
        TreasuryAccount $treasuryAccount,
        string $amount,
        string $paidOn,
        User $actor,
        string $idempotencyKey,
        ?ExchangeRate $exchangeRate = null,
        ?SypDenomination $denomination = null,
        ?string $description = null,
    ): SettlementPayment {
        $this->authorize($actor, $direction);
        $this->validateParty($direction, $party);
        $existing = SettlementPayment::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            $requestedAmount = $this->conversion->amount($amount);
            $sameRequest = $existing->direction === $direction
                && $existing->party_type === $party->getMorphClass()
                && (string) $existing->party_id === (string) $party->getKey()
                && (string) $existing->treasury_account_id === (string) $treasuryAccount->id
                && $existing->currency_code === $treasuryAccount->currency_code
                && $existing->fund_ownership === $treasuryAccount->fund_ownership
                && bccomp($existing->original_amount, $requestedAmount, 4) === 0
                && $existing->paid_on->toDateString() === $paidOn
                && $existing->syp_denomination === ($treasuryAccount->currency_code === 'SYP' ? $denomination : null)
                && $existing->exchange_rate_id === $exchangeRate?->id
                && ($existing->exchange_rate_snapshot === null ? $exchangeRate === null : ($exchangeRate !== null && bccomp($existing->exchange_rate_snapshot, $exchangeRate->rate, 12) === 0))
                && $existing->description === $description;

            if (! $sameRequest) {
                throw new DomainException('The payment idempotency key was reused with a different financial request.');
            }

            return $existing;
        }

        return DB::transaction(function () use ($direction, $party, $treasuryAccount, $amount, $paidOn, $actor, $idempotencyKey, $exchangeRate, $denomination, $description): SettlementPayment {
            $account = TreasuryAccount::query()->lockForUpdate()->findOrFail($treasuryAccount->id);

            if (! $account->is_active) {
                throw new DomainException('Payments require an active treasury account.');
            }

            if (! $account->currency()->where('is_active', true)->exists()
                || ! $account->ledgerAccount()->where('is_active', true)->where('is_control_account', true)->exists()) {
                throw new DomainException('Payments require an active currency and an active linked treasury ledger account.');
            }

            if ($account->fund_ownership === FundOwnership::ThirdParty && $direction !== SettlementDirection::Receipt) {
                throw new DomainException('Third-party funds accounts can only receive funds in this phase.');
            }

            $original = $this->conversion->amount($amount);
            $normalized = $this->normalizedAmount($account->currency_code, $original, $denomination);
            $functionalCode = $this->configuration->activateForPosting($actor)->functional_currency_code;
            $advanceRate = $this->validateRate($account->currency_code, $functionalCode, $exchangeRate, $paidOn);
            $advanceFunctional = $account->currency_code === $functionalCode ? $normalized : $this->conversion->convert($normalized, $advanceRate->rate);
            $cashRate = $advanceRate;
            $cashFunctional = $advanceFunctional;

            if ($direction === SettlementDirection::Disbursement) {
                if (bccomp($account->balance, $normalized, 4) < 0) {
                    throw new DomainException('A payment cannot overdraw its treasury account.');
                }

                $cashFunctional = $this->conversion->proportion($normalized, $account->balance, $account->functional_balance);
                $cashRate = $account->currency_code === $functionalCode ? null : $this->exchangeRates->recordDerivedCarryingRate(
                    $account->currency_code,
                    $functionalCode,
                    $this->conversion->impliedRate($cashFunctional, $normalized),
                    $paidOn,
                    'Supplier payment treasury carrying rate',
                    $actor,
                );
            }

            $payment = SettlementPayment::query()->create([
                'payment_number' => $this->numbers->next('settlement-payment', 'SP'),
                'direction' => $direction,
                'party_type' => $party->getMorphClass(),
                'party_id' => $party->getKey(),
                'treasury_account_id' => $account->id,
                'fund_ownership' => $account->fund_ownership,
                'currency_code' => $account->currency_code,
                'original_amount' => $original,
                'normalized_amount' => $normalized,
                'functional_amount' => $advanceFunctional,
                'unapplied_amount' => $normalized,
                'unapplied_functional_amount' => $advanceFunctional,
                'syp_denomination' => $account->currency_code === 'SYP' ? $denomination : null,
                'exchange_rate_id' => $advanceRate?->id,
                'exchange_rate_snapshot' => $advanceRate?->rate,
                'idempotency_key' => $idempotencyKey,
                'paid_on' => $paidOn,
                'status' => 'draft',
                'created_by' => $actor->id,
                'description' => $description,
            ]);
            $advancePurpose = $account->fund_ownership === FundOwnership::ThirdParty
                ? ControlAccountPurpose::ThirdPartyFunds
                : ($direction === SettlementDirection::Receipt ? ControlAccountPurpose::CustomerAdvances : ControlAccountPurpose::SupplierAdvances);
            $advance = $this->controls->account($advancePurpose);
            $cashLine = $this->line($account->ledger_account_id, $account->currency_code, $direction === SettlementDirection::Receipt ? $original : $normalized, $direction === SettlementDirection::Receipt, $cashRate, $direction === SettlementDirection::Receipt ? $denomination : SypDenomination::New);
            $advanceLine = $this->line($advance->id, $account->currency_code, $direction === SettlementDirection::Receipt ? $original : $normalized, $direction === SettlementDirection::Disbursement, $advanceRate, $direction === SettlementDirection::Receipt ? $denomination : SypDenomination::New);
            $lines = [$cashLine, $advanceLine];
            $this->appendFxDifference($lines, $direction === SettlementDirection::Receipt ? '0.0000' : bcsub($advanceFunctional, $cashFunctional, 4));
            $entry = $this->posting->post($payment, 'settlement.payment', $paidOn, $description ?: 'Settlement payment '.$payment->payment_number, $lines, $actor, $idempotencyKey, allowControlAccountPosting: true);
            $operator = $direction === SettlementDirection::Receipt ? 'bcadd' : 'bcsub';
            $account->update([
                'balance' => $operator($account->balance, $normalized, 4),
                'functional_balance' => $operator($account->functional_balance, $cashFunctional, 4),
            ]);
            $payment->update(['journal_entry_id' => $entry->id, 'status' => 'posted']);
            TreasuryMovement::query()->create([
                'treasury_account_id' => $account->id,
                'type' => $direction === SettlementDirection::Receipt ? TreasuryMovementType::PaymentReceipt : TreasuryMovementType::PaymentDisbursement,
                'direction' => $direction === SettlementDirection::Receipt ? 'in' : 'out',
                'original_amount' => $original,
                'normalized_amount' => $normalized,
                'functional_amount' => $cashFunctional,
                'balance_after' => $account->balance,
                'functional_balance_after' => $account->functional_balance,
                'syp_denomination' => $account->currency_code === 'SYP' ? $denomination : null,
                'exchange_rate_id' => $cashRate?->id,
                'exchange_rate_snapshot' => $cashRate?->rate,
                'journal_entry_id' => $entry->id,
                'source_type' => $payment->getMorphClass(),
                'source_id' => $payment->id,
                'idempotency_key' => $idempotencyKey,
                'occurred_on' => $paidOn,
                'created_by' => $actor->id,
                'description' => $description,
                'status' => 'posted',
            ]);
            $this->audit->record('settlement_payment.posted', $payment, $actor, newValues: ['direction' => $direction->value, 'amount' => $original, 'currency' => $account->currency_code], request: request());

            return $payment->refresh();
        }, attempts: 3);
    }

    public function allocate(
        SettlementPayment $payment,
        OpenItem $openItem,
        string $paymentAmount,
        string $documentAmount,
        string $allocatedOn,
        User $actor,
        string $idempotencyKey,
        ?ExchangeRate $settlementRate = null,
    ): PaymentAllocation {
        $this->authorize($actor, $payment->direction);
        $existing = PaymentAllocation::query()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null) {
            $sameRequest = (string) $existing->settlement_payment_id === (string) $payment->id
                && (string) $existing->open_item_id === (string) $openItem->id
                && bccomp($existing->payment_amount, $this->conversion->amount($paymentAmount), 4) === 0
                && bccomp($existing->document_amount, $this->conversion->amount($documentAmount), 4) === 0
                && $existing->allocated_on->toDateString() === $allocatedOn
                && $existing->settlement_exchange_rate_id === $settlementRate?->id
                && ($existing->settlement_exchange_rate_snapshot === null ? $settlementRate === null : ($settlementRate !== null && bccomp($existing->settlement_exchange_rate_snapshot, $settlementRate->rate, 12) === 0));

            if (! $sameRequest) {
                throw new DomainException('The allocation idempotency key was reused with a different settlement request.');
            }

            return $existing;
        }

        return DB::transaction(function () use ($payment, $openItem, $paymentAmount, $documentAmount, $allocatedOn, $actor, $idempotencyKey, $settlementRate): PaymentAllocation {
            $lockedPayment = SettlementPayment::query()->lockForUpdate()->findOrFail($payment->id);
            $lockedItem = OpenItem::query()->lockForUpdate()->findOrFail($openItem->id);
            $paymentAmount = $this->conversion->amount($paymentAmount);
            $documentAmount = $this->conversion->amount($documentAmount);
            $this->validateAllocation($lockedPayment, $lockedItem, $paymentAmount, $documentAmount, $settlementRate, $allocatedOn);
            $paymentFunctional = $this->carryingAmount($paymentAmount, $lockedPayment->unapplied_amount, $lockedPayment->unapplied_functional_amount);
            $documentFunctional = $this->carryingAmount($documentAmount, $lockedItem->outstanding_amount, $lockedItem->outstanding_functional_amount);
            $gain = '0.0000';
            $loss = '0.0000';
            $difference = $lockedItem->type === OpenItemType::Receivable
                ? bcsub($paymentFunctional, $documentFunctional, 4)
                : bcsub($documentFunctional, $paymentFunctional, 4);

            if (bccomp($difference, '0', 4) > 0) {
                $gain = $difference;
            } elseif (bccomp($difference, '0', 4) < 0) {
                $loss = bcmul($difference, '-1', 4);
            }

            $allocation = PaymentAllocation::query()->create([
                'settlement_payment_id' => $lockedPayment->id,
                'open_item_id' => $lockedItem->id,
                'payment_amount' => $paymentAmount,
                'document_amount' => $documentAmount,
                'payment_functional_amount' => $paymentFunctional,
                'document_functional_amount' => $documentFunctional,
                'realized_fx_gain' => $gain,
                'realized_fx_loss' => $loss,
                'settlement_exchange_rate_id' => $settlementRate?->id,
                'settlement_exchange_rate_snapshot' => $settlementRate?->rate,
                'idempotency_key' => $idempotencyKey,
                'allocated_on' => $allocatedOn,
                'created_by' => $actor->id,
                'status' => 'draft',
            ]);
            $paymentControl = $this->controls->account($lockedPayment->direction === SettlementDirection::Receipt ? ControlAccountPurpose::CustomerAdvances : ControlAccountPurpose::SupplierAdvances);
            $documentControl = $this->controls->account($lockedItem->type === OpenItemType::Receivable ? ControlAccountPurpose::Receivables : ControlAccountPurpose::Payables);
            $paymentRate = $lockedPayment->exchange_rate_id === null ? null : ExchangeRate::query()->findOrFail($lockedPayment->exchange_rate_id);
            $documentRate = $lockedItem->exchange_rate_id === null ? null : ExchangeRate::query()->findOrFail($lockedItem->exchange_rate_id);
            $lines = $lockedItem->type === OpenItemType::Receivable
                ? [
                    $this->line($paymentControl->id, $lockedPayment->currency_code, $paymentAmount, true, $paymentRate, SypDenomination::New),
                    $this->line($documentControl->id, $lockedItem->currency_code, $documentAmount, false, $documentRate, SypDenomination::New),
                ]
                : [
                    $this->line($documentControl->id, $lockedItem->currency_code, $documentAmount, true, $documentRate, SypDenomination::New),
                    $this->line($paymentControl->id, $lockedPayment->currency_code, $paymentAmount, false, $paymentRate, SypDenomination::New),
                ];
            $this->appendFxLines($lines, $gain, $loss);
            $entry = $this->posting->post($allocation, 'settlement.allocation', $allocatedOn, 'Payment allocation', $lines, $actor, $idempotencyKey, allowControlAccountPosting: true);
            $lockedPayment->update([
                'unapplied_amount' => bcsub($lockedPayment->unapplied_amount, $paymentAmount, 4),
                'unapplied_functional_amount' => bcsub($lockedPayment->unapplied_functional_amount, $paymentFunctional, 4),
                'status' => bccomp($lockedPayment->unapplied_amount, $paymentAmount, 4) === 0 ? 'applied' : 'partially_applied',
            ]);
            $lockedItem->update([
                'outstanding_amount' => bcsub($lockedItem->outstanding_amount, $documentAmount, 4),
                'outstanding_functional_amount' => bcsub($lockedItem->outstanding_functional_amount, $documentFunctional, 4),
                'status' => bccomp($lockedItem->outstanding_amount, $documentAmount, 4) === 0 ? 'settled' : 'partially_settled',
            ]);
            $allocation->update(['journal_entry_id' => $entry->id, 'status' => 'posted']);
            $this->audit->record('payment.allocated', $allocation, $actor, newValues: ['payment_amount' => $paymentAmount, 'document_amount' => $documentAmount, 'realized_fx_gain' => $gain, 'realized_fx_loss' => $loss], request: request());

            return $allocation->refresh();
        }, attempts: 3);
    }

    /**
     * @param  list<array{open_item:OpenItem,payment_amount:string,document_amount:string,idempotency_key:string,settlement_rate?:ExchangeRate|null}>  $allocations
     * @return list<PaymentAllocation>
     */
    public function allocateMany(SettlementPayment $payment, array $allocations, string $allocatedOn, User $actor): array
    {
        $keys = array_column($allocations, 'idempotency_key');

        if (count($keys) !== count(array_unique($keys))) {
            throw new DomainException('An allocation batch cannot reuse an idempotency key.');
        }

        return DB::transaction(function () use ($payment, $allocations, $allocatedOn, $actor): array {
            $results = [];

            foreach ($allocations as $allocation) {
                $results[] = $this->allocate($payment, $allocation['open_item'], $allocation['payment_amount'], $allocation['document_amount'], $allocatedOn, $actor, $allocation['idempotency_key'], $allocation['settlement_rate'] ?? null);
            }

            return $results;
        }, attempts: 3);
    }

    public function reversePayment(SettlementPayment $payment, string $date, string $reason, User $actor, string $idempotencyKey): SettlementPayment
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($payment, $date, $reason, $actor, $idempotencyKey): SettlementPayment {
            $locked = SettlementPayment::query()->lockForUpdate()->findOrFail($payment->id);

            $existingMovement = TreasuryMovement::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existingMovement !== null) {
                if ($locked->status === 'reversed'
                    && $existingMovement->type === TreasuryMovementType::Reversal
                    && $existingMovement->source_type === $locked->getMorphClass()
                    && (string) $existingMovement->source_id === (string) $locked->id) {
                    return $locked;
                }

                throw new DomainException('The reversal idempotency key is already associated with another treasury movement.');
            }

            if ($locked->status !== 'posted'
                || $locked->allocations()->exists()) {
                throw new DomainException('Only an unapplied posted payment can be reversed once.');
            }

            $account = TreasuryAccount::query()->lockForUpdate()->findOrFail($locked->treasury_account_id);
            $movement = TreasuryMovement::query()->where('source_type', $locked->getMorphClass())->where('source_id', $locked->id)->firstOrFail();
            $reversal = $this->posting->reverse($locked->journalEntry, $date, $reason, $actor, $idempotencyKey);
            $direction = $locked->direction === SettlementDirection::Receipt ? 'out' : 'in';

            if ($direction === 'out' && bccomp($account->balance, $movement->normalized_amount, 4) < 0) {
                throw new DomainException('The treasury balance is insufficient to reverse this receipt.');
            }

            $operator = $direction === 'in' ? 'bcadd' : 'bcsub';
            $account->update([
                'balance' => $operator($account->balance, $movement->normalized_amount, 4),
                'functional_balance' => $operator($account->functional_balance, $movement->functional_amount, 4),
            ]);
            TreasuryMovement::query()->create([
                'treasury_account_id' => $account->id, 'type' => TreasuryMovementType::Reversal, 'direction' => $direction,
                'original_amount' => $movement->original_amount, 'normalized_amount' => $movement->normalized_amount,
                'functional_amount' => $movement->functional_amount, 'balance_after' => $account->balance,
                'functional_balance_after' => $account->functional_balance, 'syp_denomination' => $movement->syp_denomination,
                'exchange_rate_id' => $movement->exchange_rate_id, 'exchange_rate_snapshot' => $movement->exchange_rate_snapshot,
                'journal_entry_id' => $reversal->id, 'source_type' => $locked->getMorphClass(), 'source_id' => $locked->id,
                'idempotency_key' => $idempotencyKey, 'occurred_on' => $date, 'created_by' => $actor->id,
                'description' => $reason, 'status' => 'posted',
            ]);
            $locked->update(['status' => 'reversed']);
            $locked->operationalPayment?->update(['status' => PaymentStatus::Reversed]);
            $this->audit->record('settlement_payment.reversed', $locked, $actor, newValues: ['reversal_journal_entry_id' => $reversal->id, 'reason' => $reason], request: request());

            return $locked->refresh();
        }, attempts: 3);
    }

    private function validateAllocation(SettlementPayment $payment, OpenItem $item, string $paymentAmount, string $documentAmount, ?ExchangeRate $rate, string $allocatedOn): void
    {
        if (! in_array($payment->status, ['posted', 'partially_applied'], true)
            || ! in_array($item->status, ['open', 'partially_settled'], true)) {
            throw new DomainException('Only posted unapplied payments and open recognized balances can be allocated.');
        }

        if ($payment->fund_ownership !== FundOwnership::Platform) {
            throw new DomainException('Funds collected for third parties cannot settle platform open items.');
        }

        $expectedType = $payment->direction === SettlementDirection::Receipt ? OpenItemType::Receivable : OpenItemType::Payable;

        if ($item->type !== $expectedType || $payment->party_type !== $item->party_type || $payment->party_id !== $item->party_id) {
            throw new DomainException('Payments can only settle eligible open items for the same party and direction.');
        }

        if (bccomp($paymentAmount, '0', 4) <= 0 || bccomp($documentAmount, '0', 4) <= 0 || bccomp($paymentAmount, $payment->unapplied_amount, 4) > 0 || bccomp($documentAmount, $item->outstanding_amount, 4) > 0) {
            throw new DomainException('An allocation cannot be negative or exceed payment or document balances.');
        }

        if ($payment->currency_code === $item->currency_code) {
            if ($rate !== null || bccomp($paymentAmount, $documentAmount, 4) !== 0) {
                throw new DomainException('Same-currency allocations require equal amounts and no settlement rate.');
            }

            return;
        }

        if ($rate === null || $rate->rate_type !== ExchangeRateType::Accounting || $rate->base_currency_code !== $payment->currency_code || $rate->quote_currency_code !== $item->currency_code) {
            throw new DomainException('Cross-currency allocations require an explicit accounting rate from payment currency to document currency.');
        }

        if ($rate->effective_on->toDateString() > $allocatedOn) {
            throw new DomainException('A settlement cannot use an exchange rate effective after its allocation date.');
        }

        if (bccomp($this->conversion->convert($paymentAmount, $rate->rate), $documentAmount, 4) !== 0) {
            throw new DomainException('Cross-currency allocation amounts do not match the settlement-rate snapshot.');
        }
    }

    private function carryingAmount(string $part, string $whole, string $functional): string
    {
        return bccomp($part, $whole, 4) === 0 ? $functional : $this->conversion->proportion($part, $whole, $functional);
    }

    private function validateParty(SettlementDirection $direction, Model $party): void
    {
        $valid = ($direction === SettlementDirection::Receipt && $party instanceof Customer)
            || ($direction === SettlementDirection::Disbursement && $party instanceof Supplier);

        if (! $valid || ! $party->exists) {
            throw new DomainException('Receipts require customers and disbursements require suppliers.');
        }
    }

    private function normalizedAmount(string $currency, string $amount, ?SypDenomination $denomination): string
    {
        if ($currency === 'SYP') {
            return $this->conversion->normalizeSyp($amount, $denomination ?? throw new DomainException('SYP payments require an explicit denomination.'));
        }

        if ($denomination !== null) {
            throw new DomainException('SYP denomination is only valid for SYP payments.');
        }

        return $amount;
    }

    private function validateRate(string $currency, string $functional, ?ExchangeRate $rate, string $paidOn): ?ExchangeRate
    {
        if ($currency === $functional) {
            if ($rate !== null) {
                throw new DomainException('Functional-currency payments cannot contain an exchange rate.');
            }

            return null;
        }

        if ($rate === null || $rate->rate_type !== ExchangeRateType::Accounting || $rate->base_currency_code !== $currency || $rate->quote_currency_code !== $functional) {
            throw new DomainException('Foreign-currency payments require an accounting rate into the functional currency.');
        }

        if ($rate->effective_on->toDateString() > $paidOn) {
            throw new DomainException('A payment cannot use an exchange rate effective after its payment date.');
        }

        return $rate;
    }

    /** @return array<string, mixed> */
    private function line(int $accountId, string $currency, string $amount, bool $debit, ?ExchangeRate $rate, ?SypDenomination $denomination): array
    {
        $line = ['account_id' => $accountId, 'transaction_currency_code' => $currency, 'transaction_debit' => $debit ? $amount : '0', 'transaction_credit' => $debit ? '0' : $amount];

        if ($currency === 'SYP') {
            $line['syp_denomination'] = ($denomination ?? SypDenomination::New)->value;
        }

        if ($rate !== null) {
            $line['exchange_rate_id'] = $rate->id;
        }

        return $line;
    }

    /** @param list<array<string, mixed>> $lines */
    private function appendFxLines(array &$lines, string $gain, string $loss): void
    {
        if (bccomp($gain, '0', 4) > 0) {
            $lines[] = ['account_id' => $this->controls->account(ControlAccountPurpose::RealizedFxGain)->id, 'credit' => $gain];
        }

        if (bccomp($loss, '0', 4) > 0) {
            $lines[] = ['account_id' => $this->controls->account(ControlAccountPurpose::RealizedFxLoss)->id, 'debit' => $loss];
        }
    }

    /** @param list<array<string, mixed>> $lines */
    private function appendFxDifference(array &$lines, string $difference): void
    {
        if (bccomp($difference, '0', 4) > 0) {
            $this->appendFxLines($lines, $difference, '0.0000');
        } elseif (bccomp($difference, '0', 4) < 0) {
            $this->appendFxLines($lines, '0.0000', bcmul($difference, '-1', 4));
        }
    }

    private function authorize(User $actor, ?SettlementDirection $direction = null): void
    {
        if ($actor->can('accounting.payments.manage')) {
            return;
        }

        $invoicePermission = match ($direction) {
            SettlementDirection::Receipt => 'sales.create',
            SettlementDirection::Disbursement => 'purchases.create',
            default => null,
        };

        if ($invoicePermission === null || ! $actor->can($invoicePermission)) {
            throw new DomainException('The user is not authorized to manage accounting payments.');
        }
    }
}

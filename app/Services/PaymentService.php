<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\ExchangeRateType;
use App\Enums\JournalEntryStatus;
use App\Enums\OpenItemType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SettlementDirection;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingControlAccount;
use App\Models\Customer;
use App\Models\DeliveryCompanyCollection;
use App\Models\ExchangeRate;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Models\Supplier;
use App\Models\TreasuryAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaymentService
{
    public function __construct(
        private DocumentNumberService $numbers,
        private AuditService $audit,
        private PaymentAllocationService $allocations,
        private AccountingConfigurationService $configuration,
        private ExchangeRateService $exchangeRates,
        private CurrencyConversionService $conversion,
    ) {}

    /** @return array{functional_rate:?ExchangeRate,settlement_rate:?ExchangeRate,functional_error:?string,settlement_error:?string} */
    public function previewRates(TreasuryAccount $treasuryAccount, string $invoiceCurrency, User $actor, string $paidAt): array
    {
        $paidOn = $this->parsePaidAt($paidAt);
        $functionalRate = null;
        $settlementRate = null;
        $functionalError = null;
        $settlementError = null;

        try {
            $functionalCurrency = $this->configuration->activateForPosting($actor)->functional_currency_code;
            if ($treasuryAccount->currency_code !== $functionalCurrency) {
                $functionalRate = $this->exchangeRates->effectiveRate($treasuryAccount->currency_code, $functionalCurrency, ExchangeRateType::Accounting, $paidOn);
            }
        } catch (DomainException $exception) {
            $functionalError = $exception->getMessage();
        }

        try {
            if ($treasuryAccount->currency_code !== strtoupper($invoiceCurrency)) {
                $settlementRate = $this->exchangeRates->effectiveRate($treasuryAccount->currency_code, strtoupper($invoiceCurrency), ExchangeRateType::Accounting, $paidOn);
            }
        } catch (DomainException $exception) {
            $settlementError = $exception->getMessage();
        }

        return [
            'functional_rate' => $functionalRate,
            'settlement_rate' => $settlementRate,
            'functional_error' => $functionalError,
            'settlement_error' => $settlementError,
        ];
    }

    public function registerInvoicePayment(
        SalesInvoice|PurchaseInvoice $invoice,
        TreasuryAccount $treasuryAccount,
        string $amount,
        PaymentMethod $method,
        User $actor,
        string $paidAt,
        string $idempotencyKey,
        ?SypDenomination $denomination = null,
        ?string $reference = null,
        ?string $notes = null,
    ): Payment {
        $this->authorizeInvoicePayment($invoice, $actor);
        $denomination ??= $treasuryAccount->currency_code === 'SYP' ? SypDenomination::New : null;

        if ($method === PaymentMethod::Credit) {
            throw new DomainException('Credit is not a cash receipt or supplier disbursement method.');
        }

        if (! Str::isUuid($idempotencyKey)) {
            throw new DomainException('A valid payment idempotency key is required.');
        }

        $paidOn = $this->parsePaidAt($paidAt);
        $reference = $reference === null ? null : (trim($reference) ?: null);
        $notes = $notes === null ? null : (trim($notes) ?: null);

        try {
            return DB::transaction(function () use ($invoice, $treasuryAccount, $amount, $method, $actor, $paidAt, $paidOn, $idempotencyKey, $denomination, $reference, $notes): Payment {
                $lockedInvoice = $invoice->newQuery()->lockForUpdate()->findOrFail($invoice->getKey());
                $existing = Payment::query()->with(['settlementPayment.treasuryAccount', 'settlementPayment.allocations'])
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    return $this->assertSameInvoicePayment($existing, $lockedInvoice, $treasuryAccount, $amount, $method, $paidAt, $denomination, $reference, $notes);
                }

                if (SettlementPayment::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                    throw new DomainException('A settlement with this key exists without its operational payment link; reconcile it before retrying.');
                }

                if ($lockedInvoice->status !== DocumentStatus::Posted) {
                    throw new DomainException('Payments are allowed only for posted, non-cancelled invoices.');
                }

                $direction = $lockedInvoice instanceof SalesInvoice ? SettlementDirection::Receipt : SettlementDirection::Disbursement;
                $party = $lockedInvoice instanceof SalesInvoice ? $lockedInvoice->customer : $lockedInvoice->supplier;
                $expectedOpenItemType = $direction === SettlementDirection::Receipt ? OpenItemType::Receivable : OpenItemType::Payable;

                if ($party === null) {
                    throw new DomainException('The invoice has no linked customer or supplier.');
                }

                if ($lockedInvoice->returns()->whereNull('journal_entry_id')->exists()) {
                    throw new DomainException('Historical returns without accounting notes must be reconciled before settlement.');
                }

                $openItem = OpenItem::query()
                    ->where('source_type', $lockedInvoice->getMorphClass())
                    ->where('source_id', $lockedInvoice->getKey())
                    ->where('type', $expectedOpenItemType)
                    ->lockForUpdate()
                    ->first();

                if ($openItem === null) {
                    throw new DomainException('This legacy or unintegrated invoice has no verified accounting receivable/payable. Reconcile it before recording a payment.');
                }

                $recognition = $openItem->recognitionJournalEntry()->lockForUpdate()->first();

                if ($openItem->status === 'cancelled'
                    || $recognition === null
                    || $recognition->status !== JournalEntryStatus::Posted
                    || $recognition->source_type !== $lockedInvoice->getMorphClass()
                    || (string) $recognition->source_id !== (string) $lockedInvoice->getKey()
                    || $recognition->reversal()->exists()
                    || ($lockedInvoice instanceof SalesInvoice && $recognition->posting_type !== SalesInvoiceAccountingService::POSTING_TYPE)
                    || ($lockedInvoice instanceof PurchaseInvoice && $recognition->posting_type !== PurchaseInvoiceAccountingService::POSTING_TYPE)) {
                    throw new DomainException('The invoice accounting recognition is missing, reversed, or inconsistent; payment is blocked.');
                }

                if ($openItem->party_type !== $party->getMorphClass()
                    || (string) $openItem->party_id !== (string) $party->getKey()
                    || $openItem->currency_code !== strtoupper($lockedInvoice->currency)) {
                    throw new DomainException('The accounting open item does not match the invoice party and currency.');
                }

                $this->assertInvoiceProjection($lockedInvoice, $openItem);

                $account = TreasuryAccount::query()->with(['currency', 'ledgerAccount'])->lockForUpdate()->findOrFail($treasuryAccount->id);

                if (! $account->is_active
                    || $account->fund_ownership->value !== 'platform'
                    || ! $account->currency?->is_active
                    || ! $account->ledgerAccount?->is_active
                    || ! $account->ledgerAccount?->is_control_account
                    || $account->ledgerAccount?->children()->exists()) {
                    throw new DomainException('Select an active platform treasury account with a valid active ledger account.');
                }

                $paymentCurrency = $account->currency_code;
                $this->assertMethodMatchesTreasury($method, $account);
                $invoiceCurrency = strtoupper($lockedInvoice->currency);
                $paymentAmount = $this->conversion->amount($amount);
                $paymentDenomination = SypDenomination::forCurrentOperation($paymentCurrency, $denomination);

                if ($paymentCurrency !== 'SYP' && $denomination !== null) {
                    throw new DomainException('A SYP denomination can only be selected for an SYP treasury account.');
                }

                $normalizedPaymentAmount = $paymentCurrency === 'SYP'
                    ? $this->conversion->normalizeSyp($paymentAmount, $paymentDenomination)
                    : $paymentAmount;
                $configuration = $this->configuration->activateForPosting($actor);
                $functionalRate = $paymentCurrency === $configuration->functional_currency_code
                    ? null
                    : $this->exchangeRates->effectiveRate($paymentCurrency, $configuration->functional_currency_code, ExchangeRateType::Accounting, $paidOn);
                $settlementRate = $paymentCurrency === $invoiceCurrency
                    ? null
                    : $this->exchangeRates->effectiveRate($paymentCurrency, $invoiceCurrency, ExchangeRateType::Accounting, $paidOn);
                $documentAmount = $settlementRate === null
                    ? $normalizedPaymentAmount
                    : $this->conversion->convert($normalizedPaymentAmount, $settlementRate->rate);

                if (bccomp($documentAmount, $openItem->outstanding_amount, 4) > 0) {
                    throw new DomainException('The payment exceeds this invoice’s verified outstanding balance; record a separate advance instead.');
                }

                $settlement = $this->allocations->recordPayment(
                    $direction,
                    $party,
                    $account,
                    $paymentAmount,
                    $paidOn,
                    $actor,
                    $idempotencyKey,
                    $functionalRate,
                    $paymentDenomination,
                    $reference,
                );
                $allocationKey = (string) Str::uuid();
                $allocation = $this->allocations->allocate(
                    $settlement,
                    $openItem,
                    $normalizedPaymentAmount,
                    $documentAmount,
                    $paidOn,
                    $actor,
                    $allocationKey,
                    $settlementRate,
                );
                $invoiceAmount = $this->originalInvoiceAmount($invoiceCurrency, $documentAmount, $openItem->syp_denomination);
                $newPaidTotal = bcadd((string) $lockedInvoice->paid_total, $invoiceAmount, 4);

                if (bccomp($newPaidTotal, (string) $lockedInvoice->grand_total, 4) > 0) {
                    throw new DomainException('The resulting invoice balance would be negative.');
                }

                $payment = $lockedInvoice->payments()->create([
                    'payment_number' => $this->numbers->next('payment', 'PAY'),
                    'direction' => $direction === SettlementDirection::Receipt ? 'incoming' : 'outgoing',
                    'method' => $method,
                    'status' => PaymentStatus::Completed,
                    'currency' => $paymentCurrency,
                    'amount' => $paymentAmount,
                    'reference' => $reference,
                    'idempotency_key' => $idempotencyKey,
                    'settlement_payment_id' => $settlement->id,
                    'paid_at' => CarbonImmutable::parse($paidAt),
                    'created_by' => $actor->id,
                    'notes' => $notes,
                ]);
                $returnedTotal = (string) $lockedInvoice->returns()->where('status', DocumentStatus::Posted->value)->sum('total');
                $discountTotal = $lockedInvoice instanceof SalesInvoice
                    ? (string) $lockedInvoice->discounts()->where('status', DocumentStatus::Posted->value)->sum('amount')
                    : '0.0000';
                $netInvoiceTotal = bcsub(bcsub((string) $lockedInvoice->grand_total, $returnedTotal, 4), $discountTotal, 4);
                $paymentStatus = bccomp($newPaidTotal, $netInvoiceTotal, 4) >= 0
                    ? PaymentStatus::Paid
                    : PaymentStatus::PartiallyPaid;
                $lockedInvoice->update(['paid_total' => $newPaidTotal, 'payment_status' => $paymentStatus]);
                if ($lockedInvoice instanceof SalesInvoice && $lockedInvoice->order_id !== null) {
                    $lockedInvoice->order()->update(['payment_status' => $paymentStatus]);
                }
                $this->audit->record('payment.integrated_with_settlement', $payment, $actor, newValues: [
                    'settlement_payment_id' => $settlement->id,
                    'allocation_id' => $allocation->id,
                    'treasury_account_id' => $account->id,
                    'currency' => $paymentCurrency,
                    'amount' => $paymentAmount,
                    'invoice_amount' => $invoiceAmount,
                    'reference' => $reference,
                ], request: request());

                return $payment->load(['settlementPayment.treasuryAccount', 'settlementPayment.allocations']);
            }, attempts: 3);
        } catch (QueryException $exception) {
            $existing = Payment::query()->with(['settlementPayment.treasuryAccount', 'settlementPayment.allocations'])
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $this->assertSameInvoicePayment($existing, $invoice, $treasuryAccount, $amount, $method, $paidAt, $denomination, $reference, $notes);
            }

            throw $exception;
        }
    }

    public function recordAdvance(
        Customer|Supplier $party,
        TreasuryAccount $treasuryAccount,
        string $amount,
        PaymentMethod $method,
        User $actor,
        string $paidAt,
        string $idempotencyKey,
        ?SypDenomination $denomination = null,
        ?string $reference = null,
        ?string $notes = null,
    ): Payment {
        $direction = $party instanceof Customer ? SettlementDirection::Receipt : SettlementDirection::Disbursement;

        if ($method === PaymentMethod::Credit) {
            throw new DomainException('Credit is not an actual customer receipt or supplier disbursement.');
        }

        $this->authorizePartyPayment($direction, $actor);
        if (! Str::isUuid($idempotencyKey)) {
            throw new DomainException('A valid payment idempotency key is required.');
        }

        $paidOn = $this->parsePaidAt($paidAt);
        $reference = $reference === null ? null : (trim($reference) ?: null);
        $notes = $notes === null ? null : (trim($notes) ?: null);
        $account = TreasuryAccount::query()->with(['currency', 'ledgerAccount'])->findOrFail($treasuryAccount->id);
        $currency = $account->currency_code;
        $denomination ??= $currency === 'SYP' ? SypDenomination::New : null;
        $functionalCurrency = $this->configuration->activateForPosting($actor)->functional_currency_code;
        $rate = $currency === $functionalCurrency
            ? null
            : $this->exchangeRates->effectiveRate($currency, $functionalCurrency, ExchangeRateType::Accounting, $paidOn);
        $existing = Payment::query()->with(['settlementPayment.treasuryAccount'])
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return $this->assertSameAdvance($existing, $party, $account, $amount, $method, $paidAt, $denomination, $reference, $notes);
        }
        $denomination = SypDenomination::forCurrentOperation($currency, $denomination);

        try {
            return DB::transaction(function () use ($party, $account, $amount, $method, $actor, $paidAt, $paidOn, $idempotencyKey, $denomination, $reference, $notes, $direction, $rate, $currency): Payment {
                $this->assertMethodMatchesTreasury($method, TreasuryAccount::query()->lockForUpdate()->findOrFail($account->id));
                if (SettlementPayment::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                    throw new DomainException('A settlement with this key exists without its operational payment link; reconcile it before retrying.');
                }

                $settlement = $this->allocations->recordPayment($direction, $party, $account, $amount, $paidOn, $actor, $idempotencyKey, $rate, $denomination, $reference);
                $payment = Payment::query()->create([
                    'payable_type' => $party->getMorphClass(),
                    'payable_id' => $party->getKey(),
                    'payment_number' => $this->numbers->next('payment', 'PAY'),
                    'direction' => $direction === SettlementDirection::Receipt ? 'incoming' : 'outgoing',
                    'method' => $method,
                    'status' => PaymentStatus::Completed,
                    'currency' => $currency,
                    'amount' => $settlement->original_amount,
                    'reference' => $reference,
                    'idempotency_key' => $idempotencyKey,
                    'settlement_payment_id' => $settlement->id,
                    'paid_at' => CarbonImmutable::parse($paidAt),
                    'created_by' => $actor->id,
                    'notes' => $notes,
                ]);
                $this->audit->record('payment.advance_recorded', $payment, $actor, newValues: [
                    'settlement_payment_id' => $settlement->id,
                    'party_type' => $party->getMorphClass(),
                    'party_id' => $party->getKey(),
                    'amount' => $settlement->original_amount,
                    'currency' => $currency,
                    'unapplied_amount' => $settlement->unapplied_amount,
                ], request: request());

                return $payment->load('settlementPayment.treasuryAccount');
            }, attempts: 3);
        } catch (QueryException $exception) {
            $existing = Payment::query()->with('settlementPayment.treasuryAccount')
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $this->assertSameAdvance($existing, $party, $account, $amount, $method, $paidAt, $denomination, $reference, $notes);
            }

            if (SettlementPayment::query()->where('idempotency_key', $idempotencyKey)->exists()) {
                throw new DomainException('A settlement with this key exists without its operational payment link; reconcile it before retrying.', previous: $exception);
            }

            throw $exception;
        }
    }

    /**
     * @param  list<array{open_item:OpenItem,payment_amount:string,document_amount:string,idempotency_key:string,settlement_rate?:ExchangeRate|null}>  $allocations
     * @return list<PaymentAllocation>
     */
    public function allocateAdvance(SettlementPayment $payment, array $allocations, string $allocatedOn, User $actor): array
    {
        if ($allocations === []) {
            throw new DomainException('Select at least one eligible receivable or payable to allocate.');
        }

        return DB::transaction(function () use ($payment, $allocations, $allocatedOn, $actor): array {
            $lockedPayment = SettlementPayment::query()->lockForUpdate()->findOrFail($payment->id);
            $direction = $lockedPayment->direction;
            $this->authorizePartyPayment($direction, $actor);

            if ($lockedPayment->fund_ownership->value !== 'platform' || ! in_array($lockedPayment->status, ['posted', 'partially_applied'], true)) {
                throw new DomainException('Only active platform-owned unapplied advances can be allocated.');
            }

            $party = $lockedPayment->party;
            $expectedPartyClass = $direction === SettlementDirection::Receipt ? Customer::class : Supplier::class;
            $operationalPayment = $lockedPayment->operationalPayment;

            if (! $party instanceof $expectedPartyClass || $operationalPayment === null
                || $operationalPayment->payable_type !== $party->getMorphClass()
                || (string) $operationalPayment->payable_id !== (string) $party->getKey()) {
                throw new DomainException('The advance has no consistent operational payment and customer/supplier link.');
            }

            $openItemIds = collect($allocations)->map(fn (array $allocation): int => $allocation['open_item']->id)->unique()->sort()->values();
            $openItems = OpenItem::query()->whereKey($openItemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $invoices = [];

            foreach ($allocations as $allocation) {
                $openItem = $openItems->get($allocation['open_item']->id);
                $invoice = $openItem?->source;
                $isEligibleInvoice = ($direction === SettlementDirection::Receipt && $invoice instanceof SalesInvoice)
                    || ($direction === SettlementDirection::Disbursement && $invoice instanceof PurchaseInvoice);

                if (! $isEligibleInvoice || $openItem->party_type !== $party->getMorphClass()
                    || (string) $openItem->party_id !== (string) $party->getKey()
                    || $invoice->status !== DocumentStatus::Posted) {
                    throw new DomainException('An advance can only be allocated to a posted invoice for the same customer or supplier.');
                }

                $invoice = $invoice->newQuery()->lockForUpdate()->findOrFail($invoice->id);
                $this->assertInvoiceProjection($invoice, $openItem);
                $invoices[$openItem->id] = $invoice;
            }

            $results = $this->allocations->allocateMany($lockedPayment, $allocations, $allocatedOn, $actor);

            foreach ($invoices as $openItemId => $invoice) {
                [$netInvoiceTotal, $paidTotal] = $this->invoiceProjection($invoice, OpenItem::query()->findOrFail($openItemId));
                $status = bccomp($paidTotal, '0', 4) === 0
                    ? PaymentStatus::Unpaid
                    : (bccomp($paidTotal, $netInvoiceTotal, 4) >= 0 ? PaymentStatus::Paid : PaymentStatus::PartiallyPaid);
                $invoice->update(['paid_total' => $paidTotal, 'payment_status' => $status]);
                if ($invoice instanceof SalesInvoice && $invoice->order_id !== null) {
                    $invoice->order()->update(['payment_status' => $status]);
                }
            }

            return $results;
        }, attempts: 3);
    }

    private function assertMethodMatchesTreasury(PaymentMethod $method, TreasuryAccount $account): void
    {
        if (AccountingControlAccount::query()->where('account_id', $account->ledger_account_id)->exists()
            || AccountingAccountMapping::query()->where('account_id', $account->ledger_account_id)->exists()) {
            throw new DomainException('حساب الخزينة متداخل مع دفتر رقابي آخر؛ يلزم تصحيح الربط والمطابقة قبل الدفع.');
        }
        $type = match ($method) {
            PaymentMethod::Cash => TreasuryAccountType::Cashbox,
            PaymentMethod::Card, PaymentMethod::BankTransfer => TreasuryAccountType::Bank,
            PaymentMethod::Wallet, PaymentMethod::ShamCash => TreasuryAccountType::Wallet,
            PaymentMethod::CashOnDelivery => TreasuryAccountType::Courier,
            default => null,
        };
        if ($type === null || $account->type !== $type) {
            throw new DomainException('طريقة الدفع لا تتوافق مع نوع الخزينة المختارة.');
        }
    }

    /**
     * Kept to fail safely for old callers; invoice payments must use the integrated settlement workflow.
     */
    public function register(
        SalesInvoice|PurchaseInvoice $invoice,
        string $amount,
        PaymentMethod $method,
        User $actor,
        string $paidAt,
        ?string $reference = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): Payment {
        throw new DomainException('This legacy payment path is disabled. Select a treasury account and use the integrated settlement workflow.');
    }

    public function refundSale(
        SalesInvoice $invoice,
        string $amount,
        PaymentMethod $method,
        User $actor,
        string $paidAt,
        ?string $reference = null,
        ?string $notes = null,
        ?string $idempotencyKey = null,
    ): Payment {
        throw new DomainException('Actual customer refunds are disabled until the approved credit-note and cash-refund workflow is implemented.');
    }

    private function assertSameInvoicePayment(
        Payment $payment,
        SalesInvoice|PurchaseInvoice $invoice,
        TreasuryAccount $treasuryAccount,
        string $amount,
        PaymentMethod $method,
        string $paidAt,
        ?SypDenomination $denomination,
        ?string $reference,
        ?string $notes,
    ): Payment {
        $settlement = $payment->settlementPayment;
        $allocation = $settlement?->allocations->first();
        $expectedDirection = $invoice instanceof SalesInvoice ? 'incoming' : 'outgoing';
        $expectedCurrency = strtoupper($treasuryAccount->currency_code);
        $normalizedAmount = $this->conversion->amount($amount);

        if ($settlement === null
            || $payment->payable_type !== $invoice->getMorphClass()
            || (string) $payment->payable_id !== (string) $invoice->getKey()
            || $payment->direction !== $expectedDirection
            || $payment->method !== $method
            || $payment->currency !== $expectedCurrency
            || bccomp($payment->amount, $normalizedAmount, 4) !== 0
            || $payment->reference !== $reference
            || $payment->notes !== $notes
            || $payment->paid_at?->toDateTimeString() !== CarbonImmutable::parse($paidAt)->toDateTimeString()
            || (string) $settlement->treasury_account_id !== (string) $treasuryAccount->id
            || $settlement->syp_denomination !== ($expectedCurrency === 'SYP' ? $denomination : null)
            || $settlement->status === 'reversed'
            || $allocation === null
            || $settlement->allocations->count() !== 1
            || $allocation->open_item_id === null
            || $allocation->openItem?->source_type !== $invoice->getMorphClass()
            || (string) $allocation->openItem?->source_id !== (string) $invoice->getKey()
            || $settlement->direction->value !== ($invoice instanceof SalesInvoice ? 'receipt' : 'disbursement')
            || $settlement->party_type !== ($invoice instanceof SalesInvoice ? $invoice->customer?->getMorphClass() : $invoice->supplier?->getMorphClass())
            || (string) $settlement->party_id !== (string) ($invoice instanceof SalesInvoice ? $invoice->customer_id : $invoice->supplier_id)) {
            throw new DomainException('The payment idempotency key was reused with different data or points to an incomplete/reversed payment.');
        }

        return $payment;
    }

    private function assertSameAdvance(
        Payment $payment,
        Customer|Supplier $party,
        TreasuryAccount $treasuryAccount,
        string $amount,
        PaymentMethod $method,
        string $paidAt,
        ?SypDenomination $denomination,
        ?string $reference,
        ?string $notes,
    ): Payment {
        $settlement = $payment->settlementPayment;

        if ($settlement === null
            || $payment->payable_type !== $party->getMorphClass()
            || (string) $payment->payable_id !== (string) $party->getKey()
            || $payment->direction !== ($party instanceof Customer ? 'incoming' : 'outgoing')
            || $payment->method !== $method
            || $payment->currency !== $treasuryAccount->currency_code
            || bccomp($payment->amount, $this->conversion->amount($amount), 4) !== 0
            || $payment->reference !== $reference
            || $payment->notes !== $notes
            || $payment->paid_at?->toDateTimeString() !== CarbonImmutable::parse($paidAt)->toDateTimeString()
            || (string) $settlement->treasury_account_id !== (string) $treasuryAccount->id
            || $settlement->syp_denomination !== ($treasuryAccount->currency_code === 'SYP' ? $denomination : null)
            || $settlement->direction !== ($party instanceof Customer ? SettlementDirection::Receipt : SettlementDirection::Disbursement)
            || $settlement->party_type !== $party->getMorphClass()
            || (string) $settlement->party_id !== (string) $party->getKey()
            || bccomp($settlement->original_amount, $this->conversion->amount($amount), 4) !== 0
            || $settlement->status === 'reversed'
            || $settlement->allocations()->exists()) {
            throw new DomainException('The payment idempotency key was reused with different advance data.');
        }

        return $payment;
    }

    public function assertInvoiceBalance(SalesInvoice|PurchaseInvoice $invoice): OpenItem
    {
        $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)
            ->where('type', $invoice instanceof SalesInvoice ? OpenItemType::Receivable : OpenItemType::Payable)->lockForUpdate()->first();
        $recognition = $item?->recognitionJournalEntry;
        if ($invoice->status !== DocumentStatus::Posted || $item === null || $recognition?->status !== JournalEntryStatus::Posted
            || $recognition->posting_type !== ($invoice instanceof SalesInvoice ? SalesInvoiceAccountingService::POSTING_TYPE : PurchaseInvoiceAccountingService::POSTING_TYPE)
            || $item->syp_denomination !== $invoice->syp_denomination
            || $recognition->source_type !== $invoice->getMorphClass() || (string) $recognition->source_id !== (string) $invoice->id
            || $recognition->reversal()->exists() || $item->status === 'cancelled'
            || $item->currency_code !== $invoice->currency || (int) $item->party_id !== (int) ($invoice instanceof SalesInvoice ? $invoice->customer_id : $invoice->supplier_id)
            || $item->party_type !== ($invoice instanceof SalesInvoice ? $invoice->customer?->getMorphClass() : $invoice->supplier?->getMorphClass())) {
            throw new DomainException('لا توجد ذمة معتمدة ومتطابقة مع الفاتورة؛ راجع التسوية قبل التحصيل.');
        }
        $this->assertInvoiceProjection($invoice, $item);

        return $item;
    }

    public function assertInvoiceProjection(SalesInvoice|PurchaseInvoice $invoice, OpenItem $openItem): void
    {
        [$netInvoiceTotal, $expectedPaid] = $this->invoiceProjection($invoice, $openItem);

        if (bccomp($expectedPaid, (string) $invoice->paid_total, 4) !== 0) {
            throw new DomainException('Operational paid/refunded totals do not reconcile to the accounting open item; reconcile legacy history before payment.');
        }

        $expectedStatus = bccomp($expectedPaid, '0', 4) === 0
            ? PaymentStatus::Unpaid
            : (bccomp($expectedPaid, $netInvoiceTotal, 4) >= 0 ? PaymentStatus::Paid : PaymentStatus::PartiallyPaid);

        if ($invoice->payment_status !== $expectedStatus) {
            throw new DomainException('The invoice payment status does not reconcile to its accounting open item.');
        }

        if ($invoice->payments()->whereNull('settlement_payment_id')
            ->whereNotIn('id', DeliveryCompanyCollection::query()->whereNotNull('payment_id')->select('payment_id'))->exists()) {
            throw new DomainException('Legacy payments are not integrated with treasury/accounting. Reconcile them before any new settlement.');
        }
    }

    /** @return array{string, string} */
    private function invoiceProjection(SalesInvoice|PurchaseInvoice $invoice, OpenItem $openItem): array
    {
        $currencyCode = strtoupper($invoice->currency);
        $outstandingInInvoiceCurrency = $this->originalInvoiceAmount($currencyCode, (string) $openItem->outstanding_amount, $openItem->syp_denomination);
        $returnedTotal = '0.0000';
        $returnCredit = '0.0000';
        foreach ($invoice->returns()->where('status', DocumentStatus::Posted->value)->get() as $return) {
            if ($return->journal_entry_id === null) {
                throw new DomainException('A posted return lacks its accounting note.');
            }
            $returnedTotal = bcadd($returnedTotal, (string) $return->total, 4);
            $returnCredit = bcadd($returnCredit, $this->originalInvoiceAmount($currencyCode,
                (string) ($invoice instanceof SalesInvoice ? $return->refund_liability : $return->reimbursement_due), $openItem->syp_denomination), 4);
        }
        $discountTotal = '0.0000';
        if ($invoice instanceof SalesInvoice) {
            foreach ($invoice->discounts()->with('journalEntry')->where('status', DocumentStatus::Posted->value)->get() as $discount) {
                $entry = $discount->journalEntry;
                if ($entry === null || $entry->status !== JournalEntryStatus::Posted
                    || $entry->source_type !== $discount->getMorphClass()
                    || (string) $entry->source_id !== (string) $discount->id
                    || $entry->posting_type !== 'sales_invoice.discount_credit_note'
                    || $entry->reversal()->exists()) {
                    throw new DomainException('A posted discount lacks its accounting note.');
                }
                $discountTotal = bcadd($discountTotal, (string) $discount->amount, 4);
            }
        }
        $netInvoiceTotal = bcsub(bcsub((string) $invoice->grand_total, $returnedTotal, 4), $discountTotal, 4);
        $expectedPaid = bcadd(bcsub($netInvoiceTotal, $outstandingInInvoiceCurrency, 4), $returnCredit, 4);

        return [$netInvoiceTotal, $expectedPaid];
    }

    private function originalInvoiceAmount(string $currencyCode, string $normalizedAmount, ?SypDenomination $denomination): string
    {
        if ($currencyCode === 'SYP' && $denomination === SypDenomination::Old) {
            return bcmul($normalizedAmount, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4);
        }

        return $normalizedAmount;
    }

    private function authorizeInvoicePayment(SalesInvoice|PurchaseInvoice $invoice, User $actor): void
    {
        $permission = $invoice instanceof SalesInvoice ? 'sales.create' : 'purchases.create';

        if (! $actor->can($permission) && ! $actor->can('accounting.payments.manage')) {
            throw new DomainException('The user is not authorized to record this invoice payment.');
        }
    }

    private function authorizePartyPayment(SettlementDirection $direction, User $actor): void
    {
        $permission = $direction === SettlementDirection::Receipt ? 'sales.create' : 'purchases.create';

        if (! $actor->can($permission) && ! $actor->can('accounting.payments.manage')) {
            throw new DomainException('The user is not authorized to record this customer/supplier advance.');
        }
    }

    private function parsePaidAt(string $paidAt): string
    {
        try {
            return CarbonImmutable::parse($paidAt)->toDateString();
        } catch (\Throwable $exception) {
            throw new DomainException('Enter a valid payment date.', previous: $exception);
        }
    }
}

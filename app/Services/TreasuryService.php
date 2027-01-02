<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FundOwnership;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Enums\TreasuryMovementType;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingControlAccount;
use App\Models\DeliveryCompanySettlement;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PurchaseReturn;
use App\Models\SalesReturn;
use App\Models\SettlementPayment;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TreasuryService
{
    public function __construct(
        private AccountingPostingService $posting,
        private AccountingConfigurationService $configuration,
        private AccountingControlAccountService $controls,
        private CurrencyConversionService $conversion,
        private ExchangeRateService $exchangeRates,
        private AuditService $audit,
    ) {}

    public function createAccount(
        string $name,
        TreasuryAccountType $type,
        FundOwnership $ownership,
        string $currencyCode,
        Account $ledgerAccount,
        User $actor,
    ): TreasuryAccount {
        $this->authorize($actor, 'accounting.treasury.configure');

        if ($ledgerAccount->type !== AccountType::Asset || ! $ledgerAccount->is_control_account || ! $ledgerAccount->is_active || $ledgerAccount->children()->exists()) {
            throw new DomainException('A treasury account requires an active leaf asset control account.');
        }

        $currencyCode = strtoupper(trim($currencyCode));

        if (! DB::table('currencies')->where('code', $currencyCode)->where('is_active', true)->exists()) {
            throw new DomainException('A treasury account requires an active configured currency.');
        }

        return DB::transaction(function () use ($name, $type, $ownership, $currencyCode, $ledgerAccount, $actor): TreasuryAccount {
            Account::query()->whereKey($ledgerAccount->id)->lockForUpdate()->firstOrFail();
            if (AccountingControlAccount::query()->where('account_id', $ledgerAccount->id)->exists()
                || AccountingAccountMapping::query()->where('account_id', $ledgerAccount->id)->exists()) {
                throw new DomainException('لا يمكن ربط الخزينة بحساب مرتبط بالذمم أو المخزون أو غرض محاسبي آخر.');
            }

            return TreasuryAccount::query()->create([
                'name' => trim($name),
                'type' => $type,
                'fund_ownership' => $ownership,
                'currency_code' => $currencyCode,
                'ledger_account_id' => $ledgerAccount->id,
                'created_by' => $actor->id,
            ]);
        }, attempts: 3);
    }

    public function deposit(
        TreasuryAccount $treasuryAccount,
        string $amount,
        string $date,
        Account $offsetAccount,
        User $actor,
        string $idempotencyKey,
        ?ExchangeRate $exchangeRate = null,
        ?SypDenomination $denomination = null,
        ?string $description = null,
        ?Model $source = null,
        ?string $offsetFunctionalAmount = null,
        ?string $offsetCurrencyCode = null,
        ?string $offsetOriginalAmount = null,
    ): TreasuryMovement {
        return $this->cashMovement($treasuryAccount, TreasuryMovementType::Deposit, 'in', $amount, $date, $offsetAccount, $actor, $idempotencyKey, $exchangeRate, $denomination, $description, $source, $offsetFunctionalAmount, $offsetCurrencyCode, $offsetOriginalAmount);
    }

    public function withdraw(
        TreasuryAccount $treasuryAccount,
        string $amount,
        string $date,
        Account $offsetAccount,
        User $actor,
        string $idempotencyKey,
        ?SypDenomination $denomination = null,
        ?string $description = null,
        ?Model $source = null,
        ?string $offsetFunctionalAmount = null,
        ?string $offsetCurrencyCode = null,
        ?string $offsetOriginalAmount = null,
    ): TreasuryMovement {
        return $this->cashMovement($treasuryAccount, TreasuryMovementType::Withdrawal, 'out', $amount, $date, $offsetAccount, $actor, $idempotencyKey, null, $denomination, $description, $source, $offsetFunctionalAmount, $offsetCurrencyCode, $offsetOriginalAmount);
    }

    /** @return array{out:TreasuryMovement,in:TreasuryMovement} */
    public function transfer(
        TreasuryAccount $source,
        TreasuryAccount $destination,
        string $amount,
        string $date,
        User $actor,
        string $idempotencyKey,
        ?string $description = null,
    ): array {
        $this->authorize($actor, 'accounting.treasury.manage');

        if ($source->currency_code !== $destination->currency_code || $source->fund_ownership !== $destination->fund_ownership) {
            throw new DomainException('Internal transfers require matching currencies and fund ownership.');
        }

        return DB::transaction(function () use ($source, $destination, $amount, $date, $actor, $idempotencyKey, $description): array {
            $existing = $this->existingMovement($idempotencyKey, TreasuryMovementType::TransferOut, $source, $amount, $date);

            if ($existing !== null) {
                $incoming = TreasuryMovement::query()->where('transfer_group', $existing->transfer_group)->where('type', TreasuryMovementType::TransferIn)->first();

                if ($incoming === null || $incoming->treasury_account_id !== $destination->id) {
                    throw new DomainException('مفتاح التحويل مستخدم لحركة مختلفة أو غير مكتملة؛ راجع سجل الخزينة.');
                }

                return ['out' => $existing, 'in' => $incoming];
            }

            [$lockedSource, $lockedDestination] = $this->lockAccounts($source, $destination);
            $normalized = $this->conversion->amount($amount);
            $this->assertAvailable($lockedSource, $normalized);
            $functional = $this->conversion->proportion($normalized, $lockedSource->balance, $lockedSource->functional_balance);
            $rate = $this->derivedRate($lockedSource, $normalized, $functional, $date, $actor, 'Internal treasury transfer carrying rate');
            $group = (string) Str::uuid();
            $out = $this->draftMovement($lockedSource, TreasuryMovementType::TransferOut, 'out', $normalized, $normalized, $date, $actor, $idempotencyKey, SypDenomination::New, $description, $group);
            $lines = [
                $this->journalLine($lockedDestination->ledger_account_id, $lockedDestination->currency_code, $normalized, true, $rate, SypDenomination::New),
                $this->journalLine($lockedSource->ledger_account_id, $lockedSource->currency_code, $normalized, false, $rate, SypDenomination::New),
            ];
            $entry = $this->posting->post($out, 'treasury.transfer', $date, $description ?: 'Internal treasury transfer', $lines, $actor, $idempotencyKey, allowControlAccountPosting: true);
            $this->applyBalance($lockedSource, 'out', $normalized, $functional);
            $this->applyBalance($lockedDestination, 'in', $normalized, $functional);
            $this->finalizeMovement($out, $entry->id, $functional, $lockedSource, $rate);
            $in = TreasuryMovement::query()->create([
                'treasury_account_id' => $lockedDestination->id,
                'type' => TreasuryMovementType::TransferIn,
                'direction' => 'in',
                'original_amount' => $normalized,
                'normalized_amount' => $normalized,
                'functional_amount' => $functional,
                'balance_after' => $lockedDestination->balance,
                'functional_balance_after' => $lockedDestination->functional_balance,
                'syp_denomination' => $lockedDestination->currency_code === 'SYP' ? SypDenomination::New : null,
                'exchange_rate_id' => $rate?->id,
                'exchange_rate_snapshot' => $rate?->rate,
                'journal_entry_id' => $entry->id,
                'source_type' => $out->getMorphClass(),
                'source_id' => $out->id,
                'transfer_group' => $group,
                'idempotency_key' => (string) Str::uuid(),
                'occurred_on' => $date,
                'created_by' => $actor->id,
                'description' => $description,
                'status' => 'posted',
            ]);
            $this->audit->record('treasury.transferred', $out, $actor, newValues: [
                'destination_treasury_account_id' => $lockedDestination->id,
                'amount' => $normalized,
                'currency' => $lockedSource->currency_code,
                'transfer_group' => $group,
            ], request: request());

            return ['out' => $out->refresh(), 'in' => $in];
        }, attempts: 3);
    }

    /** @return array{out:TreasuryMovement,in:TreasuryMovement,realized_fx_gain:string,realized_fx_loss:string} */
    public function exchange(
        TreasuryAccount $source,
        TreasuryAccount $destination,
        string $sourceAmount,
        string $destinationAmount,
        string $date,
        User $actor,
        string $idempotencyKey,
        ?ExchangeRate $destinationRate = null,
        ?SypDenomination $sourceDenomination = null,
        ?SypDenomination $destinationDenomination = null,
    ): array {
        $this->authorize($actor, 'accounting.treasury.manage');

        $sourceDenomination ??= $source->currency_code === 'SYP' ? SypDenomination::New : null;
        $destinationDenomination ??= $destination->currency_code === 'SYP' ? SypDenomination::New : null;
        if ($source->currency_code === $destination->currency_code || $source->fund_ownership !== $destination->fund_ownership) {
            throw new DomainException('Currency exchange requires different currencies with matching fund ownership.');
        }

        return DB::transaction(function () use ($source, $destination, $sourceAmount, $destinationAmount, $date, $actor, $idempotencyKey, $destinationRate, $sourceDenomination, $destinationDenomination): array {
            $existing = $this->existingMovement($idempotencyKey, TreasuryMovementType::ExchangeOut, $source, $sourceAmount, $date);

            if ($existing !== null) {
                $incoming = TreasuryMovement::query()->where('transfer_group', $existing->transfer_group)->where('type', TreasuryMovementType::ExchangeIn)->first();

                if ($incoming === null || $incoming->treasury_account_id !== $destination->id || bccomp($incoming->original_amount, $destinationAmount, 4) !== 0) {
                    throw new DomainException('مفتاح الصرف مستخدم لحركة مختلفة أو غير مكتملة؛ راجع سجل الخزينة.');
                }

                $gainAccountId = AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::RealizedFxGain)->value('account_id');
                $lossAccountId = AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::RealizedFxLoss)->value('account_id');
                $gain = $gainAccountId === null ? '0.0000' : ($existing->journalEntry?->lines()->where('account_id', $gainAccountId)->value('credit') ?? '0.0000');
                $loss = $lossAccountId === null ? '0.0000' : ($existing->journalEntry?->lines()->where('account_id', $lossAccountId)->value('debit') ?? '0.0000');

                return ['out' => $existing, 'in' => $incoming, 'realized_fx_gain' => bcadd((string) $gain, '0', 4), 'realized_fx_loss' => bcadd((string) $loss, '0', 4)];
            }

            [$lockedSource, $lockedDestination] = $this->lockAccounts($source, $destination);
            $sourceDenomination = SypDenomination::forCurrentOperation($lockedSource->currency_code, $sourceDenomination);
            $destinationDenomination = SypDenomination::forCurrentOperation($lockedDestination->currency_code, $destinationDenomination);
            $sourceNormalized = $this->normalizedAmount($lockedSource->currency_code, $sourceAmount, $sourceDenomination);
            $destinationNormalized = $this->normalizedAmount($lockedDestination->currency_code, $destinationAmount, $destinationDenomination);
            $this->assertAvailable($lockedSource, $sourceNormalized);
            $sourceFunctional = $this->conversion->proportion($sourceNormalized, $lockedSource->balance, $lockedSource->functional_balance);
            $sourceRate = $this->derivedRate($lockedSource, $sourceNormalized, $sourceFunctional, $date, $actor, 'Currency exchange source carrying rate');
            $destinationFunctional = $this->functionalAmount($lockedDestination->currency_code, $destinationNormalized, $destinationRate, $actor);
            $difference = bcsub($destinationFunctional, $sourceFunctional, 4);
            $gain = bccomp($difference, '0', 4) > 0 ? $difference : '0.0000';
            $loss = bccomp($difference, '0', 4) < 0 ? bcmul($difference, '-1', 4) : '0.0000';
            $group = (string) Str::uuid();
            $out = $this->draftMovement($lockedSource, TreasuryMovementType::ExchangeOut, 'out', $sourceAmount, $sourceNormalized, $date, $actor, $idempotencyKey, $sourceDenomination, 'Controlled currency exchange', $group);
            $lines = [
                $this->journalLine($lockedDestination->ledger_account_id, $lockedDestination->currency_code, $destinationAmount, true, $destinationRate, $destinationDenomination),
                $this->journalLine($lockedSource->ledger_account_id, $lockedSource->currency_code, $sourceAmount, false, $sourceRate, $sourceDenomination),
            ];
            $this->appendFxLine($lines, $gain, $loss);
            $entry = $this->posting->post($out, 'treasury.exchange', $date, 'Controlled currency exchange', $lines, $actor, $idempotencyKey, allowControlAccountPosting: true);
            $this->applyBalance($lockedSource, 'out', $sourceNormalized, $sourceFunctional);
            $this->applyBalance($lockedDestination, 'in', $destinationNormalized, $destinationFunctional);
            $this->finalizeMovement($out, $entry->id, $sourceFunctional, $lockedSource, $sourceRate);
            $in = TreasuryMovement::query()->create([
                'treasury_account_id' => $lockedDestination->id, 'type' => TreasuryMovementType::ExchangeIn, 'direction' => 'in',
                'original_amount' => $destinationAmount,
                'normalized_amount' => $destinationNormalized, 'functional_amount' => $destinationFunctional,
                'balance_after' => $lockedDestination->balance, 'functional_balance_after' => $lockedDestination->functional_balance,
                'syp_denomination' => $destinationDenomination, 'exchange_rate_id' => $destinationRate?->id,
                'exchange_rate_snapshot' => $destinationRate?->rate, 'journal_entry_id' => $entry->id,
                'source_type' => $out->getMorphClass(), 'source_id' => $out->id, 'transfer_group' => $group,
                'idempotency_key' => (string) Str::uuid(), 'occurred_on' => $date, 'created_by' => $actor->id,
                'description' => 'Controlled currency exchange', 'status' => 'posted',
            ]);
            $this->audit->record('treasury.currency_exchanged', $out, $actor, newValues: [
                'destination_treasury_account_id' => $lockedDestination->id,
                'source_amount' => $sourceAmount,
                'destination_amount' => $destinationAmount,
                'realized_fx_gain' => $gain,
                'realized_fx_loss' => $loss,
                'transfer_group' => $group,
            ], request: request());

            return ['out' => $out->refresh(), 'in' => $in, 'realized_fx_gain' => $gain, 'realized_fx_loss' => $loss];
        }, attempts: 3);
    }

    /** @return array{balance_matches_movements:bool,functional_balance_matches_movements:bool,ledger_matches_functional_balance:bool,ledger_balance:string} */
    public function reconcile(TreasuryAccount $account): array
    {
        $account = TreasuryAccount::query()->findOrFail($account->id);
        $movementBalance = TreasuryMovement::query()->where('treasury_account_id', $account->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN normalized_amount ELSE -normalized_amount END), 0) AS total")
            ->value('total');
        $movementFunctional = TreasuryMovement::query()->where('treasury_account_id', $account->id)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN functional_amount ELSE -functional_amount END), 0) AS total")
            ->value('total');
        $revaluationFunctional = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.account_id', $account->ledger_account_id)
            ->where('journal_entries.status', 'posted')
            ->where('journal_entries.posting_type', 'like', 'period.fx_revaluation.%')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) AS total')
            ->value('total');
        $ledgerBalance = DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.account_id', $account->ledger_account_id)
            ->where('journal_entries.status', 'posted')
            ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) AS total')
            ->value('total');

        return [
            'balance_matches_movements' => bccomp((string) $movementBalance, $account->balance, 4) === 0,
            'functional_balance_matches_movements' => bccomp(bcadd((string) $movementFunctional, (string) $revaluationFunctional, 4), $account->functional_balance, 4) === 0,
            'ledger_matches_functional_balance' => bccomp((string) $ledgerBalance, $account->functional_balance, 4) === 0,
            'ledger_balance' => bcadd((string) $ledgerBalance, '0', 4),
        ];
    }

    private function cashMovement(TreasuryAccount $account, TreasuryMovementType $type, string $direction, string $amount, string $date, Account $offsetAccount, User $actor, string $idempotencyKey, ?ExchangeRate $rate, ?SypDenomination $denomination, ?string $description, ?Model $source = null, ?string $offsetFunctionalAmount = null, ?string $offsetCurrencyCode = null, ?string $offsetOriginalAmount = null): TreasuryMovement
    {
        $this->authorize($actor, 'accounting.treasury.manage');

        return DB::transaction(function () use ($account, $type, $direction, $amount, $date, $offsetAccount, $actor, $idempotencyKey, $rate, $denomination, $description, $source, $offsetFunctionalAmount, $offsetCurrencyCode, $offsetOriginalAmount): TreasuryMovement {
            $existing = $this->existingMovement($idempotencyKey, $type, $account, $amount, $date);

            if ($existing !== null) {
                if ($source !== null && ($existing->source_type !== $source->getMorphClass() || (string) $existing->source_id !== (string) $source->getKey())) {
                    throw new DomainException('مفتاح الحركة مستخدم لمستند مختلف.');
                }

                return $existing;
            }

            $locked = TreasuryAccount::query()->lockForUpdate()->findOrFail($account->id);
            $offsetAccount = Account::query()->with('children')->lockForUpdate()->findOrFail($offsetAccount->id);
            if (! $offsetAccount->is_active || $offsetAccount->children->isNotEmpty()
                || TreasuryAccount::query()->where('ledger_account_id', $offsetAccount->id)->exists()) {
                throw new DomainException('الحساب المقابل غير صالح؛ استخدم التحويل بين الخزائن عند نقل الأموال.');
            }
            $protected = AccountingControlAccount::query()->where('account_id', $offsetAccount->id)->first()?->purpose->value;
            if ($offsetAccount->is_control_account || $protected !== null) {
                $authorized = false;
                if ($source instanceof Payment && $source->exists) {
                    $document = $source->payable;
                    $authorized = ($direction === 'out' && $document instanceof SalesReturn && $document->status->value === 'posted' && $protected === ControlAccountPurpose::CustomerRefundsPayable->value)
                        || ($direction === 'in' && $document instanceof PurchaseReturn && $document->status->value === 'posted' && $protected === ControlAccountPurpose::SupplierAdvances->value);
                    if ($direction === 'out' && $protected === ControlAccountPurpose::CustomerAdvances->value && $source->refunded_settlement_payment_id !== null) {
                        $advance = SettlementPayment::query()->lockForUpdate()->find($source->refunded_settlement_payment_id);
                        $authorized = $advance !== null && $advance->status === 'posted' && ! $advance->allocations()->exists()
                            && $advance->treasury_account_id === $locked->id && $advance->direction->value === 'receipt'
                            && bccomp((string) $advance->unapplied_amount, (string) $advance->normalized_amount, 4) === 0
                            && bccomp((string) $advance->normalized_amount, $amount, 4) === 0
                            && $source->payable instanceof Order && $source->payable->status === OrderStatus::Cancelled
                            && $source->payable->customer_id === $advance->party_id && $source->currency === $advance->currency_code
                            && $source->direction === 'outgoing' && $source->method === PaymentMethod::ShamCash;
                    }
                }
                if ($source instanceof DeliveryCompanySettlement && $source->exists && $direction === 'in') {
                    $authorized = $protected === ControlAccountPurpose::DeliveryCompanyReceivables->value && $source->treasury_account_id === $locked->id;
                }
                if (! $authorized) {
                    throw new DomainException('لا يمكن الإيداع أو السحب العام مقابل حساب رقابي؛ استخدم مستند التسوية المخصص.');
                }
            }
            $denomination = SypDenomination::forCurrentOperation($locked->currency_code, $denomination);
            $normalized = $this->normalizedAmount($locked->currency_code, $amount, $denomination);

            if ($direction === 'out') {
                $this->assertAvailable($locked, $normalized);
                $functional = $this->conversion->proportion($normalized, $locked->balance, $locked->functional_balance);
                $rate = $this->derivedRate($locked, $normalized, $functional, $date, $actor, 'Treasury withdrawal carrying rate');
            } else {
                $functional = $this->functionalAmount($locked->currency_code, $normalized, $rate, $actor);
            }

            if ($locked->fund_ownership === FundOwnership::ThirdParty) {
                if ($offsetFunctionalAmount !== null) {
                    throw new DomainException('لا يمكن تسوية التزام مرتجع من خزينة أموال الغير.');
                }
                $offsetAccount = $this->controls->account(ControlAccountPurpose::ThirdPartyFunds);
            }

            $offsetRate = $rate;
            $offsetCurrency = $locked->currency_code;
            $offsetAmount = $amount;
            $fxDifference = '0.0000';
            if ($offsetFunctionalAmount !== null) {
                $expectedPurpose = match ($source instanceof Payment ? $source->payable_type : null) {
                    (new SalesReturn)->getMorphClass() => ControlAccountPurpose::CustomerRefundsPayable,
                    (new PurchaseReturn)->getMorphClass() => ControlAccountPurpose::SupplierAdvances,
                    default => null,
                };
                if (! $source instanceof Payment || $expectedPurpose === null || $offsetAccount->id !== $this->controls->account($expectedPurpose)->id
                    || ($direction === 'out') !== ($expectedPurpose === ControlAccountPurpose::CustomerRefundsPayable)) {
                    throw new DomainException('تسوية فرق صرف المرتجع محصورة بدفعة مرتجع موثقة.');
                }
                $historical = $this->conversion->amount($offsetFunctionalAmount);
                $offsetCurrency = $offsetCurrencyCode ?? $locked->currency_code;
                $offsetAmount = $this->conversion->amount($offsetOriginalAmount ?? $amount);
                if (bccomp($historical, '0', 4) <= 0) {
                    throw new DomainException('قيمة التزام المرتجع التاريخية غير صالحة.');
                }
                $functionalCurrency = $this->configuration->activateForPosting($actor)->functional_currency_code;
                if ($offsetCurrency === $functionalCurrency) {
                    if (bccomp($historical, $offsetAmount, 4) !== 0) {
                        throw new DomainException('قيمة التسوية الوظيفية لا تطابق مبلغ المستند.');
                    }
                    $offsetRate = null;
                } else {
                    $offsetRate = $this->exchangeRates->recordDerivedCarryingRate($offsetCurrency, $functionalCurrency, $this->conversion->impliedRate($historical, $offsetAmount), $date, 'Return liability historical carrying rate', $actor);
                }
                $fxDifference = $direction === 'out' ? bcsub($historical, $functional, 4) : bcsub($functional, $historical, 4);
            }

            $movement = $this->draftMovement($locked, $type, $direction, $amount, $normalized, $date, $actor, $idempotencyKey, $denomination, $description);
            if ($source !== null) {
                $movement->update(['source_type' => $source->getMorphClass(), 'source_id' => $source->getKey()]);
            }
            $treasuryLine = $this->journalLine($locked->ledger_account_id, $locked->currency_code, $amount, $direction === 'in', $rate, $denomination);
            $offsetLine = $this->journalLine($offsetAccount->id, $offsetCurrency, $offsetAmount, $direction !== 'in', $offsetRate,
                $offsetFunctionalAmount === null ? $denomination : ($offsetCurrency === 'SYP' ? SypDenomination::New : null));
            $lines = [$treasuryLine, $offsetLine];
            if (bccomp($fxDifference, '0', 4) > 0) {
                $this->appendFxLine($lines, $fxDifference, '0.0000');
            } elseif (bccomp($fxDifference, '0', 4) < 0) {
                $this->appendFxLine($lines, '0.0000', bcmul($fxDifference, '-1', 4));
            }
            $entry = $this->posting->post($movement, 'treasury.'.$type->value, $date, $description ?: 'Treasury '.$type->value, $lines, $actor, $idempotencyKey, allowControlAccountPosting: true);
            $this->applyBalance($locked, $direction, $normalized, $functional);
            $this->finalizeMovement($movement, $entry->id, $functional, $locked, $rate);
            $this->audit->record('treasury.'.$type->value, $movement, $actor, newValues: ['amount' => $amount, 'currency' => $locked->currency_code], request: request());

            return $movement->refresh();
        }, attempts: 3);
    }

    private function existingMovement(string $key, TreasuryMovementType $type, TreasuryAccount $account, string $amount, string $date): ?TreasuryMovement
    {
        if (! Str::isUuid($key)) {
            throw new DomainException('مفتاح حركة الخزينة غير صالح.');
        }

        $existing = TreasuryMovement::query()->where('idempotency_key', $key)->lockForUpdate()->first();

        if ($existing === null) {
            return null;
        }

        if ($existing->type !== $type || $existing->treasury_account_id !== $account->id || $existing->occurred_on->toDateString() !== $date || bccomp($existing->original_amount, $amount, 4) !== 0 || $existing->status !== 'posted') {
            throw new DomainException('مفتاح الحركة مستخدم لعملية مختلفة أو غير مكتملة؛ راجع سجل الخزينة.');
        }

        return $existing;
    }

    private function draftMovement(TreasuryAccount $account, TreasuryMovementType $type, string $direction, string $original, string $normalized, string $date, User $actor, string $key, ?SypDenomination $denomination, ?string $description, ?string $group = null): TreasuryMovement
    {
        return TreasuryMovement::query()->create([
            'treasury_account_id' => $account->id, 'type' => $type, 'direction' => $direction,
            'original_amount' => $this->conversion->amount($original), 'normalized_amount' => $normalized,
            'functional_amount' => '0', 'balance_after' => $account->balance,
            'functional_balance_after' => $account->functional_balance, 'syp_denomination' => $account->currency_code === 'SYP' ? $denomination : null,
            'transfer_group' => $group, 'idempotency_key' => $key, 'occurred_on' => $date,
            'created_by' => $actor->id, 'description' => $description, 'status' => 'draft',
        ]);
    }

    private function finalizeMovement(TreasuryMovement $movement, int $journalEntryId, string $functional, TreasuryAccount $account, ?ExchangeRate $rate): void
    {
        $movement->update([
            'functional_amount' => $functional, 'balance_after' => $account->balance,
            'functional_balance_after' => $account->functional_balance, 'exchange_rate_id' => $rate?->id,
            'exchange_rate_snapshot' => $rate?->rate, 'journal_entry_id' => $journalEntryId, 'status' => 'posted',
        ]);
    }

    private function applyBalance(TreasuryAccount $account, string $direction, string $amount, string $functional): void
    {
        $operator = $direction === 'in' ? 'bcadd' : 'bcsub';
        $account->update([
            'balance' => $operator($account->balance, $amount, 4),
            'functional_balance' => $operator($account->functional_balance, $functional, 4),
        ]);
    }

    /** @return array{0:TreasuryAccount,1:TreasuryAccount} */
    private function lockAccounts(TreasuryAccount $first, TreasuryAccount $second): array
    {
        $locked = TreasuryAccount::query()->whereKey([$first->id, $second->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        return [$locked->get($first->id), $locked->get($second->id)];
    }

    private function assertAvailable(TreasuryAccount $account, string $amount): void
    {
        if (! $account->is_active || bccomp($amount, '0', 4) <= 0 || bccomp($account->balance, $amount, 4) < 0) {
            throw new DomainException('Treasury accounts cannot be inactive, overdrawn, or reduced by a non-positive amount.');
        }
    }

    private function normalizedAmount(string $currencyCode, string $amount, ?SypDenomination $denomination): string
    {
        if ($currencyCode !== 'SYP') {
            if ($denomination !== null) {
                throw new DomainException('SYP denomination is only valid for SYP treasury amounts.');
            }

            return $this->conversion->amount($amount);
        }

        if ($denomination === null) {
            throw new DomainException('SYP treasury amounts require an explicit denomination.');
        }

        return $this->conversion->normalizeSyp($amount, $denomination);
    }

    private function functionalAmount(string $currencyCode, string $normalizedAmount, ?ExchangeRate $rate, User $actor): string
    {
        $functional = $this->configuration->activateForPosting($actor)->functional_currency_code;

        if ($currencyCode === $functional) {
            return $normalizedAmount;
        }

        if ($rate === null || $rate->base_currency_code !== $currencyCode || $rate->quote_currency_code !== $functional) {
            throw new DomainException('A treasury amount requires an explicit rate into the functional currency.');
        }

        return $this->conversion->convert($normalizedAmount, $rate->rate);
    }

    private function derivedRate(TreasuryAccount $account, string $amount, string $functional, string $date, User $actor, string $source): ?ExchangeRate
    {
        $functionalCode = $this->configuration->activateForPosting($actor)->functional_currency_code;

        if ($account->currency_code === $functionalCode) {
            return null;
        }

        return $this->exchangeRates->recordDerivedCarryingRate($account->currency_code, $functionalCode, $this->conversion->impliedRate($functional, $amount), $date, $source, $actor);
    }

    /** @return array<string, mixed> */
    private function journalLine(int $accountId, string $currencyCode, string $amount, bool $debit, ?ExchangeRate $rate, ?SypDenomination $denomination): array
    {
        $line = [
            'account_id' => $accountId, 'transaction_currency_code' => $currencyCode,
            'transaction_debit' => $debit ? $amount : '0', 'transaction_credit' => $debit ? '0' : $amount,
        ];

        if ($currencyCode === 'SYP') {
            $line['syp_denomination'] = ($denomination ?? SypDenomination::New)->value;
        }

        if ($rate !== null) {
            $line['exchange_rate_id'] = $rate->id;
        }

        return $line;
    }

    /** @param list<array<string, mixed>> $lines */
    private function appendFxLine(array &$lines, string $gain, string $loss): void
    {
        if (bccomp($gain, '0', 4) > 0) {
            $lines[] = ['account_id' => $this->controls->account(ControlAccountPurpose::RealizedFxGain)->id, 'credit' => $gain];
        }

        if (bccomp($loss, '0', 4) > 0) {
            $lines[] = ['account_id' => $this->controls->account(ControlAccountPurpose::RealizedFxLoss)->id, 'debit' => $loss];
        }
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $actor->can($permission)) {
            throw new DomainException('The user is not authorized for this treasury operation.');
        }
    }
}

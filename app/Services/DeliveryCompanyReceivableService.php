<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\ExchangeRateType;
use App\Enums\FundOwnership;
use App\Enums\OpenItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\AccountingControlAccount;
use App\Models\DeliveryCompany;
use App\Models\DeliveryCompanyCollection;
use App\Models\DeliveryCompanySettlement;
use App\Models\ExchangeRate;
use App\Models\ExpenseCategory;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\SalesInvoice;
use App\Models\ShippingMethod;
use App\Models\TreasuryAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class DeliveryCompanyReceivableService
{
    public function __construct(
        private AccountingPostingService $posting,
        private AccountingControlAccountService $controls,
        private AccountingConfigurationService $configuration,
        private StandardChartSetupService $standardChart,
        private CurrencyConversionService $conversion,
        private ExchangeRateService $rates,
        private TreasuryService $treasury,
        private DocumentNumberService $numbers,
        private AuditService $audit,
        private ExpenseDraftService $expenseDrafts,
        private ExpensePostingService $expensePosting,
    ) {}

    public function collect(Order $order, string $amount, ?SypDenomination $denomination, User $actor, string $key, ?string $collectedAt = null): DeliveryCompanyCollection
    {
        if (! $actor->can('delivery.confirm') || ! $actor->can('sales.create') || ! Str::isUuid($key)) {
            throw new DomainException('تأكيد تحصيل شركة التوصيل يتطلب صلاحية اعتماد التسليم وترحيل البيع ومفتاح عملية صالحاً.');
        }

        $collectedAt ??= now()->toDateTimeString();
        $denomination ??= $order->currency === 'SYP' ? SypDenomination::New : null;
        $collectedOn = CarbonImmutable::parse($collectedAt)->toDateString();

        return DB::transaction(function () use ($order, $amount, $denomination, $actor, $key, $collectedAt, $collectedOn): DeliveryCompanyCollection {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $original = $this->conversion->amount($amount);
            $existing = DeliveryCompanyCollection::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->idempotency_key !== $key || bccomp((string) $existing->original_amount, $original, 4) !== 0 || $existing->syp_denomination !== $denomination) {
                    throw new DomainException('سُجل تحصيل مختلف لهذا الطلب سابقاً؛ راجع الذمة قبل إعادة المحاولة.');
                }

                return $existing;
            }

            $method = ShippingMethod::query()->with('deliveryCompany')->find($lockedOrder->shipping_method_id);
            $denomination = SypDenomination::forCurrentOperation($lockedOrder->currency, $denomination);
            $company = $method?->deliveryCompany;
            $invoice = SalesInvoice::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->first();
            if ($lockedOrder->status !== OrderStatus::Delivered || $lockedOrder->payment_method !== PaymentMethod::CashOnDelivery
                || $invoice?->status !== DocumentStatus::Posted || $company === null || ! $company->is_active) {
                throw new DomainException('يجب تسليم طلب COD وترحيل فاتورته وربط طريقة الشحن بشركة توصيل نشطة قبل تأكيد تحصيلها.');
            }
            if ($invoice->returns()->exists() || $invoice->customer_id === null) {
                throw new DomainException('فاتورة ذات مرتجع أو بلا عميل لا تقبل نقل الذمة إلى شركة التوصيل.');
            }
            $customerItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)
                ->where('type', OpenItemType::Receivable->value)->lockForUpdate()->first();
            if ($customerItem === null || $customerItem->party_type !== $invoice->customer->getMorphClass()
                || (int) $customerItem->party_id !== (int) $invoice->customer_id || $customerItem->currency_code !== $invoice->currency
                || ! in_array($customerItem->status, ['open', 'partially_settled'], true)) {
                throw new DomainException('ذمة العميل غير متطابقة مع الفاتورة المرحّلة؛ يلزم تصحيحها قبل نقل التحصيل.');
            }
            $normalized = $lockedOrder->currency === 'SYP'
                ? $this->conversion->normalizeSyp($original, $denomination ?? throw new DomainException('حدّد فئة الليرة المقبوضة.'))
                : $original;
            if ($lockedOrder->currency !== 'SYP' && $denomination !== null) {
                throw new DomainException('فئة الليرة متاحة فقط لتحصيل SYP.');
            }
            if (bccomp($normalized, '0', 4) <= 0 || bccomp($normalized, (string) $customerItem->outstanding_amount, 4) > 0) {
                throw new DomainException('المبلغ المحصّل يجب أن يكون موجباً ولا يتجاوز ذمة العميل المفتوحة.');
            }

            $companyAccount = $this->companyAccount($actor);
            $customerAccount = $this->controls->account(ControlAccountPurpose::Receivables);
            $collection = DeliveryCompanyCollection::query()->create([
                'delivery_company_id' => $company->id, 'order_id' => $lockedOrder->id, 'sales_invoice_id' => $invoice->id,
                'customer_open_item_id' => $customerItem->id, 'currency_code' => $lockedOrder->currency,
                'syp_denomination' => $denomination, 'original_amount' => $original, 'normalized_amount' => $normalized,
                'idempotency_key' => $key, 'confirmed_by' => $actor->id,
            ]);
            $functionalCurrency = $this->configuration->activateForPosting($actor)->functional_currency_code;
            $functional = bccomp($normalized, (string) $customerItem->outstanding_amount, 4) === 0
                ? (string) $customerItem->outstanding_functional_amount
                : $this->conversion->proportion($normalized, (string) $customerItem->outstanding_amount, (string) $customerItem->outstanding_functional_amount);
            $rate = $lockedOrder->currency === $functionalCurrency ? null
                : $this->rates->recordDerivedCarryingRate($lockedOrder->currency, $functionalCurrency,
                    $this->conversion->impliedRate($functional, $normalized), $collectedOn,
                    'Delivery company receivable historical carrying rate', $actor);
            $lines = [
                $this->line($companyAccount->id, $lockedOrder->currency, $original, true, $denomination, $rate),
                $this->line($customerAccount->id, $lockedOrder->currency, $original, false, $denomination, $rate),
            ];
            $entry = $this->posting->post($collection, 'delivery_company.collection', $collectedOn,
                'نقل تحصيل COD للطلب '.$lockedOrder->order_number.' إلى ذمة '.$company->name,
                $lines, $actor, $key, allowControlAccountPosting: true);
            $postedFunctional = (string) $entry->lines->firstWhere('account_id', $companyAccount->id)->debit;
            if (bccomp($postedFunctional, $functional, 4) !== 0) {
                throw new DomainException('فرق تقريب تاريخي في الذمة؛ يلزم مراجعة هذا الطلب قبل نقل التحصيل.');
            }
            $companyItem = OpenItem::query()->create([
                'item_number' => $this->numbers->next('open-item', 'OI'), 'type' => OpenItemType::Receivable,
                'party_type' => $company->getMorphClass(), 'party_id' => $company->id,
                'source_type' => $collection->getMorphClass(), 'source_id' => $collection->id,
                'currency_code' => $lockedOrder->currency, 'original_amount' => $original,
                'normalized_amount' => $normalized, 'functional_amount' => $functional,
                'outstanding_amount' => $normalized, 'outstanding_functional_amount' => $functional,
                'syp_denomination' => $denomination, 'exchange_rate_id' => $rate?->id,
                'exchange_rate_snapshot' => $rate?->rate, 'recognition_journal_entry_id' => $entry->id,
                'idempotency_key' => Uuid::uuid5(Uuid::NAMESPACE_DNS, 'delivery-company-open-item:'.$collection->id)->toString(),
                'recognized_on' => $entry->entry_date, 'status' => 'open', 'created_by' => $actor->id,
            ]);
            $remaining = bcsub((string) $customerItem->outstanding_amount, $normalized, 4);
            $customerItem->update([
                'outstanding_amount' => $remaining,
                'outstanding_functional_amount' => bcsub((string) $customerItem->outstanding_functional_amount, $functional, 4),
                'status' => bccomp($remaining, '0', 4) === 0 ? 'settled' : 'partially_settled',
            ]);
            $invoiceAmount = $invoice->syp_denomination === SypDenomination::Old
                ? bcmul($normalized, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4) : $normalized;
            $paidTotal = bcadd((string) $invoice->paid_total, $invoiceAmount, 4);
            if (bccomp($paidTotal, (string) $invoice->grand_total, 4) > 0) {
                throw new DomainException('سيصبح رصيد الفاتورة سالباً؛ راجع المدفوعات السابقة.');
            }
            $status = bccomp($remaining, '0', 4) === 0 ? PaymentStatus::Paid : PaymentStatus::PartiallyPaid;
            $payment = $invoice->payments()->create([
                'payment_number' => $this->numbers->next('payment', 'PAY'), 'direction' => 'incoming',
                'method' => PaymentMethod::CashOnDelivery, 'status' => PaymentStatus::Completed,
                'currency' => $invoice->currency, 'amount' => $invoiceAmount,
                'reference' => 'شركة التوصيل: '.$company->name, 'idempotency_key' => $key,
                'paid_at' => $collectedAt, 'created_by' => $actor->id,
                'notes' => 'تحصيل مؤكّد لدى شركة التوصيل؛ لم تدخل خزينة المتجر بعد.',
            ]);
            $invoice->update(['paid_total' => $paidTotal, 'payment_status' => $status]);
            $lockedOrder->update(['payment_status' => $status]);
            $collection->update(['company_open_item_id' => $companyItem->id, 'payment_id' => $payment->id,
                'journal_entry_id' => $entry->id, 'functional_amount' => $functional]);
            $this->audit->record('delivery_company.collection_confirmed', $collection, $actor,
                newValues: ['company_id' => $company->id, 'amount' => $original, 'currency' => $lockedOrder->currency], request: request());

            return $collection->refresh();
        }, attempts: 3);
    }

    /** @param array<int, string> $amountsByCollectionId Normalized amounts in the treasury currency. */
    public function settle(DeliveryCompany $company, TreasuryAccount $destination, string $originalAmount, ?SypDenomination $denomination,
        array $amountsByCollectionId, string $reference, User $actor, string $key, ?ExpenseCategory $feeCategory = null, ?string $feeAmount = null): DeliveryCompanySettlement
    {
        $denomination ??= $destination->currency_code === 'SYP' ? SypDenomination::New : null;
        if (! $actor->can('delivery.settle') || ! $actor->can('accounting.treasury.manage')
            || ! $actor->can('accounting.control-accounts.post') || ! Str::isUuid($key) || mb_strlen(trim($reference)) < 4) {
            throw new DomainException('تسوية شركة التوصيل تتطلب التفويض المالي ومرجع استلام صالحاً.');
        }

        return DB::transaction(function () use ($company, $destination, $originalAmount, $denomination, $amountsByCollectionId, $reference, $actor, $key, $feeCategory, $feeAmount): DeliveryCompanySettlement {
            $original = $this->conversion->amount($originalAmount);
            $feeOriginal = $this->conversion->amount($feeAmount ?? '0');
            if ((bccomp($feeOriginal, '0', 4) > 0) !== ($feeCategory !== null)
                || ($feeCategory !== null && (! $actor->can('expenses.manage') || ! $feeCategory->is_active || $feeCategory->ledger_account_id === null))) {
                throw new DomainException('أجر شركة التوصيل يتطلب مبلغاً موجباً وتصنيف مصروف مرتبطاً بحساب معتمد وصلاحية المصروفات.');
            }
            $existing = DeliveryCompanySettlement::query()->where('idempotency_key', $key)->lockForUpdate()->first();
            if ($existing !== null) {
                $recorded = $existing->allocations()->pluck('normalized_amount', 'delivery_company_collection_id')->all();
                $requested = collect($amountsByCollectionId)->mapWithKeys(fn ($value, $id): array => [(int) $id => $this->conversion->amount((string) $value)])->all();
                if ($existing->delivery_company_id !== $company->id || $existing->treasury_account_id !== $destination->id
                    || bccomp((string) $existing->original_amount, $original, 4) !== 0 || $existing->reference !== trim($reference)
                    || $existing->syp_denomination !== $denomination || $recorded !== $requested
                    || bccomp((string) $existing->fee_original_amount, $feeOriginal, 4) !== 0
                    || $existing->feeExpense?->expense_category_id !== $feeCategory?->id) {
                    throw new DomainException('مفتاح التسوية مستخدم لتسوية مختلفة.');
                }

                return $existing;
            }
            $account = TreasuryAccount::query()->lockForUpdate()->findOrFail($destination->id);
            $denomination = SypDenomination::forCurrentOperation($account->currency_code, $denomination);
            if (! $account->is_active || $account->fund_ownership !== FundOwnership::Platform
                || $account->type === TreasuryAccountType::Courier || $account->ledgerAccount === null) {
                throw new DomainException('اختر خزينة متجر نشطة ومملوكة للمتجر، لا عهدة مندوب.');
            }
            $normalized = $account->currency_code === 'SYP'
                ? $this->conversion->normalizeSyp($original, $denomination ?? throw new DomainException('حدّد فئة الليرة المستلمة.'))
                : $original;
            $feeNormalized = $account->currency_code === 'SYP'
                ? $this->conversion->normalizeSyp($feeOriginal, $denomination ?? throw new DomainException('حدّد فئة الليرة المستلمة.'))
                : $feeOriginal;
            if ($account->currency_code !== 'SYP' && $denomination !== null) {
                throw new DomainException('فئة الليرة متاحة لتسوية SYP فقط.');
            }
            if (bccomp($normalized, '0', 4) <= 0 || $amountsByCollectionId === []) {
                throw new DomainException('حدّد مبلغاً موجباً وطلباً واحداً على الأقل للتسوية.');
            }
            $collections = DeliveryCompanyCollection::query()->whereKey(array_keys($amountsByCollectionId))
                ->where('delivery_company_id', $company->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($collections->count() !== count($amountsByCollectionId)) {
                throw new DomainException('الطلبات المختارة لا تخص شركة التوصيل المحددة.');
            }
            $items = OpenItem::query()->whereKey($collections->pluck('company_open_item_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $allocated = '0.0000';
            $historical = '0.0000';
            $parts = [];
            foreach ($collections as $collection) {
                $item = $items->get($collection->company_open_item_id);
                $part = $this->conversion->amount((string) $amountsByCollectionId[$collection->id]);
                if ($item === null || $item->party_type !== $company->getMorphClass() || (int) $item->party_id !== $company->id
                    || $item->currency_code !== $account->currency_code || ! in_array($item->status, ['open', 'partially_settled'], true)
                    || bccomp($part, '0', 4) <= 0 || bccomp($part, (string) $item->outstanding_amount, 4) > 0) {
                    throw new DomainException('رصيد أحد الطلبات غير صالح أو يتجاوز الذمة المتبقية بعملة الخزينة.');
                }
                $functionalPart = bccomp($part, (string) $item->outstanding_amount, 4) === 0
                    ? (string) $item->outstanding_functional_amount
                    : $this->conversion->proportion($part, (string) $item->outstanding_amount, (string) $item->outstanding_functional_amount);
                $parts[] = [$collection, $item, $part, $functionalPart];
                $allocated = bcadd($allocated, $part, 4);
                $historical = bcadd($historical, $functionalPart, 4);
            }
            if (bccomp($allocated, bcadd($normalized, $feeNormalized, 4), 4) !== 0) {
                throw new DomainException('مجموع المبالغ المخصصة للطلبات يجب أن يساوي المبلغ المستلم فعلياً مع أجر التوصيل المعتمد.');
            }
            $settlement = DeliveryCompanySettlement::query()->create([
                'delivery_company_id' => $company->id, 'treasury_account_id' => $account->id,
                'currency_code' => $account->currency_code, 'syp_denomination' => $denomination,
                'original_amount' => $original, 'normalized_amount' => $normalized,
                'fee_original_amount' => $feeOriginal, 'fee_normalized_amount' => $feeNormalized,
                'reference' => trim($reference), 'idempotency_key' => $key, 'confirmed_by' => $actor->id,
            ]);
            $functionalCurrency = $this->configuration->activateForPosting($actor)->functional_currency_code;
            $rate = $account->currency_code === $functionalCurrency ? null
                : $this->rates->effectiveRate($account->currency_code, $functionalCurrency, ExchangeRateType::Accounting, today()->toDateString());
            $companyAccount = $this->companyAccount($actor);
            $movement = $this->treasury->deposit($account, $original, today()->toDateString(), $companyAccount, $actor, $key,
                $rate, $denomination, 'استلام تسوية شركة التوصيل '.$company->name.' — '.$reference, $settlement);
            $cashFunctional = (string) $movement->functional_amount;
            $feeFunctional = '0.0000';
            $expense = null;
            if ($feeCategory !== null) {
                $expense = $this->expenseDrafts->create([
                    'category_id' => $feeCategory->id, 'expense_date' => today()->toDateString(),
                    'currency' => $account->currency_code, 'amount' => $feeOriginal,
                    'payment_method' => PaymentMethod::Other, 'description' => 'أجر شركة التوصيل '.$company->name,
                    'notes' => 'خصم موثق من التسوية '.$reference, 'syp_denomination' => $denomination,
                ], [], $actor, Uuid::uuid5(Uuid::NAMESPACE_DNS, 'delivery-company-fee-draft:'.$settlement->id)->toString());
                $expense = $this->expensePosting->postDeliveryCompanyFee($expense, $settlement, $actor, $rate);
                $feeFunctional = (string) $expense->journalEntry->lines()->where('account_id', $feeCategory->ledger_account_id)->value('debit');
            }
            foreach ($parts as [$collection, $item, $part, $functionalPart]) {
                $remaining = bcsub((string) $item->outstanding_amount, $part, 4);
                $item->update([
                    'outstanding_amount' => $remaining,
                    'outstanding_functional_amount' => bcsub((string) $item->outstanding_functional_amount, $functionalPart, 4),
                    'status' => bccomp($remaining, '0', 4) === 0 ? 'settled' : 'partially_settled',
                ]);
                $settlement->allocations()->create([
                    'delivery_company_collection_id' => $collection->id,
                    'normalized_amount' => $part, 'functional_amount' => $functionalPart,
                ]);
            }
            $difference = bcsub(bcadd($cashFunctional, $feeFunctional, 4), $historical, 4);
            $fxEntry = null;
            if (bccomp($difference, '0', 4) !== 0) {
                $fxAccount = $this->controls->account(bccomp($difference, '0', 4) > 0
                    ? ControlAccountPurpose::RealizedFxGain : ControlAccountPurpose::RealizedFxLoss);
                $absolute = bccomp($difference, '0', 4) > 0 ? $difference : bcmul($difference, '-1', 4);
                $fxLines = bccomp($difference, '0', 4) > 0
                    ? [['account_id' => $companyAccount->id, 'debit' => $absolute], ['account_id' => $fxAccount->id, 'credit' => $absolute]]
                    : [['account_id' => $fxAccount->id, 'debit' => $absolute], ['account_id' => $companyAccount->id, 'credit' => $absolute]];
                $fxEntry = $this->posting->post($settlement, 'delivery_company.realized_fx', today()->toDateString(),
                    'فرق الصرف المحقق لتسوية '.$company->name.' — '.$reference, $fxLines, $actor,
                    Uuid::uuid5(Uuid::NAMESPACE_DNS, 'delivery-company-fx:'.$settlement->id)->toString(), allowControlAccountPosting: true);
            }
            $settlement->update([
                'treasury_movement_id' => $movement->id, 'fx_journal_entry_id' => $fxEntry?->id,
                'functional_amount' => $cashFunctional, 'historical_functional_amount' => $historical,
                'fee_expense_id' => $expense?->id, 'fee_functional_amount' => $feeFunctional,
            ]);
            $this->audit->record('delivery_company.settled', $settlement, $actor,
                newValues: ['company_id' => $company->id, 'amount' => $original, 'currency' => $account->currency_code,
                    'orders' => count($parts)], request: request());

            return $settlement->refresh();
        }, attempts: 3);
    }

    private function companyAccount(User $actor): Account
    {
        if (! AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::DeliveryCompanyReceivables->value)->exists()) {
            $this->standardChart->provision($actor, ControlAccountPurpose::DeliveryCompanyReceivables);
        }

        return $this->controls->account(ControlAccountPurpose::DeliveryCompanyReceivables);
    }

    /** @return array<string, mixed> */
    private function line(int $accountId, string $currency, string $amount, bool $debit, ?SypDenomination $denomination, ?ExchangeRate $rate): array
    {
        $line = ['account_id' => $accountId, 'transaction_currency_code' => $currency,
            'transaction_debit' => $debit ? $amount : '0', 'transaction_credit' => $debit ? '0' : $amount];
        if ($currency === 'SYP') {
            $line['syp_denomination'] = $denomination?->value;
        }
        if ($rate !== null) {
            $line['exchange_rate_id'] = $rate->id;
        }

        return $line;
    }
}

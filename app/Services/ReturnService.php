<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FundOwnership;
use App\Enums\InventoryMovementType;
use App\Enums\JournalEntryStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\DeliveryCompanyCollection;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class ReturnService
{
    public function __construct(
        private InventoryService $inventory,
        private InventoryValuationService $valuation,
        private AccountingPostingService $posting,
        private AccountingControlAccountService $controls,
        private CurrencyConversionService $conversion,
        private DocumentNumberService $numbers,
        private AuditService $audit,
        private TreasuryService $treasury,
        private ExchangeRateService $exchangeRates,
    ) {}

    /**
     * @param  array<int, string>  $quantities
     * @param  array<int, string>  $dispositions  sellable, quarantined, or damaged for each selected item
     */
    public function postSaleReturn(SalesInvoice $invoice, array $quantities, User $actor, string $reason, string $requestKey, array $dispositions = []): SalesReturn
    {
        $this->authorize($actor, 'sales.refund', $requestKey, $reason);
        $requestHash = $this->requestHash($quantities, $reason, $dispositions);

        return DB::transaction(function () use ($invoice, $quantities, $actor, $reason, $requestKey, $dispositions, $requestHash): SalesReturn {
            $lockedInvoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $existing = SalesReturn::query()->where('request_key', $requestKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->sales_invoice_id !== $lockedInvoice->id || $existing->journal_entry_id === null || $existing->request_payload_hash !== $requestHash) {
                    throw new DomainException('مفتاح المرتجع مستخدم لمعاملة أخرى أو مرتجع غير مكتمل.');
                }

                return $existing->load('items');
            }
            $this->assertPosted($lockedInvoice);
            if ($lockedInvoice->returns()->whereNull('journal_entry_id')->exists()) {
                throw new DomainException('يوجد مرتجع تاريخي غير مرحل لهذه الفاتورة؛ طابقه قبل مرتجع جديد.');
            }
            $openItem = $this->openItem($lockedInvoice);
            $this->assertReturnProjection($lockedInvoice, $openItem);
            $items = $lockedInvoice->items()->with('variant')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $taxByItem = $this->salesTaxByItem($lockedInvoice, $items);
            $discountState = $this->salesDiscountState($lockedInvoice, $items);
            $return = SalesReturn::query()->create([
                'return_number' => $this->numbers->next('sales_return', 'SR'),
                'sales_invoice_id' => $lockedInvoice->id,
                'warehouse_id' => $lockedInvoice->warehouse_id,
                'return_date' => today(),
                'status' => DocumentStatus::Draft,
                'request_key' => $requestKey,
                'request_payload_hash' => $requestHash,
                'reason' => trim($reason),
                'created_by' => $actor->id,
            ]);
            $netTotal = '0.0000';
            $taxTotal = '0.0000';
            $hasReturnedItems = false;
            $costByDisposition = ['sellable' => '0.0000', 'quarantined' => '0.0000', 'damaged' => '0.0000'];

            foreach ($quantities as $itemId => $rawQuantity) {
                $quantity = $this->conversion->amount((string) $rawQuantity);
                if (bccomp($quantity, '0', 4) === 0) {
                    continue;
                }
                $item = $items->get((int) $itemId);
                $disposition = $dispositions[(int) $itemId] ?? null;
                if ($item === null || $item->variant === null || ! array_key_exists($disposition, $costByDisposition)) {
                    throw new DomainException('اختر بنداً موجوداً وتصنيف فحص صالحاً لكل كمية مرتجعة.');
                }
                [$previousQuantity, $previousNet, $previousCost, $previousTax] = $this->priorSalesAmounts($item);
                if ($discountState !== null) {
                    $previousNet = $discountState[$item->id]['returned'];
                }
                $remaining = bcsub((string) $item->quantity, $previousQuantity, 4);
                if (bccomp($quantity, $remaining, 4) > 0) {
                    throw new DomainException('كمية المرتجع تتجاوز الكمية المتبقية للبند '.$item->product_name);
                }
                $original = $this->originalMovement($lockedInvoice, $item->id, InventoryMovementType::Sale);
                $originalCost = bcmul((string) $original->functional_value_change, '-1', 4);
                $lineNet = $this->share($quantity, $remaining, (string) $item->line_total, $previousNet, (string) $item->quantity);
                if ($discountState !== null) {
                    $remainingGross = bcsub((string) $item->line_total, $previousNet, 4);
                    $discount = $this->remainingDiscountShare($quantity, $remaining, $discountState[$item->id]['discount'], $lineNet, $remainingGross);
                    $lineNet = bcsub($lineNet, $discount, 4);
                    if (bccomp($lineNet, '0', 4) < 0) {
                        throw new DomainException('تعذر مطابقة خصم البند مع المرتجع؛ راجع السجل المحاسبي.');
                    }
                }
                $lineTax = $this->share($quantity, $remaining, $taxByItem[$item->id], $previousTax, (string) $item->quantity);
                $lineCost = $this->share($quantity, $remaining, $originalCost, $previousCost, (string) $item->quantity);
                if (bccomp($lineCost, '0', 4) <= 0) {
                    throw new DomainException('لقطة تكلفة البند التاريخية لا تسمح بعكس تكلفة هذا المرتجع.');
                }
                $return->items()->create([
                    'sales_invoice_item_id' => $item->id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $quantity,
                    'unit_price' => bcdiv($lineNet, $quantity, 4),
                    'line_total' => $lineNet,
                    'tax_total' => $lineTax,
                    'unit_cost_snapshot' => bcdiv($lineCost, $quantity, 4),
                    'line_cost' => $lineCost,
                    'functional_cost' => $lineCost,
                    'disposition' => $disposition,
                ]);
                $hasReturnedItems = true;
                if ($disposition === 'sellable') {
                    $movement = $this->inventory->adjust($item->variant, $lockedInvoice->warehouse, $quantity, InventoryMovementType::SaleReturn, $return, $actor, $reason, Uuid::uuid5(Uuid::NAMESPACE_DNS, "sales-return:{$return->id}:{$item->id}")->toString());
                    $this->valuation->valuePostedReturn($original, $movement, $lineCost);
                }
                $costByDisposition[$disposition] = bcadd($costByDisposition[$disposition], $lineCost, 4);
                $netTotal = bcadd($netTotal, $lineNet, 4);
                $taxTotal = bcadd($taxTotal, $lineTax, 4);
            }
            $total = bcadd($netTotal, $taxTotal, 4);
            if (! $hasReturnedItems || bccomp($total, '0', 4) < 0 || (bccomp($total, '0', 4) === 0 && $discountState === null)) {
                throw new DomainException('يلزم اختيار كمية مرتجعة ذات قيمة موجبة.');
            }
            $normalized = $this->normalizeInvoiceAmount($lockedInvoice, $total);
            $settled = $this->lesser($normalized, (string) $openItem->outstanding_amount);
            $liability = bcsub($normalized, $settled, 4);
            $functionalTotal = $this->conversion->proportion($normalized, (string) $openItem->normalized_amount, (string) $openItem->functional_amount);
            $functionalReceivable = bccomp($settled, (string) $openItem->outstanding_amount, 4) === 0
                ? (string) $openItem->outstanding_functional_amount
                : $this->conversion->proportion($settled, (string) $openItem->outstanding_amount, (string) $openItem->outstanding_functional_amount);
            $functionalLiability = bcsub($functionalTotal, $functionalReceivable, 4);
            if (bccomp($functionalLiability, '0', 4) < 0) {
                throw new DomainException('قيمة ذمة العميل التاريخية لا تتسق مع الإشعار الدائن.');
            }
            $functionalTax = bccomp($taxTotal, '0', 4) > 0
                ? $this->conversion->proportion($taxTotal, $total, $functionalTotal) : '0.0000';
            $functionalNet = bcsub($functionalTotal, $functionalTax, 4);
            $lines = [];
            $this->addLine($lines, $this->financialAccount(FinancialAccountPurpose::SalesReturnsAndAllowances), $functionalNet, true);
            if (bccomp($functionalTax, '0', 4) > 0) {
                $this->addLine($lines, $this->controls->account(ControlAccountPurpose::SalesTaxPayable)->id, $functionalTax, true);
            }
            $this->addLine($lines, $this->controls->account(ControlAccountPurpose::Receivables)->id, $functionalReceivable, false);
            $this->addLine($lines, $this->controls->account(ControlAccountPurpose::CustomerRefundsPayable)->id, $functionalLiability, false);
            $cogs = $this->financialAccount(FinancialAccountPurpose::CostOfGoodsSold);
            foreach ($costByDisposition as $disposition => $cost) {
                if (bccomp($cost, '0', 4) === 0) {
                    continue;
                }
                $debitAccount = match ($disposition) {
                    'sellable' => $this->controls->account(ControlAccountPurpose::InventoryAsset)->id,
                    'quarantined' => $this->controls->account(ControlAccountPurpose::QuarantinedInventory)->id,
                    'damaged' => $this->financialAccount(FinancialAccountPurpose::InventoryLossesAndAdjustments),
                };
                $this->addLine($lines, $debitAccount, $cost, true);
                $this->addLine($lines, $cogs, $cost, false);
            }
            $entry = $this->posting->post($return, 'sales_return.credit_note', today()->toDateString(), 'إشعار دائن '.$return->return_number, $lines, $actor, $requestKey, allowControlAccountPosting: true);
            $openItem->update([
                'outstanding_amount' => bcsub((string) $openItem->outstanding_amount, $settled, 4),
                'outstanding_functional_amount' => bcsub((string) $openItem->outstanding_functional_amount, $functionalReceivable, 4),
                'status' => bccomp((string) $openItem->outstanding_amount, $settled, 4) === 0 ? 'settled' : 'partially_settled',
            ]);
            $return->update(['status' => DocumentStatus::Posted, 'total' => $total, 'refund_liability' => $liability, 'journal_entry_id' => $entry->id, 'posted_by' => $actor->id, 'posted_at' => now()]);
            $this->syncPaymentStatus($lockedInvoice);
            $this->audit->record('sales_return.credit_note_posted', $return, $actor, newValues: ['total' => $total, 'refund_liability' => $liability, 'journal_entry_id' => $entry->id], request: request());

            return $return->refresh()->load('items');
        }, attempts: 3);
    }

    /** @param array<int, string> $quantities */
    public function postPurchaseReturn(PurchaseInvoice $invoice, array $quantities, User $actor, string $reason, string $requestKey): PurchaseReturn
    {
        $this->authorize($actor, 'purchases.return', $requestKey, $reason);
        $requestHash = $this->requestHash($quantities, $reason);

        return DB::transaction(function () use ($invoice, $quantities, $actor, $reason, $requestKey, $requestHash): PurchaseReturn {
            $lockedInvoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $existing = PurchaseReturn::query()->where('request_key', $requestKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->purchase_invoice_id !== $lockedInvoice->id || $existing->journal_entry_id === null || $existing->request_payload_hash !== $requestHash) {
                    throw new DomainException('مفتاح المرتجع مستخدم لمعاملة أخرى أو مرتجع غير مكتمل.');
                }

                return $existing->load('items');
            }
            $this->assertPosted($lockedInvoice);
            if ($lockedInvoice->returns()->whereNull('journal_entry_id')->exists()) {
                throw new DomainException('يوجد مرتجع تاريخي غير مرحل لهذه الفاتورة؛ طابقه قبل مرتجع جديد.');
            }
            $openItem = $this->openItem($lockedInvoice);
            $this->assertReturnProjection($lockedInvoice, $openItem);
            $return = PurchaseReturn::query()->create([
                'return_number' => $this->numbers->next('purchase_return', 'PR'),
                'purchase_invoice_id' => $lockedInvoice->id,
                'warehouse_id' => $lockedInvoice->warehouse_id,
                'return_date' => today(),
                'status' => DocumentStatus::Draft,
                'request_key' => $requestKey,
                'request_payload_hash' => $requestHash,
                'reason' => trim($reason),
                'created_by' => $actor->id,
            ]);
            $items = $lockedInvoice->items()->with('variant')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $total = '0.0000';
            $functionalCost = '0.0000';
            foreach ($quantities as $itemId => $rawQuantity) {
                $quantity = $this->conversion->amount((string) $rawQuantity);
                if (bccomp($quantity, '0', 4) === 0) {
                    continue;
                }
                $item = $items->get((int) $itemId);
                if ($item === null || $item->variant === null) {
                    throw new DomainException('بند الشراء أو نوع المنتج التاريخي غير متاح للمرتجع.');
                }
                [$previousQuantity, $previousAmount, $previousCost] = $this->priorPurchaseAmounts($item);
                $remaining = bcsub((string) $item->quantity, $previousQuantity, 4);
                if (bccomp($quantity, $remaining, 4) > 0) {
                    throw new DomainException('كمية مرتجع المورد تتجاوز الكمية المتبقية للبند '.$item->product_name);
                }
                $original = $this->originalMovement($lockedInvoice, $item->id, InventoryMovementType::Purchase);
                $lineAmount = $this->share($quantity, $remaining, (string) $item->line_total, $previousAmount, (string) $item->quantity);
                $lineCost = $this->share($quantity, $remaining, (string) $original->functional_value_change, $previousCost, (string) $item->quantity);
                if (bccomp($lineCost, '0', 4) <= 0) {
                    throw new DomainException('لقطة تكلفة الشراء التاريخية لا تسمح بهذا المرتجع.');
                }
                $return->items()->create([
                    'purchase_invoice_item_id' => $item->id,
                    'product_variant_id' => $item->product_variant_id,
                    'quantity' => $quantity,
                    'unit_cost' => bcdiv($lineAmount, $quantity, 4),
                    'line_total' => $lineAmount,
                    'functional_cost' => $lineCost,
                ]);
                $movement = $this->inventory->adjust($item->variant, $lockedInvoice->warehouse, bcmul($quantity, '-1', 4), InventoryMovementType::PurchaseReturn, $return, $actor, $reason, Uuid::uuid5(Uuid::NAMESPACE_DNS, "purchase-return:{$return->id}:{$item->id}")->toString());
                $this->valuation->valuePostedReturn($original, $movement, $lineCost);
                $total = bcadd($total, $lineAmount, 4);
                $functionalCost = bcadd($functionalCost, $lineCost, 4);
            }
            if (bccomp($total, '0', 4) <= 0) {
                throw new DomainException('يلزم اختيار كمية مرتجعة ذات قيمة موجبة.');
            }
            $normalized = $this->normalizeInvoiceAmount($lockedInvoice, $total);
            $settled = $this->lesser($normalized, (string) $openItem->outstanding_amount);
            $reimbursement = bcsub($normalized, $settled, 4);
            $functionalPayable = bccomp($settled, (string) $openItem->outstanding_amount, 4) === 0
                ? (string) $openItem->outstanding_functional_amount
                : $this->conversion->proportion($settled, (string) $openItem->outstanding_amount, (string) $openItem->outstanding_functional_amount);
            $functionalReimbursement = bcsub($functionalCost, $functionalPayable, 4);
            if (bccomp($functionalReimbursement, '0', 4) < 0) {
                throw new DomainException('تكلفة الشراء التاريخية لا تتسق مع ذمة المورد؛ يلزم مطابقة.');
            }
            $lines = [];
            $this->addLine($lines, $this->controls->account(ControlAccountPurpose::Payables)->id, $functionalPayable, true);
            $this->addLine($lines, $this->controls->account(ControlAccountPurpose::SupplierAdvances)->id, $functionalReimbursement, true);
            $this->addLine($lines, $this->controls->account(ControlAccountPurpose::InventoryAsset)->id, $functionalCost, false);
            $entry = $this->posting->post($return, 'purchase_return.debit_note', today()->toDateString(), 'إشعار مدين '.$return->return_number, $lines, $actor, $requestKey, allowControlAccountPosting: true);
            $openItem->update([
                'outstanding_amount' => bcsub((string) $openItem->outstanding_amount, $settled, 4),
                'outstanding_functional_amount' => bcsub((string) $openItem->outstanding_functional_amount, $functionalPayable, 4),
                'status' => bccomp((string) $openItem->outstanding_amount, $settled, 4) === 0 ? 'settled' : 'partially_settled',
            ]);
            $return->update(['status' => DocumentStatus::Posted, 'total' => $total, 'reimbursement_due' => $reimbursement, 'journal_entry_id' => $entry->id, 'posted_by' => $actor->id, 'posted_at' => now()]);
            $this->syncPaymentStatus($lockedInvoice);
            $this->audit->record('purchase_return.debit_note_posted', $return, $actor, newValues: ['total' => $total, 'reimbursement_due' => $reimbursement, 'journal_entry_id' => $entry->id], request: request());

            return $return->refresh()->load('items');
        }, attempts: 3);
    }

    public function refundSaleReturn(SalesReturn $return, TreasuryAccount $treasuryAccount, string $amount, PaymentMethod $method, User $actor, string $date, string $reference, string $requestKey, bool $payoutConfirmed, ?string $treasuryAmount = null): Payment
    {
        $this->authorizePayout($actor, 'sales.refund', $requestKey, $reference, $payoutConfirmed);
        $this->assertSettlementMethod($method);

        return DB::transaction(function () use ($return, $treasuryAccount, $amount, $method, $actor, $date, $reference, $requestKey, $treasuryAmount): Payment {
            $locked = SalesReturn::query()->lockForUpdate()->findOrFail($return->id);
            $invoice = $locked->invoice;
            [$cashAmount] = $this->settlementAmount($treasuryAccount, $invoice->currency, $amount, $treasuryAmount, $date, false);
            $existing = Payment::query()->where('idempotency_key', $requestKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->payable_type !== $locked->getMorphClass() || $existing->payable_id !== $locked->id
                    || $existing->reference !== trim($reference) || $existing->method !== $method
                    || $existing->paid_at?->toDateTimeString() !== CarbonImmutable::parse($date)->toDateTimeString()
                    || ! TreasuryMovement::query()->where('idempotency_key', $requestKey)->where('treasury_account_id', $treasuryAccount->id)->where('normalized_amount', $cashAmount)->exists()
                    || bccomp((string) $existing->amount, $amount, 4) !== 0) {
                    throw new DomainException('مفتاح رد المبلغ مستخدم بمعطيات مختلفة.');
                }

                return $existing;
            }
            $normalized = $this->conversion->amount($amount);
            $this->assertPayoutAccount($treasuryAccount);
            $remaining = bcsub((string) $locked->refund_liability, (string) $locked->refund_total, 4);
            if ($locked->status !== DocumentStatus::Posted || $locked->journal_entry_id === null
                || bccomp($normalized, $remaining, 4) > 0) {
                throw new DomainException('المبلغ يتجاوز التزام الرد المثبت بإشعار دائن مرحل.');
            }
            $functionalSettlement = $this->functionalPayoutAmount($locked, ControlAccountPurpose::CustomerRefundsPayable, $normalized, $remaining);
            $payment = Payment::query()->create([
                'payable_type' => $locked->getMorphClass(), 'payable_id' => $locked->id,
                'payment_number' => $this->numbers->next('payment', 'PAY'), 'direction' => 'outgoing',
                'method' => $method, 'status' => PaymentStatus::Completed,
                'currency' => $invoice->currency, 'amount' => $normalized,
                'reference' => trim($reference), 'idempotency_key' => $requestKey,
                'paid_at' => $date, 'created_by' => $actor->id,
                'notes' => 'رد مؤكد لإشعار دائن '.$locked->return_number,
            ]);
            $movement = $this->treasury->withdraw($treasuryAccount, $cashAmount, CarbonImmutable::parse($date)->toDateString(), $this->controls->account(ControlAccountPurpose::CustomerRefundsPayable), $actor, $requestKey,
                $treasuryAccount->currency_code === 'SYP' ? SypDenomination::New : null, 'رد للعميل '.$locked->return_number.'؛ مرجع '.$reference, $payment, $functionalSettlement, $invoice->currency, $normalized);
            $locked->update(['refund_total' => bcadd((string) $locked->refund_total, $normalized, 4)]);
            $invoice->update(['refunded_total' => bcadd((string) $invoice->refunded_total, $normalized, 4)]);
            $this->audit->record('sales_return.refund_paid', $payment, $actor, newValues: ['treasury_movement_id' => $movement->id, 'amount' => $normalized, 'reference' => trim($reference)], request: request());

            return $payment;
        }, attempts: 3);
    }

    public function reimbursePurchaseReturn(PurchaseReturn $return, TreasuryAccount $treasuryAccount, string $amount, PaymentMethod $method, User $actor, string $date, string $reference, string $requestKey, bool $receiptConfirmed, ?string $treasuryAmount = null): Payment
    {
        $this->authorizePayout($actor, 'purchases.return', $requestKey, $reference, $receiptConfirmed);
        $this->assertSettlementMethod($method);

        return DB::transaction(function () use ($return, $treasuryAccount, $amount, $method, $actor, $date, $reference, $requestKey, $treasuryAmount): Payment {
            $locked = PurchaseReturn::query()->lockForUpdate()->findOrFail($return->id);
            $invoice = $locked->invoice;
            [$cashAmount, $cashRate] = $this->settlementAmount($treasuryAccount, $invoice->currency, $amount, $treasuryAmount, $date, true);
            $existing = Payment::query()->where('idempotency_key', $requestKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->payable_type !== $locked->getMorphClass() || $existing->payable_id !== $locked->id
                    || $existing->reference !== trim($reference) || $existing->method !== $method
                    || $existing->paid_at?->toDateTimeString() !== CarbonImmutable::parse($date)->toDateTimeString()
                    || ! TreasuryMovement::query()->where('idempotency_key', $requestKey)->where('treasury_account_id', $treasuryAccount->id)->where('normalized_amount', $cashAmount)->exists()
                    || bccomp((string) $existing->amount, $amount, 4) !== 0) {
                    throw new DomainException('مفتاح تحصيل المورد مستخدم بمعطيات مختلفة.');
                }

                return $existing;
            }
            $normalized = $this->conversion->amount($amount);
            $this->assertPayoutAccount($treasuryAccount);
            $remaining = bcsub((string) $locked->reimbursement_due, (string) $locked->reimbursed_total, 4);
            if ($locked->status !== DocumentStatus::Posted || $locked->journal_entry_id === null
                || bccomp($normalized, $remaining, 4) > 0) {
                throw new DomainException('المبلغ يتجاوز مستحق التعويض المثبت بإشعار مدين مرحل.');
            }
            $functionalSettlement = $this->functionalPayoutAmount($locked, ControlAccountPurpose::SupplierAdvances, $normalized, $remaining);
            $rate = $cashRate;
            $payment = Payment::query()->create([
                'payable_type' => $locked->getMorphClass(), 'payable_id' => $locked->id,
                'payment_number' => $this->numbers->next('payment', 'PAY'), 'direction' => 'incoming',
                'method' => $method, 'status' => PaymentStatus::Completed,
                'currency' => $invoice->currency, 'amount' => $normalized,
                'reference' => trim($reference), 'idempotency_key' => $requestKey,
                'paid_at' => $date, 'created_by' => $actor->id,
                'notes' => 'تعويض مورد مؤكد لإشعار مدين '.$locked->return_number,
            ]);
            $movement = $this->treasury->deposit($treasuryAccount, $cashAmount, CarbonImmutable::parse($date)->toDateString(), $this->controls->account(ControlAccountPurpose::SupplierAdvances), $actor, $requestKey,
                exchangeRate: $rate, denomination: $treasuryAccount->currency_code === 'SYP' ? SypDenomination::New : null, description: 'تعويض مورد '.$locked->return_number.'؛ مرجع '.$reference, source: $payment, offsetFunctionalAmount: $functionalSettlement, offsetCurrencyCode: $invoice->currency, offsetOriginalAmount: $normalized);
            $locked->update(['reimbursed_total' => bcadd((string) $locked->reimbursed_total, $normalized, 4)]);
            $this->audit->record('purchase_return.reimbursement_received', $payment, $actor, newValues: ['treasury_movement_id' => $movement->id, 'amount' => $normalized, 'reference' => trim($reference)], request: request());

            return $payment;
        }, attempts: 3);
    }

    private function authorizePayout(User $actor, string $permission, string $requestKey, string $reference, bool $confirmed): void
    {
        if (! $actor->can($permission) || ! $actor->can('accounting.treasury.manage') || ! Str::isUuid($requestKey)) {
            throw new DomainException('لا تملك صلاحية حركة المرتجع والخزينة أو مفتاح الطلب غير صالح.');
        }
        if (! $confirmed || mb_strlen(trim($reference)) < 4) {
            throw new DomainException('أكد التحويل أو القبض الفعلي وأدخل مرجعاً موثقاً قبل حركة الخزينة.');
        }
    }

    private function assertSettlementMethod(PaymentMethod $method): void
    {
        if (! in_array($method, [PaymentMethod::Cash, PaymentMethod::BankTransfer, PaymentMethod::Wallet, PaymentMethod::ShamCash], true)) {
            throw new DomainException('اختر طريقة قبض أو رد فعلية مدعومة للخزينة.');
        }
    }

    private function assertPayoutAccount(TreasuryAccount $account): void
    {
        $account = TreasuryAccount::query()->lockForUpdate()->findOrFail($account->id);
        if (! $account->is_active || $account->fund_ownership !== FundOwnership::Platform) {
            throw new DomainException('اختر خزينة منصة نشطة.');
        }
    }

    /** @return array{0:string,1:?ExchangeRate} */
    private function settlementAmount(TreasuryAccount $account, string $documentCurrency, string $documentAmount, ?string $treasuryAmount, string $date, bool $receipt): array
    {
        $document = $this->conversion->amount($documentAmount);
        $cash = $this->conversion->amount($treasuryAmount ?? $documentAmount);
        if (bccomp($document, '0', 4) <= 0 || bccomp($cash, '0', 4) <= 0) {
            throw new DomainException('يجب أن يكون مبلغ المستند ومبلغ الخزينة موجبين.');
        }
        $account = TreasuryAccount::query()->findOrFail($account->id);
        $functional = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
        if ($functional === null) {
            throw new DomainException('العملة الوظيفية غير مهيأة.');
        }
        $day = CarbonImmutable::parse($date)->toDateString();
        $cashRate = $account->currency_code === $functional || (! $receipt && $account->currency_code === $documentCurrency) ? null
            : $this->exchangeRates->effectiveRate($account->currency_code, $functional, ExchangeRateType::Accounting, $day);
        if ($account->currency_code !== $documentCurrency) {
            if ($treasuryAmount === null) {
                throw new DomainException('أدخل المبلغ الفعلي بعملة الخزينة للتحويل بين عملتين.');
            }
            $documentRate = $documentCurrency === $functional ? null
                : $this->exchangeRates->effectiveRate($documentCurrency, $functional, ExchangeRateType::Accounting, $day);
            $documentFunctional = $documentRate === null ? $document : $this->conversion->convert($document, (string) $documentRate->rate);
            $cashFunctional = $cashRate === null ? $cash : $this->conversion->convert($cash, (string) $cashRate->rate);
            $difference = bcsub($documentFunctional, $cashFunctional, 4);
            if (bccomp($difference, '0.0001', 4) > 0 || bccomp($difference, '-0.0001', 4) < 0) {
                throw new DomainException('مبلغ الخزينة لا يطابق قيمة المستند بسعر الصرف المحاسبي في تاريخ التسوية.');
            }
        } elseif ($treasuryAmount !== null && bccomp($cash, $document, 4) !== 0) {
            throw new DomainException('مبلغ الخزينة يجب أن يساوي مبلغ المستند عند تطابق العملة.');
        }

        return [$cash, $cashRate];
    }

    private function functionalPayoutAmount(SalesReturn|PurchaseReturn $return, ControlAccountPurpose $purpose, string $amount, string $remaining): string
    {
        $accountId = $this->controls->account($purpose)->id;
        $original = JournalEntryLine::query()->where('journal_entry_id', $return->journal_entry_id)->where('account_id', $accountId)->first();
        $functionalOriginal = $return instanceof SalesReturn ? $original?->credit : $original?->debit;
        if ($functionalOriginal === null || bccomp((string) $functionalOriginal, '0', 4) <= 0) {
            throw new DomainException('قيمة حق المرتجع التاريخية غير مكتملة؛ طابق الإشعار قبل الدفع.');
        }
        $paid = '0.0000';
        $payments = Payment::query()->where('payable_type', $return->getMorphClass())->where('payable_id', $return->id)->orderBy('id')->get();
        foreach ($payments as $payment) {
            $movement = TreasuryMovement::query()->where('source_type', $payment->getMorphClass())->where('source_id', $payment->id)->first();
            $line = $movement?->journal_entry_id === null ? null : JournalEntryLine::query()->where('journal_entry_id', $movement->journal_entry_id)->where('account_id', $accountId)->first();
            $functionalPaid = $return instanceof SalesReturn ? $line?->debit : $line?->credit;
            if ($functionalPaid === null) {
                throw new DomainException('حركة رد تاريخية بلا قيد مطابق؛ طابقها قبل دفعة جديدة.');
            }
            $paid = bcadd($paid, (string) $functionalPaid, 4);
        }
        $functionalRemaining = bcsub((string) $functionalOriginal, $paid, 4);
        if (bccomp($functionalRemaining, '0', 4) <= 0 || bccomp($remaining, '0', 4) <= 0) {
            throw new DomainException('القيمة الدفترية المتبقية للمرتجع غير صالحة.');
        }

        return bccomp($amount, $remaining, 4) === 0
            ? $functionalRemaining : $this->conversion->proportion($amount, $remaining, $functionalRemaining);
    }

    private function authorize(User $actor, string $permission, string $requestKey, string $reason): void
    {
        if (! $actor->can($permission) || ! Str::isUuid($requestKey)) {
            throw new DomainException('لا تملك صلاحية المرتجع أو أن مفتاح الطلب غير صالح.');
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new DomainException('أدخل سبباً موثقاً للمرتجع من خمسة أحرف على الأقل.');
        }
    }

    /** @param array<int, string> $quantities @param array<int, string> $dispositions */
    private function requestHash(array $quantities, string $reason, array $dispositions = []): string
    {
        ksort($quantities);
        ksort($dispositions);

        return hash('sha256', json_encode([$quantities, trim($reason), $dispositions], JSON_THROW_ON_ERROR));
    }

    private function assertPosted(SalesInvoice|PurchaseInvoice $invoice): void
    {
        if ($invoice->status !== DocumentStatus::Posted) {
            throw new DomainException('المرتجع متاح للفواتير المرحلة فقط.');
        }
    }

    private function openItem(SalesInvoice|PurchaseInvoice $invoice): OpenItem
    {
        $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->lockForUpdate()->first();
        if ($item === null || $item->recognition_journal_entry_id === null || $item->recognitionJournalEntry?->reversal()->exists()
            || $item->currency_code !== strtoupper($invoice->currency)
            || $item->party_id !== ($invoice instanceof SalesInvoice ? $invoice->customer_id : $invoice->supplier_id)) {
            throw new DomainException('ذمة الفاتورة التاريخية غير مكتملة أو غير مطابقة؛ طابقها قبل المرتجع.');
        }

        return $item;
    }

    private function assertReturnProjection(SalesInvoice|PurchaseInvoice $invoice, OpenItem $openItem): void
    {
        if ($invoice->payments()->whereNull('settlement_payment_id')
            ->whereNotIn('id', DeliveryCompanyCollection::query()->whereNotNull('payment_id')->select('payment_id'))->exists()) {
            throw new DomainException('دفعات الفاتورة التاريخية غير مربوطة بالخزينة؛ يلزم مطابقتها قبل المرتجع.');
        }
        $returned = '0.0000';
        $liabilities = '0.0000';
        foreach ($invoice->returns()->where('status', DocumentStatus::Posted->value)->get() as $return) {
            $returned = bcadd($returned, (string) $return->total, 4);
            $liabilities = bcadd($liabilities, (string) ($invoice instanceof SalesInvoice ? $return->refund_liability : $return->reimbursement_due), 4);
        }
        $discounted = '0.0000';
        if ($invoice instanceof SalesInvoice) {
            foreach ($invoice->discounts()->where('status', DocumentStatus::Posted->value)->get() as $discount) {
                $discounted = bcadd($discounted, (string) $discount->amount, 4);
            }
        }
        $outstanding = $openItem->currency_code === 'SYP' && $openItem->syp_denomination === SypDenomination::Old
            ? bcmul((string) $openItem->outstanding_amount, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4)
            : (string) $openItem->outstanding_amount;
        $credit = $openItem->currency_code === 'SYP' && $openItem->syp_denomination === SypDenomination::Old
            ? bcmul($liabilities, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 4) : $liabilities;
        $expectedPaid = bcadd(bcsub(bcsub(bcsub((string) $invoice->grand_total, $returned, 4), $discounted, 4), $outstanding, 4), $credit, 4);
        if (bccomp($expectedPaid, (string) $invoice->paid_total, 4) !== 0) {
            throw new DomainException('الدفعات والذمة والمرتجعات السابقة لا تتطابق؛ يلزم تصحيح تاريخي قبل المرتجع.');
        }
    }

    private function syncPaymentStatus(SalesInvoice|PurchaseInvoice $invoice): void
    {
        $returned = (string) $invoice->returns()->where('status', DocumentStatus::Posted->value)->sum('total');
        $discounted = $invoice instanceof SalesInvoice
            ? (string) $invoice->discounts()->where('status', DocumentStatus::Posted->value)->sum('amount')
            : '0.0000';
        $net = bcsub(bcsub((string) $invoice->grand_total, $returned, 4), $discounted, 4);
        $paid = (string) $invoice->paid_total;
        $status = bccomp($paid, '0', 4) === 0 ? PaymentStatus::Unpaid
            : (bccomp($paid, $net, 4) >= 0 ? PaymentStatus::Paid : PaymentStatus::PartiallyPaid);
        $invoice->update(['payment_status' => $status]);
    }

    private function originalMovement(SalesInvoice|PurchaseInvoice $invoice, int $itemId, InventoryMovementType $type): StockMovement
    {
        $key = Uuid::uuid5(Uuid::NAMESPACE_DNS, ($type === InventoryMovementType::Sale ? 'sales-issue:' : 'purchase-receipt:')."{$invoice->id}:{$itemId}")->toString();
        $movement = StockMovement::query()->where('idempotency_key', $key)->where('reference_type', $invoice->getMorphClass())->where('reference_id', $invoice->id)->where('type', $type)->first();
        if ($movement === null || $movement->functional_value_change === null || $movement->valuation_currency_code === null) {
            throw new DomainException('حركة التكلفة التاريخية للبند غير موجودة؛ يمنع هذا المرتجع وحده حتى المطابقة.');
        }

        return $movement;
    }

    /**
     * @param  Collection<int, SalesInvoiceItem>  $items
     * @return array<int, string>
     */
    private function salesTaxByItem(SalesInvoice $invoice, Collection $items): array
    {
        $storedTax = $items->reduce(fn (string $total, SalesInvoiceItem $item): string => bcadd($total, (string) $item->tax_total, 4), '0.0000');
        $invoiceTax = (string) $invoice->tax_total;
        if (bccomp($storedTax, $invoiceTax, 4) === 0) {
            return $items->mapWithKeys(fn (SalesInvoiceItem $item): array => [$item->id => (string) $item->tax_total])->all();
        }
        if (bccomp($storedTax, '0', 4) !== 0) {
            throw new DomainException('توزيع ضريبة البنود التاريخية لا يطابق ضريبة الفاتورة؛ يلزم مطابقة.');
        }
        $net = $items->reduce(fn (string $total, SalesInvoiceItem $item): string => bcadd($total, (string) $item->line_total, 4), '0.0000');
        if (bccomp($net, '0', 4) <= 0 && bccomp($invoiceTax, '0', 4) > 0) {
            throw new DomainException('لا يمكن توزيع الضريبة دون قيمة بنود أصلية موجبة.');
        }
        $allocated = '0.0000';
        $taxByItem = [];
        foreach ($items->values() as $index => $item) {
            $tax = $index === $items->count() - 1
                ? bcsub($invoiceTax, $allocated, 4)
                : $this->conversion->proportion((string) $item->line_total, $net, $invoiceTax);
            $taxByItem[$item->id] = $tax;
            $allocated = bcadd($allocated, $tax, 4);
        }

        return $taxByItem;
    }

    /**
     * Reconstruct line allocations in journal order without changing posted history.
     *
     * @param  Collection<int, SalesInvoiceItem>  $items
     * @return array<int, array{quantity:string, returned:string, discount:string}>|null
     */
    private function salesDiscountState(SalesInvoice $invoice, Collection $items, bool $includeUndiscountedHistory = false): ?array
    {
        $discounts = $invoice->discounts()->where('status', DocumentStatus::Posted->value)->get();
        if ($discounts->isEmpty() && ! $includeUndiscountedHistory) {
            return null;
        }

        $returns = $invoice->returns()->with('items')->where('status', DocumentStatus::Posted->value)->get();
        $events = $discounts->concat($returns)->sortBy('journal_entry_id')->values();
        $journalIds = $events->pluck('journal_entry_id');
        if ($journalIds->contains(null) || $journalIds->unique()->count() !== $events->count()) {
            throw new DomainException('سجل الخصومات والمرتجعات غير مكتمل؛ يلزم مطابقته قبل إنشاء مرتجع.');
        }
        $journals = JournalEntry::query()->whereIn('id', $journalIds)->get()->keyBy('id');
        $state = [];
        foreach ($items as $item) {
            $state[$item->id] = ['quantity' => '0.0000', 'returned' => '0.0000', 'discount' => '0.0000'];
        }

        foreach ($events as $event) {
            $journal = $journals->get($event->journal_entry_id);
            $isReturn = $event instanceof SalesReturn;
            if ($journal === null || $journal->status !== JournalEntryStatus::Posted
                || $journal->source_type !== $event->getMorphClass()
                || (string) $journal->source_id !== (string) $event->id
                || $journal->posting_type !== ($isReturn ? 'sales_return.credit_note' : 'sales_invoice.discount_credit_note')
                || $journal->reversal()->exists()) {
                throw new DomainException('قيد خصم أو مرتجع سابق غير صالح؛ يلزم مطابقته قبل إنشاء مرتجع.');
            }
            if (! $isReturn) {
                $this->allocateSalesDiscount($items, $state, (string) $event->amount);

                continue;
            }

            $sum = '0.0000';
            foreach ($event->items as $returnedItem) {
                $id = $returnedItem->sales_invoice_item_id;
                $item = $items->get($id);
                if ($item === null || ! isset($state[$id])) {
                    throw new DomainException('بند مرتجع تاريخي غير متاح؛ يلزم مطابقته قبل إنشاء مرتجع.');
                }
                $remaining = bcsub((string) $item->quantity, $state[$id]['quantity'], 4);
                $quantity = (string) $returnedItem->quantity;
                if (bccomp($quantity, '0', 4) <= 0 || bccomp($quantity, $remaining, 4) > 0) {
                    throw new DomainException('كمية مرتجع تاريخي غير متطابقة؛ يلزم مراجعتها.');
                }
                $gross = $this->share($quantity, $remaining, (string) $item->line_total, $state[$id]['returned'], (string) $item->quantity);
                $remainingGross = bcsub((string) $item->line_total, $state[$id]['returned'], 4);
                $discount = $this->remainingDiscountShare($quantity, $remaining, $state[$id]['discount'], $gross, $remainingGross);
                if (bccomp(bcsub($gross, $discount, 4), (string) $returnedItem->line_total, 4) !== 0) {
                    throw new DomainException('خصم مرتجع تاريخي غير مطابق؛ يلزم تسويته محاسبياً قبل إنشاء مرتجع جديد.');
                }
                $state[$id]['quantity'] = bcadd($state[$id]['quantity'], $quantity, 4);
                $state[$id]['returned'] = bcadd($state[$id]['returned'], $gross, 4);
                $state[$id]['discount'] = bcsub($state[$id]['discount'], $discount, 4);
                $sum = bcadd($sum, bcadd((string) $returnedItem->line_total, (string) $returnedItem->tax_total, 4), 4);
            }
            if (bccomp($sum, (string) $event->total, 4) !== 0) {
                throw new DomainException('مجموع بنود مرتجع تاريخي لا يطابق إشعاره؛ يلزم مطابقته.');
            }
        }

        return $state;
    }

    /** @return array<int, string> */
    public function salesDiscountAllocations(SalesInvoice $invoice, string $amount): array
    {
        $items = $invoice->items()->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $state = $this->salesDiscountState($invoice, $items, true);
        $before = $state;
        $this->allocateSalesDiscount($items, $state, $amount);
        $allocations = [];
        foreach ($state as $itemId => $values) {
            $share = bcsub($values['discount'], $before[$itemId]['discount'], 4);
            if (bccomp($share, '0', 4) > 0) {
                $allocations[$itemId] = $share;
            }
        }

        return $allocations;
    }

    /**
     * @param  Collection<int, SalesInvoiceItem>  $items
     * @param  array<int, array{quantity:string, returned:string, discount:string}>  $state
     */
    private function allocateSalesDiscount(Collection $items, array &$state, string $amount): void
    {
        $eligible = [];
        $remainingBase = '0.0000';
        foreach ($items as $item) {
            $base = bcsub(bcsub((string) $item->line_total, $state[$item->id]['returned'], 4), $state[$item->id]['discount'], 4);
            if (bccomp($base, '0', 4) < 0) {
                throw new DomainException('قيمة بند تاريخي لا تطابق خصوماته ومرتجعاته.');
            }
            if (bccomp($base, '0', 4) > 0) {
                $eligible[$item->id] = $base;
                $remainingBase = bcadd($remainingBase, $base, 4);
            }
        }
        if (bccomp($amount, $remainingBase, 4) > 0) {
            throw new DomainException('الخصم التاريخي أكبر من قيمة البنود المتاحة؛ يلزم مطابقته قبل المرتجع.');
        }
        $remainingDiscount = $amount;
        foreach ($eligible as $id => $base) {
            $share = bccomp($base, $remainingBase, 4) === 0
                ? $remainingDiscount
                : $this->conversion->proportion($base, $remainingBase, $remainingDiscount);
            $share = $this->lesser($share, $base);
            $state[$id]['discount'] = bcadd($state[$id]['discount'], $share, 4);
            $remainingDiscount = bcsub($remainingDiscount, $share, 4);
            $remainingBase = bcsub($remainingBase, $base, 4);
        }
        if (bccomp($remainingDiscount, '0', 4) !== 0) {
            throw new DomainException('تعذر توزيع خصم الفاتورة بدقة على البنود.');
        }
    }

    private function remainingDiscountShare(string $quantity, string $remaining, string $discount, string $gross, string $remainingGross): string
    {
        if (bccomp($discount, '0', 4) === 0) {
            return '0.0000';
        }

        $share = bccomp($quantity, $remaining, 4) === 0
            ? $discount
            : $this->conversion->proportion($quantity, $remaining, $discount);
        $share = $this->lesser($share, $gross);
        $minimum = bcsub($discount, bcsub($remainingGross, $gross, 4), 4);

        return bccomp($share, $minimum, 4) < 0 ? $minimum : $share;
    }

    /** @return array{string,string,string,string} */
    private function priorSalesAmounts(SalesInvoiceItem $item): array
    {
        $prior = DB::table('sales_return_items')->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->where('sales_invoice_item_id', $item->id)->where('sales_returns.status', DocumentStatus::Posted->value)
            ->selectRaw('SUM(quantity) AS quantity, SUM(line_total) AS amount, SUM(functional_cost) AS cost, SUM(tax_total) AS tax')->first();

        return [(string) ($prior->quantity ?? '0.0000'), (string) ($prior->amount ?? '0.0000'), (string) ($prior->cost ?? '0.0000'), (string) ($prior->tax ?? '0.0000')];
    }

    /** @return array{string,string,string} */
    private function priorPurchaseAmounts(PurchaseInvoiceItem $item): array
    {
        $prior = DB::table('purchase_return_items')->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->where('purchase_invoice_item_id', $item->id)->where('purchase_returns.status', DocumentStatus::Posted->value)
            ->selectRaw('SUM(quantity) AS quantity, SUM(line_total) AS amount, SUM(functional_cost) AS cost')->first();

        return [(string) ($prior->quantity ?? '0.0000'), (string) ($prior->amount ?? '0.0000'), (string) ($prior->cost ?? '0.0000')];
    }

    private function share(string $quantity, string $remaining, string $original, string $prior, string $originalQuantity): string
    {
        return bccomp($quantity, $remaining, 4) === 0
            ? bcsub($original, $prior, 4)
            : $this->conversion->proportion($quantity, $originalQuantity, $original);
    }

    private function normalizeInvoiceAmount(SalesInvoice|PurchaseInvoice $invoice, string $amount): string
    {
        return $invoice->currency === 'SYP'
            ? $this->conversion->normalizeSyp($amount, $invoice->syp_denomination ?? throw new DomainException('تسمية الليرة التاريخية غير متاحة.'))
            : $amount;
    }

    private function lesser(string $first, string $second): string
    {
        return bccomp($first, $second, 4) <= 0 ? $first : $second;
    }

    /** @param array<int, array{account_id:int,debit?:string,credit?:string}> $lines */
    private function addLine(array &$lines, int $accountId, string $amount, bool $debit): void
    {
        if (bccomp($amount, '0', 4) > 0) {
            $lines[] = ['account_id' => $accountId, $debit ? 'debit' : 'credit' => $amount];
        }
    }

    private function financialAccount(FinancialAccountPurpose $purpose): int
    {
        $mapping = AccountingAccountMapping::query()->where('purpose', $purpose->value)->with('account')->first();
        if ($mapping?->account === null) {
            throw new DomainException('الحساب المالي المطلوب للمرتجع غير مربوط: '.$purpose->label());
        }

        return $mapping->account->id;
    }
}

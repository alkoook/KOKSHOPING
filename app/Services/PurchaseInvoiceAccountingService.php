<?php

namespace App\Services;

use App\Enums\AccountingReadinessStatus;
use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FulfillmentMode;
use App\Enums\InventoryMovementType;
use App\Enums\JournalEntryStatus;
use App\Enums\OpenItemType;
use App\Enums\SypDenomination;
use App\Models\AccountingConfiguration;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\StockMovement;
use App\Models\User;
use DomainException;
use Ramsey\Uuid\Uuid;

class PurchaseInvoiceAccountingService
{
    public const POSTING_TYPE = 'purchase_invoice.recognition';

    public function __construct(
        private FinancialReadinessService $readiness,
        private AccountingPostingService $posting,
        private AccountingControlAccountService $controls,
        private ExchangeRateService $exchangeRates,
        private CurrencyConversionService $conversion,
        private OpenItemService $openItems,
    ) {}

    /** @return array<string, mixed> */
    public function readinessFor(PurchaseInvoice $invoice, User $actor, ?string $recognitionDate = null, bool $receiptAlreadyProcessed = false): array
    {
        $recognitionDate ??= now()->toDateString();
        $result = $this->readiness->assess(
            'purchase_invoice',
            $recognitionDate,
            strtoupper($invoice->currency),
            $actor,
            (string) $invoice->tax_total,
            includesShipping: bccomp((string) $invoice->shipping_total, '0', 4) > 0,
        );

        foreach ($this->invoiceIssues($invoice, $receiptAlreadyProcessed) as [$kind, $message, $action]) {
            $key = match ($kind) {
                'decision' => 'business_decisions',
                default => 'missing_configuration',
            };
            $result[$key][] = $message;
            $result['next_actions'][] = $action;
        }

        foreach (['missing_configuration', 'reasons', 'business_decisions', 'next_actions'] as $key) {
            $result[$key] = array_values(array_unique($result[$key]));
        }

        $result['status'] = $result['missing_configuration'] !== []
            ? AccountingReadinessStatus::NotReady->value
            : ($result['business_decisions'] !== [] ? AccountingReadinessStatus::BusinessDecisionRequired->value : AccountingReadinessStatus::Ready->value);

        return $result;
    }

    public function assertReadyForPosting(PurchaseInvoice $invoice, User $actor, bool $goodsReceivedAndControlTransferred, string $recognitionDate): void
    {
        if (! $actor->can('purchases.create')) {
            throw new DomainException('The user is not authorized to post administrative purchase invoices.');
        }

        if (! $goodsReceivedAndControlTransferred) {
            throw new DomainException('أكد استلام البضاعة وفحصها وانتقال السيطرة إلى المنشأة قبل اعتماد الفاتورة.');
        }

        $status = $this->readinessFor($invoice, $actor, $recognitionDate);

        if ($status['status'] !== AccountingReadinessStatus::Ready->value) {
            $details = array_merge($status['missing_configuration'], $status['business_decisions'], $status['reasons']);
            throw new DomainException('فاتورة الشراء غير جاهزة للترحيل المحاسبي: '.implode(' ', array_unique($details)));
        }

        if ($invoice->payments()->exists()
            || bccomp((string) $invoice->paid_total, '0', 4) > 0
            || $invoice->payment_status?->value !== 'unpaid'
            || $invoice->returns()->exists()
            || OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->exists()
            || JournalEntry::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->exists()) {
            throw new DomainException('لا يمكن ربط فاتورة لها دفعات أو تسويات أو مرتجعات أو قيود مالية سابقة؛ طابقها محاسبياً أولاً.');
        }
    }

    public function recognize(PurchaseInvoice $invoice, User $actor, string $recognitionDate): JournalEntry
    {
        $status = $this->readinessFor($invoice, $actor, $recognitionDate, receiptAlreadyProcessed: true);

        if ($status['status'] !== AccountingReadinessStatus::Ready->value) {
            throw new DomainException('تغيرت جاهزية المحاسبة قبل الترحيل؛ أعد فحص الإعدادات.');
        }

        $this->assertReceiptPresent($invoice);

        $functionalCurrency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');

        if (! is_string($functionalCurrency) || $functionalCurrency === '') {
            throw new DomainException('العملة الوظيفية غير معتمدة.');
        }

        $currencyCode = strtoupper($invoice->currency);
        $exchangeRate = $currencyCode === $functionalCurrency
            ? null
            : $this->exchangeRates->effectiveRate($currencyCode, $functionalCurrency, ExchangeRateType::Accounting, $recognitionDate);
        $denomination = $currencyCode === 'SYP' ? $invoice->syp_denomination : null;
        $inventoryValue = $invoice->items->reduce(
            fn (string $total, PurchaseInvoiceItem $item): string => bcadd($total, (string) $item->line_total, 4),
            '0.0000',
        );
        $inventory = $this->controls->account(ControlAccountPurpose::InventoryAsset);
        $payables = $this->controls->account(ControlAccountPurpose::Payables);
        $lines = [
            $this->line($inventory->id, $currencyCode, $inventoryValue, true, $denomination, $exchangeRate?->id, 'Inventory acquired under purchase invoice '.$invoice->invoice_number),
            $this->line($payables->id, $currencyCode, (string) $invoice->grand_total, false, $denomination, $exchangeRate?->id, 'Supplier payable '.$invoice->invoice_number),
        ];

        $entry = $this->posting->postAdministrativePurchaseInvoice(
            $invoice,
            $recognitionDate,
            'Purchase invoice recognition '.$invoice->invoice_number,
            $lines,
            $actor,
            $this->recognitionKey($invoice),
        );

        $this->openItems->recognizeSupplierPayable(
            $invoice,
            $entry,
            $actor,
            Uuid::uuid5(Uuid::NAMESPACE_DNS, 'purchase-invoice-payable:'.$invoice->id)->toString(),
        );

        return $entry;
    }

    public function assertAlreadyRecognized(PurchaseInvoice $invoice, User $actor): JournalEntry
    {
        $entry = $this->recognitionEntry($invoice);
        $item = $this->payable($invoice);

        if ($entry === null || $item === null || $item->recognition_journal_entry_id !== $entry->id) {
            throw new DomainException('فاتورة الشراء مرحّلة تاريخياً أو أن بيانات ترحيلها والذمم غير مكتملة؛ لا يُنشأ لها ترحيل رجعي تلقائي.');
        }

        if ($entry->reversal()->exists()) {
            throw new DomainException('تم عكس قيد فاتورة الشراء بينما ما زالت الفاتورة معتمدة؛ يلزم إصلاح الحالة يدوياً.');
        }

        $this->assertReceiptPresent($invoice);

        $this->openItems->recognizeSupplierPayable(
            $invoice,
            $entry,
            $actor,
            Uuid::uuid5(Uuid::NAMESPACE_DNS, 'purchase-invoice-payable:'.$invoice->id)->toString(),
        );

        $currencyCode = strtoupper($invoice->currency);
        $denomination = $currencyCode === 'SYP' ? $invoice->syp_denomination : null;
        $originalAmount = $this->conversion->amount((string) $invoice->grand_total);
        $normalizedAmount = $currencyCode === 'SYP'
            ? $this->conversion->normalizeSyp($originalAmount, $denomination ?? throw new DomainException('SYP purchase invoices require an explicit denomination.'))
            : $originalAmount;
        $inventoryAmount = $invoice->items()->sum('line_total');
        $entry->loadMissing('lines');
        $debitLines = $entry->lines->filter(fn ($line): bool => bccomp((string) $line->transaction_debit, '0', 4) > 0);
        $creditLines = $entry->lines->filter(fn ($line): bool => bccomp((string) $line->transaction_credit, '0', 4) > 0);

        if ($item->party_type !== $invoice->supplier->getMorphClass()
            || (string) $item->party_id !== (string) $invoice->supplier_id
            || $item->currency_code !== $currencyCode
            || bccomp((string) $item->original_amount, (string) $invoice->grand_total, 4) !== 0
            || bccomp((string) $item->normalized_amount, $normalizedAmount, 4) !== 0
            || $item->syp_denomination !== $denomination
            || $debitLines->count() !== 1
            || $creditLines->count() !== 1
            || $entry->lines->count() !== 2
            || $debitLines->first()->transaction_currency_code !== $currencyCode
            || $creditLines->first()->transaction_currency_code !== $currencyCode
            || bccomp((string) $debitLines->first()->transaction_debit, (string) $inventoryAmount, 4) !== 0
            || bccomp((string) $creditLines->first()->transaction_credit, (string) $invoice->grand_total, 4) !== 0
            || $debitLines->first()->syp_denomination !== $denomination
            || $creditLines->first()->syp_denomination !== $denomination) {
            throw new DomainException('تمت إعادة محاولة فاتورة ببيانات مالية مختلفة عن القيد الأصلي؛ أوقف المعالجة وراجع السجل.');
        }

        return $entry;
    }

    public function reverseRecognitionIfPresent(PurchaseInvoice $invoice, User $actor, string $reason): ?JournalEntry
    {
        $entry = $this->recognitionEntry($invoice);
        $item = $this->payable($invoice);

        if ($entry === null && $item === null) {
            return null;
        }

        if ($entry === null || $item === null || $item->recognition_journal_entry_id !== $entry->id) {
            throw new DomainException('بيانات القيد وذمم المورد غير متطابقة؛ أوقف الإلغاء واطلب مراجعة محاسبية.');
        }

        if ($item->allocations()->exists()) {
            throw new DomainException('لا يمكن إلغاء فاتورة لها ذمم مخصصة لتسوية مالية.');
        }

        $reversal = $this->posting->reverse(
            $entry,
            now()->toDateString(),
            'إلغاء فاتورة الشراء '.$invoice->invoice_number.'؛ السبب: '.trim($reason),
            $actor,
            Uuid::uuid5(Uuid::NAMESPACE_DNS, 'purchase-invoice-reversal:'.$invoice->id)->toString(),
            administrativePurchaseInvoiceCancellation: true,
        );
        $this->openItems->cancelSupplierPayable($item, $actor, $reason);

        return $reversal;
    }

    /** @return array{entry:?JournalEntry,reversal:?JournalEntry,payable:?OpenItem,readiness:?array<string,mixed>} */
    public function overview(PurchaseInvoice $invoice, User $actor): array
    {
        $entry = $this->recognitionEntry($invoice);
        $payable = $this->payable($invoice);
        $status = match (true) {
            $entry !== null && ($payable === null || $payable->recognition_journal_entry_id !== $entry->id) => 'integrity_error',
            $entry !== null && $entry->reversal()->exists() => 'reversed',
            $entry !== null => 'recognized',
            $invoice->status->value === 'draft' => 'pending',
            default => 'legacy_or_unintegrated',
        };

        return [
            'status' => $status,
            'entry' => $entry,
            'reversal' => $entry?->reversal()->first(),
            'payable' => $payable,
            'functional_amount' => $payable?->functional_amount,
            'functional_currency' => $entry?->functional_currency_code
                ?? AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code'),
            'readiness' => $invoice->status->value === 'draft' ? $this->readinessFor($invoice, $actor) : null,
        ];
    }

    private function recognitionEntry(PurchaseInvoice $invoice): ?JournalEntry
    {
        return JournalEntry::query()
            ->with(['lines.account', 'period', 'reversal'])
            ->where('source_type', $invoice->getMorphClass())
            ->where('source_id', $invoice->getKey())
            ->where('posting_type', self::POSTING_TYPE)
            ->where('status', JournalEntryStatus::Posted)
            ->first();
    }

    private function payable(PurchaseInvoice $invoice): ?OpenItem
    {
        return OpenItem::query()
            ->where('source_type', $invoice->getMorphClass())
            ->where('source_id', $invoice->getKey())
            ->where('type', OpenItemType::Payable)
            ->first();
    }

    private function assertReceiptPresent(PurchaseInvoice $invoice): void
    {
        if ($invoice->items->isEmpty()) {
            throw new DomainException('لا يمكن إثبات أصل المخزون دون بنود فاتورة.');
        }

        foreach ($invoice->items as $item) {
            $variant = $item->variant;

            if ($variant === null || $variant->product === null
                || ! $variant->track_inventory || ! $variant->product->track_inventory
                || ($variant->product->fulfillment_mode !== null && $variant->product->fulfillment_mode !== FulfillmentMode::StockOwned)) {
                throw new DomainException('لا يمكن ترحيل حساب فاتورة الشراء دون صنف مخزون مملوك ومصنف للتتبع.');
            }

            $expectedKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, "purchase-receipt:{$invoice->id}:{$item->id}")->toString();
            $movement = StockMovement::query()
                ->where('idempotency_key', $expectedKey)
                ->where('reference_type', $invoice->getMorphClass())
                ->where('reference_id', $invoice->id)
                ->where('product_variant_id', $variant->id)
                ->where('warehouse_id', $invoice->warehouse_id)
                ->where('type', InventoryMovementType::Purchase)
                ->first();

            if ($movement === null
                || bccomp((string) $movement->quantity_change, (string) $item->quantity, 4) !== 0
                || bccomp(bcsub((string) $movement->quantity_after, (string) $movement->quantity_before, 4), (string) $item->quantity, 4) !== 0) {
                throw new DomainException('لم يُسجل استلام مخزون موثوق يطابق هذه الفاتورة؛ لا يمكن إثبات الأصل أو ذمة المورد.');
            }
        }
    }

    /** @return list<array{0:string,1:string,2:string}> */
    private function invoiceIssues(PurchaseInvoice $invoice, bool $receiptAlreadyProcessed = false): array
    {
        $issues = [];

        if ($invoice->supplier === null || $invoice->supplier->status?->value !== 'active') {
            $issues[] = ['missing', 'المورد غير موجود أو غير نشط.', 'اختر مورداً نشطاً وتحقق من هوية المورد على الفاتورة.'];
        }

        if ((strtoupper($invoice->currency) === 'SYP') !== ($invoice->syp_denomination instanceof SypDenomination)) {
            $issues[] = ['missing', 'فاتورة SYP تتطلب تحديد الليرة القديمة أو الجديدة صراحةً؛ لا تُستنتج التسمية التاريخية.', 'حدّد التسمية للفواتير الجديدة، وراجع الفواتير القديمة يدوياً دون تعديل تلقائي.'];
        }

        if ($invoice->payments()->exists()
            || bccomp((string) $invoice->paid_total, '0', 4) > 0
            || $invoice->payment_status?->value !== 'unpaid'
            || $invoice->returns()->exists()
            || OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->exists()
            || JournalEntry::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->exists()) {
            $issues[] = ['missing', 'توجد دفعة أو تسوية أو مرتجع أو قيد سابق على هذه الفاتورة.', 'طابق السجل المالي السابق قبل إنشاء ذمة جديدة أو إضافة المخزون مرة أخرى.'];
        }

        if (bccomp((string) $invoice->shipping_total, '0', 4) > 0) {
            $issues[] = ['decision', 'رسوم الشحن غير مصنفة بسياسة معتمدة بين رسملة المخزون والمصروف.', 'اعتمد سياسة تصنيف الشحن واربط الحساب المناسب قبل ترحيل فاتورة تحتوي شحناً.'];
        }

        $grossTotal = '0.0000';
        $discountTotal = '0.0000';
        $netTotal = '0.0000';
        foreach ($invoice->items as $item) {
            $quantity = (string) $item->quantity;
            $unitCost = (string) $item->unit_cost;
            $gross = bcmul($quantity, $unitCost, 4);
            $grossTotal = bcadd($grossTotal, $gross, 4);
            $discountTotal = bcadd($discountTotal, (string) $item->discount_total, 4);
            $netTotal = bcadd($netTotal, (string) $item->line_total, 4);

            if (bccomp($quantity, '0', 4) <= 0
                || bccomp($unitCost, '0', 4) < 0
                || bccomp((string) $item->discount_total, '0', 4) < 0
                || bccomp((string) $item->discount_total, $gross, 4) > 0
                || bccomp((string) $item->line_total, bcsub($gross, (string) $item->discount_total, 4), 4) !== 0) {
                $issues[] = ['missing', 'كمية أو تكلفة أو خصم أو إجمالي أحد بنود الشراء غير متسق.', 'صحح تفاصيل البند وإجمالياته في المسودة قبل الترحيل.'];
            }

            if (bccomp((string) $item->tax_total, '0', 4) > 0) {
                $issues[] = ['decision', 'ضريبة بند الشراء لا تحمل تصنيفاً قانونياً/محاسبياً معتمداً.', 'اعتمد معالجة الضريبة وحدد ما إذا كانت قابلة للاسترداد قبل الترحيل.'];
            }

            if ($item->variant === null || $item->variant->product === null) {
                $issues[] = ['missing', 'أحد أصناف الفاتورة أو منتجه لم يعد متاحاً.', 'أوقف الترحيل وراجع مرجع الصنف دون إعادة ربط الفاتورة تلقائياً.'];

                continue;
            }

            $variant = $item->variant;
            $product = $variant->product;

            if (! $variant->track_inventory || ! $product->track_inventory
                || ($product->fulfillment_mode !== null && $product->fulfillment_mode !== FulfillmentMode::StockOwned)) {
                $issues[] = ['decision', 'أحد البنود ليس مخزوناً مملوكاً قابلاً للرسملة وفق تصنيفه الحالي.', 'اعتمد تصنيف البند وحساب معالجته قبل استخدام فاتورة الشراء هذه.'];
            }
        }

        if (! $receiptAlreadyProcessed && StockMovement::query()
            ->where('reference_type', $invoice->getMorphClass())
            ->where('reference_id', $invoice->id)
            ->exists()) {
            $issues[] = ['missing', 'توجد حركة مخزون سابقة مرتبطة بالفاتورة.', 'راجع الحركة الموجودة ولا تعاود اعتماد الفاتورة قبل تسوية مرجعها.'];
        }

        if ($invoice->items->isEmpty()
            || bccomp((string) $invoice->grand_total, '0', 4) <= 0
            || bccomp($netTotal, '0', 4) <= 0
            || bccomp($grossTotal, (string) $invoice->subtotal, 4) !== 0
            || bccomp($discountTotal, (string) $invoice->discount_total, 4) !== 0
            || bccomp(bcadd(bcadd($netTotal, (string) $invoice->tax_total, 4), (string) $invoice->shipping_total, 4), (string) $invoice->grand_total, 4) !== 0) {
            $issues[] = ['missing', 'إجماليات الفاتورة لا تتطابق مع الكميات والتكاليف والخصومات والضرائب المسجلة.', 'أعد حفظ المسودة وتحقق من توزيع الخصم وإجمالي المستند قبل الترحيل.'];
        }

        return $issues;
    }

    /** @return array<string, mixed> */
    private function line(int $accountId, string $currency, string $amount, bool $debit, ?SypDenomination $denomination, ?int $exchangeRateId, string $description): array
    {
        $line = [
            'account_id' => $accountId,
            'transaction_currency_code' => $currency,
            'transaction_debit' => $debit ? $amount : '0.0000',
            'transaction_credit' => $debit ? '0.0000' : $amount,
            'description' => $description,
        ];

        if ($currency === 'SYP') {
            $line['syp_denomination'] = $denomination?->value;
        }

        if ($exchangeRateId !== null) {
            $line['exchange_rate_id'] = $exchangeRateId;
        }

        return $line;
    }

    private function recognitionKey(PurchaseInvoice $invoice): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_DNS, 'purchase-invoice-recognition:'.$invoice->id)->toString();
    }
}

<?php

namespace App\Services;

use App\Enums\AccountingReadinessStatus;
use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\JournalEntryStatus;
use App\Enums\OpenItemType;
use App\Enums\SypDenomination;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\SalesInvoice;
use App\Models\TreasuryMovement;
use App\Models\User;
use DomainException;
use Ramsey\Uuid\Uuid;

class SalesInvoiceAccountingService
{
    public const POSTING_TYPE = 'sales_invoice.recognition';

    public function __construct(
        private FinancialReadinessService $readiness,
        private AccountingPostingService $posting,
        private AccountingControlAccountService $controls,
        private ExchangeRateService $exchangeRates,
        private OpenItemService $openItems,
    ) {}

    /** @return array<string, mixed> */
    public function readinessFor(SalesInvoice $invoice, User $actor, ?string $recognitionDate = null): array
    {
        return $this->readiness->assess(
            'sales_invoice',
            $recognitionDate ?? now()->toDateString(),
            strtoupper($invoice->currency),
            $actor,
            (string) $invoice->tax_total,
            includesShipping: bccomp((string) $invoice->shipping_total, '0', 4) > 0,
        );
    }

    public function assertReadyForPosting(SalesInvoice $invoice, User $actor, bool $controlTransferredConfirmed, string $recognitionDate): void
    {
        if (! $controlTransferredConfirmed) {
            throw new DomainException('أكد تسليم البضاعة وانتقال السيطرة إلى العميل قبل اعتماد الفاتورة.');
        }

        if ($invoice->customer_id === null || $invoice->customer === null) {
            throw new DomainException('لا يمكن إنشاء ذمم محاسبية دون ربط الفاتورة بعميل.');
        }

        if (bccomp((string) $invoice->grand_total, '0', 4) <= 0) {
            throw new DomainException('لا يمكن ترحيل فاتورة بإجمالي صفري أو سالب.');
        }

        $currencyCode = strtoupper($invoice->currency);

        if (($currencyCode === 'SYP') !== ($invoice->syp_denomination instanceof SypDenomination)) {
            throw new DomainException('يجب تحديد تسمية الليرة القديمة أو الجديدة صراحةً، ولا يجوز استنتاجها من القيمة.');
        }

        if ($invoice->payments()->exists()
            || $invoice->returns()->exists()
            || bccomp((string) $invoice->paid_total, '0', 4) !== 0
            || bccomp((string) $invoice->refunded_total, '0', 4) !== 0
            || $invoice->payment_status->value !== 'unpaid') {
            throw new DomainException('لا يمكن ترحيل فاتورة لها دفعات أو مبالغ مستردة أو مرتجعات سابقة.');
        }

        if (OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->exists()
            || TreasuryMovement::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->exists()
            || JournalEntry::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->exists()) {
            throw new DomainException('توجد سجلات مالية سابقة مرتبطة بالفاتورة؛ أوقف الترحيل وراجعها دون إنشاء قيود إضافية.');
        }

        $this->assertInvoiceTotals($invoice);
        $status = $this->readinessFor($invoice, $actor, $recognitionDate);

        if ($status['status'] !== AccountingReadinessStatus::Ready->value) {
            $details = array_merge($status['missing_configuration'], $status['business_decisions'], $status['reasons']);
            throw new DomainException('الفاتورة غير جاهزة للترحيل المحاسبي: '.implode(' ', array_unique($details)));
        }
    }

    public function recognize(SalesInvoice $invoice, User $actor, string $recognitionDate, string $functionalCostTotal): JournalEntry
    {
        $status = $this->readinessFor($invoice, $actor, $recognitionDate);
        if ($status['status'] !== AccountingReadinessStatus::Ready->value) {
            throw new DomainException('تغيرت جاهزية المحاسبة قبل الترحيل؛ أعد فحص الإعدادات.');
        }

        $functionalCurrency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
        if (! is_string($functionalCurrency) || $functionalCurrency === '') {
            throw new DomainException('العملة الوظيفية غير معتمدة.');
        }

        $currencyCode = strtoupper($invoice->currency);
        $exchangeRate = $currencyCode === $functionalCurrency
            ? null
            : $this->exchangeRates->effectiveRate($currencyCode, $functionalCurrency, ExchangeRateType::Accounting, $recognitionDate);
        $denomination = $currencyCode === 'SYP' ? $invoice->syp_denomination : null;
        $lines = [];
        $receivables = $this->controls->account(ControlAccountPurpose::Receivables);
        $revenue = $this->financialAccount(FinancialAccountPurpose::ProductSalesRevenue);
        $this->appendLine($lines, $receivables->id, $currencyCode, (string) $invoice->grand_total, true, $denomination, $exchangeRate?->id);
        $merchandiseRevenue = bcsub((string) $invoice->subtotal, (string) $invoice->discount_total, 4);
        $this->appendLine($lines, $revenue->id, $currencyCode, $merchandiseRevenue, false, $denomination, $exchangeRate?->id);

        if (bccomp((string) $invoice->shipping_total, '0', 4) > 0) {
            $shippingRevenue = $this->financialAccount(FinancialAccountPurpose::ShippingRevenue);
            $this->appendLine($lines, $shippingRevenue->id, $currencyCode, (string) $invoice->shipping_total, false, $denomination, $exchangeRate?->id);
        }

        if (bccomp((string) $invoice->tax_total, '0', 4) > 0) {
            $taxPayable = $this->controls->account(ControlAccountPurpose::SalesTaxPayable);
            $this->appendLine($lines, $taxPayable->id, $currencyCode, (string) $invoice->tax_total, false, $denomination, $exchangeRate?->id);
        }

        if (bccomp($functionalCostTotal, '0', 4) > 0) {
            $costOfGoodsSold = $this->financialAccount(FinancialAccountPurpose::CostOfGoodsSold);
            $inventoryAsset = $this->controls->account(ControlAccountPurpose::InventoryAsset);
            $lines[] = ['account_id' => $costOfGoodsSold->id, 'debit' => $functionalCostTotal];
            $lines[] = ['account_id' => $inventoryAsset->id, 'credit' => $functionalCostTotal];
        }

        $entry = $this->posting->postAdministrativeSalesInvoice(
            $invoice,
            $recognitionDate,
            'Sales invoice recognition '.$invoice->invoice_number,
            $lines,
            $actor,
            $this->recognitionKey($invoice),
        );

        $this->openItems->recognizeSalesReceivable(
            $invoice,
            $entry,
            $actor,
            Uuid::uuid5(Uuid::NAMESPACE_DNS, 'sales-invoice-receivable:'.$invoice->id)->toString(),
        );

        return $entry;
    }

    public function assertAlreadyRecognized(SalesInvoice $invoice): JournalEntry
    {
        $entry = $this->recognitionEntry($invoice);

        if ($entry === null) {
            throw new DomainException('هذه فاتورة مرحّلة تاريخياً أو خارج تكامل المحاسبة؛ لم يتم إنشاء ترحيل رجعي لها.');
        }

        $item = $this->receivable($invoice);
        if ($item === null || $item->recognition_journal_entry_id !== $entry->id) {
            throw new DomainException('بيانات ترحيل الفاتورة والذمم غير مكتملة؛ يلزم فحص محاسبي قبل إعادة المحاولة.');
        }

        return $entry;
    }

    public function reverseRecognitionIfPresent(SalesInvoice $invoice, User $actor, string $reason): ?JournalEntry
    {
        $entry = $this->recognitionEntry($invoice);
        $item = $this->receivable($invoice);

        if ($entry === null && $item === null) {
            return null;
        }

        if ($entry === null || $item === null || $item->recognition_journal_entry_id !== $entry->id) {
            throw new DomainException('بيانات ترحيل الفاتورة والذمم غير مكتملة؛ لا يمكن إلغاء مستند مالي غير متسق.');
        }

        if ($item->allocations()->exists()) {
            throw new DomainException('لا يمكن إلغاء فاتورة لها ذمم مخصصة لتسوية مالية.');
        }

        $reversalReason = 'إلغاء فاتورة '.$invoice->invoice_number.'؛ السبب موثق على الفاتورة';
        $reversalKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, 'sales-invoice-reversal:'.$invoice->id)->toString();
        $reversal = $this->posting->reverse($entry, now()->toDateString(), $reversalReason, $actor, $reversalKey, administrativeSalesInvoiceCancellation: true);
        $this->openItems->cancelSalesReceivable($item, $actor, $reason);

        return $reversal;
    }

    /** @return array{entry:?JournalEntry,reversal:?JournalEntry,receivable:?OpenItem,readiness:?array<string,mixed>} */
    public function overview(SalesInvoice $invoice, User $actor): array
    {
        $entry = $this->recognitionEntry($invoice);
        $reversal = $entry?->reversal()->first();
        $receivable = $this->receivable($invoice);
        $functionalReceivableAmount = '0.0000';

        if ($entry !== null && $receivable !== null) {
            $receivableAccountId = $this->controls->account(ControlAccountPurpose::Receivables)->id;

            foreach ($entry->lines->where('account_id', $receivableAccountId) as $line) {
                $functionalReceivableAmount = bcadd($functionalReceivableAmount, (string) $line->debit, 4);
            }
        }

        $accountingStatus = match (true) {
            $entry !== null && ($receivable === null || $receivable->recognition_journal_entry_id !== $entry->id) => 'integrity_error',
            $entry !== null && $reversal !== null => 'reversed',
            $entry !== null => 'recognized',
            $invoice->status->value === 'draft' => 'pending',
            default => 'legacy_or_unintegrated',
        };

        $costPostingStatus = 'unverified';
        if ($entry !== null) {
            if (bccomp((string) $invoice->cost_total, '0', 4) === 0) {
                $costPostingStatus = 'no_cost';
            } else {
                $entry->loadMissing('lines.account:id,type');
                $costDebit = '0.0000';
                $inventoryCredit = '0.0000';
                foreach ($entry->lines as $line) {
                    if ($line->account?->type === AccountType::Expense) {
                        $costDebit = bcadd($costDebit, (string) $line->debit, 4);
                    }
                    if ($line->account?->type === AccountType::Asset) {
                        $inventoryCredit = bcadd($inventoryCredit, (string) $line->credit, 4);
                    }
                }
                $costPostingStatus = bccomp($costDebit, '0', 4) > 0 && bccomp($costDebit, $inventoryCredit, 4) === 0
                    ? 'posted' : 'missing';
            }
        }

        return [
            'status' => $accountingStatus,
            'entry' => $entry,
            'reversal' => $reversal,
            'receivable' => $receivable,
            'functional_receivable_amount' => $functionalReceivableAmount,
            'functional_currency' => $entry?->functional_currency_code ?? AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code'),
            'readiness' => $invoice->status->value === 'draft' ? $this->readinessFor($invoice, $actor) : null,
            'cost_posting_status' => $costPostingStatus,
        ];
    }

    private function assertInvoiceTotals(SalesInvoice $invoice): void
    {
        $items = $invoice->items()->lockForUpdate()->get();
        if ($items->isEmpty()) {
            throw new DomainException('يجب أن تحتوي فاتورة البيع على بند واحد على الأقل.');
        }

        foreach (['discount_total', 'tax_total', 'shipping_total'] as $amountField) {
            if (bccomp((string) $invoice->{$amountField}, '0', 4) < 0) {
                throw new DomainException('لا يمكن ترحيل تعديلات فاتورة سالبة.');
            }
        }

        $subtotal = '0.0000';
        $discount = '0.0000';
        $netMerchandise = '0.0000';
        $itemTax = '0.0000';

        foreach ($items as $item) {
            $gross = bcmul((string) $item->quantity, (string) $item->unit_price, 4);
            if (bccomp((string) $item->quantity, '0', 4) <= 0
                || bccomp((string) $item->unit_price, '0', 4) <= 0
                || bccomp((string) $item->discount_total, '0', 4) < 0
                || bccomp((string) $item->tax_total, '0', 4) < 0
                || bccomp((string) $item->discount_total, $gross, 4) > 0
                || bccomp((string) $item->line_total, bcsub($gross, (string) $item->discount_total, 4), 4) !== 0) {
                throw new DomainException('تفاصيل البنود أو الخصم لا تتطابق حسابياً؛ لم يتم ترحيل الفاتورة.');
            }

            $subtotal = bcadd($subtotal, $gross, 4);
            $discount = bcadd($discount, (string) $item->discount_total, 4);
            $netMerchandise = bcadd($netMerchandise, (string) $item->line_total, 4);
            $itemTax = bcadd($itemTax, (string) $item->tax_total, 4);
        }

        if (bccomp($subtotal, (string) $invoice->subtotal, 4) !== 0
            || bccomp($discount, (string) $invoice->discount_total, 4) !== 0
            || (bccomp($itemTax, '0', 4) > 0 && bccomp($itemTax, (string) $invoice->tax_total, 4) !== 0)
            || bccomp(bcadd($netMerchandise, bcadd((string) $invoice->tax_total, (string) $invoice->shipping_total, 4), 4), (string) $invoice->grand_total, 4) !== 0) {
            throw new DomainException('إجماليات الفاتورة لا تتطابق مع البنود والخصومات والضريبة والشحن؛ راجع المستند قبل الترحيل.');
        }
    }

    private function appendLine(array &$lines, int $accountId, string $currency, string $amount, bool $debit, ?SypDenomination $denomination, ?int $exchangeRateId): void
    {
        if (bccomp($amount, '0', 4) <= 0) {
            return;
        }

        $line = [
            'account_id' => $accountId,
            'transaction_currency_code' => $currency,
            'transaction_debit' => $debit ? $amount : '0.0000',
            'transaction_credit' => $debit ? '0.0000' : $amount,
        ];

        if ($denomination !== null) {
            $line['syp_denomination'] = $denomination->value;
        }

        if ($exchangeRateId !== null) {
            $line['exchange_rate_id'] = $exchangeRateId;
        }

        $lines[] = $line;
    }

    private function financialAccount(FinancialAccountPurpose $purpose): Account
    {
        $mapping = AccountingAccountMapping::query()->with('account')->where('purpose', $purpose->value)->first();

        if ($mapping?->account === null) {
            throw new DomainException('الحساب المالي المطلوب غير مربوط: '.$purpose->label());
        }

        return $mapping->account;
    }

    private function recognitionEntry(SalesInvoice $invoice): ?JournalEntry
    {
        return JournalEntry::query()
            ->with(['lines', 'reversal', 'period'])
            ->where('source_type', $invoice->getMorphClass())
            ->where('source_id', $invoice->id)
            ->where('posting_type', self::POSTING_TYPE)
            ->where('status', JournalEntryStatus::Posted->value)
            ->first();
    }

    private function receivable(SalesInvoice $invoice): ?OpenItem
    {
        return OpenItem::query()
            ->where('source_type', $invoice->getMorphClass())
            ->where('source_id', $invoice->id)
            ->where('type', OpenItemType::Receivable->value)
            ->first();
    }

    private function recognitionKey(SalesInvoice $invoice): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_DNS, 'sales-invoice-recognition:'.$invoice->id)->toString();
    }
}

<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\FinancialAccountPurpose;
use App\Enums\PaymentStatus;
use App\Models\AccountingAccountMapping;
use App\Models\OpenItem;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceDiscount;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SalesInvoiceDiscountService
{
    public function __construct(
        private AccountingPostingService $posting,
        private AccountingControlAccountService $controls,
        private CurrencyConversionService $conversion,
        private DocumentNumberService $numbers,
        private AuditService $audit,
        private ReturnService $returns,
    ) {}

    public function grantDiscount(SalesInvoice $invoice, User $actor, string $type, string $value, string $reason, string $requestKey): SalesInvoiceDiscount
    {
        $this->authorize($actor, $requestKey, $reason);
        if (! in_array($type, ['fixed', 'percentage'], true)) {
            throw new DomainException('نوع الخصم غير مدعوم.');
        }
        $amount = $this->discountAmount($type, $value, (string) $invoice->grand_total);
        if ($amount === null || bccomp($amount, '0', 4) <= 0) {
            throw new DomainException('قيمة الخصم غير صالحة.');
        }
        $requestHash = hash('sha256', json_encode([$type, $value, trim($reason)], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($invoice, $actor, $type, $value, $amount, $reason, $requestKey, $requestHash): SalesInvoiceDiscount {
            $locked = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $existing = SalesInvoiceDiscount::query()->where('request_key', $requestKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->sales_invoice_id !== $locked->id || $existing->journal_entry_id === null || $existing->request_payload_hash !== $requestHash) {
                    throw new DomainException('مفتاح الخصم مستخدم لمعاملة أخرى أو خصم غير مكتمل.');
                }

                return $existing;
            }
            $this->assertPosted($locked);
            $openItem = $this->openItem($locked);
            $normalized = $this->normalizeInvoiceAmount($locked, $amount);
            if (bccomp($normalized, (string) $openItem->outstanding_amount, 4) > 0) {
                throw new DomainException('قيمة الخصم تتجاوز الذمة المتبقية للفاتورة. عدّل القيمة أو سجّل تسوية الدفعات أولاً.');
            }
            $allocations = $this->returns->salesDiscountAllocations($locked, $amount);
            $functionalAmount = bccomp($normalized, (string) $openItem->outstanding_amount, 4) === 0
                ? (string) $openItem->outstanding_functional_amount
                : $this->conversion->proportion($normalized, (string) $openItem->outstanding_amount, (string) $openItem->outstanding_functional_amount);

            $discount = SalesInvoiceDiscount::query()->create([
                'discount_number' => $this->numbers->next('sales_invoice_discount', 'SD'),
                'sales_invoice_id' => $locked->id,
                'discount_type' => $type,
                'value' => $value,
                'amount' => $amount,
                'status' => DocumentStatus::Draft,
                'request_key' => $requestKey,
                'request_payload_hash' => $requestHash,
                'reason' => trim($reason),
                'created_by' => $actor->id,
            ]);
            foreach ($allocations as $itemId => $allocation) {
                DB::table('sales_invoice_discount_allocations')->insert([
                    'sales_invoice_discount_id' => $discount->id,
                    'sales_invoice_item_id' => $itemId,
                    'amount' => $allocation,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $lines = [];
            $this->addLine($lines, $this->financialAccount(FinancialAccountPurpose::SalesReturnsAndAllowances), $functionalAmount, true);
            $this->addLine($lines, $this->controls->account(ControlAccountPurpose::Receivables)->id, $functionalAmount, false);

            $entry = $this->posting->post($discount, 'sales_invoice.discount_credit_note', today()->toDateString(), 'خصم عميل '.$discount->discount_number, $lines, $actor, $requestKey, allowControlAccountPosting: true);

            $openItem->update([
                'outstanding_amount' => bcsub((string) $openItem->outstanding_amount, $normalized, 4),
                'outstanding_functional_amount' => bcsub((string) $openItem->outstanding_functional_amount, $functionalAmount, 4),
                'status' => bccomp((string) $openItem->outstanding_amount, $normalized, 4) === 0 ? 'settled' : 'partially_settled',
            ]);

            $discount->update(['status' => DocumentStatus::Posted, 'journal_entry_id' => $entry->id, 'posted_by' => $actor->id, 'posted_at' => now()]);
            $this->syncPaymentStatus($locked);
            $this->audit->record('sales_invoice.discount_granted', $discount, $actor, newValues: ['discount_type' => $type, 'value' => $value, 'amount' => $amount, 'journal_entry_id' => $entry->id], request: request());

            return $discount->refresh();
        }, attempts: 3);
    }

    private function discountAmount(string $type, string $value, string $base): ?string
    {
        if (preg_match('/^\d{1,10}(?:\.\d{1,4})?$/', $value) !== 1) {
            return null;
        }

        $amount = $type === 'fixed'
            ? $value
            : (bccomp($value, '100', 4) <= 0 ? bcdiv(bcmul($base, $value, 8), '100', 4) : null);

        return $amount !== null && bccomp($amount, '0', 4) > 0 ? $amount : null;
    }

    private function authorize(User $actor, string $requestKey, string $reason): void
    {
        if (! $actor->can('sales.refund') || ! Str::isUuid($requestKey)) {
            throw new DomainException('لا تملك صلاحية منح الخصم أو أن مفتاح الطلب غير صالح.');
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw new DomainException('أدخل سبباً موثقاً للخصم من خمسة أحرف على الأقل.');
        }
    }

    private function assertPosted(SalesInvoice $invoice): void
    {
        if ($invoice->status !== DocumentStatus::Posted) {
            throw new DomainException('منح الخصم متاح للفواتير المرحلة فقط.');
        }
    }

    private function openItem(SalesInvoice $invoice): OpenItem
    {
        $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->lockForUpdate()->first();
        if ($item === null || $item->recognition_journal_entry_id === null || $item->recognitionJournalEntry?->reversal()->exists()
            || $item->currency_code !== strtoupper($invoice->currency)
            || $item->party_id !== $invoice->customer_id) {
            throw new DomainException('ذمة الفاتورة التاريخية غير مكتملة أو غير مطابقة؛ طابقها قبل منح الخصم.');
        }

        return $item;
    }

    private function normalizeInvoiceAmount(SalesInvoice $invoice, string $amount): string
    {
        return $invoice->currency === 'SYP'
            ? $this->conversion->normalizeSyp($amount, $invoice->syp_denomination ?? throw new DomainException('تسمية الليرة التاريخية غير متاحة.'))
            : $amount;
    }

    private function syncPaymentStatus(SalesInvoice $invoice): void
    {
        $returned = (string) $invoice->returns()->where('status', DocumentStatus::Posted->value)->sum('total');
        $discounted = (string) $invoice->discounts()->where('status', DocumentStatus::Posted->value)->sum('amount');
        $net = bcsub(bcsub((string) $invoice->grand_total, $returned, 4), $discounted, 4);
        $paid = (string) $invoice->paid_total;
        $status = bccomp($paid, '0', 4) === 0 ? PaymentStatus::Unpaid
            : (bccomp($paid, $net, 4) >= 0 ? PaymentStatus::Paid : PaymentStatus::PartiallyPaid);
        $invoice->update(['payment_status' => $status]);
    }

    /** @param array<int, array{account_id:int, debit?:string, credit?:string}> $lines */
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
            throw new DomainException('الحساب المالي المطلوب للخصم غير مربوط: '.$purpose->label());
        }

        return $mapping->account->id;
    }
}

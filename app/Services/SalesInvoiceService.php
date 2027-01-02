<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PartyStatus;
use App\Enums\PaymentMethod;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\TreasuryAccount;
use App\Models\TreasuryMovement;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class SalesInvoiceService
{
    public function __construct(
        private InventoryService $inventory,
        private AuditService $audit,
        private InvoicePresentationService $presentation,
        private SalesInvoiceAccountingService $accounting,
        private StorefrontAdvanceApplicationService $advances,
        private InventoryValuationService $valuation,
        private PaymentService $payments,
    ) {}

    public function postDirectPaid(SalesInvoice $invoice, TreasuryAccount $treasury, PaymentMethod $method, User $actor, bool $controlTransferredConfirmed, string $paymentKey, ?string $reference = null, ?string $notes = null, ?string $paidAt = null): SalesInvoice
    {
        if (! $actor->can('sales.create')) {
            throw new DomainException('لا تملك صلاحية اعتماد البيع المباشر.');
        }

        return DB::transaction(function () use ($invoice, $treasury, $method, $actor, $controlTransferredConfirmed, $paymentKey, $reference, $notes, $paidAt): SalesInvoice {
            $locked = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status === DocumentStatus::Posted) {
                if ($locked->customer?->code === 'KOKILO-SYSTEM-WALKIN'
                    && Payment::query()->where('idempotency_key', $paymentKey)->where('payable_type', $locked->getMorphClass())->where('payable_id', $locked->id)->exists()
                    && bccomp((string) $locked->paid_total, (string) $locked->grand_total, 4) === 0) {
                    return $locked;
                }

                throw new DomainException('الفاتورة معتمدة مسبقاً؛ راجع القبض قبل إعادة المحاولة.');
            }

            if ($locked->status !== DocumentStatus::Draft || $locked->order_id !== null || $locked->customer_id !== null) {
                throw new DomainException('هذا الإجراء مخصص لمسودة بيع مباشر بلا عميل فقط.');
            }

            if (bccomp((string) $locked->grand_total, '0', 4) <= 0 || $locked->items()->where('unit_price', '<=', 0)->exists()) {
                throw new DomainException('صحح سعر كل صنف وإجمالي الفاتورة قبل قبض البيع المباشر.');
            }

            $account = TreasuryAccount::query()->lockForUpdate()->findOrFail($treasury->id);
            if ($account->currency_code !== $locked->currency || ($locked->currency === 'SYP' && ! $locked->syp_denomination instanceof SypDenomination)) {
                throw new DomainException('اختر خزينة بنفس عملة الفاتورة وتسمية الليرة الصحيحة.');
            }

            if (in_array($method, [PaymentMethod::Credit, PaymentMethod::CashOnDelivery], true)) {
                throw new DomainException('اختر وسيلة قبض فعلية للبيع المباشر.');
            }

            $matchingMethod = match ($account->type) {
                TreasuryAccountType::Cashbox => $method === PaymentMethod::Cash,
                TreasuryAccountType::Wallet => in_array($method, [PaymentMethod::Wallet, PaymentMethod::ShamCash], true),
                TreasuryAccountType::Bank => in_array($method, [PaymentMethod::BankTransfer, PaymentMethod::Card], true),
                default => false,
            };
            if (! $matchingMethod) {
                throw new DomainException('وسيلة القبض لا تطابق نوع الخزينة المختارة؛ صحح الاختيار قبل الاعتماد.');
            }

            $walkIn = Customer::query()->firstOrCreate(
                ['code' => 'KOKILO-SYSTEM-WALKIN'],
                ['name' => 'عميل البيع المباشر', 'status' => PartyStatus::Active, 'notes' => 'طرف نظامي للمبيعات المباشرة المقبوضة بالكامل فقط.'],
            );
            if ($walkIn->name !== 'عميل البيع المباشر' || $walkIn->status !== PartyStatus::Active
                || $walkIn->notes !== 'طرف نظامي للمبيعات المباشرة المقبوضة بالكامل فقط.') {
                throw new DomainException('طرف البيع المباشر النظامي غير صالح؛ راجع الإدارة قبل الترحيل.');
            }

            $locked->update(['customer_id' => $walkIn->id]);
            $posted = $this->post($locked, $actor, $controlTransferredConfirmed);
            $this->payments->registerInvoicePayment(
                $posted,
                $account,
                (string) $posted->grand_total,
                $method,
                $actor,
                $paidAt ?? now()->toDateTimeString(),
                $paymentKey,
                $posted->currency === 'SYP' ? $posted->syp_denomination : null,
                $reference,
                $notes,
            );

            return $posted->refresh();
        }, attempts: 3);
    }

    public function post(SalesInvoice $invoice, User $actor, bool $controlTransferredConfirmed = false): SalesInvoice
    {
        if (! $actor->can('sales.create')) {
            throw new DomainException('The user is not authorized to post administrative sales invoices.');
        }

        return DB::transaction(function () use ($invoice, $actor, $controlTransferredConfirmed): SalesInvoice {
            $lockedInvoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status === DocumentStatus::Posted) {
                $this->accounting->assertAlreadyRecognized($lockedInvoice);

                return $lockedInvoice->refresh()->load(['items', 'customer', 'warehouse']);
            }

            if ($lockedInvoice->status !== DocumentStatus::Draft) {
                throw new DomainException('Only draft sales invoices can be posted.');
            }

            $recognitionDate = now()->toDateString();
            $this->accounting->assertReadyForPosting($lockedInvoice, $actor, $controlTransferredConfirmed, $recognitionDate);
            $this->advances->assertSafeOrderLink($lockedInvoice);
            $usesStorefrontReservation = $lockedInvoice->order_id !== null && $lockedInvoice->order()->first()?->items()->exists();

            $items = $lockedInvoice->items()->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw new DomainException('A sales invoice must contain at least one item.');
            }

            $variants = ProductVariant::query()
                ->with('product')
                ->whereIn('id', $items->pluck('product_variant_id')->filter())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $costTotal = '0.0000';
            $functionalCostTotal = '0.0000';
            $profitTotal = '0.0000';
            $itemFunctionalCosts = [];

            foreach ($items as $item) {
                $variant = $variants->get($item->product_variant_id);

                if ($variant === null) {
                    throw new DomainException("The variant for {$item->product_name} is unavailable.");
                }

                if (! $variant->track_inventory || ! $variant->product->track_inventory) {
                    throw new DomainException('بيع صنف غير متتبع يتطلب سياسة تكلفة معتمدة؛ أوقف الترحيل.');
                }

                $saleKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, "sales-issue:{$lockedInvoice->id}:{$item->id}")->toString();
                if (StockMovement::query()->where('idempotency_key', $saleKey)->exists()) {
                    throw new DomainException('توجد حركة بيع سابقة لمسودة الفاتورة؛ راجعها قبل إعادة الاعتماد.');
                }
                $movement = ! $usesStorefrontReservation
                    ? $this->inventory->adjust(
                        $variant,
                        $lockedInvoice->warehouse,
                        bcmul($item->quantity, '-1', 4),
                        InventoryMovementType::Sale,
                        $lockedInvoice,
                        $actor,
                        idempotencyKey: $saleKey,
                    )
                    : $this->inventory->commitReservation(
                        $variant,
                        $lockedInvoice->warehouse,
                        (string) $item->quantity,
                        $lockedInvoice,
                        $actor,
                        $saleKey,
                    );
                $functionalLineCost = $this->valuation->consumeSale($movement);
                $itemFunctionalCosts[$item->id] = $functionalLineCost;
                $functionalCostTotal = bcadd($functionalCostTotal, $functionalLineCost, 4);
            }

            $journalEntry = $this->accounting->recognize($lockedInvoice, $actor, $recognitionDate, $functionalCostTotal);
            $receivableLine = $journalEntry->lines->firstWhere('transaction_currency_code', strtoupper($lockedInvoice->currency));
            $rate = $receivableLine?->exchange_rate_snapshot;
            $allocatedTransactionCost = '0.0000';
            foreach ($items->values() as $index => $item) {
                $lineCost = $index === $items->count() - 1
                    ? bcsub($this->transactionCost($functionalCostTotal, $rate, $lockedInvoice), $allocatedTransactionCost, 4)
                    : $this->transactionCost($itemFunctionalCosts[$item->id], $rate, $lockedInvoice);
                $allocatedTransactionCost = bcadd($allocatedTransactionCost, $lineCost, 4);
                $lineProfit = bcsub((string) $item->line_total, $lineCost, 4);
                $item->update([
                    'unit_cost_snapshot' => bcdiv($lineCost, (string) $item->quantity, 4),
                    'line_cost' => $lineCost,
                    'line_profit' => $lineProfit,
                ]);
                $costTotal = bcadd($costTotal, $lineCost, 4);
                $profitTotal = bcadd($profitTotal, $lineProfit, 4);
            }
            $lockedInvoice->update([
                'status' => DocumentStatus::Posted,
                'presentation_snapshot' => $this->presentation->captureSales($lockedInvoice),
                'cost_total' => $costTotal,
                'profit_total' => $profitTotal,
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            $this->audit->record('sales_invoice.posted', $lockedInvoice, $actor, newValues: [
                'cost_total' => $costTotal,
                'profit_total' => $profitTotal,
                'grand_total' => $lockedInvoice->grand_total,
                'control_transferred_confirmed' => true,
                'revenue_recognition_date' => $recognitionDate,
                'recognition_journal_entry_id' => $journalEntry->id,
            ], request: request());

            $this->advances->apply($lockedInvoice, $actor);

            return $lockedInvoice->refresh()->load(['items', 'customer', 'warehouse']);
        }, attempts: 3);
    }

    private function transactionCost(string $functionalCost, ?string $rate, SalesInvoice $invoice): string
    {
        if ($rate === null) {
            return $functionalCost;
        }

        if (bccomp($rate, '0', 12) <= 0) {
            throw new DomainException('لقطة سعر صرف فاتورة البيع غير صالحة لتثبيت التكلفة.');
        }

        $normalized = bcdiv($functionalCost, $rate, 8);
        $transaction = $invoice->currency === 'SYP' && $invoice->syp_denomination?->value === 'old'
            ? bcmul($normalized, CurrencyConversionService::SYP_OLD_TO_NEW_RATIO, 8)
            : $normalized;

        return bcadd($transaction, '0.00005', 4);
    }

    public function cancel(SalesInvoice $invoice, User $actor, string $reason): SalesInvoice
    {
        if (! $actor->can('sales.create')) {
            throw new DomainException('The user is not authorized to cancel administrative sales invoices.');
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) {
            throw new DomainException('A cancellation reason between 5 and 1000 characters is required.');
        }

        return DB::transaction(function () use ($invoice, $actor, $reason): SalesInvoice {
            $lockedInvoice = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status === DocumentStatus::Cancelled) {
                throw new DomainException('The sales invoice is already cancelled.');
            }

            if ($lockedInvoice->order_id !== null && $lockedInvoice->order()->where('status', OrderStatus::Delivered)->exists()) {
                throw new DomainException('لا يمكن إلغاء فاتورة طلب تم تسليمه؛ استخدم مسار المرتجع المعتمد.');
            }

            if ($lockedInvoice->payments()->exists()
                || $lockedInvoice->returns()->exists()
                || bccomp((string) $lockedInvoice->paid_total, '0', 4) > 0
                || bccomp((string) $lockedInvoice->refunded_total, '0', 4) > 0
                || OpenItem::query()
                    ->where('source_type', $lockedInvoice->getMorphClass())
                    ->where('source_id', $lockedInvoice->id)
                    ->whereHas('allocations')
                    ->exists()) {
                throw new DomainException('An invoice with any payment, refund, return, or settlement allocation cannot be cancelled.');
            }

            if ($lockedInvoice->status === DocumentStatus::Posted) {
                $this->accounting->reverseRecognitionIfPresent($lockedInvoice, $actor, $reason);
                $items = $lockedInvoice->items()->with('variant.product')->lockForUpdate()->get();

                foreach ($items as $item) {
                    if ($item->variant?->track_inventory && $item->variant->product->track_inventory) {
                        $sale = StockMovement::query()->where('idempotency_key', Uuid::uuid5(Uuid::NAMESPACE_DNS, "sales-issue:{$lockedInvoice->id}:{$item->id}")->toString())->firstOrFail();
                        $reversalMovement = $this->inventory->adjust(
                            $item->variant,
                            $lockedInvoice->warehouse,
                            $item->quantity,
                            InventoryMovementType::SaleReturn,
                            $lockedInvoice,
                            $actor,
                            'Invoice cancellation: '.$reason,
                            Uuid::uuid5(Uuid::NAMESPACE_DNS, "sales-cancel:{$lockedInvoice->id}:{$item->id}")->toString(),
                        );
                        $this->valuation->restoreCancelledSale($sale, $reversalMovement);
                    }
                }
            }

            $oldStatus = $lockedInvoice->status->value;
            $lockedInvoice->update(['status' => DocumentStatus::Cancelled, 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancellation_reason' => $reason]);
            $this->audit->record('sales_invoice.cancelled', $lockedInvoice, $actor, oldValues: ['status' => $oldStatus], newValues: ['status' => DocumentStatus::Cancelled->value, 'reason' => $reason], request: request());

            return $lockedInvoice->refresh();
        }, attempts: 3);
    }

    public function delete(SalesInvoice $invoice, User $actor): void
    {
        if (! $actor->can('sales.create')) {
            throw new DomainException('لا تملك صلاحية حذف فاتورة البيع.');
        }

        DB::transaction(function () use ($invoice, $actor): void {
            $locked = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status === DocumentStatus::Posted || $locked->posted_at !== null) {
                throw new DomainException('لا يمكن حذف فاتورة سبق اعتمادها؛ استخدم الأرشفة بدلاً من الحذف.');
            }

            if (! in_array($locked->status, [DocumentStatus::Draft, DocumentStatus::Cancelled], true)) {
                throw new DomainException('يمكن حذف المسودات والفواتير الملغاة غير المرحلة فقط.');
            }

            if ($this->hasSalesInvoiceDependencies($locked)) {
                throw new DomainException('لا يمكن حذف الفاتورة لارتباطها بقيود محاسبية أو دفعات أو حركات مخزون أو ذمم أو مرتجعات.');
            }

            $snapshot = $locked->only(['invoice_number', 'status', 'customer_id', 'warehouse_id', 'invoice_date', 'currency', 'grand_total']);
            $locked->items()->delete();
            $locked->delete();

            $this->audit->record('sales_invoice.deleted', $locked, $actor, oldValues: $snapshot, request: request());
        }, attempts: 3);
    }

    public function archive(SalesInvoice $invoice, User $actor): void
    {
        if (! $actor->can('sales.create')) {
            throw new DomainException('لا تملك صلاحية أرشفة فاتورة البيع.');
        }

        DB::transaction(function () use ($invoice, $actor): void {
            $locked = SalesInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status === DocumentStatus::Draft) {
                throw new DomainException('لا يمكن أرشفة مسودة؛ احذفها أو اعتمدها أولاً.');
            }

            if ($locked->archived_at !== null) {
                return;
            }

            $locked->update(['archived_at' => now(), 'archived_by' => $actor->id]);
            $this->audit->record('sales_invoice.archived', $locked, $actor, oldValues: ['archived_at' => null], newValues: ['archived_at' => $locked->archived_at?->toIso8601String()], request: request());
        }, attempts: 3);
    }

    private function hasSalesInvoiceDependencies(SalesInvoice $invoice): bool
    {
        $morph = $invoice->getMorphClass();
        $id = $invoice->id;

        return JournalEntry::query()->where('source_type', $morph)->where('source_id', $id)->exists()
            || TreasuryMovement::query()->where('source_type', $morph)->where('source_id', $id)->exists()
            || Payment::query()->where('payable_type', $morph)->where('payable_id', $id)->exists()
            || StockMovement::query()->where('reference_type', $morph)->where('reference_id', $id)->exists()
            || OpenItem::query()->where('source_type', $morph)->where('source_id', $id)->exists()
            || $invoice->returns()->exists()
            || $invoice->discounts()->exists();
    }
}

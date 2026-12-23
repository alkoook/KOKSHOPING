<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\InventoryMovementType;
use App\Models\InventoryCostLayer;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\StockMovement;
use App\Models\TreasuryMovement;
use App\Models\User;
use DomainException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

class PurchaseInvoiceService
{
    public function __construct(
        private InventoryService $inventory,
        private AuditService $audit,
        private InvoicePresentationService $presentation,
        private PurchaseInvoiceAccountingService $accounting,
        private InventoryValuationService $valuation,
        private AccountingControlAccountService $controls,
        private CurrencyConversionService $conversion,
    ) {}

    public function post(PurchaseInvoice $invoice, User $actor, bool $goodsReceivedAndControlTransferred = false): PurchaseInvoice
    {
        if (! $actor->can('purchases.create')) {
            throw new DomainException('The user is not authorized to post administrative purchase invoices.');
        }

        return DB::transaction(function () use ($invoice, $actor, $goodsReceivedAndControlTransferred): PurchaseInvoice {
            $lockedInvoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status === DocumentStatus::Posted) {
                $this->accounting->assertAlreadyRecognized($lockedInvoice, $actor);

                return $lockedInvoice->refresh()->load(['items', 'supplier', 'warehouse']);
            }

            if ($lockedInvoice->status !== DocumentStatus::Draft) {
                throw new DomainException('Only draft purchase invoices can be posted.');
            }

            $recognitionDate = now()->toDateString();
            $lockedInvoice->load('supplier');
            $items = $lockedInvoice->items()->orderBy('id')->lockForUpdate()->get();

            if ($items->isEmpty()) {
                throw new DomainException('A purchase invoice must contain at least one item.');
            }

            $variants = ProductVariant::query()
                ->whereIn('id', $items->pluck('product_variant_id')->unique())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
            $products = Product::query()
                ->whereKey($variants->pluck('product_id')->unique())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($items as $item) {
                $variant = $variants->get($item->product_variant_id);
                $variant?->setRelation('product', $products->get($variant->product_id));
                $item->setRelation('variant', $variant);
            }

            $lockedInvoice->setRelation('items', $items);
            $this->accounting->assertReadyForPosting($lockedInvoice, $actor, $goodsReceivedAndControlTransferred, $recognitionDate);
            $costSnapshot = [];
            $receiptMovements = [];
            $invoiceMovements = StockMovement::query()
                ->where('reference_type', $lockedInvoice->getMorphClass())
                ->where('reference_id', $lockedInvoice->id)
                ->exists();

            if ($invoiceMovements) {
                throw new DomainException('توجد حركة مخزون سابقة مرتبطة بمسودة الفاتورة؛ راجعها قبل إعادة الاعتماد.');
            }

            foreach ($items->groupBy('product_variant_id') as $variantItems) {
                $variant = $variants->get($variantItems->first()->product_variant_id);

                if ($variant === null || $variant->product === null) {
                    throw new DomainException("The variant for {$variantItems->first()->product_name} is unavailable.");
                }

                $invoiceUnitCost = (string) $variantItems->last()->unit_cost;
                $costSnapshot[(string) $variant->id] = [
                    'before' => $variant->getRawOriginal('cost'),
                    'after' => $invoiceUnitCost,
                ];
                $variant->update(['cost' => $invoiceUnitCost]);

                foreach ($variantItems as $item) {
                    if (! $variant->track_inventory || ! $variant->product->track_inventory) {
                        continue;
                    }

                    $receiptKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, "purchase-receipt:{$lockedInvoice->id}:{$item->id}")->toString();

                    if (StockMovement::query()->where('idempotency_key', $receiptKey)->exists()) {
                        throw new DomainException('مفتاح استلام المخزون مستخدم مسبقاً؛ راجع سجل الحركة قبل إعادة المحاولة.');
                    }

                    $receiptMovements[$item->id] = $this->inventory->adjust(
                        $variant,
                        $lockedInvoice->warehouse,
                        $item->quantity,
                        InventoryMovementType::Purchase,
                        $lockedInvoice,
                        $actor,
                        idempotencyKey: $receiptKey,
                    );
                }
            }

            $lockedInvoice->setRelation('items', $items);
            $journalEntry = $this->accounting->recognize($lockedInvoice, $actor, $recognitionDate);
            $inventoryAccountId = $this->controls->account(ControlAccountPurpose::InventoryAsset)->id;
            $inventoryDebit = $journalEntry->lines->firstWhere('account_id', $inventoryAccountId);
            if ($inventoryDebit === null) {
                throw new DomainException('قيد الشراء لا يحتوي قيمة أصل المخزون؛ أوقف الترحيل للمطابقة.');
            }
            $functionalValue = (string) $inventoryDebit->debit;
            $netValue = $items->reduce(fn (string $sum, PurchaseInvoiceItem $item): string => bcadd($sum, (string) $item->line_total, 4), '0.0000');
            $allocatedValue = '0.0000';

            foreach ($items->values() as $index => $item) {
                if (! isset($receiptMovements[$item->id])) {
                    throw new DomainException('حركة استلام أحد البنود مفقودة؛ أوقف الترحيل للمطابقة.');
                }
                $itemValue = $index === $items->count() - 1
                    ? bcsub($functionalValue, $allocatedValue, 4)
                    : $this->conversion->proportion((string) $item->line_total, $netValue, $functionalValue);
                $this->valuation->receivePurchase(
                    $receiptMovements[$item->id], $itemValue, $journalEntry->functional_currency_code, $item,
                    $inventoryDebit->exchange_rate_id, $inventoryDebit->exchange_rate_snapshot,
                );
                $allocatedValue = bcadd($allocatedValue, $itemValue, 4);
            }

            $lockedInvoice->update([
                'status' => DocumentStatus::Posted,
                'presentation_snapshot' => $this->presentation->capturePurchase($lockedInvoice),
                'posting_cost_snapshot' => ['variants' => $costSnapshot],
                'posted_by' => $actor->id,
                'posted_at' => now(),
            ]);
            $previousCosts = array_map(fn (array $snapshot): mixed => $snapshot['before'], $costSnapshot);
            $postedCosts = array_map(fn (array $snapshot): string => $snapshot['after'], $costSnapshot);
            $this->audit->record('purchase_invoice.posted', $lockedInvoice, $actor, newValues: [
                'grand_total' => $lockedInvoice->grand_total,
                'control_transferred_confirmed' => true,
                'accounting_date' => $recognitionDate,
                'recognition_journal_entry_id' => $journalEntry->id,
                'product_variant_costs' => $postedCosts,
            ], oldValues: [
                'product_variant_costs' => $previousCosts,
            ], request: request());

            return $lockedInvoice->refresh()->load(['items', 'supplier', 'warehouse']);
        }, attempts: 3);
    }

    public function cancel(PurchaseInvoice $invoice, User $actor, string $reason): PurchaseInvoice
    {
        if (! $actor->can('purchases.create')) {
            throw new DomainException('The user is not authorized to cancel administrative purchase invoices.');
        }

        $reason = trim($reason);

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 1000) {
            throw new DomainException('A cancellation reason between 5 and 1000 characters is required.');
        }

        return DB::transaction(function () use ($invoice, $actor, $reason): PurchaseInvoice {
            $lockedInvoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($lockedInvoice->status === DocumentStatus::Cancelled) {
                throw new DomainException('The purchase invoice is already cancelled.');
            }

            $payable = $this->accounting->overview($lockedInvoice, $actor)['payable'];

            if ($lockedInvoice->payments()->exists()
                || bccomp((string) $lockedInvoice->paid_total, '0', 4) > 0
                || $lockedInvoice->payment_status?->value !== 'unpaid'
                || $lockedInvoice->returns()->exists()
                || $payable?->allocations()->exists()
                || TreasuryMovement::query()->where('source_type', $lockedInvoice->getMorphClass())->where('source_id', $lockedInvoice->id)->exists()) {
                throw new DomainException('لا يمكن إلغاء فاتورة لها دفعات أو مرتجعات أو تسويات/حركات مالية؛ عالجها عبر مسارها المخصص أولاً.');
            }

            if ($lockedInvoice->status === DocumentStatus::Posted) {
                $items = $lockedInvoice->items()->orderBy('id')->lockForUpdate()->get();
                $variants = ProductVariant::query()
                    ->whereIn('id', $items->pluck('product_variant_id')->unique())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');
                $products = Product::query()
                    ->whereKey($variants->pluck('product_id')->unique())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($items as $item) {
                    $variant = $variants->get($item->product_variant_id);
                    $variant?->setRelation('product', $products->get($variant->product_id));
                    $item->setRelation('variant', $variant);
                }

                $this->assertInventoryCanBeReversed($lockedInvoice, $items);

                $this->accounting->reverseRecognitionIfPresent($lockedInvoice, $actor, $reason);

                foreach ($items as $item) {
                    if ($item->variant->track_inventory && $item->variant->product->track_inventory) {
                        $receipt = StockMovement::query()->where('idempotency_key', Uuid::uuid5(Uuid::NAMESPACE_DNS, "purchase-receipt:{$lockedInvoice->id}:{$item->id}")->toString())->firstOrFail();
                        $reversalMovement = $this->inventory->adjust(
                            $item->variant,
                            $lockedInvoice->warehouse,
                            bcmul($item->quantity, '-1', 4),
                            InventoryMovementType::PurchaseReturn,
                            $lockedInvoice,
                            $actor,
                            'Invoice cancellation: '.$reason,
                            Uuid::uuid5(Uuid::NAMESPACE_DNS, "purchase-cancel:{$lockedInvoice->id}:{$item->id}")->toString(),
                        );
                        $this->valuation->reversePurchaseReceipt($receipt, $reversalMovement);
                    }
                }

                $restoredCosts = $this->restoreLastPurchaseCosts($lockedInvoice, $items);
            }

            $oldStatus = $lockedInvoice->status->value;
            $lockedInvoice->update(['status' => DocumentStatus::Cancelled, 'cancelled_by' => $actor->id, 'cancelled_at' => now(), 'cancellation_reason' => $reason]);
            $this->audit->record('purchase_invoice.cancelled', $lockedInvoice, $actor, oldValues: ['status' => $oldStatus], newValues: [
                'status' => DocumentStatus::Cancelled->value,
                'reason' => $reason,
                'restored_product_variant_costs' => $restoredCosts ?? [],
            ], request: request());

            return $lockedInvoice->refresh();
        }, attempts: 3);
    }

    /** @param EloquentCollection<int, PurchaseInvoiceItem> $items */
    private function assertInventoryCanBeReversed(PurchaseInvoice $invoice, EloquentCollection $items): void
    {
        foreach ($items->groupBy('product_variant_id') as $variantItems) {
            $variant = $variantItems->first()->variant;

            if ($variant === null || $variant->product === null) {
                throw new DomainException('تعذر تحديد الصنف أو المنتج المرتبط بحركة الاستلام؛ لا يمكن إلغاء المخزون بأمان.');
            }

            if (! $variant->track_inventory || ! $variant->product->track_inventory) {
                continue;
            }

            $receivedQuantity = '0.0000';
            foreach ($variantItems as $item) {
                $receiptKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, "purchase-receipt:{$invoice->id}:{$item->id}")->toString();
                $movement = StockMovement::query()
                    ->where('idempotency_key', $receiptKey)
                    ->where('reference_type', $invoice->getMorphClass())
                    ->where('reference_id', $invoice->id)
                    ->where('product_variant_id', $variant->id)
                    ->where('warehouse_id', $invoice->warehouse_id)
                    ->where('type', InventoryMovementType::Purchase)
                    ->lockForUpdate()
                    ->first();

                if ($movement === null || bccomp((string) $movement->quantity_change, (string) $item->quantity, 4) !== 0) {
                    throw new DomainException('سجل استلام المخزون غير مكتمل أو لا يطابق كمية الفاتورة؛ لا يمكن عكسه بأمان.');
                }

                $receivedQuantity = bcadd($receivedQuantity, (string) $movement->quantity_change, 4);
                $layer = InventoryCostLayer::query()->where('source_movement_id', $movement->id)->lockForUpdate()->first();
                if ($layer === null || $layer->warehouse_id !== $invoice->warehouse_id
                    || bccomp($layer->remaining_quantity, $layer->original_quantity, 4) !== 0
                    || bccomp($layer->remaining_functional_value, $layer->original_functional_value, 4) !== 0) {
                    throw new DomainException("لا يمكن إلغاء الفاتورة: طبقة تكلفة الصنف {$variant->sku} استُهلكت أو نُقلت.");
                }
                $cancellationKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, "purchase-cancel:{$invoice->id}:{$item->id}")->toString();

                if (StockMovement::query()->where('idempotency_key', $cancellationKey)->exists()) {
                    throw new DomainException('توجد حركة عكس سابقة لم تكتمل حالة الفاتورة؛ أوقف الإلغاء وراجع سجل الحركة.');
                }
            }

            $level = InventoryLevel::query()
                ->where('warehouse_id', $invoice->warehouse_id)
                ->where('product_variant_id', $variant->id)
                ->lockForUpdate()
                ->first();

            if ($level === null
                || bccomp((string) $level->reserved_quantity, '0', 4) > 0
                || bccomp((string) $level->quantity, $receivedQuantity, 4) < 0) {
                throw new DomainException("لا يمكن إلغاء الفاتورة: الكمية المتبقية أو المحجوزة للصنف {$variant->sku} غير كافية أو ملتبسة.");
            }

        }
    }

    /** @param EloquentCollection<int, PurchaseInvoiceItem> $items */
    private function restoreLastPurchaseCosts(PurchaseInvoice $invoice, EloquentCollection $items): array
    {
        $restoredVariants = [];
        foreach ($items as $item) {
            $variant = $item->variant;

            if (isset($restoredVariants[$variant->id])) {
                continue;
            }

            $latest = PurchaseInvoiceItem::query()->where('product_variant_id', $variant->id)
                ->whereHas('invoice', fn ($query) => $query->where('status', DocumentStatus::Posted)->where('id', '!=', $invoice->id))
                ->orderByDesc('id')->first();
            $variant->update(['cost' => $latest?->unit_cost]);
            $restoredVariants[$variant->id] = $latest?->unit_cost;
        }

        return $restoredVariants;
    }

    public function delete(PurchaseInvoice $invoice, User $actor): void
    {
        if (! $actor->can('purchases.create')) {
            throw new DomainException('لا تملك صلاحية حذف فاتورة الشراء.');
        }

        DB::transaction(function () use ($invoice, $actor): void {
            $locked = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status === DocumentStatus::Posted || $locked->posted_at !== null) {
                throw new DomainException('لا يمكن حذف فاتورة سبق اعتمادها؛ استخدم الأرشفة بدلاً من الحذف.');
            }

            if (! in_array($locked->status, [DocumentStatus::Draft, DocumentStatus::Cancelled], true)) {
                throw new DomainException('يمكن حذف المسودات والفواتير الملغاة غير المرحلة فقط.');
            }

            if ($this->hasPurchaseInvoiceDependencies($locked)) {
                throw new DomainException('لا يمكن حذف الفاتورة لارتباطها بقيود محاسبية أو دفعات أو حركات مخزون أو ذمم أو مرتجعات.');
            }

            $snapshot = $locked->only(['invoice_number', 'status', 'supplier_id', 'warehouse_id', 'invoice_date', 'currency', 'grand_total']);
            $locked->items()->delete();
            $locked->delete();

            $this->audit->record('purchase_invoice.deleted', $locked, $actor, oldValues: $snapshot, request: request());
        }, attempts: 3);
    }

    public function archive(PurchaseInvoice $invoice, User $actor): void
    {
        if (! $actor->can('purchases.create')) {
            throw new DomainException('لا تملك صلاحية أرشفة فاتورة الشراء.');
        }

        DB::transaction(function () use ($invoice, $actor): void {
            $locked = PurchaseInvoice::query()->lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status === DocumentStatus::Draft) {
                throw new DomainException('لا يمكن أرشفة مسودة؛ احذفها أو اعتمدها أولاً.');
            }

            if ($locked->archived_at !== null) {
                return;
            }

            $locked->update(['archived_at' => now(), 'archived_by' => $actor->id]);
            $this->audit->record('purchase_invoice.archived', $locked, $actor, oldValues: ['archived_at' => null], newValues: ['archived_at' => $locked->archived_at?->toIso8601String()], request: request());
        }, attempts: 3);
    }

    private function hasPurchaseInvoiceDependencies(PurchaseInvoice $invoice): bool
    {
        $morph = $invoice->getMorphClass();
        $id = $invoice->id;

        return JournalEntry::query()->where('source_type', $morph)->where('source_id', $id)->exists()
            || TreasuryMovement::query()->where('source_type', $morph)->where('source_id', $id)->exists()
            || Payment::query()->where('payable_type', $morph)->where('payable_id', $id)->exists()
            || StockMovement::query()->where('reference_type', $morph)->where('reference_id', $id)->exists()
            || OpenItem::query()->where('source_type', $morph)->where('source_id', $id)->exists()
            || $invoice->returns()->exists();
    }
}

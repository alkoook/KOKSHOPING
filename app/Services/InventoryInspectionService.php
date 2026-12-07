<?php

namespace App\Services;

use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\FinancialAccountPurpose;
use App\Enums\InventoryMovementType;
use App\Models\AccountingAccountMapping;
use App\Models\InventoryInspection;
use App\Models\SalesReturnItem;
use App\Models\StockMovement;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class InventoryInspectionService
{
    public function __construct(
        private InventoryService $inventory,
        private InventoryValuationService $valuation,
        private AccountingPostingService $posting,
        private AccountingControlAccountService $controls,
        private CurrencyConversionService $conversion,
        private AuditService $audit,
    ) {}

    public function inspect(SalesReturnItem $returnItem, string $quantity, string $outcome, string $reason, User $actor, string $requestKey): InventoryInspection
    {
        if (! $actor->can('inventory.adjust') || ! $actor->can('sales.refund') || ! Str::isUuid($requestKey)) {
            throw new DomainException('لا تملك صلاحية فحص المرتجعات وعزل المخزون أو مفتاح الطلب غير صالح.');
        }
        $quantity = $this->conversion->amount($quantity);
        $reason = trim($reason);
        if (bccomp($quantity, '0', 4) <= 0 || ! in_array($outcome, ['release', 'write_off'], true) || mb_strlen($reason) < 5) {
            throw new DomainException('حدد كمية موجبة ونتيجة فحص وسبباً موثقاً من خمسة أحرف على الأقل.');
        }

        return DB::transaction(function () use ($returnItem, $quantity, $outcome, $reason, $actor, $requestKey): InventoryInspection {
            $item = SalesReturnItem::query()->lockForUpdate()->findOrFail($returnItem->id);
            $existing = InventoryInspection::query()->where('request_key', $requestKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->sales_return_item_id !== $item->id || $existing->outcome !== $outcome
                    || bccomp((string) $existing->quantity, $quantity, 4) !== 0 || $existing->reason !== $reason
                    || $existing->status !== 'posted' || $existing->journal_entry_id === null) {
                    throw new DomainException('مفتاح الفحص مستخدم لمعطيات مختلفة أو فحص غير مكتمل.');
                }

                return $existing;
            }
            $return = $item->salesReturn;
            if ($item->disposition !== 'quarantined' || $return?->status !== DocumentStatus::Posted || $return->journal_entry_id === null) {
                throw new DomainException('الإطلاق أو الشطب متاح فقط لبند مرتجع مرحل ومعزول في الحجر.');
            }
            $prior = InventoryInspection::query()->where('sales_return_item_id', $item->id)->where('status', 'posted')
                ->selectRaw('COALESCE(SUM(quantity), 0) quantity, COALESCE(SUM(functional_cost), 0) cost')->first();
            $remainingQuantity = bcsub((string) $item->quantity, (string) $prior->quantity, 4);
            $remainingCost = bcsub((string) $item->functional_cost, (string) $prior->cost, 4);
            if (bccomp($quantity, $remainingQuantity, 4) > 0 || bccomp($remainingCost, '0', 4) <= 0) {
                throw new DomainException('كمية أو قيمة الفحص تتجاوز رصيد الحجر التاريخي المتبقي.');
            }
            $cost = bccomp($quantity, $remainingQuantity, 4) === 0
                ? $remainingCost : $this->conversion->proportion($quantity, $remainingQuantity, $remainingCost);
            if (bccomp($cost, '0', 4) <= 0) {
                throw new DomainException('حصة التكلفة التاريخية للفحص غير موجبة.');
            }
            $inspection = InventoryInspection::query()->create([
                'sales_return_item_id' => $item->id, 'outcome' => $outcome, 'quantity' => $quantity,
                'functional_cost' => $cost, 'reason' => $reason, 'request_key' => $requestKey,
                'created_by' => $actor->id, 'inspected_on' => today()->toDateString(), 'status' => 'draft',
            ]);
            $quarantineAccount = $this->controls->account(ControlAccountPurpose::QuarantinedInventory);
            $movement = null;
            if ($outcome === 'release') {
                $invoiceItem = $item->invoiceItem;
                $invoice = $return->invoice;
                $originalKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, "sales-issue:{$invoice->id}:{$invoiceItem?->id}")->toString();
                $original = StockMovement::query()->where('idempotency_key', $originalKey)
                    ->where('reference_type', $invoice->getMorphClass())->where('reference_id', $invoice->id)
                    ->where('type', InventoryMovementType::Sale)->first();
                if ($original === null || $original->functional_value_change === null || $item->product_variant_id !== $original->product_variant_id) {
                    throw new DomainException('حركة تكلفة البيع التاريخية غير مكتملة؛ لا يمكن إطلاق الكمية المعزولة.');
                }
                $variant = $invoiceItem->variant;
                if ($variant === null) {
                    throw new DomainException('نوع المنتج التاريخي مفقود؛ لا يمكن إطلاق الكمية المعزولة.');
                }
                $movement = $this->inventory->adjust($variant, $invoice->warehouse, $quantity, InventoryMovementType::SaleReturn,
                    $inspection, $actor, $reason, Uuid::uuid5(Uuid::NAMESPACE_DNS, "inspection:{$inspection->id}")->toString());
                $this->valuation->valuePostedReturn($original, $movement, $cost);
                $debitAccountId = $this->controls->account(ControlAccountPurpose::InventoryAsset)->id;
            } else {
                $mapping = AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::InventoryLossesAndAdjustments)->first();
                if ($mapping?->account === null || ! $mapping->account->is_active) {
                    throw new DomainException('اربط حساب خسائر المخزون النشط قبل شطب كمية الحجر.');
                }
                $debitAccountId = $mapping->account_id;
            }
            $entry = $this->posting->post($inspection, 'inventory_inspection.'.$outcome, today()->toDateString(), 'فحص مرتجع معزول: '.$reason, [
                ['account_id' => $debitAccountId, 'debit' => $cost],
                ['account_id' => $quarantineAccount->id, 'credit' => $cost],
            ], $actor, $requestKey, allowControlAccountPosting: true);
            $inspection->update(['status' => 'posted', 'journal_entry_id' => $entry->id, 'stock_movement_id' => $movement?->id]);
            $this->audit->record('inventory.inspection_posted', $inspection, $actor, newValues: [
                'outcome' => $outcome, 'quantity' => $quantity, 'functional_cost' => $cost, 'journal_entry_id' => $entry->id,
            ], request: request());

            return $inspection->refresh();
        }, attempts: 3);
    }
}

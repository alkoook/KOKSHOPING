<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\InventoryMovementType;
use App\Enums\NormalBalance;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingConfiguration;
use App\Models\InventoryLevel;
use App\Models\InventoryOpening;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InventoryValuationService
{
    public function __construct(
        private AccountingPostingService $posting,
        private AccountingConfigurationService $configuration,
        private AccountingControlAccountService $controls,
        private CurrencyConversionService $conversion,
        private AuditService $audit,
        private AdminNotificationService $notifications,
    ) {}

    public function writeOff(ProductVariant $variant, Warehouse $warehouse, string $quantity, InventoryMovementType $type, string $reason, User $actor, string $requestKey): StockMovement
    {
        if (! $actor->can('inventory.adjust') || ! $actor->can('accounting.control-accounts.post') || ! Str::isUuid($requestKey)) {
            throw new DomainException('شطب المخزون المقوّم يتطلب تفويض المخزون والترحيل الرقابي ومفتاح طلب صالحاً.');
        }
        if (! in_array($type, [InventoryMovementType::Damage, InventoryMovementType::Loss], true) || mb_strlen(trim($reason)) < 5) {
            throw new DomainException('اختر تلفاً أو فقداً مع سبب موثق من خمسة أحرف على الأقل.');
        }
        $quantity = $this->conversion->amount($quantity);
        if (bccomp($quantity, '0', 4) <= 0) {
            throw new DomainException('كمية الشطب يجب أن تكون موجبة.');
        }

        return DB::transaction(function () use ($variant, $warehouse, $quantity, $type, $reason, $actor, $requestKey): StockMovement {
            $existing = StockMovement::query()->where('idempotency_key', $requestKey)->lockForUpdate()->first();
            if ($existing !== null) {
                if ($existing->type !== $type || $existing->product_variant_id !== $variant->id || $existing->warehouse_id !== $warehouse->id
                    || bccomp((string) $existing->quantity_change, bcmul($quantity, '-1', 4), 4) !== 0
                    || $existing->notes !== trim($reason) || $existing->functional_value_change === null
                    || ! JournalEntry::query()->where('source_type', $existing->getMorphClass())->where('source_id', $existing->id)
                        ->where('posting_type', 'inventory.write_off')->where('status', 'posted')->exists()) {
                    throw new DomainException('مفتاح شطب المخزون مستخدم لمعطيات مختلفة أو حركة غير مكتملة.');
                }

                return $existing;
            }
            $level = InventoryLevel::query()->where('warehouse_id', $warehouse->id)
                ->where('product_variant_id', $variant->id)->lockForUpdate()->firstOrFail();
            $functionalCurrency = $this->configuration->activateForPosting($actor)->functional_currency_code;
            if ($level->valuation_quantity === null || $level->valuation_value === null || $level->valuation_currency_code !== $functionalCurrency
                || bccomp((string) $level->valuation_quantity, (string) $level->quantity, 4) !== 0
                || bccomp($quantity, $level->availableQuantity(), 4) > 0) {
                throw new DomainException('الرصيد غير مقوّم أو غير مطابق أو الكمية محجوزة؛ يلزم جرد ومطابقة قبل الشطب.');
            }
            $cost = bccomp($quantity, (string) $level->quantity, 4) === 0
                ? (string) $level->valuation_value
                : $this->conversion->proportion($quantity, (string) $level->quantity, (string) $level->valuation_value);
            if (bccomp($cost, '0', 4) <= 0) {
                throw new DomainException('تكلفة الكمية المشطوبة غير موجبة؛ طابق تقييم المخزون أولاً.');
            }
            $afterQuantity = bcsub((string) $level->quantity, $quantity, 4);
            $afterValue = bcsub((string) $level->valuation_value, $cost, 4);
            $mapping = AccountingAccountMapping::query()->where('purpose', FinancialAccountPurpose::InventoryLossesAndAdjustments)->with('account')->first();
            if ($mapping?->account === null || ! $mapping->account->is_active) {
                throw new DomainException('اربط حساب خسائر وتسويات المخزون النشط قبل الشطب.');
            }
            $movement = StockMovement::query()->create([
                'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
                'type' => $type, 'quantity_change' => bcmul($quantity, '-1', 4),
                'quantity_before' => $level->quantity, 'quantity_after' => $afterQuantity,
                'idempotency_key' => $requestKey, 'created_by' => $actor->id,
                'notes' => trim($reason), 'occurred_at' => now(),
                'functional_value_change' => bcmul($cost, '-1', 4),
                'functional_value_before' => $level->valuation_value,
                'functional_value_after' => $afterValue,
                'unit_cost_snapshot' => bcdiv($cost, $quantity, 12),
                'valuation_currency_code' => $functionalCurrency,
            ]);
            $this->posting->post($movement, 'inventory.write_off', today()->toDateString(), 'شطب مخزون مقوّم: '.trim($reason), [
                ['account_id' => $mapping->account_id, 'debit' => $cost],
                ['account_id' => $this->controls->account(ControlAccountPurpose::InventoryAsset)->id, 'credit' => $cost],
            ], $actor, $requestKey, allowControlAccountPosting: true);
            $level->update(['quantity' => $afterQuantity, 'valuation_quantity' => $afterQuantity, 'valuation_value' => $afterValue]);
            if (bccomp((string) $level->reorder_point, '0', 4) > 0 && bccomp((string) $movement->quantity_before, (string) $level->reorder_point, 4) > 0
                && bccomp($afterQuantity, (string) $level->reorder_point, 4) <= 0) {
                $this->notifications->publish("inventory.low:{$warehouse->id}:{$variant->id}:{$requestKey}", 'general', 'تنبيه نقص مخزون', "الصنف {$variant->sku} وصل إلى حد إعادة الطلب في {$warehouse->name}", null, null, 'low_stock');
            }
            $this->audit->record('inventory.write_off', $movement, $actor, newValues: [
                'type' => $type->value, 'quantity' => $quantity, 'functional_cost' => $cost,
            ], request: request());

            return $movement;
        }, attempts: 3);
    }

    public function open(
        InventoryLevel $inventoryLevel,
        string $verifiedQuantity,
        string $functionalUnitCost,
        Account $counterpartAccount,
        User $actor,
        string $openingDate,
        string $verificationNote,
        string $idempotencyKey,
    ): InventoryOpening {
        if (! $actor->can('inventory.adjust') || ! $actor->can('accounting.accounts.manage') || ! $actor->can('accounting.control-accounts.post')) {
            throw new DomainException('يلزم تفويض المخزون والحسابات لاعتماد رصيد افتتاحي مقوّم.');
        }

        if (! Str::isUuid($idempotencyKey) || mb_strlen(trim($verificationNote)) < 10) {
            throw new DomainException('يلزم مفتاح طلب صالح وملاحظة تحقق من الجرد والتكلفة.');
        }

        $quantity = $this->conversion->amount($verifiedQuantity);
        $unitCost = $this->conversion->amount($functionalUnitCost);

        if (bccomp($quantity, '0', 4) <= 0 || bccomp($unitCost, '0', 4) <= 0) {
            throw new DomainException('يجب أن تكون الكمية والتكلفة الافتتاحية موجبتين ومثبتتين.');
        }

        return DB::transaction(function () use ($inventoryLevel, $quantity, $unitCost, $counterpartAccount, $actor, $openingDate, $verificationNote, $idempotencyKey): InventoryOpening {
            $level = InventoryLevel::query()->lockForUpdate()->findOrFail($inventoryLevel->id);
            $existing = InventoryOpening::query()->where('inventory_level_id', $level->id)->lockForUpdate()->first();
            $value = bcmul($quantity, $unitCost, 4);

            if ($existing !== null) {
                if ($existing->idempotency_key !== $idempotencyKey
                    || bccomp((string) $existing->verified_quantity, $quantity, 4) !== 0
                    || bccomp((string) $existing->functional_value, $value, 4) !== 0
                    || $existing->counterpart_account_id !== $counterpartAccount->id
                    || $existing->opening_date->toDateString() !== $openingDate
                    || $existing->verification_note !== trim($verificationNote)
                    || $existing->journal_entry_id === null) {
                    throw new DomainException('رُصد افتتاح مخزون سابق مختلف أو غير مكتمل؛ يلزم تسوية موثقة.');
                }

                return $existing;
            }

            if ($level->valuation_quantity !== null || $level->valuation_value !== null || bccomp((string) $level->quantity, $quantity, 4) !== 0) {
                throw new DomainException('كمية الجرد لا تطابق رصيد المخزون الحالي أو أن التقييم سبق افتتاحه.');
            }

            $counterpart = Account::query()->lockForUpdate()->findOrFail($counterpartAccount->id);
            if (! $counterpart->is_active || $counterpart->type !== AccountType::Equity
                || $counterpart->normal_balance !== NormalBalance::Credit
                || ! $counterpart->allows_posting || $counterpart->is_control_account || $counterpart->children()->exists()) {
                throw new DomainException('يلزم حساب حقوق ملكية افتتاحي صالح ومعتمد كطرف مقابل.');
            }

            $functionalCurrency = $this->configuration->activateForPosting($actor)->functional_currency_code;
            $inventoryAccount = $this->controls->account(ControlAccountPurpose::InventoryAsset);
            $opening = InventoryOpening::query()->create([
                'inventory_level_id' => $level->id,
                'opening_date' => $openingDate,
                'verified_quantity' => $quantity,
                'functional_value' => $value,
                'functional_currency_code' => $functionalCurrency,
                'counterpart_account_id' => $counterpart->id,
                'approved_by' => $actor->id,
                'idempotency_key' => $idempotencyKey,
                'verification_note' => trim($verificationNote),
            ]);
            $entry = $this->posting->post($opening, 'inventory.opening', $openingDate, 'افتتاح مخزون موثق '.$opening->id, [
                ['account_id' => $inventoryAccount->id, 'debit' => $value],
                ['account_id' => $counterpart->id, 'credit' => $value],
            ], $actor, $idempotencyKey, allowControlAccountPosting: true);
            $opening->update(['journal_entry_id' => $entry->id]);
            $level->update(['valuation_quantity' => $quantity, 'valuation_value' => $value, 'valuation_currency_code' => $functionalCurrency]);
            $this->audit->record('inventory.valuation_opened', $opening, $actor, newValues: [
                'verified_quantity' => $quantity, 'functional_value' => $value, 'functional_currency_code' => $functionalCurrency,
                'journal_entry_id' => $entry->id,
            ], request: request());

            return $opening->refresh();
        }, attempts: 3);
    }

    public function receivePurchase(StockMovement $stockMovement, string $functionalValue, string $functionalCurrencyCode): StockMovement
    {
        $value = $this->conversion->amount($functionalValue);

        if ($stockMovement->type !== InventoryMovementType::Purchase || ! $stockMovement->reference instanceof PurchaseInvoice
            || bccomp((string) $stockMovement->quantity_change, '0', 4) <= 0 || bccomp($value, '0', 4) <= 0) {
            throw new DomainException('تقييم الاستلام متاح لحركة شراء موثقة وقيمة موجبة فقط.');
        }

        return DB::transaction(function () use ($stockMovement, $value, $functionalCurrencyCode): StockMovement {
            $movement = StockMovement::query()->lockForUpdate()->findOrFail($stockMovement->id);
            if ($movement->functional_value_change !== null) {
                if (bccomp((string) $movement->functional_value_change, $value, 4) !== 0
                    || $movement->valuation_currency_code !== $functionalCurrencyCode) {
                    throw new DomainException('حركة الاستلام مقوّمة مسبقاً بقيمة مختلفة.');
                }

                return $movement;
            }

            $level = InventoryLevel::query()->where('warehouse_id', $movement->warehouse_id)
                ->where('product_variant_id', $movement->product_variant_id)->lockForUpdate()->firstOrFail();
            $beforeQuantity = $level->valuation_quantity;
            $beforeValue = $level->valuation_value;

            if ($beforeQuantity === null && bccomp((string) $movement->quantity_before, '0', 4) === 0) {
                $beforeQuantity = '0.0000';
                $beforeValue = '0.0000';
            }

            if ($beforeQuantity === null || $beforeValue === null
                || bccomp((string) $beforeQuantity, (string) $movement->quantity_before, 4) !== 0
                || bccomp((string) $level->quantity, (string) $movement->quantity_after, 4) < 0
                || ($level->valuation_currency_code !== null && $level->valuation_currency_code !== $functionalCurrencyCode)) {
                throw new DomainException('الرصيد السابق غير مقوّم أو لا يطابق الاستلام؛ افتح رصيداً موثقاً أولاً.');
            }

            $afterValue = bcadd((string) $beforeValue, $value, 4);
            $level->update([
                'valuation_quantity' => $movement->quantity_after,
                'valuation_value' => $afterValue,
                'valuation_currency_code' => $functionalCurrencyCode,
            ]);
            $movement->update([
                'functional_value_change' => $value,
                'functional_value_before' => $beforeValue,
                'functional_value_after' => $afterValue,
                'unit_cost_snapshot' => bcdiv($value, (string) $movement->quantity_change, 12),
                'valuation_currency_code' => $functionalCurrencyCode,
            ]);

            return $movement->refresh();
        }, attempts: 3);
    }

    public function consumeSale(StockMovement $stockMovement): string
    {
        if ($stockMovement->type !== InventoryMovementType::Sale || ! $stockMovement->reference instanceof SalesInvoice) {
            throw new DomainException('استهلاك التكلفة متاح لحركة فاتورة بيع موثقة فقط.');
        }

        return DB::transaction(function () use ($stockMovement): string {
            $movement = StockMovement::query()->lockForUpdate()->findOrFail($stockMovement->id);
            if ($movement->functional_value_change !== null) {
                return bcmul((string) $movement->functional_value_change, '-1', 4);
            }

            $level = InventoryLevel::query()->where('warehouse_id', $movement->warehouse_id)
                ->where('product_variant_id', $movement->product_variant_id)->lockForUpdate()->firstOrFail();
            $beforeQuantity = $level->valuation_quantity;
            $beforeValue = $level->valuation_value;

            if ($beforeQuantity === null || $beforeValue === null || $level->valuation_currency_code === null
                || bccomp((string) $beforeQuantity, (string) $movement->quantity_before, 4) !== 0
                || bccomp((string) $level->quantity, (string) $movement->quantity_after, 4) !== 0
                || bccomp((string) $movement->quantity_change, '0', 4) >= 0) {
                throw new DomainException('لا يمكن بيع مخزون غير مقوّم أو حركة لا تطابق رصيد التكلفة.');
            }

            $quantitySold = bcmul((string) $movement->quantity_change, '-1', 4);
            $cost = bccomp($quantitySold, (string) $beforeQuantity, 4) === 0
                ? (string) $beforeValue
                : $this->conversion->proportion($quantitySold, (string) $beforeQuantity, (string) $beforeValue);
            $afterValue = bcsub((string) $beforeValue, $cost, 4);

            if (bccomp($afterValue, '0', 4) < 0 || bccomp((string) $movement->quantity_after, '0', 4) < 0) {
                throw new DomainException('استهلاك التكلفة ينتج رصيداً سالباً؛ أوقف الترحيل للمطابقة.');
            }

            $level->update(['valuation_quantity' => $movement->quantity_after, 'valuation_value' => $afterValue]);
            $movement->update([
                'functional_value_change' => bcmul($cost, '-1', 4),
                'functional_value_before' => $beforeValue,
                'functional_value_after' => $afterValue,
                'unit_cost_snapshot' => bcdiv($cost, $quantitySold, 12),
                'valuation_currency_code' => $level->valuation_currency_code,
            ]);

            return $cost;
        }, attempts: 3);
    }

    public function reversePurchaseReceipt(StockMovement $receipt, StockMovement $reversal): StockMovement
    {
        if ($receipt->type !== InventoryMovementType::Purchase || $reversal->type !== InventoryMovementType::PurchaseReturn
            || $receipt->reference_type !== $reversal->reference_type || $receipt->reference_id !== $reversal->reference_id
            || $receipt->warehouse_id !== $reversal->warehouse_id || $receipt->product_variant_id !== $reversal->product_variant_id
            || bccomp((string) $receipt->quantity_change, bcmul((string) $reversal->quantity_change, '-1', 4), 4) !== 0) {
            throw new DomainException('حركة عكس استلام الشراء لا تطابق حركة الأصل.');
        }

        return DB::transaction(function () use ($receipt, $reversal): StockMovement {
            $original = StockMovement::query()->lockForUpdate()->findOrFail($receipt->id);
            $movement = StockMovement::query()->lockForUpdate()->findOrFail($reversal->id);

            if ($original->functional_value_change === null) {
                throw new DomainException('استلام الشراء غير مقوّم تاريخياً؛ يلزم تصحيح موثق قبل الإلغاء.');
            }

            $cost = (string) $original->functional_value_change;
            if ($movement->functional_value_change !== null) {
                if (bccomp((string) $movement->functional_value_change, bcmul($cost, '-1', 4), 4) !== 0) {
                    throw new DomainException('حركة إلغاء الشراء مقوّمة بقيمة مختلفة.');
                }

                return $movement;
            }

            $level = InventoryLevel::query()->where('warehouse_id', $movement->warehouse_id)
                ->where('product_variant_id', $movement->product_variant_id)->lockForUpdate()->firstOrFail();

            if ($level->valuation_quantity === null || $level->valuation_value === null
                || bccomp((string) $level->valuation_quantity, (string) $movement->quantity_before, 4) !== 0
                || bccomp((string) $level->quantity, (string) $movement->quantity_after, 4) !== 0
                || bccomp((string) $level->valuation_value, $cost, 4) < 0) {
                throw new DomainException('رصيد تقييم المخزون لا يسمح بعكس استلام الشراء بأمان.');
            }

            $beforeValue = (string) $level->valuation_value;
            $afterValue = bcsub($beforeValue, $cost, 4);
            $level->update(['valuation_quantity' => $movement->quantity_after, 'valuation_value' => $afterValue]);
            $movement->update([
                'functional_value_change' => bcmul($cost, '-1', 4),
                'functional_value_before' => $beforeValue,
                'functional_value_after' => $afterValue,
                'unit_cost_snapshot' => $original->unit_cost_snapshot,
                'valuation_currency_code' => $original->valuation_currency_code,
            ]);

            return $movement->refresh();
        }, attempts: 3);
    }

    public function restoreCancelledSale(StockMovement $sale, StockMovement $reversal): StockMovement
    {
        if ($sale->type !== InventoryMovementType::Sale || $reversal->type !== InventoryMovementType::SaleReturn
            || $sale->reference_type !== $reversal->reference_type || $sale->reference_id !== $reversal->reference_id
            || $sale->warehouse_id !== $reversal->warehouse_id || $sale->product_variant_id !== $reversal->product_variant_id
            || bccomp((string) $reversal->quantity_change, bcmul((string) $sale->quantity_change, '-1', 4), 4) !== 0) {
            throw new DomainException('حركة إلغاء البيع لا تطابق حركة الأصل.');
        }

        return DB::transaction(function () use ($sale, $reversal): StockMovement {
            $original = StockMovement::query()->lockForUpdate()->findOrFail($sale->id);
            $movement = StockMovement::query()->lockForUpdate()->findOrFail($reversal->id);
            if ($original->functional_value_change === null || bccomp((string) $original->functional_value_change, '0', 4) >= 0) {
                throw new DomainException('تكلفة البيع الأصلية غير مثبتة؛ أوقف الإلغاء للمطابقة.');
            }

            $cost = bcmul((string) $original->functional_value_change, '-1', 4);
            if ($movement->functional_value_change !== null) {
                if (bccomp((string) $movement->functional_value_change, $cost, 4) !== 0) {
                    throw new DomainException('حركة عكس البيع مقوّمة بقيمة مختلفة.');
                }

                return $movement;
            }

            $level = InventoryLevel::query()->where('warehouse_id', $movement->warehouse_id)
                ->where('product_variant_id', $movement->product_variant_id)->lockForUpdate()->firstOrFail();
            if ($level->valuation_quantity === null || $level->valuation_value === null
                || $level->valuation_currency_code !== $original->valuation_currency_code
                || bccomp((string) $level->valuation_quantity, (string) $movement->quantity_before, 4) !== 0
                || bccomp((string) $level->quantity, (string) $movement->quantity_after, 4) !== 0) {
                throw new DomainException('رصيد تقييم المخزون لا يسمح بعكس البيع بأمان.');
            }

            $beforeValue = (string) $level->valuation_value;
            $afterValue = bcadd($beforeValue, $cost, 4);
            $level->update(['valuation_quantity' => $movement->quantity_after, 'valuation_value' => $afterValue]);
            $movement->update([
                'functional_value_change' => $cost,
                'functional_value_before' => $beforeValue,
                'functional_value_after' => $afterValue,
                'unit_cost_snapshot' => $original->unit_cost_snapshot,
                'valuation_currency_code' => $original->valuation_currency_code,
            ]);

            return $movement->refresh();
        }, attempts: 3);
    }

    public function valuePostedReturn(StockMovement $original, StockMovement $returnMovement, string $functionalCost): StockMovement
    {
        $isSaleReturn = $original->type === InventoryMovementType::Sale && $returnMovement->type === InventoryMovementType::SaleReturn;
        $isPurchaseReturn = $original->type === InventoryMovementType::Purchase && $returnMovement->type === InventoryMovementType::PurchaseReturn;
        $cost = $this->conversion->amount($functionalCost);

        if ((! $isSaleReturn && ! $isPurchaseReturn) || bccomp($cost, '0', 4) <= 0
            || $original->warehouse_id !== $returnMovement->warehouse_id
            || $original->product_variant_id !== $returnMovement->product_variant_id
            || $original->functional_value_change === null || $original->valuation_currency_code === null) {
            throw new DomainException('لقطة التكلفة التاريخية للمرتجع غير مكتملة أو حركة المخزون لا تطابق الأصل.');
        }

        return DB::transaction(function () use ($original, $returnMovement, $cost, $isSaleReturn): StockMovement {
            $movement = StockMovement::query()->lockForUpdate()->findOrFail($returnMovement->id);
            $signedCost = $isSaleReturn ? $cost : bcmul($cost, '-1', 4);
            if ($movement->functional_value_change !== null) {
                if (bccomp((string) $movement->functional_value_change, $signedCost, 4) !== 0) {
                    throw new DomainException('حركة المرتجع مقومة سابقاً بقيمة مختلفة.');
                }

                return $movement;
            }

            $level = InventoryLevel::query()->where('warehouse_id', $movement->warehouse_id)
                ->where('product_variant_id', $movement->product_variant_id)->lockForUpdate()->firstOrFail();
            if ($level->valuation_quantity === null || $level->valuation_value === null
                || $level->valuation_currency_code !== $original->valuation_currency_code
                || bccomp((string) $level->valuation_quantity, (string) $movement->quantity_before, 4) !== 0
                || bccomp((string) $level->quantity, (string) $movement->quantity_after, 4) !== 0) {
                throw new DomainException('رصيد تقييم المخزون لا يطابق حركة المرتجع؛ يلزم تصحيح موثق.');
            }
            $afterValue = bcadd((string) $level->valuation_value, $signedCost, 4);
            if (bccomp($afterValue, '0', 4) < 0) {
                throw new DomainException('التكلفة التاريخية للمرتجع تتجاوز قيمة المخزون الحالية.');
            }
            $movement->update([
                'functional_value_change' => $signedCost,
                'functional_value_before' => $level->valuation_value,
                'functional_value_after' => $afterValue,
                'unit_cost_snapshot' => bcdiv($cost, $isSaleReturn ? (string) $movement->quantity_change : bcmul((string) $movement->quantity_change, '-1', 4), 12),
                'valuation_currency_code' => $level->valuation_currency_code,
            ]);
            $level->update(['valuation_quantity' => $movement->quantity_after, 'valuation_value' => $afterValue]);

            return $movement->refresh();
        }, attempts: 3);
    }

    /** @return array{functional_currency:string,stock_value:string,ledger_value:string,difference:string,unvalued_levels:int,inconsistent_levels:int,matched:bool} */
    public function reconcile(): array
    {
        $functionalCurrency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
        if ($functionalCurrency === null) {
            throw new DomainException('اعتمد العملة الوظيفية قبل مطابقة قيمة المخزون.');
        }

        $inventoryAccount = $this->controls->account(ControlAccountPurpose::InventoryAsset);
        $stockValue = '0.0000';
        $unvaluedLevels = 0;
        $inconsistentLevels = 0;
        InventoryLevel::query()->orderBy('id')->chunkById(500, function ($levels) use ($functionalCurrency, &$stockValue, &$unvaluedLevels, &$inconsistentLevels): void {
            foreach ($levels as $level) {
                if ($level->valuation_quantity === null || $level->valuation_value === null || $level->valuation_currency_code === null) {
                    if (bccomp((string) $level->quantity, '0', 4) !== 0) {
                        $unvaluedLevels++;
                    }

                    continue;
                }

                if ($level->valuation_currency_code !== $functionalCurrency
                    || bccomp((string) $level->valuation_quantity, (string) $level->quantity, 4) !== 0) {
                    $inconsistentLevels++;
                }
                $stockValue = bcadd($stockValue, (string) $level->valuation_value, 4);
            }
        });

        $ledgerValue = '0.0000';
        JournalEntryLine::query()->where('account_id', $inventoryAccount->id)
            ->whereHas('entry', fn ($query) => $query->where('status', 'posted')->where('functional_currency_code', $functionalCurrency))
            ->orderBy('id')->chunkById(500, function ($lines) use (&$ledgerValue): void {
                foreach ($lines as $line) {
                    $ledgerValue = bcadd($ledgerValue, bcsub((string) $line->debit, (string) $line->credit, 4), 4);
                }
            });

        $difference = bcsub($stockValue, $ledgerValue, 4);

        return [
            'functional_currency' => $functionalCurrency,
            'stock_value' => $stockValue,
            'ledger_value' => $ledgerValue,
            'difference' => $difference,
            'unvalued_levels' => $unvaluedLevels,
            'inconsistent_levels' => $inconsistentLevels,
            'matched' => bccomp($difference, '0', 4) === 0 && $unvaluedLevels === 0 && $inconsistentLevels === 0,
        ];
    }
}

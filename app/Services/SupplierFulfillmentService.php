<?php

namespace App\Services;

use App\Enums\ExchangeRateType;
use App\Enums\FulfillmentMode;
use App\Enums\SypDenomination;
use App\Models\AccountingConfiguration;
use App\Models\Currency;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\SupplierAvailability;
use App\Models\SupplierProcurement;
use App\Models\SupplierQuantityReservation;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupplierFulfillmentService
{
    public function __construct(
        private AuditService $audit,
        private CurrencyConversionService $conversion,
        private ExchangeRateService $rates,
    ) {}

    public function assertReadyForDispatch(Order $order): void
    {
        $order->loadMissing(['items.variant.product', 'items.supplierReservation', 'items.supplierProcurements']);
        $hasSupplierSourcedItems = false;

        foreach ($order->items as $item) {
            if ($item->variant?->product?->fulfillment_mode !== FulfillmentMode::SupplierSourced) {
                continue;
            }

            $hasSupplierSourcedItems = true;

            $reservation = $item->supplierReservation;
            $purchasedQuantity = $item->supplierProcurements->reduce(
                fn (string $total, SupplierProcurement $procurement): string => bcadd($total, $procurement->quantity, 4),
                '0.0000',
            );

            if ($reservation === null || $reservation->status !== 'fulfilled'
                || bccomp($reservation->consumed_quantity, $item->quantity, 4) !== 0
                || bccomp($purchasedQuantity, $item->quantity, 4) !== 0) {
                throw new DomainException('لا يمكن شحن الطلب قبل تسجيل شراء المورد الفعلي لكامل كمية كل بند مورّد.');
            }
        }

        if ($hasSupplierSourcedItems) {
            throw new DomainException('لا يمكن شحن الطلب المورّد من المورد بعد: تسجيل الشراء لا ينقل ملكية المخزون ولا ينشئ فاتورة شراء أو طبقات تكلفة. يلزم اعتماد صفة المتجر وطريقة إثبات تكلفة المورد والفاتورة قبل التسليم.');
        }
    }

    public function approveAvailability(
        ProductVariant $variant,
        User $actor,
        string $quantity,
        int $validityHours = 24,
        ?Supplier $supplier = null,
        ?string $estimatedUnitCost = null,
        ?string $estimatedCurrency = null,
        ?string $reference = null,
        ?string $note = null,
    ): SupplierAvailability {
        $this->authorize($actor, 'supplier_availability.manage');
        $quantity = $this->positiveDecimal($quantity, 'الكمية المؤكدة من المورد');

        if ($validityHours < 1 || $validityHours > 720) {
            throw new DomainException('مدة صلاحية توفر المورد يجب أن تكون بين ساعة و720 ساعة.');
        }

        if ($estimatedUnitCost !== null && $estimatedUnitCost !== '') {
            $estimatedUnitCost = $this->conversion->amount($estimatedUnitCost);
            $this->activeCurrency((string) $estimatedCurrency);
        } else {
            $estimatedUnitCost = null;
            $estimatedCurrency = null;
        }

        return DB::transaction(function () use ($variant, $actor, $quantity, $validityHours, $supplier, $estimatedUnitCost, $estimatedCurrency, $reference, $note): SupplierAvailability {
            $lockedVariant = ProductVariant::query()->with('product')->lockForUpdate()->findOrFail($variant->id);
            $this->assertSupplierSourced($lockedVariant);
            $availability = SupplierAvailability::query()->whereBelongsTo($lockedVariant, 'variant')->lockForUpdate()->first();

            if ($availability !== null && bccomp($quantity, $availability->reserved_quantity, 4) < 0) {
                throw new DomainException('لا يمكن خفض الكمية المؤكدة عن الحجوزات القائمة لدى المورد.');
            }

            $oldValues = $availability?->only(['status', 'confirmed_quantity', 'reserved_quantity', 'supplier_id', 'expires_at', 'estimated_unit_cost', 'estimated_currency', 'supplier_reference']);
            $availability ??= new SupplierAvailability(['product_variant_id' => $lockedVariant->id]);
            $availability->fill([
                'supplier_id' => $supplier?->id,
                'status' => 'available',
                'confirmed_quantity' => $quantity,
                'estimated_unit_cost' => $estimatedUnitCost,
                'estimated_currency' => $estimatedCurrency,
                'verified_by' => $actor->id,
                'verified_at' => now(),
                'expires_at' => now()->addHours($validityHours),
                'supplier_reference' => $reference === null ? null : trim($reference),
                'verification_note' => $note === null ? null : trim($note),
            ])->save();
            $this->audit->record('supplier.availability.approved', $availability, $actor, $oldValues, $availability->only(['status', 'confirmed_quantity', 'reserved_quantity', 'supplier_id', 'expires_at', 'verified_by', 'estimated_unit_cost', 'estimated_currency', 'supplier_reference']), request: request());

            return $availability->refresh();
        }, attempts: 3);
    }

    public function markUnavailable(ProductVariant $variant, User $actor, ?string $note = null): SupplierAvailability
    {
        $this->authorize($actor, 'supplier_availability.manage');

        return DB::transaction(function () use ($variant, $actor, $note): SupplierAvailability {
            $availability = SupplierAvailability::query()->where('product_variant_id', $variant->id)->lockForUpdate()->firstOrFail();
            $oldValues = $availability->only(['status', 'confirmed_quantity', 'reserved_quantity', 'expires_at']);
            $availability->update(['status' => 'unavailable', 'verification_note' => $note === null ? $availability->verification_note : trim($note)]);
            $this->audit->record('supplier.availability.revoked', $availability, $actor, $oldValues, $availability->only(['status', 'confirmed_quantity', 'reserved_quantity', 'expires_at']), request: request());

            return $availability->refresh();
        }, attempts: 3);
    }

    public function assertCanOrder(ProductVariant $variant, string $quantity): void
    {
        if ($variant->product?->fulfillment_mode !== FulfillmentMode::SupplierSourced) {
            return;
        }

        $quantity = $this->positiveDecimal($quantity, 'كمية الطلب');
        $availability = $variant->relationLoaded('supplierAvailability') ? $variant->supplierAvailability : $variant->supplierAvailability()->first();

        if ($availability === null || $availability->effectiveStatus() !== 'available' || bccomp($availability->remainingQuantity(), $quantity, 4) < 0) {
            throw new DomainException('المنتج غير متاح حالياً من المورد أو أن الكمية المطلوبة تتجاوز الكمية المؤكدة.');
        }
    }

    public function reserveForOrderItem(OrderItem $item): SupplierQuantityReservation
    {
        $variant = ProductVariant::query()->with('product')->findOrFail($item->product_variant_id);

        if ($variant->product->fulfillment_mode !== FulfillmentMode::SupplierSourced) {
            throw new DomainException('يمكن حجز كمية المورد لبنود التوريد من المورد فقط.');
        }

        return DB::transaction(function () use ($item, $variant): SupplierQuantityReservation {
            $availability = SupplierAvailability::query()->where('product_variant_id', $variant->id)->lockForUpdate()->first();

            if ($availability === null || $availability->effectiveStatus() !== 'available' || bccomp($availability->remainingQuantity(), $item->quantity, 4) < 0) {
                throw new DomainException('الكمية المؤكدة من المورد لم تعد متاحة؛ لم يتم إنشاء الطلب.');
            }

            $reserved = bcadd($availability->reserved_quantity, $item->quantity, 4);
            $availability->update(['reserved_quantity' => $reserved]);
            $reservation = SupplierQuantityReservation::query()->create([
                'order_item_id' => $item->id,
                'product_variant_id' => $variant->id,
                'supplier_availability_id' => $availability->id,
                'quantity' => $item->quantity,
                'consumed_quantity' => '0.0000',
                'status' => 'reserved',
            ]);
            $this->audit->record('supplier.quantity.reserved', $reservation, null, newValues: ['order_item_id' => $item->id, 'variant_id' => $variant->id, 'quantity' => $item->quantity]);

            return $reservation;
        }, attempts: 3);
    }

    public function releaseOrderReservations(Order $order, User $actor): void
    {
        $reservations = SupplierQuantityReservation::query()
            ->whereIn('order_item_id', $order->items()->select('id'))
            ->where('status', 'reserved')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($reservations as $reservation) {
            $remaining = bcsub($reservation->quantity, $reservation->consumed_quantity, 4);
            $availability = SupplierAvailability::query()->lockForUpdate()->findOrFail($reservation->supplier_availability_id);

            if (bccomp($remaining, '0', 4) > 0) {
                $availability->update(['reserved_quantity' => bcsub($availability->reserved_quantity, $remaining, 4)]);
            }

            $reservation->update(['status' => 'released', 'released_at' => now()]);
            $this->audit->record('supplier.quantity.released', $reservation, $actor, oldValues: ['status' => 'reserved'], newValues: ['status' => 'released', 'quantity' => $remaining], request: request());
        }
    }

    /** @param array{idempotency_key:string, quantity:string, unit_cost:string, currency:string, purchased_at:string, supplier_id?:int|null, denomination?:string|null, reference?:string|null, receipt_path?:string|null, notes?:string|null} $data */
    public function recordProcurement(OrderItem $item, array $data, User $actor): SupplierProcurement
    {
        $this->authorize($actor, 'supplier_procurements.manage');

        if (! Str::isUuid($data['idempotency_key'])) {
            throw new DomainException('تعذر التحقق من محاولة تسجيل الشراء. أعد تحميل الصفحة.');
        }

        return DB::transaction(function () use ($item, $data, $actor): SupplierProcurement {
            $lockedItem = OrderItem::query()->with('order')->lockForUpdate()->findOrFail($item->id);
            $existing = SupplierProcurement::query()->where('idempotency_key', $data['idempotency_key'])->first();

            if ($existing !== null) {
                if ($existing->order_item_id !== $lockedItem->id) {
                    throw new DomainException('استُخدم معرّف تسجيل الشراء لبند طلب آخر. أعد تحميل الصفحة.');
                }

                return $existing;
            }

            $variant = ProductVariant::query()->with('product')->findOrFail($lockedItem->product_variant_id);
            $this->assertSupplierSourced($variant);
            $reservation = SupplierQuantityReservation::query()->whereBelongsTo($lockedItem)->lockForUpdate()->firstOrFail();

            if ($reservation->status !== 'reserved' || in_array($lockedItem->order->status->value, ['cancelled', 'returned', 'refunded'], true)) {
                throw new DomainException('لا يمكن تسجيل شراء لبند طلب ملغى أو محرر الحجز.');
            }

            $quantity = $this->positiveDecimal($data['quantity'], 'الكمية المشتراة');
            $remainingReservation = bcsub($reservation->quantity, $reservation->consumed_quantity, 4);

            if (bccomp($quantity, $remainingReservation, 4) > 0) {
                throw new DomainException('الكمية المشتراة تتجاوز الكمية المتبقية في حجز المورد.');
            }

            $currency = $this->activeCurrency($data['currency']);
            $unitCost = $this->conversion->amount($data['unit_cost']);
            $denomination = $currency->code === 'SYP' ? ($data['denomination'] ?? SypDenomination::New->value) : null;
            if ($denomination === SypDenomination::Old->value) {
                throw new DomainException('استخدم الليرة السورية الحالية لعمليات الشراء الجديدة من المورد.');
            }
            if ($denomination !== null && SypDenomination::tryFrom($denomination) === null) {
                throw new DomainException('فئة الليرة السورية غير صالحة.');
            }
            $purchasedAt = $data['purchased_at'];
            $functionalCurrency = AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code');
            $functionalUnitCost = null;
            $rateId = null;
            $rateSnapshot = null;
            $normalizedCost = $currency->code === 'SYP' && $denomination === SypDenomination::Old->value
                ? $this->conversion->normalizeSyp($unitCost, SypDenomination::Old)
                : $unitCost;

            if ($functionalCurrency !== null && $functionalCurrency === $currency->code) {
                $functionalUnitCost = $normalizedCost;
                $rateSnapshot = '1.000000000000';
            } elseif ($functionalCurrency !== null) {
                try {
                    $rate = $this->rates->effectiveRate($currency->code, $functionalCurrency, ExchangeRateType::Accounting, substr($purchasedAt, 0, 10));
                    $rateId = $rate->id;
                    $rateSnapshot = $rate->rate;
                    $functionalUnitCost = $this->conversion->convert($normalizedCost, $rate->rate);
                } catch (DomainException) {
                    // Preserve original procurement evidence when no historical rate exists.
                }
            }

            $availability = SupplierAvailability::query()->lockForUpdate()->findOrFail($reservation->supplier_availability_id);
            $availability->update([
                'confirmed_quantity' => bcsub($availability->confirmed_quantity, $quantity, 4),
                'reserved_quantity' => bcsub($availability->reserved_quantity, $quantity, 4),
            ]);
            $consumed = bcadd($reservation->consumed_quantity, $quantity, 4);
            $reservation->update([
                'consumed_quantity' => $consumed,
                'status' => bccomp($consumed, $reservation->quantity, 4) === 0 ? 'fulfilled' : 'reserved',
                'fulfilled_at' => bccomp($consumed, $reservation->quantity, 4) === 0 ? now() : null,
            ]);

            $procurement = SupplierProcurement::query()->create([
                'idempotency_key' => $data['idempotency_key'],
                'order_item_id' => $lockedItem->id,
                'product_variant_id' => $variant->id,
                'supplier_id' => $data['supplier_id'] ?? $availability->supplier_id,
                'quantity' => $quantity,
                'original_unit_cost' => $unitCost,
                'original_currency' => $currency->code,
                'syp_denomination' => $denomination,
                'functional_unit_cost' => $functionalUnitCost,
                'functional_currency' => $functionalUnitCost === null ? null : $functionalCurrency,
                'exchange_rate_id' => $rateId,
                'exchange_rate_snapshot' => $rateSnapshot,
                'purchased_at' => $purchasedAt,
                'supplier_receipt_reference' => $data['reference'] ?? null,
                'private_receipt_path' => $data['receipt_path'] ?? null,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => $actor->id,
            ]);
            $this->audit->record('supplier.procurement.recorded', $procurement, $actor, newValues: [
                'order_item_id' => $lockedItem->id, 'quantity' => $quantity,
                'original_unit_cost' => $unitCost, 'original_currency' => $currency->code,
                'functional_unit_cost' => $functionalUnitCost, 'supplier_id' => $procurement->supplier_id,
                'purchased_at' => $procurement->purchased_at?->toIso8601String(),
                'supplier_receipt_reference' => $procurement->supplier_receipt_reference,
            ], request: request());

            return $procurement;
        }, attempts: 3);
    }

    private function authorize(User $actor, string $permission): void
    {
        if (! $actor->can($permission)) {
            abort(403);
        }
    }

    private function assertSupplierSourced(ProductVariant $variant): void
    {
        if ($variant->product?->fulfillment_mode !== FulfillmentMode::SupplierSourced) {
            throw new DomainException('هذه العملية متاحة فقط للمنتجات الموردة من المورد.');
        }
    }

    private function positiveDecimal(string $value, string $label): string
    {
        $amount = $this->conversion->amount($value);

        if (bccomp($amount, '0', 4) <= 0) {
            throw new DomainException("يجب أن تكون {$label} أكبر من صفر.");
        }

        return $amount;
    }

    private function activeCurrency(string $code): Currency
    {
        $currency = Currency::query()->whereKey(strtoupper(trim($code)))->where('is_active', true)->first();

        if ($currency === null) {
            throw new DomainException('العملة غير مهيأة أو غير نشطة.');
        }

        return $currency;
    }
}

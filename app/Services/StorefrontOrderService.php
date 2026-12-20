<?php

namespace App\Services;

use App\Enums\FulfillmentMode;
use App\Enums\OrderStatus;
use App\Enums\PartyStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Bundle;
use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\ShippingMethod;
use App\Models\Warehouse;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class StorefrontOrderService
{
    public function __construct(
        private DocumentNumberService $numbers,
        private InventoryService $inventory,
        private PhoneNormalizer $phones,
        private StorefrontPaymentService $payments,
        private AuditService $audit,
        private StorefrontSettings $settings,
        private SupplierFulfillmentService $supplierFulfillment,
        private AdminNotificationService $notifications,
        private ShippingQuoteService $shipping,
        private StorefrontPaymentAvailability $paymentAvailability,
        private PromotionPricingService $promotions,
        private BundleCatalogService $bundles,
    ) {}

    /**
     * @param  array<int, int>  $cart
     * @param  array<int, int>  $bundles
     * @param  array{name: string, phone: string, address: string, shipping_method_id?: int, shipping_area_id?: int, alternative_phone?: string|null, region?: string, city?: string, area?: string, landmark?: string|null, notes?: string|null, payment_reference?: string|null, payment_method?: string}  $customerData
     */
    public function place(array $cart, array $customerData, string $idempotencyKey, array $bundles = []): Order
    {
        try {
            return DB::transaction(function () use ($cart, $customerData, $idempotencyKey, $bundles): Order {
                $existingOrder = Order::query()->where('idempotency_key', $idempotencyKey)->first();

                if ($existingOrder !== null) {
                    return $existingOrder->load(['items', 'paymentAttempts']);
                }

                if ($cart === [] && $bundles === []) {
                    throw new DomainException('السلة فارغة أو تتجاوز الحد الأقصى للمنتجات.');
                }

                if (count($cart) + count($bundles) > 50) {
                    throw new DomainException('السلة فارغة أو تتجاوز الحد الأقصى للمنتجات.');
                }

                if (! preg_match('/^\s*\S+\s+\S+\s+\S+(?:\s+\S+)*\s*$/u', $customerData['name'] ?? '')
                    || ! $this->phones->isValid($customerData['phone'] ?? '')
                    || mb_strlen(trim($customerData['address'] ?? '')) < 8) {
                    throw new DomainException('أدخل الاسم الثلاثي ورقم الموبايل والعنوان التفصيلي بشكل صحيح.');
                }

                ksort($cart);
                $variants = ProductVariant::query()
                    ->whereIn('id', array_keys($cart))
                    ->where('is_active', true)
                    ->whereHas('product', fn (Builder $query): Builder => $query->published())
                    ->with(['product', 'options.attribute:id,name', 'supplierAvailability'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($variants->count() !== count($cart)) {
                    throw new DomainException('أحد منتجات السلة لم يعد متاحاً. حدّث السلة ثم حاول مجدداً.');
                }

                ksort($bundles);
                $bundleModels = $bundles === []
                    ? collect()
                    : Bundle::query()->available(now()->toDateTimeString())
                        ->whereIn('id', array_keys($bundles))
                        ->with(['items.variant.product', 'items.variant.options.attribute:id,name', 'items.variant.supplierAvailability'])
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                if ($bundleModels->count() !== count($bundles)) {
                    throw new DomainException('إحدى الباقات لم تعد متاحة. حدّث السلة ثم حاول مجدداً.');
                }

                $requiresOwnedInventory = $variants->contains(fn (ProductVariant $variant): bool => $variant->product->fulfillment_mode !== FulfillmentMode::SupplierSourced
                    && $variant->track_inventory
                    && $variant->product->track_inventory,
                );
                foreach ($bundleModels as $bundle) {
                    foreach ($bundle->items as $item) {
                        $variant = $item->variant;
                        if ($variant->product->fulfillment_mode !== FulfillmentMode::SupplierSourced
                            && $variant->track_inventory
                            && $variant->product->track_inventory) {
                            $requiresOwnedInventory = true;
                        }
                    }
                }
                $warehouse = $this->storefrontWarehouse($requiresOwnedInventory);

                $normalizedPhone = $this->phones->normalize($customerData['phone']);
                $customer = $this->findOrCreateCustomer($normalizedPhone, $customerData);
                $subtotal = '0.0000';
                $discountTotal = '0.0000';
                $preparedLines = [];
                $currency = $this->settings->get('currency.default', 'USD') ?: 'USD';

                foreach ($cart as $variantId => $quantity) {
                    if ($quantity < 1 || $quantity > 99) {
                        throw new DomainException('يجب أن تكون كمية كل منتج بين 1 و99.');
                    }

                    /** @var ProductVariant $variant */
                    $variant = $variants->get($variantId);
                    if ($variant === null || bccomp($variant->effectivePrice($currency), '0', 4) <= 0) {
                        throw new DomainException('أحد المنتجات غير مسعّر بعملة المتجر الحالية؛ راجع السلة قبل إتمام الطلب.');
                    }
                    $this->supplierFulfillment->assertCanOrder($variant, (string) $quantity);
                    $offer = $this->promotions->quote($variant, $quantity, $currency, lock: true);
                    $subtotal = bcadd($subtotal, bcmul($offer['original_unit_price'], (string) $quantity, 4), 4);
                    $discountTotal = bcadd($discountTotal, $offer['discount_total'], 4);
                    $preparedLines[] = [
                        'variant' => $variant,
                        'quantity' => $quantity,
                        'unit_price' => $offer['original_unit_price'],
                        'original_unit_price' => $offer['original_unit_price'],
                        'effective_unit_price' => $offer['effective_unit_price'],
                        'discount_total' => $offer['discount_total'],
                        'promotion_id' => $offer['promotion_id'],
                        'bundle_id' => null,
                        'bundle_quantity' => null,
                        'line_total' => $offer['line_total'],
                        'attributes_snapshot' => $variant->options->map(fn ($option): array => [
                            'attribute' => $option->attribute->name,
                            'value' => $option->label,
                        ])->values()->all(),
                    ];
                }

                foreach ($bundles as $bundleId => $quantity) {
                    if ($quantity < 1 || $quantity > 99) {
                        throw new DomainException('يجب أن تكون كمية كل باقة بين 1 و99.');
                    }

                    /** @var Bundle $bundle */
                    $bundle = $bundleModels->get($bundleId);
                    $this->bundles->assertPurchasable($bundle, $currency, $quantity);
                    $quote = $this->bundles->quote($bundle, $quantity, $currency);

                    foreach ($quote['lines'] as $line) {
                        $variant = $line['variant'];
                        $this->supplierFulfillment->assertCanOrder($variant, $line['quantity']);
                        $subtotal = bcadd($subtotal, bcmul($line['original_unit_price'], $line['quantity'], 4), 4);
                        $discountTotal = bcadd($discountTotal, $line['discount_total'], 4);
                        $preparedLines[] = [
                            'variant' => $variant,
                            'quantity' => $line['quantity'],
                            'unit_price' => $line['original_unit_price'],
                            'original_unit_price' => $line['original_unit_price'],
                            'effective_unit_price' => $line['effective_unit_price'],
                            'discount_total' => $line['discount_total'],
                            'promotion_id' => null,
                            'bundle_id' => $bundle->id,
                            'bundle_quantity' => (string) $quantity,
                            'line_total' => $line['line_total'],
                            'attributes_snapshot' => $variant->options->map(fn ($option): array => [
                                'attribute' => $option->attribute->name,
                                'value' => $option->label,
                            ])->values()->all(),
                        ];
                    }
                }

                $paymentMethod = PaymentMethod::tryFrom($customerData['payment_method'] ?? PaymentMethod::ShamCash->value);

                if (! in_array($paymentMethod, [PaymentMethod::ShamCash, PaymentMethod::CashOnDelivery], true)) {
                    throw new DomainException('طريقة الدفع المختارة غير متاحة للطلب.');
                }

                if (! $this->paymentAvailability->available($paymentMethod, $currency)) {
                    throw new DomainException('طريقة الدفع المختارة غير مفعلة أو غير مهيأة لهذه العملة.');
                }

                if ($paymentMethod === PaymentMethod::ShamCash && mb_strlen(trim((string) ($customerData['payment_reference'] ?? ''))) < 4) {
                    throw new DomainException('يلزم مرجع تحويل Sham Cash صالح.');
                }

                $shippingUnits = $cart;
                foreach ($bundles as $bundleId => $quantity) {
                    foreach ($bundleModels->get($bundleId)->items as $item) {
                        $shippingUnits[$item->product_variant_id] = ($shippingUnits[$item->product_variant_id] ?? 0) + $quantity * (int) round((float) $item->quantity);
                    }
                }

                $shipping = isset($customerData['shipping_method_id'], $customerData['shipping_area_id'])
                    ? $this->shipping->quote($shippingUnits, (int) $customerData['shipping_method_id'], (int) $customerData['shipping_area_id'])
                    : null;
                if ($shipping === null && ShippingMethod::query()->exists()) {
                    throw new DomainException('يرجى اختيار طريقة الشحن ومنطقة التوصيل.');
                }
                if ($paymentMethod === PaymentMethod::CashOnDelivery
                    && ($shipping === null || ! $this->paymentAvailability->codAvailableForShipping($currency, $shipping['method_id']))) {
                    throw new DomainException('الدفع عند الاستلام غير متاح لطريقة الشحن المختارة. اختر طريقة شحن أو دفع أخرى.');
                }
                $shippingFee = $shipping['fee'] ?? '0.0000';

                $order = Order::query()->create([
                    'order_number' => $this->numbers->next('order', 'ORD'),
                    'tracking_token' => (string) Str::uuid(),
                    'customer_id' => $customer->id,
                    'source_warehouse_id' => $warehouse?->id,
                    'shipping_method_id' => $shipping['method_id'] ?? null,
                    'shipping_area_id' => $shipping['area_id'] ?? null,
                    'shipping_method_name' => $shipping['method_name'] ?? null,
                    'customer_name' => $customerData['name'],
                    'customer_phone' => $normalizedPhone,
                    'customer_alternative_phone' => $customerData['alternative_phone'] ?? null,
                    'shipping_address' => $customerData['address'],
                    'shipping_region' => $customerData['region'] ?? null,
                    'shipping_city' => $customerData['city'] ?? null,
                    'shipping_area' => $shipping['area_name'] ?? ($customerData['area'] ?? null),
                    'shipping_landmark' => $customerData['landmark'] ?? null,
                    'status' => OrderStatus::Pending,
                    'payment_status' => $paymentMethod === PaymentMethod::ShamCash ? PaymentStatus::PendingVerification : PaymentStatus::Unpaid,
                    'payment_method' => $paymentMethod,
                    'channel' => 'storefront',
                    'currency' => $currency,
                    'subtotal' => $subtotal,
                    'discount_total' => $discountTotal,
                    'shipping_total' => $shippingFee,
                    'grand_total' => bcadd(bcsub($subtotal, $discountTotal, 4), $shippingFee, 4),
                    'notes' => $customerData['notes'] ?? null,
                    'idempotency_key' => $idempotencyKey,
                ]);

                foreach ($preparedLines as $line) {
                    /** @var ProductVariant $variant */
                    $variant = $line['variant'];
                    $orderItem = $order->items()->create([
                        'product_variant_id' => $variant->id,
                        'product_name' => $variant->product->name,
                        'sku' => $variant->sku,
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'original_unit_price' => $line['original_unit_price'],
                        'effective_unit_price' => $line['effective_unit_price'],
                        'promotion_id' => $line['promotion_id'],
                        'bundle_id' => $line['bundle_id'],
                        'bundle_quantity' => $line['bundle_quantity'],
                        'discount_total' => $line['discount_total'],
                        'line_total' => $line['line_total'],
                        'attributes_snapshot' => $line['attributes_snapshot'],
                    ]);

                    if ($variant->product->fulfillment_mode === FulfillmentMode::SupplierSourced) {
                        $this->supplierFulfillment->reserveForOrderItem($orderItem);
                    } elseif ($variant->track_inventory && $variant->product->track_inventory) {
                        if ($warehouse === null) {
                            throw new DomainException('تعذر تجهيز الطلب حالياً. لا يوجد مستودع متجر نشط.');
                        }

                        $this->inventory->reserve($variant, $warehouse, (string) $line['quantity']);
                    }
                }

                foreach (collect($preparedLines)->pluck('promotion_id')->filter()->unique() as $promotionId) {
                    Promotion::query()->whereKey($promotionId)->increment('usage_count');
                }

                foreach (array_keys($bundles) as $bundleId) {
                    Bundle::query()->whereKey($bundleId)->increment('usage_count');
                }

                $order->statusHistory()->create([
                    'from_status' => null,
                    'to_status' => OrderStatus::Pending,
                    'changed_by' => null,
                    'notes' => 'Storefront guest checkout.',
                ]);
                if ($paymentMethod === PaymentMethod::ShamCash) {
                    $paymentKey = Uuid::uuid5(Uuid::NAMESPACE_DNS, $idempotencyKey.':sham-cash')->toString();
                    $this->payments->createPendingShamCash($order, (string) $customerData['payment_reference'], $paymentKey);
                }
                $this->audit->record('storefront.order_created', $order, null, newValues: [
                    'order_number' => $order->order_number,
                    'customer_id' => $customer->id,
                    'grand_total' => $order->grand_total,
                    'payment_method' => $paymentMethod->value,
                ], request: request());

                $this->notifications->newOrder($order);

                return $order->load(['items', 'paymentAttempts']);
            }, attempts: 3);
        } catch (QueryException $exception) {
            $existingOrder = Order::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existingOrder !== null) {
                return $existingOrder->load(['items', 'paymentAttempts']);
            }

            throw $exception;
        }
    }

    private function storefrontWarehouse(bool $required): ?Warehouse
    {
        $configuredWarehouseId = $this->settings->getManaged('storefront.warehouse_id');

        $warehouse = Warehouse::query()
            ->where('is_active', true)
            ->when($configuredWarehouseId, fn (Builder $query): Builder => $query->whereKey($configuredWarehouseId))
            ->orderByRaw("CASE WHEN code = 'MAIN' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if ($warehouse === null && $required) {
            throw new DomainException('تعذر تجهيز الطلب حالياً. لا يوجد مستودع متجر نشط.');
        }

        return $warehouse;
    }

    /**
     * @param  array{name: string, phone: string, address: string, shipping_method_id?: int, shipping_area_id?: int, alternative_phone?: string|null, region?: string, city?: string, area?: string, landmark?: string|null, notes?: string|null, payment_reference?: string|null, payment_method?: string}  $customerData
     */
    private function findOrCreateCustomer(string $normalizedPhone, array $customerData): Customer
    {
        $customer = Customer::query()->where('phone_normalized', $normalizedPhone)->lockForUpdate()->first();

        if ($customer === null) {
            $phoneSuffix = substr(ltrim($normalizedPhone, '+'), -8);
            $customer = Customer::query()
                ->whereNull('phone_normalized')
                ->where('phone', 'like', '%'.$phoneSuffix)
                ->limit(20)
                ->lockForUpdate()
                ->get()
                ->first(fn (Customer $candidate): bool => $this->phones->normalize((string) $candidate->phone) === $normalizedPhone);
        }

        $customer ??= new Customer;
        $customer->fill([
            'name' => $customerData['name'],
            'phone' => $normalizedPhone,
            'phone_normalized' => $normalizedPhone,
            'alternative_phone' => $customerData['alternative_phone'] ?? null,
            'status' => PartyStatus::Active,
        ]);
        $customer->save();

        $address = $customer->addresses()->firstOrNew([
            'city' => $customerData['city'] ?? null,
            'area' => $customerData['area'] ?? null,
            'address_line' => $customerData['address'],
        ]);
        $customer->addresses()->where('is_default', true)->update(['is_default' => false]);
        $address->fill([
            'label' => 'عنوان التوصيل',
            'contact_name' => $customerData['name'],
            'phone' => $normalizedPhone,
            'country' => 'SY',
            'is_default' => true,
        ])->save();

        return $customer;
    }
}

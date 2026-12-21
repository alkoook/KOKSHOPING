<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\PaymentMethod;
use App\Models\Bundle;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\ProductVariant;
use App\Models\ShippingMethod;
use App\Services\BundleCatalogService;
use App\Services\CommercialReadinessService;
use App\Services\PhoneNormalizer;
use App\Services\PromotionPricingService;
use App\Services\ShippingQuoteService;
use App\Services\StorefrontOrderService;
use App\Services\StorefrontSettings;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Component;

class Create extends Component
{
    public string $customerSearch = '';

    public string $productSearch = '';

    public string $bundleSearch = '';

    public string $name = '';

    public string $phone = '';

    public string $alternativePhone = '';

    public string $address = '';

    public string $notes = '';

    public string $internalNotes = '';

    public string $source = 'instagram';

    public string $currency = 'USD';

    public ?int $shippingMethodId = null;

    public ?int $shippingAreaId = null;

    public string $paymentMethod = 'cash_on_delivery';

    public string $paymentReference = '';

    public string $manualDiscountType = '';

    public string $manualDiscountValue = '';

    public string $manualDiscountReason = '';

    public string $shippingOverrideAmount = '';

    public string $shippingOverrideReason = '';

    /** @var array<int, int> */
    public array $cart = [];

    /** @var array<int, int> */
    public array $bundleCart = [];

    public string $idempotencyKey = '';

    public function mount(StorefrontSettings $settings): void
    {
        abort_unless(auth()->user()?->can('orders.update'), 403);
        $this->idempotencyKey = (string) Str::uuid();
        $this->currency = $settings->get('currency.default', 'USD') ?: 'USD';
    }

    public function selectCustomer(int $customerId): void
    {
        abort_unless(auth()->user()?->can('orders.update'), 403);
        $customer = Customer::query()->where('status', 'active')->findOrFail($customerId);
        $this->name = $customer->name;
        $this->phone = (string) $customer->phone;
        $this->alternativePhone = (string) $customer->alternative_phone;
        $this->customerSearch = '';
    }

    public function addProduct(int $variantId): void
    {
        abort_unless(auth()->user()?->can('orders.update'), 403);
        $variant = ProductVariant::query()->whereKey($variantId)->where('is_active', true)
            ->sellable()
            ->whereHas('product', fn (Builder $query): Builder => $query->published())
            ->with(['product', 'inventoryLevels', 'supplierAvailability'])->firstOrFail();
        $currency = $this->currency;
        $quantity = ($this->cart[$variantId] ?? 0) + 1;
        if (bccomp($variant->effectivePrice($currency), '0', 4) <= 0 || $quantity > 99
            || bccomp($variant->availableQuantity(), (string) $quantity, 4) < 0) {
            $this->addError('productSearch', 'المنتج غير مسعّر أو الكمية المطلوبة غير متاحة.');

            return;
        }
        $this->cart[$variantId] = $quantity;
        $this->productSearch = '';
        $this->resetErrorBag('productSearch');
        $this->dispatch('manual-order-focus-search');
    }

    public function changeQuantity(int $variantId, int $quantity): void
    {
        abort_unless(auth()->user()?->can('orders.update'), 403);
        if (! isset($this->cart[$variantId])) {
            return;
        }
        if ($quantity <= 0) {
            unset($this->cart[$variantId]);

            return;
        }
        $variant = ProductVariant::query()->whereKey($variantId)->with(['product', 'inventoryLevels', 'supplierAvailability'])->firstOrFail();
        if ($quantity > 99 || bccomp($variant->availableQuantity(), (string) $quantity, 4) < 0) {
            $this->addError('cart', 'الكمية المطلوبة تتجاوز المخزون المتاح.');

            return;
        }
        $this->cart[$variantId] = $quantity;
        $this->resetErrorBag('cart');
    }

    public function addBundle(int $bundleId, BundleCatalogService $catalog, StorefrontSettings $settings): void
    {
        abort_unless(auth()->user()?->can('orders.update'), 403);
        $bundle = Bundle::query()->available(now()->toDateTimeString())->publiclyBrowsable()->findOrFail($bundleId);
        $currency = $settings->get('currency.default', 'USD') ?: 'USD';
        $quantity = ($this->bundleCart[$bundleId] ?? 0) + 1;
        if (! $catalog->isPriced($bundle, $currency) || $quantity > 99 || $catalog->availableQuantity($bundle) < $quantity) {
            $this->addError('bundleSearch', 'الباقة غير مسعّرة أو الكمية المطلوبة غير متاحة.');

            return;
        }
        $this->bundleCart[$bundleId] = $quantity;
        $this->bundleSearch = '';
    }

    public function changeBundleQuantity(int $bundleId, int $quantity, BundleCatalogService $catalog): void
    {
        abort_unless(auth()->user()?->can('orders.update'), 403);
        if (! isset($this->bundleCart[$bundleId])) {
            return;
        }
        if ($quantity <= 0) {
            unset($this->bundleCart[$bundleId]);

            return;
        }
        $bundle = Bundle::query()->available(now()->toDateTimeString())->findOrFail($bundleId);
        if ($quantity > 99 || $catalog->availableQuantity($bundle) < $quantity) {
            $this->addError('bundleCart', 'الكمية المطلوبة من الباقة غير متاحة.');

            return;
        }
        $this->bundleCart[$bundleId] = $quantity;
    }

    public function updatedShippingMethodId(): void
    {
        $this->shippingAreaId = null;
    }

    public function updatedCurrency(): void
    {
        $this->shippingMethodId = null;
        $this->shippingAreaId = null;
    }

    public function submit(StorefrontOrderService $orders, PhoneNormalizer $phones, CommercialReadinessService $readiness): mixed
    {
        abort_unless(auth()->user()?->can('orders.update'), 403);
        $data = $this->validate([
            'name' => ['required', 'string', 'max:120', 'regex:/^\s*\S+\s+\S+\s+\S+(?:\s+\S+)*\s*$/u'],
            'phone' => ['required', 'string', 'max:40'],
            'alternativePhone' => ['nullable', 'string', 'max:40'],
            'address' => ['required', 'string', 'min:8', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'internalNotes' => ['nullable', 'string', 'max:1000'],
            'source' => ['required', 'in:facebook,instagram,whatsapp,phone,direct,other'],
            'currency' => ['required', 'in:USD,SYP', 'exists:currencies,code'],
            'shippingMethodId' => ['required', 'integer', 'exists:shipping_methods,id'],
            'shippingAreaId' => ['required', 'integer', 'exists:shipping_areas,id'],
            'paymentMethod' => ['required', 'in:cash_on_delivery,sham_cash'],
            'paymentReference' => ['required_if:paymentMethod,sham_cash', 'nullable', 'string', 'min:4', 'max:120'],
            'manualDiscountType' => ['nullable', 'in:fixed,percentage,final_total'],
            'manualDiscountValue' => ['required_with:manualDiscountType', 'nullable', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/'],
            'manualDiscountReason' => ['required_with:manualDiscountType', 'nullable', 'string', 'min:5', 'max:500'],
            'shippingOverrideAmount' => ['nullable', 'regex:/^\d{1,10}(?:\.\d{1,4})?$/'],
            'shippingOverrideReason' => ['required_with:shippingOverrideAmount', 'nullable', 'string', 'min:5', 'max:500'],
            'cart' => ['array', 'max:50'],
            'cart.*' => ['required', 'integer', 'min:1', 'max:99'],
            'bundleCart' => ['array', 'max:50'],
            'bundleCart.*' => ['required', 'integer', 'min:1', 'max:99'],
            'idempotencyKey' => ['required', 'uuid'],
        ]);
        if (! $phones->isValid($data['phone']) || $data['alternativePhone'] !== '' && ! $phones->isValid($data['alternativePhone'])) {
            $this->addError('phone', 'أدخل رقم هاتف صحيحاً مع رمز الدولة أو الرقم المحلي.');

            return null;
        }
        if (($data['manualDiscountType'] !== '' || $data['shippingOverrideAmount'] !== '') && ! auth()->user()->can('sales.create')) {
            abort(403);
        }
        if ($data['cart'] === [] && $data['bundleCart'] === []) {
            $this->addError('cart', 'أضف منتجاً أو باقة واحدة على الأقل.');

            return null;
        }
        if ($data['manualDiscountType'] !== '' && $data['bundleCart'] !== []) {
            $this->addError('manualDiscountType', 'لا يمكن استبدال خصم باقة ذات سعر مستقل بخصم يدوي.');

            return null;
        }
        $blockers = $readiness->checkoutBlockers(PaymentMethod::from($data['paymentMethod']), $data['currency']);
        if ($blockers !== []) {
            $this->addError('submit', 'لا يمكن إنشاء الطلب قبل إكمال: '.implode('، ', $blockers));

            return null;
        }
        try {
            $options = [];
            if ($data['manualDiscountType'] !== '') {
                $options = ['manual_discount_type' => $data['manualDiscountType'], 'manual_discount_value' => $data['manualDiscountValue'], 'manual_discount_reason' => $data['manualDiscountReason']];
            }
            if ($data['shippingOverrideAmount'] !== '') {
                $options += ['shipping_override_amount' => $data['shippingOverrideAmount'], 'shipping_override_reason' => $data['shippingOverrideReason']];
            }
            $order = $orders->place(array_map('intval', $data['cart']), [
                'name' => trim($data['name']), 'phone' => $data['phone'], 'alternative_phone' => $data['alternativePhone'] ?: null,
                'address' => trim($data['address']), 'notes' => $data['notes'] ?: null,
                'internal_notes' => $data['internalNotes'] ?: null, 'order_source' => $data['source'], 'created_by' => auth()->id(),
                'currency' => $data['currency'],
                'shipping_method_id' => $data['shippingMethodId'], 'shipping_area_id' => $data['shippingAreaId'],
                'payment_method' => $data['paymentMethod'], 'payment_reference' => $data['paymentReference'] ?: null,
                ...$options,
            ], $data['idempotencyKey'], array_map('intval', $data['bundleCart']));

            return $this->redirectRoute('admin.orders.show', $order, navigate: true);
        } catch (DomainException $exception) {
            $this->addError('submit', UserFacingMessage::fromException($exception));

            return null;
        }
    }

    public function render(PromotionPricingService $pricing, ShippingQuoteService $shipping, StorefrontSettings $settings, BundleCatalogService $bundleCatalog): View
    {
        abort_unless(auth()->user()?->can('orders.update'), 403);
        $currency = $this->currency;
        $variants = ProductVariant::query()->whereKey(array_keys($this->cart))->with(['product', 'inventoryLevels', 'supplierAvailability'])->get()->keyBy('id');
        $quotes = $pricing->quoteLines(collect($this->cart)->map(fn (int $quantity, int $id): array => ['variant' => $variants->get($id), 'quantity' => $quantity])
            ->filter(fn (array $line): bool => $line['variant'] !== null)->values(), $currency);
        $subtotal = '0.0000';
        $discount = '0.0000';
        foreach ($this->cart as $id => $quantity) {
            if (! isset($quotes[$id])) {
                continue;
            }
            $subtotal = bcadd($subtotal, bcmul($quotes[$id]['original_unit_price'], (string) $quantity, 4), 4);
            $discount = bcadd($discount, $quotes[$id]['discount_total'], 4);
        }
        $selectedBundles = Bundle::query()->whereKey(array_keys($this->bundleCart))->with('items.variant.product')->get()->keyBy('id');
        $bundleQuotes = [];
        foreach ($this->bundleCart as $id => $quantity) {
            if ($bundle = $selectedBundles->get($id)) {
                $bundleQuotes[$id] = $bundleCatalog->quote($bundle, $quantity, $currency);
                $subtotal = bcadd($subtotal, $bundleQuotes[$id]['standalone_total'], 4);
                $discount = bcadd($discount, $bundleQuotes[$id]['discount_total'], 4);
            }
        }
        $automaticDiscount = $discount;
        if ($this->manualDiscountType !== '' && $this->bundleCart === [] && auth()->user()->can('sales.create')) {
            $discount = $pricing->manualDiscountAmount($this->manualDiscountType, $this->manualDiscountValue, $subtotal) ?? $discount;
        }
        $shippingFee = '0.0000';
        if (($this->cart !== [] || $this->bundleCart !== []) && $this->shippingMethodId && $this->shippingAreaId) {
            try {
                $shippingUnits = $this->cart;
                foreach ($bundleQuotes as $quote) {
                    foreach ($quote['lines'] as $line) {
                        $id = $line['variant']->id;
                        $shippingUnits[$id] = ($shippingUnits[$id] ?? 0) + (int) $line['quantity'];
                    }
                }
                $shippingFee = $shipping->quote($shippingUnits, $this->shippingMethodId, $this->shippingAreaId)['fee'];
            } catch (DomainException) {
                $shippingFee = '0.0000';
            }
        }
        if ($this->shippingOverrideAmount !== '' && auth()->user()->can('sales.create')
            && preg_match('/^\d{1,10}(?:\.\d{1,4})?$/', $this->shippingOverrideAmount) === 1) {
            $shippingFee = $this->shippingOverrideAmount;
        }

        return view('livewire.admin.orders.create', [
            'currency' => $currency, 'selectedVariants' => $variants, 'quotes' => $quotes,
            'selectedBundles' => $selectedBundles, 'bundleQuotes' => $bundleQuotes,
            'subtotal' => $subtotal, 'discount' => $discount, 'automaticDiscount' => $automaticDiscount, 'shippingFee' => $shippingFee,
            'total' => bcadd(bcsub($subtotal, $discount, 4), $shippingFee, 4),
            'customers' => mb_strlen(trim($this->customerSearch)) >= 2 ? Customer::query()->where('status', 'active')
                ->where(fn (Builder $query): Builder => $query->where('name', 'like', '%'.$this->customerSearch.'%')->orWhere('phone', 'like', '%'.$this->customerSearch.'%'))
                ->limit(8)->get() : collect(),
            'products' => mb_strlen(trim($this->productSearch)) >= 2 ? ProductVariant::query()->where('is_active', true)
                ->sellable()
                ->whereHas('product', fn (Builder $query): Builder => $query->published())
                ->where(fn (Builder $query): Builder => $query->where('sku', 'like', '%'.$this->productSearch.'%')
                    ->orWhere('barcode', 'like', '%'.$this->productSearch.'%')
                    ->orWhereHas('product', fn (Builder $product): Builder => $product->where('name', 'like', '%'.$this->productSearch.'%')))
                ->with(['product', 'inventoryLevels', 'supplierAvailability'])->limit(12)->get() : collect(),
            'bundles' => mb_strlen(trim($this->bundleSearch)) >= 2 ? Bundle::query()->available(now()->toDateTimeString())
                ->publiclyBrowsable()->where('name', 'like', '%'.$this->bundleSearch.'%')->limit(8)->get() : collect(),
            'shippingMethods' => ShippingMethod::query()->where('is_active', true)->with(['areas' => fn ($query) => $query->where('is_active', true)->where('currency_code', $currency)])->orderBy('name')->get(),
            'currencies' => Currency::query()->whereIn('code', ['USD', 'SYP'])->where('is_active', true)->orderBy('code')->get(['code']),
        ])->layout('layouts.app', ['title' => 'إنشاء طلب يدوي']);
    }
}

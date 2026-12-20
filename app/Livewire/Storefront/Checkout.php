<?php

namespace App\Livewire\Storefront;

use App\Enums\PaymentMethod;
use App\Models\ShippingMethod;
use App\Services\CommercialReadinessService;
use App\Services\PhoneNormalizer;
use App\Services\ShippingQuoteService;
use App\Services\StorefrontCart;
use App\Services\StorefrontOrderService;
use App\Services\StorefrontPaymentAvailability;
use App\Services\StorefrontSettings;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Component;

class Checkout extends Component
{
    public string $name = '';

    public string $phone = '';

    public string $address = '';

    public string $customerNotes = '';

    public ?int $shippingMethodId = null;

    public ?int $shippingAreaId = null;

    public string $paymentReference = '';

    public string $paymentMethod = 'sham_cash';

    public string $idempotencyKey = '';

    public function updatedShippingMethodId(): void
    {
        $this->shippingAreaId = null;
    }

    public function mount(StorefrontCart $cart): void
    {
        if ($cart->count() === 0) {
            $this->redirectRoute('storefront.cart', navigate: true);

            return;
        }

        $this->idempotencyKey = (string) Str::uuid();
    }

    public function submit(
        StorefrontCart $cart,
        StorefrontOrderService $orders,
        PhoneNormalizer $phones,
        CommercialReadinessService $readiness,
    ): mixed {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:120', 'regex:/^\s*\S+\s+\S+\s+\S+(?:\s+\S+)*\s*$/u'],
            'phone' => ['required', 'string', 'max:40'],
            'address' => ['required', 'string', 'min:8', 'max:500'],
            'customerNotes' => ['nullable', 'string', 'max:1000'],
            'shippingMethodId' => ['required', 'integer'],
            'shippingAreaId' => ['required', 'integer'],
            'paymentReference' => ['required_if:paymentMethod,sham_cash', 'nullable', 'string', 'min:4', 'max:120'],
            'paymentMethod' => ['required', 'in:sham_cash,cash_on_delivery'],
            'idempotencyKey' => ['required', 'uuid'],
        ], [
            'name.required' => 'أدخل الاسم الثلاثي الكامل.',
            'name.regex' => 'يجب أن يتكون الاسم من ثلاثة أجزاء على الأقل.',
            'phone.required' => 'أدخل رقم الموبايل.',
            'address.required' => 'أدخل عنوان التوصيل التفصيلي.',
            'address.min' => 'أدخل عنواناً تفصيلياً من 8 أحرف على الأقل.',
            'shippingMethodId.required' => 'اختر طريقة الشحن.',
            'shippingAreaId.required' => 'اختر منطقة التوصيل.',
            'paymentReference.required_if' => 'أدخل مرجع تحويل شام كاش.',
            'paymentMethod.required' => 'اختر طريقة دفع متاحة.',
            'paymentMethod.in' => 'طريقة الدفع غير متاحة.',
            'integer' => 'الخيار المحدد غير صالح.',
            'string' => 'قيمة الحقل غير صالحة.',
            'max' => 'قيمة الحقل تتجاوز الحد المسموح.',
            'min' => 'قيمة الحقل أقل من الحد المطلوب.',
            'uuid' => 'تعذر التحقق من محاولة الطلب. أعد تحميل الصفحة.',
        ]);

        if (! $phones->isValid($validated['phone'])) {
            $this->addError('phone', 'يرجى إدخال رقم هاتف صحيح مع رمز الدولة أو الرقم المحلي.');

            return null;
        }

        $blockers = $readiness->checkoutBlockers(PaymentMethod::from($validated['paymentMethod']));
        if ($blockers !== []) {
            $this->addError('checkout', __('setup.errors.checkout'));

            return null;
        }

        $rateLimitKey = 'storefront-checkout:'.request()->ip();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 8)) {
            $this->addError('checkout', 'محاولات كثيرة. يرجى الانتظار قليلًا ثم المحاولة مجددًا.');

            return null;
        }

        RateLimiter::hit($rateLimitKey, 60);

        try {
            $order = $orders->place($cart->raw(), [
                'name' => $validated['name'],
                'phone' => $validated['phone'],
                'address' => $validated['address'],
                'notes' => trim($validated['customerNotes'] ?? '') ?: null,
                'shipping_method_id' => $validated['shippingMethodId'],
                'shipping_area_id' => $validated['shippingAreaId'],
                'payment_reference' => $validated['paymentReference'] ?? null,
                'payment_method' => $validated['paymentMethod'],
            ], $validated['idempotencyKey'], $cart->rawBundles());
        } catch (DomainException $exception) {
            $this->addError('checkout', UserFacingMessage::fromException($exception));

            return null;
        }

        $cart->clear();
        $this->dispatch('cart-updated');

        return $this->redirectRoute('storefront.orders.success', ['token' => $order->tracking_token], navigate: true);
    }

    public function render(StorefrontCart $cart, StorefrontSettings $settings, ShippingQuoteService $shipping, StorefrontPaymentAvailability $payments, CommercialReadinessService $readiness): View
    {
        $currency = $settings->get('currency.default', 'USD') ?: 'USD';
        $shamCashAvailable = $payments->available(PaymentMethod::ShamCash, $currency)
            && filled($settings->get('storefront.sham_cash_destination'));
        $codAvailable = $payments->codAvailableForShipping($currency, $this->shippingMethodId);
        if (($this->paymentMethod === 'sham_cash' && ! $shamCashAvailable)
            || ($this->paymentMethod === 'cash_on_delivery' && ! $codAvailable)
            || $this->paymentMethod === '') {
            $this->paymentMethod = $shamCashAvailable ? 'sham_cash' : ($codAvailable ? 'cash_on_delivery' : '');
        }

        $methods = ShippingMethod::query()->where('is_active', true)
            ->whereHas('areas', fn ($query) => $query->where('is_active', true)->where('currency_code', $settings->get('currency.default', 'USD') ?: 'USD'))
            ->with(['areas' => fn ($query) => $query->where('is_active', true)->where('currency_code', $settings->get('currency.default', 'USD') ?: 'USD')->orderBy('name')])
            ->orderBy('name')->get();
        $totals = $cart->totals();
        $shippingFee = null;
        if ($this->shippingMethodId !== null && $this->shippingAreaId !== null) {
            try {
                $shippingFee = $shipping->quote($cart->expandedRaw(), $this->shippingMethodId, $this->shippingAreaId)['fee'];
                $totals['grand_total'] = bcadd($totals['grand_total'], $shippingFee, 4);
            } catch (DomainException) {
                $shippingFee = null;
            }
        }
        $selectedPaymentMethod = PaymentMethod::tryFrom($this->paymentMethod);

        return view('livewire.storefront.checkout', [
            'items' => $cart->items(),
            'bundleItems' => $cart->bundleItems(),
            'hasUnpricedItems' => $cart->items()->contains(fn (array $item): bool => ! $item['is_priced']) || $cart->bundleItems()->contains(fn (array $item): bool => ! $item['is_priced']),
            'totals' => $totals,
            'shippingMethods' => $methods,
            'shippingFee' => $shippingFee,
            'shamCashDestination' => $settings->get('storefront.sham_cash_destination'),
            'shamCashInstructions' => $settings->get('storefront.sham_cash_instructions'),
            'shamCashQrUrl' => $settings->get('storefront.sham_cash_qr_url_'.strtolower($totals['currency'])),
            'shamCashAvailable' => $shamCashAvailable,
            'codAvailable' => $codAvailable,
            'readinessBlockers' => $selectedPaymentMethod
                ? $readiness->checkoutBlockers($selectedPaymentMethod)
                : [__('setup.readiness.payment_method.title')],
        ])->layout('layouts.store', ['title' => 'إتمام الطلب']);
    }
}

<?php

namespace App\Livewire\Storefront;

use App\Services\PhoneNormalizer;
use App\Services\StorefrontCart;
use App\Services\StorefrontOrderService;
use App\Services\StorefrontSettings;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Component;

class Checkout extends Component
{
    public string $name = '';

    public string $phone = '';

    public string $alternativePhone = '';

    public string $region = '';

    public string $city = '';

    public string $area = '';

    public string $address = '';

    public string $landmark = '';

    public string $notes = '';

    public string $paymentReference = '';

    public string $idempotencyKey = '';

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
    ): mixed {
        $validated = $this->validate([
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'phone' => ['required', 'string', 'max:40'],
            'alternativePhone' => ['nullable', 'string', 'max:40'],
            'region' => ['required', 'string', 'max:120'],
            'city' => ['required', 'string', 'max:120'],
            'area' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'min:8', 'max:500'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'paymentReference' => ['required', 'string', 'min:4', 'max:120'],
            'idempotencyKey' => ['required', 'uuid'],
        ]);

        if (! $phones->isValid($validated['phone'])) {
            $this->addError('phone', 'يرجى إدخال رقم هاتف صحيح مع رمز الدولة أو الرقم المحلي.');

            return null;
        }

        if ($validated['alternativePhone'] !== '' && ! $phones->isValid($validated['alternativePhone'])) {
            $this->addError('alternativePhone', 'رقم الهاتف البديل غير صحيح.');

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
                'alternative_phone' => $validated['alternativePhone'] ?: null,
                'region' => $validated['region'],
                'city' => $validated['city'],
                'area' => $validated['area'],
                'address' => $validated['address'],
                'landmark' => $validated['landmark'] ?: null,
                'notes' => $validated['notes'] ?: null,
                'payment_reference' => $validated['paymentReference'],
            ], $validated['idempotencyKey']);
        } catch (DomainException $exception) {
            $this->addError('checkout', $exception->getMessage());

            return null;
        }

        $cart->clear();
        $this->dispatch('cart-updated');

        return $this->redirectRoute('storefront.orders.success', ['token' => $order->tracking_token], navigate: true);
    }

    public function render(StorefrontCart $cart, StorefrontSettings $settings): View
    {
        return view('livewire.storefront.checkout', [
            'items' => $cart->items(),
            'totals' => $cart->totals(),
            'shamCashDestination' => $settings->get('storefront.sham_cash_destination'),
            'shamCashInstructions' => $settings->get('storefront.sham_cash_instructions'),
        ])->layout('layouts.store', ['title' => 'إتمام الطلب']);
    }
}

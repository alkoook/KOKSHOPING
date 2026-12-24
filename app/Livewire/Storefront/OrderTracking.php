<?php

namespace App\Livewire\Storefront;

use App\Models\Order;
use App\Services\PhoneNormalizer;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;

class OrderTracking extends Component
{
    public ?Order $order = null;

    public string $orderNumber = '';

    public string $phone = '';

    public bool $success = false;

    public function mount(?string $token = null): void
    {
        if ($token !== null) {
            $this->order = Order::query()->where('tracking_token', $token)->firstOrFail();
            $this->success = request()->routeIs('storefront.orders.success');
        }
    }

    public function track(PhoneNormalizer $phones): mixed
    {
        $validated = $this->validate([
            'orderNumber' => ['required', 'string', 'max:60'],
            'phone' => ['required', 'string', 'max:40'],
        ]);
        $rateLimitKey = 'storefront-tracking:'.request()->ip();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 12)) {
            $this->addError('tracking', 'محاولات كثيرة. يرجى الانتظار قبل إعادة المحاولة.');

            return null;
        }

        RateLimiter::hit($rateLimitKey, 60);
        $normalizedPhone = $phones->normalize($validated['phone']);
        $order = Order::query()
            ->where('order_number', $validated['orderNumber'])
            ->first();

        if ($order === null
            || ! $phones->isValid($validated['phone'])
            || $phones->normalize((string) $order->customer_phone) !== $normalizedPhone) {
            $this->addError('tracking', 'لم نعثر على طلب يطابق هذه البيانات.');

            return null;
        }

        return $this->redirectRoute('storefront.orders.track', ['token' => $order->tracking_token], navigate: true);
    }

    public function render(StorefrontSettings $settings): View
    {
        $this->order?->loadMissing(['items', 'paymentAttempts' => fn ($query) => $query->latest('id'), 'statusHistory']);

        return view('livewire.storefront.order-tracking', [
            'shamCashInstructions' => $settings->get('storefront.sham_cash_instructions'),
        ])->layout('layouts.store', [
            'title' => $this->order === null ? 'تتبع الطلب' : 'الطلب '.$this->order->order_number,
            'robots' => 'noindex,nofollow',
        ]);
    }
}

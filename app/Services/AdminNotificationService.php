<?php

namespace App\Services;

use App\Jobs\SendTelegramMessage;
use App\Models\AdminNotification;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminNotificationService
{
    public function __construct(private TelegramService $telegram, private OrderShippingManifestService $manifests) {}

    public function publish(string $eventKey, string $kind, string $title, string $message, ?string $routeName = null, ?int $routeId = null, ?string $telegramEvent = null, ?string $telegramMessage = null): void
    {
        try {
            $permission = match ($routeName) {
                'admin.orders.show' => 'orders.view',
                'admin.sales.show' => 'sales.view',
                'admin.purchases.show' => 'purchases.view',
                'admin.feedback.index' => 'feedback.manage',
                default => $kind === 'order' ? 'orders.view' : 'dashboard.view',
            };
            User::query()->where('is_active', true)->with('roles.permissions')->chunkById(100, function ($users) use ($eventKey, $kind, $title, $message, $routeName, $routeId, $permission): void {
                foreach ($users as $user) {
                    if (! $user->can($permission)) {
                        continue;
                    }
                    AdminNotification::query()->firstOrCreate(['user_id' => $user->id, 'event_key' => $eventKey], [
                        'kind' => $kind, 'title' => $title, 'message' => $message, 'route_name' => $routeName, 'route_id' => $routeId,
                    ]);
                }
            });

        } catch (Throwable $exception) {
            Log::warning('تعذر تجهيز إشعار إداري', ['event' => $eventKey, 'type' => $exception::class]);
        }

        try {
            if ($telegramEvent === null || ! $this->telegram->enabledFor($telegramEvent)) {
                return;
            }

            $telegramBody = $telegramMessage ?? $this->lifecycleTelegramMessage($title, $message, $routeName, $routeId);
            DB::afterCommit(function () use ($eventKey, $telegramBody): void {
                $queuedKey = 'telegram.queued:'.hash('sha256', $eventKey);
                try {
                    if (! Cache::add($queuedKey, true, now()->addDays(30))) {
                        return;
                    }

                    SendTelegramMessage::dispatch($eventKey, $telegramBody);
                } catch (Throwable $exception) {
                    try {
                        Cache::forget($queuedKey);
                    } catch (Throwable) {
                    }
                    Log::warning('تعذر جدولة إشعار Telegram', ['event' => $eventKey, 'type' => $exception::class]);
                }
            });
        } catch (Throwable $exception) {
            Log::warning('تعذر التحقق من إعدادات إشعار Telegram', ['event' => $eventKey, 'type' => $exception::class]);
        }
    }

    public function newOrder(Order $order): void
    {
        $order->loadMissing('items');
        $lines = $order->items->map(fn ($item): string => '• '.$this->telegramText($item->fulfillmentLabel())
            .' × '.$this->telegramAmount((string) $item->quantity)
            .' — '.$this->telegramAmount((string) $item->unit_price)
            .' × '.$this->telegramAmount((string) $item->quantity)
            .' = '.$this->telegramAmount((string) $item->line_total).' '.$order->currency)->implode("\n");
        $link = rtrim((string) config('app.url'), '/').route('admin.orders.show', $order, false);
        $delivery = collect([$order->shipping_method_name, $order->shipping_area, $order->shipping_address])
            ->filter()->map(fn ($value): string => $this->telegramText((string) $value))->implode(' · ');
        $details = [
            '✨ KOKILO | طلب جديد',
            '━━━━━━━━━━━━',
            '🧾 الطلب: '.$this->telegramText($order->order_number),
            'المصدر: '.$order->sourceLabel(),
            '🕒 الوقت: '.$order->created_at?->timezone(config('app.business_timezone'))->format('Y-m-d H:i'),
            '👤 العميل: '.$this->telegramText($order->customer_name),
            '📞 الهاتف: '.$this->telegramText($order->customer_phone),
            '━━━━━━━━━━━━',
            '🛍️ المنتجات:',
            $lines,
            '━━━━━━━━━━━━',
            'قيمة المنتجات: '.$this->telegramAmount((string) $order->subtotal).' '.$order->currency,
            'الخصم: '.$this->telegramAmount((string) $order->discount_total).' '.$order->currency,
            'الشحن: '.$this->telegramAmount((string) $order->shipping_total).' '.$order->currency,
            '💰 الإجمالي: '.$this->telegramAmount((string) $order->grand_total).' '.$order->currency,
            'التحصيل عند التسليم: '.$this->telegramAmount($this->manifests->amountToCollect($order)).' '.$order->currency,
            '🚚 التوصيل: '.($delivery !== '' ? $delivery : 'غير محدد'),
            '💳 الدفع: '.($order->payment_method?->label() ?? 'غير محدد').' · '.($order->payment_status?->label() ?? 'غير محدد'),
            '📦 حالة الطلب: '.($order->status?->label() ?? 'غير محدد'),
        ];
        if ($order->notes) {
            $details[] = '📝 ملاحظات العميل: '.$this->telegramText($order->notes);
        }
        $details[] = '🔐 الإدارة (تتطلب صلاحية): '.$link;
        $this->publish("order.created:{$order->id}", 'order', 'طلب جديد', "الطلب {$order->order_number} من {$order->customer_name}",
            'admin.orders.show', $order->id, 'new_orders', implode("\n", $details));
    }

    private function telegramText(?string $value): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $value)), 0, 180);
    }

    private function telegramAmount(string $value): string
    {
        if (trim($value) === '') {
            return '0';
        }

        if (! str_contains($value, '.')) {
            return $value;
        }

        return rtrim(rtrim($value, '0'), '.') ?: '0';
    }

    private function lifecycleTelegramMessage(string $title, string $message, ?string $routeName, ?int $routeId): string
    {
        $lines = ['✦ KOKILO | '.$this->telegramText($title), '━━━━━━━━━━━━', $this->telegramText($message)];
        if ($routeName && $routeId) {
            $lines[] = '🔐 عرض في الإدارة (يتطلب صلاحية): '.rtrim((string) config('app.url'), '/').route($routeName, $routeId, false);
        }

        return implode("\n", $lines);
    }
}

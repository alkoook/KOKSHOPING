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
    public function __construct(private TelegramService $telegram) {}

    public function publish(string $eventKey, string $kind, string $title, string $message, ?string $routeName = null, ?int $routeId = null, ?string $telegramEvent = null, ?string $telegramMessage = null): void
    {
        try {
            $permission = match ($routeName) {
                'admin.orders.show' => 'orders.view',
                'admin.sales.show' => 'sales.view',
                'admin.purchases.show' => 'purchases.view',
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

            if ($telegramEvent !== null && $this->telegram->enabledFor($telegramEvent)) {
                DB::afterCommit(function () use ($eventKey, $telegramMessage, $message): void {
                    $queuedKey = 'telegram.queued:'.hash('sha256', $eventKey);
                    try {
                        if (! Cache::add($queuedKey, true, now()->addDays(30))) {
                            return;
                        }

                        SendTelegramMessage::dispatch($eventKey, $telegramMessage ?? $message);
                    } catch (Throwable $exception) {
                        try {
                            Cache::forget($queuedKey);
                        } catch (Throwable) {
                        }
                        Log::warning('تعذر جدولة إشعار Telegram', ['event' => $eventKey, 'type' => $exception::class]);
                    }
                });
            }
        } catch (Throwable $exception) {
            Log::warning('تعذر تجهيز إشعار إداري', ['event' => $eventKey, 'type' => $exception::class]);
        }
    }

    public function newOrder(Order $order): void
    {
        $order->loadMissing('items');
        $lines = $order->items->map(fn ($item): string => "{$item->product_name} × {$item->quantity}")->implode("\n");
        $link = route('admin.orders.show', $order);
        $this->publish("order.created:{$order->id}", 'order', 'طلب جديد', "الطلب {$order->order_number} من {$order->customer_name}",
            'admin.orders.show', $order->id, 'new_orders',
            "طلب جديد: {$order->order_number}\nالعميل: {$order->customer_name}\nالهاتف: {$order->customer_phone}\n{$lines}\nالإجمالي: {$order->grand_total} {$order->currency}\nالدفع: ".($order->payment_method?->label() ?? 'غير محدد')."\nرابط الإدارة (يتطلب صلاحية): {$link}");
    }
}

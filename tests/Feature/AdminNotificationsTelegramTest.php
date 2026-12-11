<?php

use App\Jobs\SendTelegramMessage;
use App\Livewire\Admin\NotificationIndicators;
use App\Livewire\Admin\Settings\Telegram;
use App\Models\AdminNotification;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminNotificationService;
use App\Services\TelegramService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

test('new orders create one independent unread notification per authorized user', function () {
    $this->seed(RolePermissionSeeder::class);
    $sales = User::factory()->create();
    $sales->assignRole('Sales');
    $inventory = User::factory()->create();
    $inventory->assignRole('Inventory');
    $order = Order::factory()->create(['channel' => 'storefront']);

    app(AdminNotificationService::class)->newOrder($order);
    app(AdminNotificationService::class)->newOrder($order);

    expect(AdminNotification::query()->where('user_id', $sales->id)->where('kind', 'order')->count())->toBe(1)
        ->and(AdminNotification::query()->where('user_id', $inventory->id)->count())->toBe(0);

    $this->actingAs($sales);
    Livewire::test(NotificationIndicators::class)->assertSee('طلب جديد')->call('markAllRead', 'order');
    expect(AdminNotification::query()->where('user_id', $sales->id)->whereNull('read_at')->count())->toBe(0);
});

test('users cannot mark another users notifications or use the order indicator without permission', function () {
    $this->seed(RolePermissionSeeder::class);
    $sales = User::factory()->create();
    $sales->assignRole('Sales');
    $inventory = User::factory()->create();
    $inventory->assignRole('Inventory');
    $notification = AdminNotification::query()->create(['user_id' => $sales->id, 'event_key' => 'sample', 'kind' => 'order', 'title' => 'طلب', 'message' => 'طلب جديد']);

    $this->actingAs($inventory);
    Livewire::test(NotificationIndicators::class)->call('markAllRead', 'order')->assertForbidden();
    Livewire::test(NotificationIndicators::class)->call('markRead', $notification->id)->assertNotFound();
    expect($notification->fresh()->read_at)->toBeNull();
});

test('notification records roll back with a failed business transaction', function () {
    $this->seed(RolePermissionSeeder::class);
    $sales = User::factory()->create();
    $sales->assignRole('Sales');
    $order = Order::factory()->create();

    try {
        DB::transaction(function () use ($order): void {
            app(AdminNotificationService::class)->newOrder($order);
            throw new RuntimeException('فشل تجريبي');
        });
    } catch (RuntimeException) {
    }

    expect(AdminNotification::query()->where('user_id', $sales->id)->count())->toBe(0);
});

test('new order Telegram message is queued once after the order transaction commits', function () {
    Queue::fake();
    foreach (['telegram.enabled' => '1', 'telegram.event.new_orders' => '1'] as $key => $value) {
        Setting::query()->create(['key' => $key, 'value' => $value, 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
    }
    $order = Order::factory()->create(['channel' => 'storefront']);

    DB::transaction(function () use ($order): void {
        app(AdminNotificationService::class)->newOrder($order);
        app(AdminNotificationService::class)->newOrder($order);
        Queue::assertNothingPushed();
    });

    Queue::assertPushed(SendTelegramMessage::class, 1);
});

test('admin layout mounts the global toast host', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()->assertSee('admin-toast-stack')->assertSee('admin-indicators');
});

test('telegram secrets stay encrypted and failed sends do not change an order', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $this->actingAs($admin);
    Livewire::test(Telegram::class)->set('enabled', true)->set('botToken', '123456:'.str_repeat('a', 35))
        ->set('chatId', '-123456789')->set('events.new_orders', true)->call('save')->assertHasNoErrors();

    $secret = Setting::query()->where('key', 'telegram.bot_token')->firstOrFail();
    expect($secret->value)->not->toContain('123456:')
        ->and($secret->is_public)->toBeFalse()
        ->and(app(TelegramService::class)->enabledFor('new_orders'))->toBeTrue();

    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false], 502)]);
    $order = Order::factory()->create();
    Livewire::test(Telegram::class)->call('sendTest')->assertSee('فشل إرسال رسالة الاختبار');
    expect($order->fresh())->not->toBeNull();
});

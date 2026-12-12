<?php

use App\Jobs\SendTelegramMessage;
use App\Livewire\Admin\NotificationIndicators;
use App\Livewire\Admin\Settings\Telegram;
use App\Models\AdminNotification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdminNotificationService;
use App\Services\TelegramService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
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

test('new order Telegram message presents Arabic commercial details without excess decimal zeros', function () {
    Queue::fake();
    foreach (['telegram.enabled' => '1', 'telegram.event.new_orders' => '1'] as $key => $value) {
        Setting::query()->create(['key' => $key, 'value' => $value, 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
    }
    $order = Order::factory()->create([
        'customer_name' => 'أحمد سالم خليل', 'customer_phone' => '0933000000',
        'shipping_method_name' => 'توصيل محلي', 'shipping_area' => 'دمشق', 'shipping_address' => 'شارع النصر',
        'subtotal' => '45.0000', 'shipping_total' => '5.0000', 'grand_total' => '50.0000',
        'notes' => 'الاتصال قبل الوصول',
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id, 'product_variant_id' => ProductVariant::factory()->create()->id,
        'product_name' => 'منتج تجريبي', 'sku' => 'TEST-1', 'quantity' => '2.0000',
        'unit_price' => '22.5000', 'line_total' => '45.0000',
    ]);

    app(AdminNotificationService::class)->newOrder($order);

    Queue::assertPushed(SendTelegramMessage::class, fn (SendTelegramMessage $job): bool => str_contains($job->message, '✨ KOKILO | طلب جديد')
        && str_contains($job->message, 'منتج تجريبي × 2 — 22.5 × 2 = 45 USD')
        && str_contains($job->message, 'الإجمالي: 50 USD')
        && str_contains($job->message, 'الاتصال قبل الوصول')
        && str_contains($job->message, rtrim((string) config('app.url'), '/')));
});

test('lifecycle Telegram messages carry branding and an authorized administration link', function () {
    Queue::fake();
    foreach (['telegram.enabled' => '1', 'telegram.event.order_status' => '1'] as $key => $value) {
        Setting::query()->create(['key' => $key, 'value' => $value, 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
    }
    $order = Order::factory()->create();

    app(AdminNotificationService::class)->publish('order.status:'.$order->id, 'general', 'تحديث حالة طلب',
        'تم تسليم الطلب '.$order->order_number, 'admin.orders.show', $order->id, 'order_status');

    Queue::assertPushed(SendTelegramMessage::class, fn (SendTelegramMessage $job): bool => str_contains($job->message, '✦ KOKILO | تحديث حالة طلب')
        && str_contains($job->message, $order->order_number)
        && str_contains($job->message, rtrim((string) config('app.url'), '/').route('admin.orders.show', $order, false)));
});

test('Telegram dispatch remains independent when an admin notification cannot be stored', function () {
    $this->seed(RolePermissionSeeder::class);
    $sales = User::factory()->create();
    $sales->assignRole('Sales');
    $order = Order::factory()->create(['channel' => 'storefront']);
    foreach (['telegram.enabled' => '1', 'telegram.event.new_orders' => '1'] as $key => $value) {
        Setting::query()->create(['key' => $key, 'value' => $value, 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
    }
    AdminNotification::creating(fn () => throw new RuntimeException('simulated notification storage failure'));
    Queue::fake([SendTelegramMessage::class]);

    app(AdminNotificationService::class)->newOrder($order);

    Queue::assertPushed(SendTelegramMessage::class, 1);
    expect($order->fresh())->not->toBeNull();
});

test('a permanently failed Telegram job can be queued again after settings are repaired', function () {
    $job = new SendTelegramMessage('order.created:42', 'طلب تجريبي');
    $key = 'telegram.queued:'.hash('sha256', $job->eventKey);
    Cache::put($key, true, now()->addDays(30));

    $job->failed(new RuntimeException('delivery failed'));

    expect(Cache::has($key))->toBeFalse();
});

test('Telegram connection check verifies the configured chat as well as the bot', function () {
    Setting::query()->create(['key' => 'telegram.bot_token', 'value' => Crypt::encryptString('123456:'.str_repeat('a', 35)), 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
    Setting::query()->create(['key' => 'telegram.chat_id', 'value' => '-123456789', 'type' => 'string', 'group' => 'telegram', 'is_public' => false]);
    Http::preventStrayRequests();
    Http::fake([
        'api.telegram.org/*/getMe' => Http::response(['ok' => true]),
        'api.telegram.org/*/getChat' => Http::response(['ok' => false], 400),
    ]);

    expect(app(TelegramService::class)->checkConnection())->toBeFalse();
    Http::assertSentCount(2);
});

test('Telegram settings identify an inactive queue worker without exposing credentials', function () {
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    config()->set('queue.default', 'database');
    Cache::forget('background:worker:last_seen');

    $this->actingAs($admin);
    Livewire::test(Telegram::class)->assertSee('عامل الإشعارات الخلفية غير نشط');
    Cache::put('background:worker:last_seen', now()->toIso8601String(), now()->addMinutes(10));
    Livewire::test(Telegram::class)->assertSee('عامل الإشعارات الخلفية نشط');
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

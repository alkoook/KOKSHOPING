<?php

use App\Enums\OrderStatus;
use App\Livewire\Admin\Orders\Show;
use App\Models\AuditLog;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderDiscountAdjustmentService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

function adjustableOrder(): Order
{
    $order = Order::factory()->create([
        'status' => OrderStatus::Pending, 'subtotal' => '200.0000', 'discount_total' => '20.0000',
        'shipping_total' => '10.0000', 'grand_total' => '190.0000',
    ]);
    $order->items()->create([
        'product_name' => 'منتج أول', 'quantity' => '1.0000', 'unit_price' => '100.0000',
        'original_unit_price' => '100.0000', 'effective_unit_price' => '80.0000',
        'automatic_discount_total' => '20.0000', 'discount_total' => '20.0000', 'line_total' => '80.0000',
    ]);
    $order->items()->create([
        'product_name' => 'منتج ثانٍ', 'quantity' => '1.0000', 'unit_price' => '100.0000',
        'original_unit_price' => '100.0000', 'effective_unit_price' => '100.0000',
        'automatic_discount_total' => '0.0000', 'discount_total' => '0.0000', 'line_total' => '100.0000',
    ]);

    return $order;
}

test('authorized adjustment preserves automatic discounts and reconciles exact totals without financial entries', function () {
    $order = adjustableOrder();
    $user = User::factory()->create();
    foreach (['orders.update', 'sales.create'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $user->givePermissionTo($permission);
    }
    $key = (string) Str::uuid();

    $changed = app(OrderDiscountAdjustmentService::class)->adjust($order, $user, 'fixed', '30', 'خصم اتفاق موثق', $key);
    expect($changed->discount_total)->toBe('50.0000')
        ->and($changed->grand_total)->toBe('160.0000')
        ->and($changed->items->reduce(fn (string $sum, $item): string => bcadd($sum, $item->line_total, 4), '0.0000'))->toBe('150.0000')
        ->and($changed->items->reduce(fn (string $sum, $item): string => bcadd($sum, $item->manual_discount_total, 4), '0.0000'))->toBe('30.0000')
        ->and($changed->items->first()->automatic_discount_total)->toBe('20.0000')
        ->and(AuditLog::query()->where('event', 'order.discount_adjusted')->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe(0);

    app(OrderDiscountAdjustmentService::class)->adjust($order, $user, 'fixed', '30', 'خصم اتفاق موثق', $key);
    expect(AuditLog::query()->where('event', 'order.discount_adjusted')->count())->toBe(1)
        ->and($order->fresh()->grand_total)->toBe('160.0000');
});

test('discount adjustment rejects unauthorized actors and delivered orders', function () {
    $order = adjustableOrder();
    $user = User::factory()->create();
    expect(fn () => app(OrderDiscountAdjustmentService::class)->adjust($order, $user, 'fixed', '10', 'سبب موثق واضح', (string) Str::uuid()))
        ->toThrow(HttpException::class);

    foreach (['orders.update', 'sales.create'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $user->givePermissionTo($permission);
    }
    $order->update(['status' => OrderStatus::Delivered]);
    expect(fn () => app(OrderDiscountAdjustmentService::class)->adjust($order, $user, 'fixed', '10', 'سبب موثق واضح', (string) Str::uuid()))
        ->toThrow(DomainException::class);
    expect($order->fresh()->grand_total)->toBe('190.0000');
});

test('discount adjustment blocks inconsistent historical totals without altering the order', function () {
    $order = adjustableOrder();
    $user = User::factory()->create();
    foreach (['orders.update', 'sales.create'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $user->givePermissionTo($permission);
    }
    $order->items()->first()->update(['line_total' => '70.0000']);

    expect(fn () => app(OrderDiscountAdjustmentService::class)->adjust($order, $user, 'fixed', '10', 'سبب موثق واضح', (string) Str::uuid()))
        ->toThrow(DomainException::class, 'إجماليات الطلب التاريخية غير متطابقة');
    expect($order->fresh()->grand_total)->toBe('190.0000')
        ->and(AuditLog::query()->where('event', 'order.discount_adjusted')->count())->toBe(0);
});

test('order detail exposes authorized discount adjustment action', function () {
    $order = adjustableOrder();
    $user = User::factory()->create();
    foreach (['orders.update', 'sales.create'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $user->givePermissionTo($permission);
    }

    Livewire::actingAs($user)->test(Show::class, ['order' => $order])
        ->assertSee('تعديل خصم الطلب')->set('discountType', 'final_total')
        ->set('discountValue', '140')->set('discountReason', 'اتفاق مع العميل')
        ->call('adjustDiscount')->assertHasNoErrors();

    expect($order->fresh()->grand_total)->toBe('150.0000');
});

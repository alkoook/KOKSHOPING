<?php

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;

test('valid order transitions are persisted with history', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user, 'creator')->create();

    $transitioned = app(OrderService::class)->transition(
        $order,
        OrderStatus::Confirmed,
        $user,
        'Inventory confirmed',
    );

    expect($transitioned->status)->toBe(OrderStatus::Confirmed)
        ->and($transitioned->confirmed_at)->not->toBeNull()
        ->and($transitioned->statusHistory()->count())->toBe(1);

    $this->assertDatabaseHas('order_status_histories', [
        'order_id' => $order->id,
        'from_status' => OrderStatus::Pending->value,
        'to_status' => OrderStatus::Confirmed->value,
        'changed_by' => $user->id,
    ]);
});

test('invalid order transitions are rejected without changing state', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user, 'creator')->create([
        'status' => OrderStatus::Confirmed,
    ]);

    expect(fn () => app(OrderService::class)->transition($order, OrderStatus::Delivered, $user))
        ->toThrow(DomainException::class);

    expect($order->fresh()->status)->toBe(OrderStatus::Confirmed)
        ->and($order->statusHistory()->count())->toBe(0);
});

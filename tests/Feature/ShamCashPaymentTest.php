<?php

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Admin\Orders\Show;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentAttempt;
use App\Models\User;
use App\Services\StorefrontPaymentService;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

test('Sham Cash verification creates one native payment and remains idempotent', function () {
    $order = Order::factory()->create([
        'payment_method' => PaymentMethod::ShamCash,
        'payment_status' => PaymentStatus::PendingVerification,
        'grand_total' => '45.5000',
    ]);
    $attempt = PaymentAttempt::factory()->for($order)->create(['amount' => '45.5000']);
    $actor = User::factory()->create();
    $service = app(StorefrontPaymentService::class);

    $first = $service->verify($attempt, $actor);
    $second = $service->verify($attempt, $actor);

    expect($second->is($first))->toBeTrue()
        ->and(Payment::query()->count())->toBe(1)
        ->and($first->payable->is($order))->toBeTrue()
        ->and($first->method)->toBe(PaymentMethod::ShamCash)
        ->and($attempt->refresh()->status)->toBe(PaymentAttemptStatus::Verified)
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::Paid);
});

test('an authorized admin can verify a storefront payment from order details', function () {
    Permission::findOrCreate('orders.view');
    Permission::findOrCreate('orders.update');
    $actor = User::factory()->create();
    $actor->givePermissionTo(['orders.view', 'orders.update']);
    $order = Order::factory()->create([
        'payment_method' => PaymentMethod::ShamCash,
        'payment_status' => PaymentStatus::PendingVerification,
        'grand_total' => '20.0000',
    ]);
    $attempt = PaymentAttempt::factory()->for($order)->create();

    $this->actingAs($actor);
    Livewire::test(Show::class, ['order' => $order])
        ->call('verifyPayment', $attempt->id)
        ->assertHasNoErrors();

    expect($order->refresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(Payment::query()->count())->toBe(1);
});

test('rejecting a pending reference is idempotent and does not create a payment', function () {
    $order = Order::factory()->create(['payment_status' => PaymentStatus::PendingVerification]);
    $attempt = PaymentAttempt::factory()->for($order)->create();
    $actor = User::factory()->create();
    $service = app(StorefrontPaymentService::class);

    $service->reject($attempt, $actor, 'Reference not found');
    $service->reject($attempt, $actor, 'Reference not found');

    expect($attempt->refresh()->status)->toBe(PaymentAttemptStatus::Rejected)
        ->and($attempt->rejection_reason)->toBe('Reference not found')
        ->and($order->refresh()->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and(Payment::query()->count())->toBe(0);
});

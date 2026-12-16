<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Livewire\Admin\Orders\Show;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use App\Services\UserFacingMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

test('English business exceptions become actionable Arabic and technical failures remain hidden', function () {
    expect(UserFacingMessage::fromException(new DomainException('Posting to a closed financial period is prohibited.')))
        ->toBe('الفترة المالية مغلقة. لا يمكن ترحيل العملية حتى تُراجع صلاحية إعادة فتحها.')
        ->and(UserFacingMessage::fromException(new DomainException('SQLSTATE[23000] insert into secret_table failed')))
        ->toBe(trans('interface.errors.operation_failed', [], 'ar'))
        ->and(UserFacingMessage::fromException(new DomainException('المبلغ غير صالح.')))
        ->toBe('المبلغ غير صالح.');
});

test('unexpected Arabic technical exceptions are hidden rather than shown as business errors', function () {
    expect(UserFacingMessage::fromException(new RuntimeException('تعذر فتح ملف داخلي في /private/secret')))
        ->toBe(trans('interface.errors.operation_failed', [], 'ar'));
});

test('enum labels use the Arabic catalogue even when the request locale is English', function () {
    app()->setLocale('en');

    expect(OrderStatus::FailedDelivery->label())->toContain('فشل التسليم')
        ->and(PaymentMethod::ShamCash->label())->toBe('شام كاش');
});

test('order action does not leak an English transition exception to the administrator', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('orders.view', 'web');
    Permission::findOrCreate('orders.update', 'web');
    $user->givePermissionTo(['orders.view', 'orders.update']);
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    Livewire::actingAs($user)->test(Show::class, ['order' => $order])
        ->call('changeStatus', OrderStatus::Shipped->value)
        ->assertHasErrors('orderStatus')->assertDontSee('Order cannot transition');
    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

test('the default audit interface hides raw event codes identifiers and JSON details', function () {
    $user = User::factory()->create(['is_active' => true]);
    Permission::findOrCreate('audit.view', 'web');
    $user->givePermissionTo('audit.view');
    AuditLog::query()->create([
        'actor_id' => $user->id,
        'event' => 'order.shipping_company_assigned',
        'old_values' => ['secret_key' => 'secret-value'],
    ]);

    $this->actingAs($user)->get(route('admin.audit.index'))
        ->assertOk()->assertSee('إسناد شركة توصيل للطلب')
        ->assertDontSeeText('order.shipping_company_assigned')->assertDontSee('secret-value');
});

test('HTTP business and database failures never expose raw technical details', function () {
    Route::get('/localization-business-error', fn () => throw new DomainException('Posting to a closed financial period is prohibited.'));
    Route::get('/localization-database-error', fn () => DB::table('nonexistent_localization_table')->first());

    $this->get('/localization-business-error')->assertStatus(422)->assertSee('الفترة المالية مغلقة')->assertDontSee('Posting to a closed');
    $this->getJson('/localization-database-error')->assertStatus(500)
        ->assertJsonPath('message', trans('interface.errors.operation_failed', [], 'ar'))
        ->assertDontSee('SQLSTATE');
});

<?php

use App\Enums\MerchantSubscriptionStatus;
use App\Models\Merchant;
use App\Models\MerchantPlan;
use App\Models\MerchantSubscription;
use App\Models\User;
use App\Services\MerchantSubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

function merchantSubscriptionActor(): User
{
    $actor = User::factory()->create();
    Gate::define('merchant_subscriptions.manage', fn (User $user): bool => $user->is($actor));

    return $actor;
}

test('assignment preserves an immutable plan snapshot and records no payment', function () {
    $actor = merchantSubscriptionActor();
    $merchant = Merchant::factory()->create();
    $plan = MerchantPlan::factory()->create(['name' => 'احترافية', 'price' => '90.0000', 'duration_days' => 30, 'max_published_listings' => 25]);

    $subscription = app(MerchantSubscriptionService::class)->assign($merchant, $plan, '2026-11-01', null, $actor, activateAdministratively: true, activationNote: 'اعتماد إداري');
    $plan->update(['name' => 'اسم جديد', 'price' => '120.0000', 'max_published_listings' => 40]);

    expect($subscription->fresh()->plan_name_snapshot)->toBe('احترافية')
        ->and($subscription->fresh()->price_snapshot)->toBe('90.0000')
        ->and($subscription->fresh()->listing_capacity_snapshot)->toBe(25)
        ->and($subscription->fresh()->activation_basis)->toBe('administrative');
    $this->assertDatabaseHas('audit_logs', ['event' => 'merchant_subscription.assigned', 'subject_id' => $subscription->id]);
    expect(DB::table('settlement_payments')->count())->toBe(0)->and(DB::table('journal_entries')->count())->toBe(0);
});

test('overlapping subscriptions are rejected without partial records', function () {
    $actor = merchantSubscriptionActor();
    $merchant = Merchant::factory()->create();
    $plan = MerchantPlan::factory()->create(['duration_days' => 30]);
    $service = app(MerchantSubscriptionService::class);
    $service->assign($merchant, $plan, '2026-11-01', null, $actor);

    expect(fn () => $service->assign($merchant, $plan, '2026-11-15', null, $actor))->toThrow(DomainException::class, 'cannot overlap');

    expect(MerchantSubscription::query()->count())->toBe(1);
});

test('renewal starts after the prior term and links both history records', function () {
    $actor = merchantSubscriptionActor();
    $merchant = Merchant::factory()->create();
    $plan = MerchantPlan::factory()->create(['duration_days' => 30]);
    $service = app(MerchantSubscriptionService::class);
    $original = $service->assign($merchant, $plan, '2026-11-01', null, $actor);

    $renewal = $service->renew($original, $plan, $actor);

    expect($renewal->starts_on->toDateString())->toBe('2026-12-01')
        ->and($renewal->previous_subscription_id)->toBe($original->id)
        ->and(MerchantSubscription::query()->count())->toBe(2);
});

test('administrative activation is explicit and cannot imply payment', function () {
    $actor = merchantSubscriptionActor();
    $subscription = MerchantSubscription::factory()->create(['status' => MerchantSubscriptionStatus::Scheduled]);

    expect(fn () => app(MerchantSubscriptionService::class)->activate($subscription, $actor, ''))->toThrow(DomainException::class);
    $activated = app(MerchantSubscriptionService::class)->activate($subscription, $actor, 'منحة إدارية موثقة');

    expect($activated->status)->toBe(MerchantSubscriptionStatus::Active)
        ->and($activated->activation_basis)->toBe('administrative')
        ->and($activated->activation_note)->toBe('منحة إدارية موثقة');
    expect(DB::table('settlement_payments')->count())->toBe(0);
});

test('an unauthorized actor cannot assign subscriptions', function () {
    $actor = User::factory()->create();
    $merchant = Merchant::factory()->create();
    $plan = MerchantPlan::factory()->create();

    expect(fn () => app(MerchantSubscriptionService::class)->assign($merchant, $plan, '2026-11-01', null, $actor))->toThrow(DomainException::class, 'not authorized');

    expect(MerchantSubscription::query()->count())->toBe(0);
});

test('a plan change is atomic and preserves the prior snapshot', function () {
    $actor = merchantSubscriptionActor();
    $merchant = Merchant::factory()->create();
    $oldPlan = MerchantPlan::factory()->create(['name' => 'أساسية']);
    $newPlan = MerchantPlan::factory()->create(['name' => 'متقدمة', 'max_published_listings' => 50]);
    $service = app(MerchantSubscriptionService::class);
    $original = $service->assign($merchant, $oldPlan, '2026-11-01', null, $actor);

    $changed = $service->changePlan($original, $newPlan, '2026-11-15', $actor, 'ترقية بطلب الإدارة');

    expect($original->fresh()->status)->toBe(MerchantSubscriptionStatus::Cancelled)
        ->and($original->fresh()->plan_name_snapshot)->toBe('أساسية')
        ->and($changed->plan_name_snapshot)->toBe('متقدمة')
        ->and($changed->previous_subscription_id)->toBe($original->id);
});

test('expiry respects grace dates in the application timezone', function () {
    $actor = merchantSubscriptionActor();
    MerchantSubscription::factory()->create([
        'status' => MerchantSubscriptionStatus::Active,
        'starts_on' => '2026-10-01',
        'ends_on' => '2026-10-30',
        'grace_ends_on' => '2026-11-05',
    ]);

    $beforeGrace = app(MerchantSubscriptionService::class)->expireDue(CarbonImmutable::parse('2026-11-05', config('app.timezone')), $actor);
    $afterGrace = app(MerchantSubscriptionService::class)->expireDue(CarbonImmutable::parse('2026-11-06', config('app.timezone')), $actor);

    expect($beforeGrace)->toBe(0)->and($afterGrace)->toBe(1)
        ->and(MerchantSubscription::query()->sole()->status)->toBe(MerchantSubscriptionStatus::Expired);
});

test('subscription snapshots and history cannot be rewritten or deleted', function () {
    $subscription = MerchantSubscription::factory()->create();

    expect(fn () => $subscription->update(['price_snapshot' => '1.0000']))->toThrow(DomainException::class, 'immutable');
    expect(fn () => $subscription->delete())->toThrow(DomainException::class, 'cannot be deleted');
    expect($subscription->fresh()->price_snapshot)->toBe('25.0000');
});

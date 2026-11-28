<?php

namespace App\Services;

use App\Enums\MerchantPlanStatus;
use App\Enums\MerchantSubscriptionStatus;
use App\Models\Merchant;
use App\Models\MerchantPlan;
use App\Models\MerchantSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class MerchantSubscriptionService
{
    public function __construct(private AuditService $audit) {}

    public function assign(
        Merchant $merchant,
        MerchantPlan $plan,
        string $startsOn,
        ?string $graceEndsOn,
        User $actor,
        ?MerchantSubscription $previousSubscription = null,
        bool $activateAdministratively = false,
        ?string $activationNote = null,
    ): MerchantSubscription {
        $this->authorize($actor);

        return DB::transaction(function () use ($merchant, $plan, $startsOn, $graceEndsOn, $actor, $previousSubscription, $activateAdministratively, $activationNote): MerchantSubscription {
            Merchant::query()->lockForUpdate()->findOrFail($merchant->id);
            $lockedPlan = MerchantPlan::query()->findOrFail($plan->id);

            throw_unless($lockedPlan->status === MerchantPlanStatus::Active, \DomainException::class, 'Only active merchant plans may be assigned.');

            $start = CarbonImmutable::parse($startsOn, config('app.timezone'))->startOfDay();
            $end = $start->addDays($lockedPlan->duration_days - 1);
            $graceEnd = $graceEndsOn ? CarbonImmutable::parse($graceEndsOn, config('app.timezone'))->startOfDay() : null;
            throw_if($graceEnd?->lessThan($end), \DomainException::class, 'The grace period cannot end before the subscription.');

            $overlapExists = MerchantSubscription::query()
                ->whereBelongsTo($merchant)
                ->whereIn('status', [MerchantSubscriptionStatus::Scheduled, MerchantSubscriptionStatus::Active, MerchantSubscriptionStatus::Suspended])
                ->whereDate('starts_on', '<=', $end->toDateString())
                ->whereDate('ends_on', '>=', $start->toDateString())
                ->exists();
            throw_if($overlapExists, \DomainException::class, 'Merchant subscriptions cannot overlap.');

            $status = $activateAdministratively && $start->lessThanOrEqualTo(now(config('app.timezone'))->startOfDay())
                ? MerchantSubscriptionStatus::Active
                : MerchantSubscriptionStatus::Scheduled;

            $subscription = MerchantSubscription::query()->create([
                'merchant_id' => $merchant->id,
                'merchant_plan_id' => $lockedPlan->id,
                'previous_subscription_id' => $previousSubscription?->id,
                'starts_on' => $start->toDateString(),
                'ends_on' => $end->toDateString(),
                'grace_ends_on' => $graceEnd?->toDateString(),
                'status' => $status,
                'plan_name_snapshot' => $lockedPlan->name,
                'price_snapshot' => $lockedPlan->price,
                'currency_code_snapshot' => $lockedPlan->currency_code,
                'syp_denomination_snapshot' => $lockedPlan->syp_denomination?->value,
                'duration_days_snapshot' => $lockedPlan->duration_days,
                'listing_capacity_snapshot' => $lockedPlan->max_published_listings,
                'promotional_visibility_snapshot' => $lockedPlan->has_promotional_visibility,
                'promotional_entitlements_snapshot' => $lockedPlan->promotional_entitlements,
                'activation_basis' => $activateAdministratively ? 'administrative' : null,
                'activation_note' => $activateAdministratively ? $activationNote : null,
                'activated_at' => $activateAdministratively ? now() : null,
                'activated_by' => $activateAdministratively ? $actor->id : null,
                'created_by' => $actor->id,
            ]);
            $this->audit->record('merchant_subscription.assigned', $subscription, $actor, null, $subscription->getAttributes(), ['payment_recorded' => false], request());

            return $subscription;
        }, attempts: 3);
    }

    public function renew(MerchantSubscription $subscription, MerchantPlan $plan, User $actor, ?string $graceEndsOn = null): MerchantSubscription
    {
        $start = $subscription->ends_on->addDay()->toDateString();

        return $this->assign($subscription->merchant, $plan, $start, $graceEndsOn, $actor, $subscription);
    }

    public function changePlan(MerchantSubscription $subscription, MerchantPlan $newPlan, string $startsOn, User $actor, string $reason): MerchantSubscription
    {
        throw_if(trim($reason) === '', \DomainException::class, 'A plan change reason is required.');

        return DB::transaction(function () use ($subscription, $newPlan, $startsOn, $actor, $reason): MerchantSubscription {
            $locked = MerchantSubscription::query()->with('merchant')->lockForUpdate()->findOrFail($subscription->id);
            $this->cancel($locked, $actor, $reason);

            return $this->assign($locked->merchant, $newPlan, $startsOn, null, $actor, $locked);
        }, attempts: 3);
    }

    public function activate(MerchantSubscription $subscription, User $actor, string $note): MerchantSubscription
    {
        $this->authorize($actor);
        throw_if(trim($note) === '', \DomainException::class, 'An administrative activation note is required.');

        return $this->transition($subscription, MerchantSubscriptionStatus::Active, $actor, [
            'activation_basis' => 'administrative', 'activation_note' => $note, 'activated_at' => now(), 'activated_by' => $actor->id,
        ]);
    }

    public function suspend(MerchantSubscription $subscription, User $actor, string $reason): MerchantSubscription
    {
        throw_if(trim($reason) === '', \DomainException::class, 'A suspension reason is required.');

        return $this->transition($subscription, MerchantSubscriptionStatus::Suspended, $actor, [
            'suspended_at' => now(), 'suspended_by' => $actor->id, 'suspension_reason' => $reason,
        ]);
    }

    public function cancel(MerchantSubscription $subscription, User $actor, string $reason): MerchantSubscription
    {
        throw_if(trim($reason) === '', \DomainException::class, 'A cancellation reason is required.');

        return $this->transition($subscription, MerchantSubscriptionStatus::Cancelled, $actor, [
            'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancellation_reason' => $reason,
        ]);
    }

    public function expireDue(CarbonImmutable $asOf, User $actor): int
    {
        $this->authorize($actor);
        $count = 0;
        MerchantSubscription::query()
            ->whereIn('status', [MerchantSubscriptionStatus::Active, MerchantSubscriptionStatus::Suspended])
            ->whereDate(DB::raw('COALESCE(grace_ends_on, ends_on)'), '<', $asOf->toDateString())
            ->orderBy('id')
            ->eachById(function (MerchantSubscription $subscription) use ($actor, &$count): void {
                $this->transition($subscription, MerchantSubscriptionStatus::Expired, $actor);
                $count++;
            });

        return $count;
    }

    /** @param array<string, mixed> $attributes */
    private function transition(MerchantSubscription $subscription, MerchantSubscriptionStatus $status, User $actor, array $attributes = []): MerchantSubscription
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($subscription, $status, $actor, $attributes): MerchantSubscription {
            $locked = MerchantSubscription::query()->lockForUpdate()->findOrFail($subscription->id);
            throw_if(in_array($locked->status, [MerchantSubscriptionStatus::Cancelled, MerchantSubscriptionStatus::Expired], true), \DomainException::class, 'A terminal subscription cannot be changed.');
            $oldValues = $locked->getAttributes();
            $locked->fill(['status' => $status, ...$attributes])->save();
            $this->audit->record('merchant_subscription.status_changed', $locked, $actor, $oldValues, $locked->getAttributes(), request: request());

            return $locked;
        }, attempts: 3);
    }

    private function authorize(User $actor): void
    {
        throw_unless($actor->can('merchant_subscriptions.manage'), \DomainException::class, 'The actor is not authorized to manage merchant subscriptions.');
    }
}

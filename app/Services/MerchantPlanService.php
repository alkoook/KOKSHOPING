<?php

namespace App\Services;

use App\Enums\MerchantPlanStatus;
use App\Models\MerchantPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MerchantPlanService
{
    public function __construct(private AuditService $audit) {}

    /** @param array<string, mixed> $attributes */
    public function save(array $attributes, User $actor, ?MerchantPlan $plan = null): MerchantPlan
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($attributes, $actor, $plan): MerchantPlan {
            $oldValues = $plan?->getAttributes();
            $plan ??= new MerchantPlan;
            $plan->fill($attributes);
            $plan->created_by ??= $actor->id;
            $plan->updated_by = $actor->id;
            $plan->save();
            $this->audit->record($oldValues ? 'merchant_plan.updated' : 'merchant_plan.created', $plan, $actor, $oldValues, $plan->getAttributes(), request: request());

            return $plan;
        }, attempts: 3);
    }

    public function changeStatus(MerchantPlan $plan, MerchantPlanStatus $status, User $actor): MerchantPlan
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($plan, $status, $actor): MerchantPlan {
            $locked = MerchantPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $oldValues = $locked->getAttributes();
            $locked->status = $status;
            $locked->updated_by = $actor->id;
            $locked->archived_at = $status === MerchantPlanStatus::Archived ? now() : null;
            $locked->archived_by = $status === MerchantPlanStatus::Archived ? $actor->id : null;
            $locked->save();
            $this->audit->record('merchant_plan.status_changed', $locked, $actor, $oldValues, $locked->getAttributes(), request: request());

            return $locked;
        }, attempts: 3);
    }

    private function authorize(User $actor): void
    {
        throw_unless($actor->can('merchant_plans.manage'), \DomainException::class, 'The actor is not authorized to manage merchant plans.');
    }
}

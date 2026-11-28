<?php

namespace App\Services;

use App\Enums\MerchantStatus;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class MerchantService
{
    public function __construct(private AuditService $audit) {}

    /** @param array<string, mixed> $attributes */
    public function save(array $attributes, User $actor, ?Merchant $merchant = null): Merchant
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($attributes, $actor, $merchant): Merchant {
            $oldValues = $merchant?->getAttributes();
            $merchant ??= new Merchant;
            $merchant->fill($attributes);
            $merchant->created_by ??= $actor->id;
            $merchant->updated_by = $actor->id;
            $merchant->save();
            $this->audit->record($oldValues ? 'merchant.updated' : 'merchant.created', $merchant, $actor, $oldValues, $merchant->getAttributes(), request: request());

            return $merchant;
        }, attempts: 3);
    }

    public function changeStatus(Merchant $merchant, MerchantStatus $status, User $actor, ?string $reason = null): Merchant
    {
        $this->authorize($actor);

        return DB::transaction(function () use ($merchant, $status, $actor, $reason): Merchant {
            $locked = Merchant::query()->lockForUpdate()->findOrFail($merchant->id);
            $oldValues = $locked->getAttributes();
            $locked->status = $status;
            $locked->updated_by = $actor->id;

            if ($status === MerchantStatus::Suspended) {
                $locked->suspended_at = now();
                $locked->suspended_by = $actor->id;
                $locked->suspension_reason = $reason;
            } elseif ($status === MerchantStatus::Archived) {
                $locked->archived_at = now();
                $locked->archived_by = $actor->id;
            } else {
                $locked->suspended_at = null;
                $locked->suspended_by = null;
                $locked->suspension_reason = null;
            }

            $locked->save();
            $this->audit->record('merchant.status_changed', $locked, $actor, $oldValues, $locked->getAttributes(), ['reason' => $reason], request());

            return $locked;
        }, attempts: 3);
    }

    private function authorize(User $actor): void
    {
        throw_unless($actor->can('merchants.manage'), \DomainException::class, 'The actor is not authorized to manage merchants.');
    }
}

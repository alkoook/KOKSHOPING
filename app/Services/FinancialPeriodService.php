<?php

namespace App\Services;

use App\Enums\FinancialPeriodStatus;
use App\Models\FinancialPeriod;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

class FinancialPeriodService
{
    public function __construct(private AuditService $audit) {}

    public function create(string $name, string $startsOn, string $endsOn, User $actor): FinancialPeriod
    {
        $this->authorize($actor);
        $normalizedName = trim($name);
        $start = $this->parseDate($startsOn);
        $end = $this->parseDate($endsOn);

        if ($normalizedName === '' || mb_strlen($normalizedName) > 255) {
            throw new DomainException('A financial period name is required.');
        }

        if ($start->greaterThan($end)) {
            throw new DomainException('A financial period cannot end before it starts.');
        }

        return DB::transaction(function () use ($normalizedName, $start, $end, $actor): FinancialPeriod {
            $overlaps = FinancialPeriod::query()
                ->whereDate('starts_on', '<=', $end->toDateString())
                ->whereDate('ends_on', '>=', $start->toDateString())
                ->lockForUpdate()
                ->exists();

            if ($overlaps) {
                throw new DomainException('Financial periods cannot overlap.');
            }

            $period = FinancialPeriod::query()->create([
                'name' => $normalizedName,
                'starts_on' => $start->toDateString(),
                'ends_on' => $end->toDateString(),
                'status' => FinancialPeriodStatus::Open,
            ]);
            $this->audit->record('financial_period.created', $period, $actor, newValues: [
                'name' => $period->name,
                'starts_on' => $period->starts_on->toDateString(),
                'ends_on' => $period->ends_on->toDateString(),
                'status' => $period->status->value,
            ], request: request());

            return $period;
        }, attempts: 3);
    }

    public function changeStatus(FinancialPeriod $period, FinancialPeriodStatus $status, User $actor, ?string $reason = null): FinancialPeriod
    {
        if (! $actor->can('accounting.periods.manage')) {
            DB::transaction(fn () => $this->audit->record('financial_period.status_change_rejected', $period, $actor, newValues: [
                'requested_status' => $status->value,
                'reason' => $reason,
                'authorization' => 'denied: accounting.periods.manage',
            ], request: request()));

            throw new DomainException('The user is not authorized to manage financial periods.');
        }

        [$result, $error] = DB::transaction(function () use ($period, $status, $actor, $reason): array {
            $lockedPeriod = FinancialPeriod::query()->lockForUpdate()->findOrFail($period->id);

            if ($lockedPeriod->status === $status) {
                return [$lockedPeriod, null];
            }

            $allowed = match ($lockedPeriod->status) {
                FinancialPeriodStatus::Open => [FinancialPeriodStatus::SoftClosed, FinancialPeriodStatus::Closed],
                FinancialPeriodStatus::SoftClosed => [FinancialPeriodStatus::Open, FinancialPeriodStatus::Closed],
                FinancialPeriodStatus::Closed => [],
            };

            if (! in_array($status, $allowed, true)) {
                $message = 'The requested financial period transition is not allowed.';
                $this->audit->record('financial_period.status_change_rejected', $lockedPeriod, $actor,
                    oldValues: ['status' => $lockedPeriod->status->value],
                    newValues: ['requested_status' => $status->value, 'reason' => $reason],
                    request: request());

                return [$lockedPeriod, $message];
            }

            $oldStatus = $lockedPeriod->status;
            $lockedPeriod->update([
                'status' => $status,
                'closed_by' => $status === FinancialPeriodStatus::Open ? null : $actor->id,
                'closed_at' => $status === FinancialPeriodStatus::Closed ? now() : null,
            ]);
            $this->audit->record('financial_period.status_changed', $lockedPeriod, $actor,
                oldValues: ['status' => $oldStatus->value],
                newValues: ['status' => $status->value, 'reason' => $reason, 'authorization' => 'accounting.periods.manage'],
                request: request());

            return [$lockedPeriod->refresh(), null];
        }, attempts: 3);

        if ($error !== null) {
            throw new DomainException($error);
        }

        return $result;
    }

    private function authorize(User $actor): void
    {
        if (! $actor->can('accounting.periods.manage')) {
            throw new DomainException('The user is not authorized to manage financial periods.');
        }
    }

    private function parseDate(string $date): CarbonImmutable
    {
        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->toDateString() !== $date) {
            throw new DomainException('Accounting dates must use the Y-m-d format.');
        }

        return $parsed;
    }
}

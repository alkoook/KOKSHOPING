<?php

namespace App\Services;

use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;
use DomainException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class CommercialInitializationService
{
    public function __construct(
        private RolePermissionSeeder $roles,
        private ReferenceDataSeeder $references,
        private StandardChartSetupService $chart,
    ) {}

    /** @return array{created:int, existing:int, skipped:int} */
    public function initialize(User $actor): array
    {
        if (! $actor->is_active || ! $actor->hasRole('Super Admin') || ! $actor->can('accounting.configuration.manage')) {
            throw new DomainException('تهيئة النظام تتطلب مديراً أعلى نشطاً ومصرحاً له بإعداد المحاسبة.');
        }

        $courierRole = Role::query()->where('name', 'Courier')->where('guard_name', 'web')->first();
        if ($courierRole?->permissions()->whereNotIn('name', ['delivery.view', 'delivery.report'])->exists()) {
            throw new DomainException('دور المندوب يملك صلاحيات غير قياسية؛ راجعها يدوياً قبل التهيئة دون حذفها تلقائياً.');
        }

        try {
            return DB::transaction(function () use ($actor): array {
                $this->roles->run();
                $this->references->run();

                return $this->chart->provision($actor->fresh());
            }, attempts: 3);
        } finally {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
}

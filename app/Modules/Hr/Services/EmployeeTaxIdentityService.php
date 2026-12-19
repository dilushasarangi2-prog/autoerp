<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Services;

use Illuminate\Support\Facades\DB;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeTaxIdentityRevision;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class EmployeeTaxIdentityService
{
    public function __construct(private readonly EmployeeQueryService $employees) {}

    public function current(HrEmployee $employee): ?HrEmployeeTaxIdentityRevision
    {
        return $employee->taxIdentityRevisions()->orderByDesc('row_version')->first();
    }

    public function record(
        int $tenantId,
        int $workspaceId,
        int $employeeId,
        int $reviewerId,
        int $expectedVersion,
        ?array $identity,
        ?string $withdrawalReason = null,
    ): HrEmployeeTaxIdentityRevision {
        return DB::transaction(function () use ($tenantId, $workspaceId, $employeeId, $reviewerId, $expectedVersion, $identity, $withdrawalReason): HrEmployeeTaxIdentityRevision {
            $employee = $this->employees->employee($employeeId, $tenantId, $workspaceId, lock: true);
            $current = $employee->taxIdentityRevisions()->orderByDesc('row_version')->lockForUpdate()->first();
            $version = $current?->row_version ?? 0;
            if ($version !== $expectedVersion) {
                throw new ConflictHttpException('The tax identity changed. Refresh it before saving.');
            }
            if ($identity === null && $current?->identity === null) {
                throw new ConflictHttpException('There is no reviewed tax identity to withdraw.');
            }

            return $employee->taxIdentityRevisions()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $workspaceId,
                'reviewed_by' => $reviewerId,
                'row_version' => $version + 1,
                'identity' => $identity,
                'withdrawal_reason' => $withdrawalReason,
            ]);
        }, 3);
    }
}

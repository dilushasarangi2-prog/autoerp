<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollPayPeriod;

final class PayrollPeriodLifecycleService
{
    public function transition(
        int $tenantId,
        ?int $workspaceId,
        int $periodId,
        int $expectedVersion,
        bool $close,
        int $actorId,
        string $reason,
    ): PayrollPayPeriod {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a reason for the period change.']);
        }

        return DB::transaction(function () use ($tenantId, $workspaceId, $periodId, $expectedVersion, $close, $actorId, $reason): PayrollPayPeriod {
            $period = PayrollPayPeriod::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($periodId);
            abort_if($period->row_version !== $expectedVersion, 409, 'The pay period changed. Reload the period before continuing.');

            $scopedSharedPeriod = $period->organization_unit_id === null && $workspaceId !== null;
            $payingWorkspace = $period->organization_unit_id ?? $workspaceId;
            abort_if($scopedSharedPeriod && $period->is_closed, 409, 'The tenant-wide payroll calendar is closed. A workspace cannot reopen it.');
            $workspaceClosure = $scopedSharedPeriod
                ? $period->workspaceClosures()->where('organization_unit_id', $workspaceId)->lockForUpdate()->first()
                : null;
            $closed = $scopedSharedPeriod ? $workspaceClosure !== null : $period->is_closed;
            abort_if($closed === $close, 409, $close ? 'This pay period is already closed.' : 'This pay period is already open.');

            if ($close) {
                $this->assertReadyToClose($period, $payingWorkspace);
            }

            if ($scopedSharedPeriod && $close) {
                $period->workspaceClosures()->create(['tenant_id' => $tenantId, 'organization_unit_id' => $workspaceId]);
            } elseif ($workspaceClosure !== null) {
                $workspaceClosure->delete();
            } else {
                $period->is_closed = $close;
            }
            $period->row_version = $expectedVersion + 1;
            $period->save();
            $period->events()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $payingWorkspace,
                'actor_id' => $actorId,
                'period_version' => $period->row_version,
                'is_closed' => $close,
                'reason' => $reason,
                'occurred_at' => now(),
            ]);

            return PayrollPayPeriod::query()->withWorkspaceClosure($workspaceId)->findOrFail($period->id);
        }, attempts: 3);
    }

    private function assertReadyToClose(PayrollPayPeriod $period, ?int $workspaceId): void
    {
        $unfinished = $period->payRuns()->forTenant($period->tenant_id, $workspaceId)
            ->whereNotIn('status', [PayRunStatus::Paid, PayRunStatus::Reversed, PayRunStatus::Cancelled])->exists();
        if ($unfinished) {
            throw ValidationException::withMessages(['pay_period_id' => 'Complete, reverse, or cancel the unfinished pay runs before closing this period.']);
        }

        $pending = PayrollAdjustment::query()->forTenant($period->tenant_id, $workspaceId)
            ->whereBelongsTo($period, 'payPeriod')->where('status', AdjustmentStatus::Pending)
            ->when($workspaceId !== null, fn (Builder $adjustments) => $adjustments->where(fn (Builder $visible) => $visible
                ->where('organization_unit_id', $workspaceId)
                ->orWhere(fn (Builder $shared) => $shared->whereNull('organization_unit_id')
                    ->whereHas('employee', fn (Builder $employees) => $employees->where(fn (Builder $scope) => $scope
                        ->where('organization_unit_id', $workspaceId)->orWhereNull('organization_unit_id'))))))
            ->exists();
        if ($pending) {
            throw ValidationException::withMessages(['pay_period_id' => 'Apply or cancel the pending adjustments assigned to this period before closing it.']);
        }
    }
}

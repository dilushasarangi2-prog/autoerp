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

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Models\HrAttendancePeriodClosure;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrFinalizedRosterDay;
use Modules\Tenant\Models\TenantModel;

final class AttendancePeriodService
{
    public function __construct(private readonly TimezoneResolverInterface $timezones) {}

    public function lockForAttendanceWrite(int $tenantId): void
    {
        TenantModel::query()->whereKey($tenantId)->sharedLock()->firstOrFail(['id']);
    }

    /** @param list<string> $dates */
    public function includesAny(HrEmployee $employee, array $dates): bool
    {
        if ($dates === []) {
            return false;
        }

        $closures = $this->closuresOverlapping($employee->tenant_id, min($dates), max($dates))
            ->when($employee->organization_unit_id !== null, static fn ($query) => $query->where(
                static fn ($scope) => $scope->whereNull('organization_unit_id')->orWhere('organization_unit_id', $employee->organization_unit_id),
            ))
            ->sharedLock()->get(['start_date', 'end_date']);
        foreach ($closures as $closure) {
            foreach ($dates as $date) {
                if ($date >= $closure->start_date && $date <= $closure->end_date) {
                    return true;
                }
            }
        }

        return $employee->finalizedRosterDays()->whereIn('roster_date', $dates)->sharedLock()->first(['id']) !== null;
    }

    /**
     * @param  array<int, array{date: string, workspace: ?int, employees: list<int>}>  $days
     * @return array<int, true>
     */
    public function protectedRosterDays(int $tenantId, array $days, bool $locking = false): array
    {
        if ($days === []) {
            return [];
        }

        $dates = array_unique(array_column($days, 'date'));
        $employeeIds = array_unique(array_merge(...array_column($days, 'employees')));
        $workspaces = HrEmployee::query()->forTenant($tenantId)->whereKey($employeeIds)
            ->when($locking, static fn (Builder $query) => $query->sharedLock())->pluck('organization_unit_id', 'id');
        $closures = $this->closuresOverlapping($tenantId, min($dates), max($dates))
            ->when($locking, static fn (Builder $query) => $query->sharedLock())->get(['organization_unit_id', 'start_date', 'end_date']);
        $finalized = HrAttendanceRecord::query()->forTenant($tenantId)
            ->where('lock_status', AttendanceLockStatus::Finalized)
            ->whereIn('employee_id', $employeeIds)->whereIn('attendance_date', $dates)
            ->when($locking, static fn (Builder $query) => $query->sharedLock())->get(['employee_id', 'attendance_date'])
            ->keyBy(static fn (HrAttendanceRecord $record): string => $record->employee_id.'-'.$record->attendance_date->toDateString());
        $snapshots = HrFinalizedRosterDay::query()->forTenant($tenantId)->whereIn('employee_id', $employeeIds)->whereIn('roster_date', $dates)
            ->when($locking, static fn (Builder $query) => $query->sharedLock())->get(['employee_id', 'roster_date'])
            ->keyBy(static fn (HrFinalizedRosterDay $day): string => $day->employee_id.'-'.$day->roster_date->toDateString());

        $protected = [];
        foreach ($days as $key => ['date' => $date, 'workspace' => $workspace, 'employees' => $participants]) {
            $scopes = $workspace === null ? [] : [$workspace];
            foreach ($participants as $employeeId) {
                $scopes[] = $workspaces->get($employeeId);
                if ($finalized->has("{$employeeId}-{$date}") || $snapshots->has("{$employeeId}-{$date}")) {
                    $protected[$key] = true;
                }
            }
            if ($closures->contains(static fn (HrAttendancePeriodClosure $period): bool => $period->start_date <= $date && $period->end_date >= $date
                && ($period->organization_unit_id === null || in_array(null, $scopes, true) || in_array($period->organization_unit_id, $scopes, true)))) {
                $protected[$key] = true;
            }
        }

        return $protected;
    }

    /**
     * @param  Collection<int, HrEmployee>  $employees
     * @param  array<int, list<array{?string, ?string}>>  $periods
     * @param  list<?int>  $workspaces
     * @return array<int, array{days: list<string>, protected: array<string, bool>, workspaces: array<string, ?int>}>
     */
    public function rosterAttendanceDays(int $tenantId, Collection $employees, array $periods, array $workspaces): array
    {
        if ($periods === []) {
            return [];
        }

        $ranges = array_merge(...array_values($periods));
        $starts = array_column($ranges, 0);
        $ends = array_column($ranges, 1);
        $start = in_array(null, $starts, true) ? null : min($starts);
        $end = in_array(null, $ends, true) ? null : max($ends);
        $closures = $this->closuresOverlapping($tenantId, $start, $end)->sharedLock()
            ->get(['organization_unit_id', 'start_date', 'end_date']);
        $records = HrAttendanceRecord::query()->forTenant($tenantId)->whereIn('employee_id', array_keys($periods))
            ->when($start !== null, static fn (Builder $query) => $query->where('attendance_date', '>=', $start))
            ->when($end !== null, static fn (Builder $query) => $query->where('attendance_date', '<=', $end))
            ->select(['id', 'employee_id', 'organization_unit_id', 'attendance_date', 'lock_status'])->withExists('manualOverride')
            ->sharedLock()->get()->groupBy('employee_id');

        $checks = [];
        foreach ($employees as $employee) {
            $dates = [];
            $protected = [];
            $datedWorkspaces = [];
            $employeePeriods = $periods[$employee->id] ?? [];
            foreach ($employeePeriods as [$from, $through]) {
                foreach ($closures as $closure) {
                    if ($closure->organization_unit_id !== null && $employee->organization_unit_id !== null
                        && $closure->organization_unit_id !== $employee->organization_unit_id
                        && ! in_array($closure->organization_unit_id, $workspaces, true)) {
                        continue;
                    }
                    $first = max($from ?? $closure->start_date, $closure->start_date, $employee->joined_date?->toDateString() ?? $closure->start_date);
                    $last = min($through ?? $closure->end_date, $closure->end_date, $employee->resigned_date?->toDateString() ?? $closure->end_date);
                    for ($day = CarbonImmutable::parse($first, 'UTC'); $day->toDateString() <= $last; $day = $day->addDay()) {
                        $date = $day->toDateString();
                        $dates[$date] = true;
                        $protected[$date] = true;
                    }
                }
                foreach ($records->get($employee->id, []) as $record) {
                    $date = $record->attendance_date->toDateString();
                    if (($from === null || $date >= $from) && ($through === null || $date <= $through)) {
                        $dates[$date] = true;
                        $datedWorkspaces[$date] = $record->organization_unit_id ?? $employee->organization_unit_id;
                        if ($record->lock_status !== AttendanceLockStatus::Open || $record->manual_override_exists) {
                            $protected[$date] = $record->lock_status !== AttendanceLockStatus::Open || ($protected[$date] ?? false);
                        }
                    }
                }
            }
            if ($dates !== []) {
                $checks[$employee->id] = [
                    'days' => array_keys($dates),
                    'protected' => $protected,
                    'workspaces' => $datedWorkspaces + array_fill_keys(array_keys($dates), $employee->organization_unit_id),
                ];
            }
        }

        return $checks;
    }

    /** @return Builder<HrAttendancePeriodClosure> */
    private function closuresOverlapping(int $tenantId, ?string $start, ?string $end): Builder
    {
        return HrAttendancePeriodClosure::query()->where('tenant_id', $tenantId)
            ->when($end !== null, static fn (Builder $query) => $query->where('start_date', '<=', $end))
            ->when($start !== null, static fn (Builder $query) => $query->where('end_date', '>=', $start));
    }

    public function close(int $tenantId, string $start, string $end, ?int $organizationUnitId, ?int $closedBy): int
    {
        if ($start > $end || $end > $this->timezones->todayDateString($tenantId, $organizationUnitId)) {
            throw new InvalidArgumentException('Select an attendance period that ends today or earlier, with the end on or after the start.');
        }

        return DB::transaction(function () use ($tenantId, $start, $end, $organizationUnitId, $closedBy): int {
            TenantModel::query()->whereKey($tenantId)->lockForUpdate()->firstOrFail(['id']);
            HrAttendancePeriodClosure::query()->firstOrCreate([
                'tenant_id' => $tenantId,
                'organization_scope_key' => $organizationUnitId ?? 0,
                'start_date' => $start,
                'end_date' => $end,
            ], [
                'organization_unit_id' => $organizationUnitId,
                'closed_by' => $closedBy,
            ]);

            return HrAttendanceRecord::query()->forTenant($tenantId, $organizationUnitId)
                ->whereDate('attendance_date', '>=', $start)->whereDate('attendance_date', '<=', $end)
                ->where('lock_status', AttendanceLockStatus::Open)
                ->increment('row_version', 1, ['lock_status' => AttendanceLockStatus::Finalized->value]);
        }, attempts: 3);
    }
}

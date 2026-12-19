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
use Illuminate\Support\Collection;
use Modules\Hr\DTOs\ShiftHoursData;
use Modules\Hr\Enums\RosterStaffingIssue;
use Modules\Hr\Enums\ShiftSwapStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrShift;
use Modules\Hr\Models\HrShiftReallocation;
use Modules\Hr\Models\HrShiftSwap;

final class RosterStaffingIssues
{
    public function __construct(private readonly RosterEmployeeAvailability $availability) {}

    /**
     * @param  Collection<int, HrShiftReallocation>  $reallocations
     * @return array<int, list<string>>
     */
    public function forReallocations(int $tenantId, Collection $reallocations): array
    {
        $employees = $this->employmentDates($tenantId, $reallocations->flatMap(
            static fn (HrShiftReallocation $item): array => [$item->absent_employee_id, $item->cover_employee_id],
        ));
        $leave = $this->approvedLeave(
            $tenantId,
            $reallocations->pluck('cover_employee_id'),
            $reallocations->map(static fn (HrShiftReallocation $item): string => $item->reallocation_date->toDateString()),
        );
        $windows = [];
        foreach ($reallocations as $item) {
            $employee = $employees->get($item->cover_employee_id);
            if ($employee !== null && $item->shift !== null) {
                $windows["cover-{$item->id}"] = [$employee, $item->reallocation_date->toDateString(), $item->organization_unit_id, $this->shiftHours($item->shift)];
            }
        }
        $unavailable = $this->availability->unavailable($tenantId, $windows);

        return $reallocations->mapWithKeys(function (HrShiftReallocation $item) use ($employees, $leave, $unavailable): array {
            $date = $item->reallocation_date->toDateString();
            $overnight = $item->shift?->ends_next_day ?? false;
            $lastDate = $this->lastShiftDate($date, $overnight, $item->shift?->end_time);
            $issues = [];
            if (! $this->coversEmployment($employees->get($item->cover_employee_id), $date, $overnight)) {
                $issues[] = RosterStaffingIssue::CoverOutsideEmployment->value;
            }
            if (isset($unavailable["cover-{$item->id}"])
                || $this->overlapsApprovedLeave($leave->get($item->cover_employee_id), $date, $lastDate)) {
                $issues[] = RosterStaffingIssue::CoverUnavailable->value;
            }
            if (! $this->coversEmployment($employees->get($item->absent_employee_id), $date, false)) {
                $issues[] = RosterStaffingIssue::AbsentOutsideEmployment->value;
            }

            return [$item->id => $issues];
        })->all();
    }

    /**
     * @param  Collection<int, HrShiftSwap>  $swaps
     * @return array<int, list<string>>
     */
    public function forSwaps(int $tenantId, Collection $swaps): array
    {
        $approved = $swaps->where('status', ShiftSwapStatus::ManagerApproved);
        $employees = $this->employmentDates($tenantId, $approved->flatMap(
            static fn (HrShiftSwap $item): array => [$item->requester_employee_id, $item->target_employee_id],
        ));
        $leave = $this->approvedLeave(
            $tenantId,
            $employees->keys(),
            $approved->flatMap(static fn (HrShiftSwap $item): array => [$item->swap_date->toDateString(), $item->target_swap_date->toDateString()]),
        );
        $windows = [];
        foreach ($approved as $item) {
            $requester = $employees->get($item->requester_employee_id);
            $target = $employees->get($item->target_employee_id);
            $requesterHours = $item->schedule?->targetHours() ?? $this->shiftHours($item->targetShift);
            $targetHours = $item->schedule?->requesterHours() ?? $this->shiftHours($item->requesterShift);
            if (! $item->reversal?->requester_restored && $requester !== null && $requesterHours !== null) {
                $windows["requester-{$item->id}"] = [$requester, $item->swap_date->toDateString(), $item->organization_unit_id, $requesterHours];
            }
            if (! $item->reversal?->target_restored && $target !== null && $targetHours !== null) {
                $windows["target-{$item->id}"] = [$target, $item->target_swap_date->toDateString(), $item->organization_unit_id, $targetHours];
            }
        }
        $unavailable = $this->availability->unavailable($tenantId, $windows);

        return $approved->mapWithKeys(function (HrShiftSwap $item) use ($employees, $leave, $unavailable): array {
            $issues = [];
            $requesterDate = $item->swap_date->toDateString();
            $targetDate = $item->target_swap_date->toDateString();
            $requesterOvernight = $item->schedule?->target_ends_next_day ?? $item->targetShift?->ends_next_day ?? false;
            $targetOvernight = $item->schedule?->requester_ends_next_day ?? $item->requesterShift?->ends_next_day ?? false;
            if (! $item->reversal?->requester_restored) {
                $endTime = $item->schedule?->target_end_time ?? $item->targetShift?->end_time;
                $lastDate = $this->lastShiftDate($requesterDate, $requesterOvernight, $endTime);
                if (! $this->coversEmployment($employees->get($item->requester_employee_id), $requesterDate, $requesterOvernight)) {
                    $issues[] = RosterStaffingIssue::RequesterOutsideEmployment->value;
                }
                if (isset($unavailable["requester-{$item->id}"])
                    || $this->overlapsApprovedLeave($leave->get($item->requester_employee_id), $requesterDate, $lastDate)) {
                    $issues[] = RosterStaffingIssue::RequesterUnavailable->value;
                }
            }
            if (! $item->reversal?->target_restored) {
                $endTime = $item->schedule?->requester_end_time ?? $item->requesterShift?->end_time;
                $lastDate = $this->lastShiftDate($targetDate, $targetOvernight, $endTime);
                if (! $this->coversEmployment($employees->get($item->target_employee_id), $targetDate, $targetOvernight)) {
                    $issues[] = RosterStaffingIssue::TargetOutsideEmployment->value;
                }
                if (isset($unavailable["target-{$item->id}"])
                    || $this->overlapsApprovedLeave($leave->get($item->target_employee_id), $targetDate, $lastDate)) {
                    $issues[] = RosterStaffingIssue::TargetUnavailable->value;
                }
            }

            return [$item->id => $issues];
        })->all();
    }

    /**
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, list<string>>>
     */
    public function forRoster(int $tenantId, ?int $workspaceId, array $employeeIds, string $start, string $end): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $reallocations = HrShiftReallocation::query()->forTenant($tenantId, $workspaceId)
            ->whereBetween('reallocation_date', [$start, $end])
            ->where(static fn ($participants) => $participants->whereIn('absent_employee_id', $employeeIds)->orWhereIn('cover_employee_id', $employeeIds))
            ->with('shift')->get();
        $swaps = HrShiftSwap::query()->forTenant($tenantId, $workspaceId)->where('status', ShiftSwapStatus::ManagerApproved)
            ->where(static fn ($roles) => $roles
                ->where(static fn ($requesters) => $requesters->whereIn('requester_employee_id', $employeeIds)->whereBetween('swap_date', [$start, $end])->effectiveForSide(true))
                ->orWhere(static fn ($targets) => $targets->whereIn('target_employee_id', $employeeIds)->whereBetween('target_swap_date', [$start, $end])->effectiveForSide(false)))
            ->with(['requesterShift', 'targetShift', 'schedule', 'reversal'])->get();

        $issues = [];
        foreach ($reallocations as $item) {
            $date = $item->reallocation_date->toDateString();
            $issues[$item->id] = [[$item->absent_employee_id, $date], [$item->cover_employee_id, $date]];
        }
        $swapDays = [];
        foreach ($swaps as $item) {
            if (! $item->reversal?->requester_restored) {
                $swapDays[$item->id][] = [$item->requester_employee_id, $item->swap_date->toDateString()];
            }
            if (! $item->reversal?->target_restored) {
                $swapDays[$item->id][] = [$item->target_employee_id, $item->target_swap_date->toDateString()];
            }
        }

        $visible = array_fill_keys($employeeIds, true);
        $result = [];
        foreach ([[$issues, $this->forReallocations($tenantId, $reallocations)], [$swapDays, $this->forSwaps($tenantId, $swaps)]] as [$arrangements, $issuesById]) {
            foreach ($issuesById as $id => $warnings) {
                if ($warnings === []) {
                    continue;
                }
                foreach ($arrangements[$id] as [$employeeId, $date]) {
                    if (isset($visible[$employeeId]) && $date >= $start && $date <= $end) {
                        $result[$employeeId][$date] = array_values(array_unique([...($result[$employeeId][$date] ?? []), ...$warnings]));
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param  Collection<int, int>  $employeeIds
     * @return Collection<int, HrEmployee>
     */
    private function employmentDates(int $tenantId, Collection $employeeIds): Collection
    {
        if ($employeeIds->isEmpty()) {
            return collect();
        }

        return HrEmployee::query()->forTenant($tenantId)->whereKey($employeeIds->unique()->values()->all())
            ->get(['id', 'joined_date', 'resigned_date', 'status', 'availability_status'])->keyBy('id');
    }

    private function shiftHours(?HrShift $shift): ?ShiftHoursData
    {
        return $shift === null ? null : new ShiftHoursData($shift->start_time, $shift->end_time, $shift->ends_next_day);
    }

    private function coversEmployment(?HrEmployee $employee, string $date, bool $overnight): bool
    {
        return $employee !== null && $employee->isEmployedOn($date)
            && (! $overnight || $employee->isEmployedOn(CarbonImmutable::parse($date, 'UTC')->addDay()->toDateString()));
    }

    /**
     * @param  Collection<int, int>  $employeeIds
     * @param  Collection<int, string>  $dates
     * @return Collection<int, Collection<int, HrLeaveRequest>>
     */
    private function approvedLeave(int $tenantId, Collection $employeeIds, Collection $dates): Collection
    {
        if ($employeeIds->isEmpty() || $dates->isEmpty()) {
            return collect();
        }

        $start = $dates->min();
        $end = CarbonImmutable::parse($dates->max(), 'UTC')->addDay()->toDateString();

        return HrLeaveRequest::query()->forTenant($tenantId)
            ->whereIn('employee_id', $employeeIds->unique()->values())
            ->approvedWithin($start, $end)
            ->withExists('days')
            ->with(['days' => static fn ($days) => $days->whereBetween('leave_date', [$start, $end])])
            ->get()->groupBy('employee_id');
    }

    private function lastShiftDate(string $date, bool $overnight, ?string $endTime): string
    {
        return $overnight && ! in_array($endTime, ['00:00', '00:00:00'], true)
            ? CarbonImmutable::parse($date, 'UTC')->addDay()->toDateString()
            : $date;
    }

    /** @param  Collection<int, HrLeaveRequest>|null  $leave */
    private function overlapsApprovedLeave(?Collection $leave, string $start, string $end): bool
    {
        return $leave?->contains(static function (HrLeaveRequest $request) use ($start, $end): bool {
            // Older requests may have only their approved date range.
            if (! $request->days_exists) {
                return $request->start_date->toDateString() <= $end && $request->end_date->toDateString() >= $start;
            }

            return $request->days->contains(static fn ($day): bool => $day->leave_date->toDateString() >= $start
                && $day->leave_date->toDateString() <= $end);
        }) ?? false;
    }
}

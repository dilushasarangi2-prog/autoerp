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
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\DTOs\ResolvedShiftData;
use Modules\Hr\DTOs\ShiftAssignmentData;
use Modules\Hr\DTOs\ShiftData;
use Modules\Hr\DTOs\ShiftHoursData;
use Modules\Hr\DTOs\ShiftReallocationData;
use Modules\Hr\DTOs\ShiftSwapData;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\ShiftAssignmentType;
use Modules\Hr\Enums\ShiftStatus;
use Modules\Hr\Enums\ShiftSwapStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrHoliday;
use Modules\Hr\Models\HrHolidayCalendar;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrShift;
use Modules\Hr\Models\HrShiftAssignment;
use Modules\Hr\Models\HrShiftReallocation;
use Modules\Hr\Models\HrShiftRotation;
use Modules\Hr\Models\HrShiftRotationAssignment;
use Modules\Hr\Models\HrShiftRotationStep;
use Modules\Hr\Models\HrShiftSwap;

final class ShiftRosterService
{
    private const COMMITMENT_BATCH_SIZE = 50;

    public function __construct(private readonly TimezoneResolverInterface $timezones) {}

    public function createShift(int $tenantId, ShiftData $data): HrShift
    {
        return HrShift::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data->organizationUnitId,
            'code' => $data->code,
            'name' => $data->name,
            'color' => $data->color,
            'start_time' => $data->startTime,
            'end_time' => $data->endTime,
            'is_overnight' => $data->isOvernight,
            'grace_in_minutes' => $data->graceInMinutes,
            'grace_out_minutes' => $data->graceOutMinutes,
            'half_day_threshold_minutes' => $data->halfDayThresholdMinutes,
            'full_day_threshold_minutes' => $data->fullDayThresholdMinutes,
            'is_break_paid' => $data->isBreakPaid,
            'auto_deduct_break' => $data->autoDeductBreak,
            'auto_deduct_break_minutes' => $data->autoDeductBreakMinutes,
            'auto_deduct_threshold_minutes' => $data->autoDeductThresholdMinutes,
            'is_flexible' => $data->isFlexible,
            'status' => $data->status,
            'notes' => $data->notes,
        ]);
    }

    public function updateShift(HrShift $shift, ShiftData $data): HrShift
    {
        $shift->update([
            'row_version' => $shift->row_version + 1,
            'organization_unit_id' => $data->organizationUnitId ?? $shift->organization_unit_id,
            'code' => $data->code,
            'name' => $data->name,
            'color' => $data->color,
            'start_time' => $data->startTime,
            'end_time' => $data->endTime,
            'is_overnight' => $data->isOvernight,
            'grace_in_minutes' => $data->graceInMinutes,
            'grace_out_minutes' => $data->graceOutMinutes,
            'half_day_threshold_minutes' => $data->halfDayThresholdMinutes,
            'full_day_threshold_minutes' => $data->fullDayThresholdMinutes,
            'is_break_paid' => $data->isBreakPaid,
            'auto_deduct_break' => $data->autoDeductBreak,
            'auto_deduct_break_minutes' => $data->autoDeductBreakMinutes,
            'auto_deduct_threshold_minutes' => $data->autoDeductThresholdMinutes,
            'is_flexible' => $data->isFlexible,
            'status' => $data->status,
            'notes' => $data->notes,
        ]);

        return $shift->refresh();
    }

    public function assignShift(int $tenantId, ShiftAssignmentData $data): HrShiftAssignment
    {
        return DB::transaction(fn (): HrShiftAssignment => $this->saveAssignment($tenantId, $data), attempts: 3);
    }

    public function updateAssignment(HrShiftAssignment $assignment, ShiftAssignmentData $data): HrShiftAssignment
    {
        return DB::transaction(fn (): HrShiftAssignment => $this->saveAssignment((int) $assignment->tenant_id, $data, $assignment));
    }

    private function saveAssignment(int $tenantId, ShiftAssignmentData $data, ?HrShiftAssignment $assignment = null): HrShiftAssignment
    {
        if ($assignment?->is_cancelled) {
            throw new InvalidArgumentException('Cannot update a cancelled shift assignment.');
        }

        $previousEmployeeId = $assignment?->employee_id;
        $employees = HrEmployee::query()->forTenant($tenantId)
            ->where(static fn ($employees) => $employees
                ->where(static fn ($target) => $target->forTenant($tenantId, $data->organizationUnitId)->whereKey($data->employeeId))
                ->when($previousEmployeeId !== null && $previousEmployeeId !== $data->employeeId,
                    static fn ($employees) => $employees->orWhere('id', $previousEmployeeId)))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $employee = $employees->get($data->employeeId)
            ?? throw (new ModelNotFoundException)->setModel(HrEmployee::class, [$data->employeeId]);
        if ($employee->status !== EmployeeStatus::Active) {
            throw new InvalidArgumentException('Cannot assign shift to an inactive employee.');
        }

        $shift = HrShift::query()
            ->forTenant($tenantId, $employee->organization_unit_id ?? $data->organizationUnitId)
            ->findOrFail($data->shiftId);
        if ($shift->status !== ShiftStatus::Active) {
            throw new InvalidArgumentException('Cannot assign an inactive shift.');
        }

        $type = $data->assignmentType;
        $start = $data->startDate === null ? null : CarbonImmutable::parse($data->startDate)->toDateString();
        $end = $data->endDate === null ? null : CarbonImmutable::parse($data->endDate)->toDateString();
        if ($type === ShiftAssignmentType::SpecificDate) {
            $end = $start;
        }
        if ($type === ShiftAssignmentType::Recurring && ($data->dayOfWeek === null || $data->dayOfWeek < 1 || $data->dayOfWeek > 7)) {
            throw new InvalidArgumentException('A day of the week is required for a recurring shift.');
        }
        if ($type !== ShiftAssignmentType::Recurring && ($start === null || $end === null)) {
            throw new InvalidArgumentException('Start and end dates are required for a dated shift.');
        }
        if ($start !== null && $end !== null && $end < $start) {
            throw new InvalidArgumentException('The end date must be on or after the start date.');
        }
        if ($type === ShiftAssignmentType::Recurring) {
            if (! $employee->employmentOverlaps($start, $end)) {
                throw new InvalidArgumentException('The recurring assignment must overlap the employee’s employment dates.');
            }
        } elseif (! $employee->isEmployedOn($start) || ! $employee->isEmployedOn($end)) {
            throw new InvalidArgumentException('The assignment dates must fall within the employee’s employment.');
        }
        if ($data->isCustomTiming && ($data->customStartTime === null || $data->customEndTime === null)) {
            throw new InvalidArgumentException('Supply both start and end times for a custom shift.');
        }

        $overlaps = $employee->shiftAssignments()
            ->where('assignment_type', $type)
            ->where('is_cancelled', false)
            ->when($assignment !== null, static fn ($query) => $query->whereKeyNot($assignment->getKey()));
        if ($type === ShiftAssignmentType::SpecificDate) {
            $overlaps->whereDate('start_date', $start);
        } else {
            $overlaps
                ->when($end !== null, static fn ($query) => $query->where(static fn ($dates) => $dates->whereNull('start_date')->orWhereDate('start_date', '<=', $end)))
                ->when($start !== null, static fn ($query) => $query->where(static fn ($dates) => $dates->whereNull('end_date')->orWhereDate('end_date', '>=', $start)));
            if ($type === ShiftAssignmentType::Recurring) {
                $overlaps->where('day_of_week', $data->dayOfWeek);
            }
        }
        if ($overlaps->exists()) {
            throw new InvalidArgumentException(match ($type) {
                ShiftAssignmentType::SpecificDate => "Employee already has an active specific-date shift assignment on {$start}.",
                ShiftAssignmentType::DateRange => 'Employee already has an active overlapping date-range shift assignment.',
                ShiftAssignmentType::Recurring => "Employee already has an overlapping recurring shift assignment for day {$data->dayOfWeek}.",
            });
        }

        if ($type !== ShiftAssignmentType::Recurring && $employee->leaveRequests()->approvedWithin($start, $end)->exists()) {
            throw new InvalidArgumentException('Cannot assign shift: Employee has approved leave within the assignment dates.');
        }

        $fields = [
            'organization_unit_id' => $employee->organization_unit_id ?? $data->organizationUnitId,
            'employee_id' => $data->employeeId,
            'shift_id' => $data->shiftId,
            'assignment_type' => $type,
            'day_of_week' => $type === ShiftAssignmentType::Recurring ? $data->dayOfWeek : null,
            'start_date' => $start,
            'end_date' => $type === ShiftAssignmentType::SpecificDate ? null : $end,
            'is_custom_timing' => $data->isCustomTiming,
            'custom_start_time' => $data->isCustomTiming ? $data->customStartTime : null,
            'custom_end_time' => $data->isCustomTiming ? $data->customEndTime : null,
        ];

        $periods = $assignment === null ? [] : [$assignment->employee_id => [$this->assignmentPeriod($assignment)]];
        $periods[$employee->id][] = [$start, $end];
        $checks = $this->captureRosterCommitments($tenantId, $employees, $periods, $data->organizationUnitId);

        if ($assignment !== null) {
            $assignment->update($fields + ['row_version' => $assignment->row_version + 1]);
        } else {
            $assignment = $employee->shiftAssignments()->create($fields + [
                'tenant_id' => $tenantId,
                'assigned_by' => $data->assignedBy,
                'assigned_at' => now(),
            ]);
        }

        $this->assertRosterCommitments($tenantId, $checks);

        return $assignment->refresh();
    }

    public function cancelAssignment(HrShiftAssignment $assignment, string $reason): HrShiftAssignment
    {
        return DB::transaction(function () use ($assignment, $reason): HrShiftAssignment {
            if ($assignment->is_cancelled) {
                throw new InvalidArgumentException('Shift assignment is already cancelled.');
            }

            $tenantId = (int) $assignment->tenant_id;
            $employees = $assignment->employee()->lockForUpdate()->get()->keyBy('id');
            $checks = $this->captureRosterCommitments($tenantId, $employees, [
                $assignment->employee_id => [$this->assignmentPeriod($assignment)],
            ], $assignment->organization_unit_id);

            $assignment->update([
                'row_version' => $assignment->row_version + 1,
                'is_cancelled' => true,
                'cancellation_reason' => $reason,
            ]);
            $this->assertRosterCommitments($tenantId, $checks);

            return $assignment->refresh();
        });
    }

    /** @return array{?string, ?string} */
    private function assignmentPeriod(HrShiftAssignment $assignment): array
    {
        $start = $assignment->start_date?->toDateString();

        return [$start, $assignment->assignment_type === ShiftAssignmentType::SpecificDate ? $start : $assignment->end_date?->toDateString()];
    }

    /**
     * @param  Collection<int, HrEmployee>  $employees
     * @param  array<int, list<array{?string, ?string}>>  $periods
     * @return array<int, array{timezone: string, pairs: array<string, string>, days: list<string>, overlaps: array<string, array{string, CarbonImmutable, CarbonImmutable}>}>
     */
    private function captureRosterCommitments(int $tenantId, Collection $employees, array $periods, ?int $workspaceId): array
    {
        $checks = [];
        foreach ($employees->chunk(self::COMMITMENT_BATCH_SIZE) as $employeesBatch) {
            $batch = $this->commitmentDates($tenantId, $employeesBatch, $periods, $workspaceId);
            $roster = $this->commitmentRoster($tenantId, $batch);
            foreach ($batch as $employeeId => $check) {
                $checks[$employeeId] = $check + [
                    'overlaps' => $this->rosterCommitmentOverlaps($roster[$employeeId], $check['pairs'], $check['timezone']),
                ];
            }
        }

        return $checks;
    }

    /**
     * @param  Collection<int, HrEmployee>  $employees
     * @param  array<int, list<array{?string, ?string}>>  $periods
     * @return array<int, array{timezone: string, pairs: array<string, string>, days: list<string>}>
     */
    private function commitmentDates(int $tenantId, Collection $employees, array $periods, ?int $workspaceId): array
    {
        $bounds = [];
        foreach ($employees as $employee) {
            $ranges = $periods[$employee->id];
            $starts = array_column($ranges, 0);
            $ends = array_column($ranges, 1);
            $bounds[$employee->id] = [
                in_array(null, $starts, true) ? null : CarbonImmutable::parse(min($starts), 'UTC')->subDay()->toDateString(),
                in_array(null, $ends, true) ? null : CarbonImmutable::parse(max($ends), 'UTC')->addDay()->toDateString(),
            ];
        }

        $employeeIds = array_keys($bounds);
        $starts = array_column($bounds, 0);
        $ends = array_column($bounds, 1);
        $from = in_array(null, $starts, true) ? null : min($starts);
        $through = in_array(null, $ends, true) ? null : max($ends);
        $pairsByEmployee = [];

        foreach ([
            [HrShiftReallocation::query(), 'cover_employee_id', 'reallocation_date'],
            [HrShiftSwap::query()->where('status', ShiftSwapStatus::ManagerApproved), 'requester_employee_id', 'swap_date'],
            [HrShiftSwap::query()->where('status', ShiftSwapStatus::ManagerApproved), 'target_employee_id', 'target_swap_date'],
        ] as [$query, $employeeColumn, $dateColumn]) {
            $commitments = $query->forTenant($tenantId)->whereIn($employeeColumn, $employeeIds)
                ->when($from !== null, static fn ($query) => $query->whereDate($dateColumn, '>=', $from))
                ->when($through !== null, static fn ($query) => $query->whereDate($dateColumn, '<=', $through))
                ->get([$employeeColumn, $dateColumn]);

            foreach ($commitments as $commitment) {
                $employeeId = $commitment->{$employeeColumn};
                $day = CarbonImmutable::parse($commitment->{$dateColumn}, 'UTC');
                $date = $day->toDateString();
                [$lower, $upper] = $bounds[$employeeId];
                if (($lower !== null && $date < $lower) || ($upper !== null && $date > $upper)) {
                    continue;
                }

                $pairsByEmployee[$employeeId][$day->subDay()->toDateString()] = $date;
                $pairsByEmployee[$employeeId][$date] = $day->addDay()->toDateString();
            }
        }

        $checks = [];
        foreach ($pairsByEmployee as $employeeId => $pairs) {
            $employee = $employees->get($employeeId);
            ksort($pairs);
            $checks[$employeeId] = [
                'timezone' => $this->timezones->resolve($tenantId, $employee?->organization_unit_id ?? $workspaceId),
                'pairs' => $pairs,
                'days' => array_values(array_unique([...array_keys($pairs), ...array_values($pairs)])),
            ];
        }

        return $checks;
    }

    /** @param array<int, array{timezone: string, pairs: array<string, string>, days: list<string>, overlaps: array<string, array{string, CarbonImmutable, CarbonImmutable}>}> $checks */
    private function assertRosterCommitments(int $tenantId, array $checks): void
    {
        foreach (array_chunk($checks, self::COMMITMENT_BATCH_SIZE, true) as $batch) {
            $roster = $this->commitmentRoster($tenantId, $batch);
            foreach ($batch as $employeeId => $check) {
                foreach ($this->rosterCommitmentOverlaps($roster[$employeeId], $check['pairs'], $check['timezone']) as $day => [$kind, $start, $end]) {
                    $previous = $check['overlaps'][$day] ?? null;
                    if ($previous === null || $start->lessThan($previous[1]) || $end->greaterThan($previous[2])) {
                        throw ValidationException::withMessages([
                            'schedule' => "The roster change would overlap a {$kind} across {$day} and {$check['pairs'][$day]}.",
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  array<int, array{days: list<string>, ...}>  $checks
     * @return array<int, array<string, ResolvedShiftData>>
     */
    private function commitmentRoster(int $tenantId, array $checks): array
    {
        $byEmployee = array_map(static fn (array $check): array => $check['days'], $checks);
        $dates = array_values(array_unique(array_merge(...array_values($byEmployee))));

        return $this->resolveRosterDates($tenantId, array_keys($checks), $dates, $byEmployee);
    }

    /**
     * @param  array<string, ResolvedShiftData>  $roster
     * @param  array<string, string>  $pairs
     * @return array<string, array{string, CarbonImmutable, CarbonImmutable}>
     */
    private function rosterCommitmentOverlaps(array $roster, array $pairs, string $timezone): array
    {
        $overlaps = [];
        foreach ($pairs as $date => $followingDate) {
            $left = $roster[$date];
            $right = $roster[$followingDate];
            $sources = [$left->resolutionSource, $right->resolutionSource];
            $kind = match (true) {
                in_array('reallocation', $sources, true) => 'cover shift',
                in_array('swap', $sources, true) => 'shift swap',
                default => null,
            };
            $leftStart = $left->scheduledStart($timezone);
            $leftEnd = $left->scheduledEnd($timezone);
            $rightStart = $right->scheduledStart($timezone);
            $rightEnd = $right->scheduledEnd($timezone);
            if ($kind === null || $leftStart === null || $leftEnd === null || $rightStart === null || $rightEnd === null) {
                continue;
            }

            $start = max($leftStart, $rightStart);
            $end = min($leftEnd, $rightEnd);
            if ($start->lessThan($end)) {
                $overlaps[$date] = [$kind, $start, $end];
            }
        }

        return $overlaps;
    }

    public function requestSwap(int $tenantId, ShiftSwapData $data, ?int $requesterUserId = null): HrShiftSwap
    {
        return DB::transaction(fn (): HrShiftSwap => $this->proposeSwap($tenantId, $data, $requesterUserId), attempts: 3);
    }

    private function proposeSwap(int $tenantId, ShiftSwapData $data, ?int $requesterUserId): HrShiftSwap
    {
        if ($data->requesterEmployeeId === $data->targetEmployeeId) {
            throw new InvalidArgumentException('Cannot request a shift swap with yourself.');
        }

        $employees = $this->lockSwapEmployees($tenantId, $data->requesterEmployeeId, $data->targetEmployeeId, $data->organizationUnitId);
        if ($requesterUserId !== null && $employees->firstWhere('id', $data->requesterEmployeeId)?->user_id !== $requesterUserId) {
            throw new AuthorizationException('You can only request shift swaps for your own employee record.');
        }

        $requesterOnLeave = HrLeaveRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $data->requesterEmployeeId)
            ->approvedWithin($data->swapDate, $data->swapDate)
            ->exists();
        if ($requesterOnLeave) {
            throw new InvalidArgumentException('Requester has approved leave on the requested swap date.');
        }

        $targetOnLeave = HrLeaveRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $data->targetEmployeeId)
            ->approvedWithin($data->targetSwapDate, $data->targetSwapDate)
            ->exists();
        if ($targetOnLeave) {
            throw new InvalidArgumentException('Target peer has approved leave on the target swap date.');
        }

        $requesterShift = $this->resolveShift($tenantId, $data->requesterEmployeeId, $data->swapDate);
        $requesterHours = $requesterShift->hours();
        if ($requesterShift->shift === null || $requesterHours === null) {
            throw new InvalidArgumentException('Requester does not have a working shift on the requested swap date.');
        }

        $targetShift = $this->resolveShift($tenantId, $data->targetEmployeeId, $data->targetSwapDate);
        $targetHours = $targetShift->hours();
        if ($targetShift->shift === null || $targetHours === null) {
            throw new InvalidArgumentException('Target peer does not have a working shift on the target swap date.');
        }
        if ($requesterShift->resolutionSource === 'reallocation' || $targetShift->resolutionSource === 'reallocation') {
            throw new InvalidArgumentException('A shift assigned as cover must be changed through the cover reallocation.');
        }

        $activeSwapStatuses = [
            ShiftSwapStatus::PendingPeer->value,
            ShiftSwapStatus::PeerAccepted->value,
            ShiftSwapStatus::ManagerApproved->value,
        ];

        $requesterHasDuplicate = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', $activeSwapStatuses)
            ->forParticipantsOn([$data->requesterEmployeeId], $data->swapDate)
            ->exists();
        if ($requesterHasDuplicate) {
            throw new InvalidArgumentException('Requester already has a pending or approved shift swap on this date.');
        }

        $targetHasDuplicate = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', $activeSwapStatuses)
            ->forParticipantsOn([$data->targetEmployeeId], $data->targetSwapDate)
            ->exists();
        if ($targetHasDuplicate) {
            throw new InvalidArgumentException('Target peer already has a pending or approved shift swap on this date.');
        }

        $timezone = $this->timezones->resolve($tenantId, $data->organizationUnitId);
        $this->assertIncomingSwapFits($tenantId, $data->requesterEmployeeId, $timezone,
            $this->buildResolvedShift($targetShift->shift, $data->swapDate, 'swap', hours: $targetHours));
        $this->assertIncomingSwapFits($tenantId, $data->targetEmployeeId, $timezone,
            $this->buildResolvedShift($requesterShift->shift, $data->targetSwapDate, 'swap', hours: $requesterHours));

        $swap = HrShiftSwap::query()->create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data->organizationUnitId,
            'requester_employee_id' => $data->requesterEmployeeId,
            'target_employee_id' => $data->targetEmployeeId,
            'requester_shift_id' => $requesterShift->shift->getKey(),
            'target_shift_id' => $targetShift->shift->getKey(),
            'swap_date' => $data->swapDate,
            'target_swap_date' => $data->targetSwapDate,
            'reason' => $data->reason,
            'status' => ShiftSwapStatus::PendingPeer,
        ]);

        $schedule = $swap->schedule()->create([
            'tenant_id' => $tenantId,
            'requester_start_time' => $requesterHours->startTime,
            'requester_end_time' => $requesterHours->endTime,
            'requester_ends_next_day' => $requesterHours->isOvernight,
            'target_start_time' => $targetHours->startTime,
            'target_end_time' => $targetHours->endTime,
            'target_ends_next_day' => $targetHours->isOvernight,
        ]);

        return $swap->setRelation('schedule', $schedule);
    }

    public function peerActionSwap(HrShiftSwap $swap, int $peerEmployeeId, bool $accept): HrShiftSwap
    {
        if ($swap->target_employee_id !== $peerEmployeeId) {
            throw new InvalidArgumentException('Only the designated peer can act on this shift swap.');
        }

        if ($swap->status !== ShiftSwapStatus::PendingPeer) {
            throw new InvalidArgumentException('Shift swap is not in pending peer status.');
        }

        $swap->update([
            'row_version' => $swap->row_version + 1,
            'status' => $accept ? ShiftSwapStatus::PeerAccepted : ShiftSwapStatus::PeerRejected,
            'peer_actioned_at' => now(),
        ]);

        return $swap->refresh();
    }

    public function managerActionSwap(HrShiftSwap $swap, int $managerUserId, bool $approve, ?string $notes = null): HrShiftSwap
    {
        return DB::transaction(function () use ($swap, $managerUserId, $approve, $notes): HrShiftSwap {
            $current = HrShiftSwap::query()->whereKey($swap->getKey())->lockForUpdate()->firstOrFail();

            return $this->applyManagerDecision($current, $managerUserId, $approve, $notes);
        }, attempts: 3);
    }

    private function applyManagerDecision(HrShiftSwap $swap, int $managerUserId, bool $approve, ?string $notes): HrShiftSwap
    {
        if ($swap->status !== ShiftSwapStatus::PeerAccepted) {
            throw new InvalidArgumentException('Shift swap must be accepted by the peer before manager approval.');
        }

        if ($approve) {
            $tenantId = (int) $swap->tenant_id;
            $this->lockSwapEmployees($tenantId, $swap->requester_employee_id, $swap->target_employee_id, $swap->organization_unit_id);
            $schedule = $swap->schedule()->first();
            $offeredShifts = [];

            foreach ([
                [$swap->requester_employee_id, $swap->swap_date->toDateString(), $swap->requester_shift_id, $schedule?->requesterHours()],
                [$swap->target_employee_id, $swap->target_swap_date->toDateString(), $swap->target_shift_id, $schedule?->targetHours()],
            ] as [$employeeId, $date, $shiftId, $requestedHours]) {
                $shift = $this->resolveShift($tenantId, $employeeId, $date);
                if ($shift->shift === null || $shift->shift->getKey() !== $shiftId
                    || $shift->resolutionSource === 'reallocation'
                    || ($requestedHours !== null && $shift->hours() != $requestedHours)
                    || HrLeaveRequest::query()->where('employee_id', $employeeId)->approvedWithin($date, $date)->exists()) {
                    throw new InvalidArgumentException('The roster or approved leave changed after the swap was requested.');
                }
                $offeredShifts[$employeeId] = $shift->shift;
            }

            $timezone = $this->timezones->resolve($tenantId, $swap->organization_unit_id);
            $this->assertIncomingSwapFits($tenantId, $swap->requester_employee_id, $timezone,
                $this->buildResolvedShift($offeredShifts[$swap->target_employee_id], $swap->swap_date->toDateString(), 'swap', hours: $schedule?->targetHours()));
            $this->assertIncomingSwapFits($tenantId, $swap->target_employee_id, $timezone,
                $this->buildResolvedShift($offeredShifts[$swap->requester_employee_id], $swap->target_swap_date->toDateString(), 'swap', hours: $schedule?->requesterHours()));
        }

        $swap->update([
            'row_version' => $swap->row_version + 1,
            'status' => $approve ? ShiftSwapStatus::ManagerApproved : ShiftSwapStatus::ManagerRejected,
            'manager_actioned_by' => $managerUserId,
            'manager_actioned_at' => now(),
            'manager_notes' => $notes,
        ]);

        return $swap->refresh();
    }

    /** @return Collection<int, HrEmployee> */
    private function lockSwapEmployees(int $tenantId, int $requesterId, int $targetId, ?int $organizationUnitId): Collection
    {
        $employees = HrEmployee::query()->forTenant($tenantId, $organizationUnitId)->active()
            ->whereIn('id', [$requesterId, $targetId])->orderBy('id')->lockForUpdate()->get();
        if ($employees->count() !== 2) {
            throw new InvalidArgumentException('Both swap participants must be active employees in the selected workspace.');
        }

        return $employees;
    }

    public function cancelSwap(HrShiftSwap $swap): HrShiftSwap
    {
        if (! $swap->status->canWithdraw()) {
            throw new InvalidArgumentException('Only pending or peer-accepted shift swaps can be cancelled.');
        }

        $swap->update([
            'row_version' => $swap->row_version + 1,
            'status' => ShiftSwapStatus::Cancelled,
        ]);

        return $swap->refresh();
    }

    public function reallocateCover(int $tenantId, ShiftReallocationData $data): HrShiftReallocation
    {
        return DB::transaction(function () use ($tenantId, $data): HrShiftReallocation {
            $this->assertReallocationAllowed($tenantId, $data);

            return HrShiftReallocation::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $data->organizationUnitId,
                'absent_employee_id' => $data->absentEmployeeId,
                'cover_employee_id' => $data->coverEmployeeId,
                'shift_id' => $data->shiftId,
                'reallocation_date' => $data->reallocationDate,
                'reason_code' => $data->reasonCode,
                'notes' => $data->notes,
                'reallocated_by' => $data->reallocatedBy,
            ])->refresh();
        }, attempts: 3);
    }

    public function assertReallocationAllowed(int $tenantId, ShiftReallocationData $data, ?int $currentId = null): void
    {
        if ($data->absentEmployeeId === $data->coverEmployeeId) {
            throw new InvalidArgumentException('Absent employee and cover employee cannot be the same.');
        }

        $participants = [$data->absentEmployeeId, $data->coverEmployeeId];
        $employees = HrEmployee::query()->forTenant($tenantId, $data->organizationUnitId)->active()
            ->whereIn('id', $participants)->orderBy('id')->lockForUpdate()->get();
        if ($employees->count() !== 2) {
            throw new InvalidArgumentException('Both reallocation participants must be active employees in the selected workspace.');
        }
        if ($employees->contains(fn (HrEmployee $employee): bool => ! $employee->isEmployedOn($data->reallocationDate))) {
            throw new InvalidArgumentException('Both participants must be employed on the reallocation date.');
        }
        if (HrShiftSwap::query()->forTenant($tenantId)->where('status', ShiftSwapStatus::ManagerApproved)
            ->forParticipantsOn($participants, $data->reallocationDate)->exists()) {
            throw new InvalidArgumentException('A participant has an approved shift swap on the reallocation date.');
        }

        $shift = HrShift::query()->forTenant($tenantId, $data->organizationUnitId)->findOrFail($data->shiftId);
        if ($shift->status !== ShiftStatus::Active) {
            throw new InvalidArgumentException('Cannot reallocate an inactive shift.');
        }

        $timezone = $this->timezones->resolve($tenantId, $data->organizationUnitId);
        $window = $this->buildResolvedShift($shift, $data->reallocationDate, 'reallocation');
        [$start, $end] = $this->scheduledBounds($window, $timezone);
        if (HrLeaveRequest::query()->where('employee_id', $data->coverEmployeeId)
            ->approvedWithin($start->toDateString(), $end->toDateString())->exists()) {
            throw new InvalidArgumentException('Cover employee has approved leave during the selected shift.');
        }
        if (! HrEmployee::query()->whereKey($data->coverEmployeeId)->availableForWorkBetween($start, $end)->exists()) {
            throw new InvalidArgumentException('Cover employee is unavailable during the selected shift.');
        }
        if ($this->overlapsAdjacentShift($tenantId, $data->coverEmployeeId, $start, $end, $timezone, $currentId)) {
            throw new InvalidArgumentException('The cover shift overlaps an existing shift on an adjacent date.');
        }

        if (HrShiftReallocation::query()->forTenant($tenantId)
            ->when($currentId !== null, fn ($query) => $query->whereKeyNot($currentId))
            ->whereDate('reallocation_date', $data->reallocationDate)
            ->where(fn ($query) => $query->whereIn('absent_employee_id', $participants)->orWhereIn('cover_employee_id', $participants))
            ->exists()) {
            throw new InvalidArgumentException('One of the employees already has a shift reallocation on this date.');
        }
    }

    private function assertIncomingSwapFits(int $tenantId, int $employeeId, string $timezone, ResolvedShiftData $incoming): void
    {
        [$start, $end] = $this->scheduledBounds($incoming, $timezone);
        if (HrLeaveRequest::query()->where('employee_id', $employeeId)
            ->approvedWithin($start->toDateString(), $end->toDateString())->exists()) {
            throw new InvalidArgumentException('A swap participant has approved leave during the incoming shift.');
        }
        if (! HrEmployee::query()->whereKey($employeeId)->availableForWorkBetween($start, $end)->exists()) {
            throw new InvalidArgumentException('A swap participant is unavailable during the incoming shift.');
        }
        if ($this->overlapsAdjacentShift($tenantId, $employeeId, $start, $end, $timezone)) {
            throw new InvalidArgumentException('The incoming shift overlaps an existing shift on an adjacent date.');
        }
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function scheduledBounds(ResolvedShiftData $shift, string $timezone): array
    {
        $start = $shift->scheduledStart($timezone);
        $end = $shift->scheduledEnd($timezone);
        if ($start === null || $end === null) {
            throw new InvalidArgumentException('The selected shift requires start and end times.');
        }

        return [$start, $end];
    }

    private function overlapsAdjacentShift(int $tenantId, int $employeeId, CarbonImmutable $start, CarbonImmutable $end, string $timezone, ?int $ignoredReallocationId = null): bool
    {
        $dates = [$start->subDay()->toDateString()];
        if (! $start->isSameDay($end)) {
            $dates[] = $end->toDateString();
        }

        foreach ($dates as $date) {
            $adjacent = $this->resolveShift($tenantId, $employeeId, $date, $ignoredReallocationId);
            $adjacentStart = $adjacent->scheduledStart($timezone);
            $adjacentEnd = $adjacent->scheduledEnd($timezone);
            if ($adjacentStart !== null && $adjacentEnd !== null && $adjacentStart->lessThan($end) && $start->lessThan($adjacentEnd)) {
                return true;
            }
        }

        return false;
    }

    public function createRotation(int $tenantId, array $data): HrShiftRotation
    {
        return HrShiftRotation::query()->create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $data['organization_unit_id'] ?? null,
            'code' => $data['code'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'cycle_days' => (int) ($data['cycle_days'] ?? 7),
            'status' => $data['status'] ?? 'active',
        ])->refresh();
    }

    /** @param array{code?: string, name?: string, description?: string|null, cycle_days?: int, status?: string} $data */
    public function updateRotation(HrShiftRotation $rotation, array $data): HrShiftRotation
    {
        $cycleDays = (int) ($data['cycle_days'] ?? $rotation->cycle_days);
        $status = $data['status'] ?? $rotation->status;

        return $this->changeRotationPattern($rotation, function () use ($rotation, $data, $cycleDays, $status): HrShiftRotation {
            $rotation->update([
                'code' => $data['code'] ?? $rotation->code,
                'name' => $data['name'] ?? $rotation->name,
                'description' => array_key_exists('description', $data) ? $data['description'] : $rotation->description,
                'cycle_days' => $cycleDays,
                'status' => $status,
                'row_version' => $rotation->row_version + 1,
            ]);
            $rotation->steps()->where('day_sequence', '>', $cycleDays)->delete();

            return $rotation->fresh('steps.shift');
        }, $status !== $rotation->status || ($status === 'active' && $cycleDays !== $rotation->cycle_days));
    }

    public function addRotationStep(HrShiftRotation $rotation, int $daySequence, ?int $shiftId, ?string $notes = null): HrShiftRotationStep
    {
        return DB::transaction(function () use ($rotation, $daySequence, $shiftId, $notes): HrShiftRotationStep {
            $rotation = HrShiftRotation::query()->lockForUpdate()->findOrFail($rotation->id);

            return $this->changeRotationPattern($rotation, function () use ($rotation, $daySequence, $shiftId, $notes): HrShiftRotationStep {
                $this->assertRotationStepAllowed($rotation, $daySequence, $shiftId);
                $step = $rotation->steps()->create([
                    'tenant_id' => $rotation->tenant_id,
                    'organization_unit_id' => $rotation->organization_unit_id,
                    'day_sequence' => $daySequence,
                    'shift_id' => $shiftId,
                    'notes' => $notes,
                ]);
                $rotation->increment('row_version');

                return $step->refresh();
            }, $rotation->status === 'active');
        }, attempts: 3);
    }

    public function updateRotationStep(HrShiftRotation $rotation, HrShiftRotationStep $step, int $day, ?int $shiftId, ?string $notes): HrShiftRotationStep
    {
        return $this->changeRotationPattern($rotation, function () use ($rotation, $step, $day, $shiftId, $notes): HrShiftRotationStep {
            $this->assertRotationStepAllowed($rotation, $day, $shiftId, $step->id);
            $step->update(['day_sequence' => $day, 'shift_id' => $shiftId, 'notes' => $notes, 'row_version' => $step->row_version + 1]);
            $rotation->increment('row_version');

            return $step->fresh('shift');
        }, $rotation->status === 'active' && ($day !== $step->day_sequence || $shiftId !== $step->shift_id));
    }

    public function deleteRotationStep(HrShiftRotation $rotation, HrShiftRotationStep $step): void
    {
        $this->changeRotationPattern($rotation, function () use ($rotation, $step): void {
            $step->delete();
            $rotation->increment('row_version');
        }, $rotation->status === 'active');
    }

    /**
     * The caller holds the rotation lock throughout the pattern write.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    private function changeRotationPattern(HrShiftRotation $rotation, Closure $write, bool $affectsRoster): mixed
    {
        if (! $affectsRoster) {
            return $write();
        }

        $tenantId = (int) $rotation->tenant_id;
        $assignments = $rotation->assignments()->where('is_active', true)->orderBy('id')->lockForUpdate()
            ->get(['id', 'employee_id', 'anchor_date', 'end_date']);
        $periods = [];
        foreach ($assignments as $assignment) {
            $periods[$assignment->employee_id][] = [$assignment->anchor_date->toDateString(), $assignment->end_date?->toDateString()];
        }
        $employees = HrEmployee::query()->forTenant($tenantId)->whereKey(array_keys($periods))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $checks = $this->captureRosterCommitments($tenantId, $employees, $periods, $rotation->organization_unit_id);
        $result = $write();
        $this->assertRosterCommitments($tenantId, $checks);

        return $result;
    }

    private function assertRotationStepAllowed(HrShiftRotation $rotation, int $daySequence, ?int $shiftId, ?int $current = null): void
    {
        if ($daySequence < 1 || $daySequence > $rotation->cycle_days || $rotation->steps()->where('day_sequence', $daySequence)
            ->when($current !== null, static fn ($query) => $query->whereKeyNot($current))->exists()) {
            throw ValidationException::withMessages(['day_sequence' => 'Choose an unused day within the rotation’s cycle.']);
        }

        if ($shiftId !== null && ! HrShift::query()->forTenant((int) $rotation->tenant_id, $rotation->organization_unit_id)
            ->when($rotation->organization_unit_id === null, static fn ($query) => $query->whereNull('organization_unit_id'))
            ->whereKey($shiftId)->where('status', ShiftStatus::Active)->exists()) {
            throw ValidationException::withMessages(['shift_id' => 'Choose an active shift in the rotation’s workspace.']);
        }
    }

    public function assignRotation(
        int $tenantId,
        int $employeeId,
        int $rotationId,
        string $anchorDate,
        ?string $endDate = null,
        ?int $organizationUnitId = null,
    ): HrShiftRotationAssignment {
        return DB::transaction(function () use ($tenantId, $employeeId, $rotationId, $anchorDate, $endDate, $organizationUnitId): HrShiftRotationAssignment {
            $rotation = HrShiftRotation::query()->forTenant($tenantId, $organizationUnitId)->lockForUpdate()->findOrFail($rotationId);
            $employee = HrEmployee::query()->forTenant($tenantId, $organizationUnitId)->lockForUpdate()->findOrFail($employeeId);
            $this->assertRotationAssignmentAllowed($employee, $rotation, $anchorDate, $endDate);
            $checks = $this->captureRosterCommitments($tenantId, collect([$employeeId => $employee]), [
                $employeeId => [[$anchorDate, $endDate]],
            ], $organizationUnitId);

            $assignment = $employee->shiftRotationAssignments()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $employee->organization_unit_id,
                'shift_rotation_id' => $rotationId,
                'anchor_date' => $anchorDate,
                'end_date' => $endDate,
                'is_active' => true,
            ]);
            $this->assertRosterCommitments($tenantId, $checks);

            return $assignment->refresh();
        }, attempts: 3);
    }

    /** @param array{shift_rotation_id?: int, anchor_date?: string, end_date?: string|null, is_active?: bool} $data */
    public function changeRotationAssignment(int $tenantId, ?int $workspaceId, int $assignmentId, int $expectedVersion, array $data): ?HrShiftRotationAssignment
    {
        $reference = HrShiftRotationAssignment::query()->forTenant($tenantId, $workspaceId)->findOrFail($assignmentId);
        $rotationId = (int) ($data['shift_rotation_id'] ?? $reference->shift_rotation_id);

        return DB::transaction(function () use ($tenantId, $workspaceId, $assignmentId, $expectedVersion, $data, $reference, $rotationId): ?HrShiftRotationAssignment {
            HrShiftRotation::query()->forTenant($tenantId)->whereKey(array_unique([$reference->shift_rotation_id, $rotationId]))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $assignment = HrShiftRotationAssignment::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($assignmentId);
            if ($assignment->row_version !== $expectedVersion || $assignment->shift_rotation_id !== $reference->shift_rotation_id) {
                return null;
            }

            $anchorDate = $data['anchor_date'] ?? $assignment->anchor_date->toDateString();
            $endDate = array_key_exists('end_date', $data) ? $data['end_date'] : $assignment->end_date?->toDateString();
            $isActive = (bool) ($data['is_active'] ?? $assignment->is_active);
            $rotation = HrShiftRotation::query()->forTenant($tenantId, $isActive || isset($data['shift_rotation_id']) ? $workspaceId : null)
                ->lockForUpdate()->findOrFail($rotationId);
            $employeeQuery = HrEmployee::query()->forTenant($tenantId, $isActive ? $workspaceId : null)->lockForUpdate();
            $employee = $isActive ? $employeeQuery->findOrFail($assignment->employee_id) : $employeeQuery->find($assignment->employee_id);

            $this->assertRotationAssignmentAllowed($employee, $rotation, $anchorDate, $endDate, $isActive, $assignment->id);
            $checks = [];
            if ($employee !== null) {
                $checks = $this->captureRosterCommitments($tenantId, collect([$employee->id => $employee]), [
                    $employee->id => [[$assignment->anchor_date->toDateString(), $assignment->end_date?->toDateString()], [$anchorDate, $endDate]],
                ], $workspaceId);
            }
            $assignment->update([
                'shift_rotation_id' => $rotationId,
                'anchor_date' => $anchorDate,
                'end_date' => $endDate,
                'is_active' => $isActive,
                'row_version' => $assignment->row_version + 1,
            ]);
            $this->assertRosterCommitments($tenantId, $checks);

            return $assignment->refresh();
        }, attempts: 3);
    }

    private function assertRotationAssignmentAllowed(
        ?HrEmployee $employee,
        HrShiftRotation $rotation,
        string $anchorDate,
        ?string $endDate,
        bool $isActive = true,
        ?int $currentId = null,
    ): void {
        if ($endDate !== null && CarbonImmutable::parse($endDate)->lessThan(CarbonImmutable::parse($anchorDate))) {
            throw new InvalidArgumentException('Rotation assignment end date cannot be before anchor date.');
        }

        if (! $isActive) {
            return;
        }

        if ($employee?->status !== EmployeeStatus::Active || $rotation->status !== 'active') {
            throw new InvalidArgumentException('An active assignment requires an active employee and shift rotation.');
        }
        if (! $employee->employmentOverlaps($anchorDate, $endDate)) {
            throw new InvalidArgumentException('The rotation assignment must overlap the employee’s employment dates.');
        }

        if ($employee->shiftRotationAssignments()
            ->where('is_active', true)
            ->when($currentId !== null, fn ($query) => $query->whereKeyNot($currentId))
            ->when($endDate !== null, fn ($query) => $query->whereDate('anchor_date', '<=', $endDate))
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $anchorDate))
            ->exists()) {
            throw new InvalidArgumentException('Employee already has an active overlapping shift rotation assignment.');
        }
    }

    public function resolveShift(int $tenantId, int $employeeId, string $civilDate, ?int $ignoredReallocationId = null): ResolvedShiftData
    {
        $employee = HrEmployee::query()->where('tenant_id', $tenantId)
            ->find($employeeId, ['id', 'organization_unit_id', 'joined_date', 'resigned_date']);
        if ($employee === null || ! $employee->isEmployedOn($civilDate)) {
            return $this->outsideEmployment($civilDate);
        }

        $date = CarbonImmutable::parse($civilDate);

        // 1. Check Shift Reallocation (Cover assignment)
        $reallocation = HrShiftReallocation::query()
            ->where('tenant_id', $tenantId)
            ->when($ignoredReallocationId !== null, static fn ($query) => $query->whereKeyNot($ignoredReallocationId))
            ->where('cover_employee_id', $employeeId)
            ->whereDate('reallocation_date', $civilDate)
            ->with('shift')
            ->first();

        if ($reallocation !== null && $reallocation->shift !== null) {
            return $this->buildResolvedShift($reallocation->shift, $civilDate, 'reallocation');
        }

        // 1b. Check if employee was reallocated away (absent) on this date
        $absentReallocation = HrShiftReallocation::query()
            ->where('tenant_id', $tenantId)
            ->when($ignoredReallocationId !== null, static fn ($query) => $query->whereKeyNot($ignoredReallocationId))
            ->where('absent_employee_id', $employeeId)
            ->whereDate('reallocation_date', $civilDate)
            ->exists();

        if ($absentReallocation) {
            return new ResolvedShiftData(
                shift: null,
                shiftDate: $civilDate,
                isWorkingDay: false,
                isRestDay: false,
                isHoliday: false,
                holidayName: null,
                startTime: null,
                endTime: null,
                isOvernight: false,
                graceInMinutes: 0,
                graceOutMinutes: 0,
                resolutionSource: 'reallocation_absent',
            );
        }

        // 2. Check Approved Shift Swap
        $swapAsRequester = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->where('requester_employee_id', $employeeId)
            ->whereDate('swap_date', $civilDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->with(['targetShift', 'schedule'])
            ->first();

        if ($swapAsRequester !== null && $swapAsRequester->targetShift !== null) {
            return $this->buildResolvedShift($swapAsRequester->targetShift, $civilDate, 'swap', hours: $swapAsRequester->schedule?->targetHours());
        }

        $swapAsTarget = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->where('target_employee_id', $employeeId)
            ->whereDate('target_swap_date', $civilDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->with(['requesterShift', 'schedule'])
            ->first();

        if ($swapAsTarget !== null && $swapAsTarget->requesterShift !== null) {
            return $this->buildResolvedShift($swapAsTarget->requesterShift, $civilDate, 'swap', hours: $swapAsTarget->schedule?->requesterHours());
        }

        // 3. Check Specific-Date Override
        $specificDate = HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('assignment_type', ShiftAssignmentType::SpecificDate)
            ->whereDate('start_date', $civilDate)
            ->where('is_cancelled', false)
            ->with('shift')
            ->first();

        if ($specificDate !== null && $specificDate->shift !== null) {
            return $this->buildResolvedShift($specificDate->shift, $civilDate, 'specific_date', $specificDate);
        }

        // 4. Check Public Holiday (before date-range, rotation, and recurring schedules)
        $holiday = $this->resolveHolidayForEmployee(
            $tenantId,
            $employee->organization_unit_id,
            $civilDate,
        );

        if ($holiday !== null) {
            return new ResolvedShiftData(
                shift: null,
                shiftDate: $civilDate,
                isWorkingDay: false,
                isRestDay: false,
                isHoliday: true,
                holidayName: $holiday->name,
                startTime: null,
                endTime: null,
                isOvernight: false,
                graceInMinutes: 0,
                graceOutMinutes: 0,
                resolutionSource: 'holiday',
                holidayCompOffEligible: $holiday->is_comp_off_eligible,
                holidayOvertimeMultiplier: $holiday->overtime_multiplier,
            );
        }

        // 5. Check Date-Range Assignment
        $dateRange = HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('assignment_type', ShiftAssignmentType::DateRange)
            ->whereDate('start_date', '<=', $civilDate)
            ->whereDate('end_date', '>=', $civilDate)
            ->where('is_cancelled', false)
            ->with('shift')
            ->first();

        if ($dateRange !== null && $dateRange->shift !== null) {
            return $this->buildResolvedShift($dateRange->shift, $civilDate, 'date_range', $dateRange);
        }

        // 5b. Check Shift Rotation Assignment (only active rotations)
        $rotationAssignment = HrShiftRotationAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('is_active', true)
            ->whereDate('anchor_date', '<=', $civilDate)
            ->where(function ($q) use ($civilDate): void {
                $q->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $civilDate);
            })
            ->whereHas('rotation', static fn ($q) => $q->where('status', 'active'))
            ->with(['rotation.steps.shift'])
            ->first();

        if ($rotationAssignment !== null && $rotationAssignment->rotation !== null && $rotationAssignment->rotation->status === 'active') {
            $anchor = CarbonImmutable::parse($rotationAssignment->anchor_date);
            $dayDiff = $anchor->diffInDays($date);
            $cycleDays = max(1, (int) $rotationAssignment->rotation->cycle_days);
            $stepSequence = ($dayDiff % $cycleDays) + 1;

            $step = $rotationAssignment->rotation->steps->firstWhere('day_sequence', $stepSequence);
            if ($step !== null) {
                if ($step->shift !== null) {
                    return $this->buildResolvedShift($step->shift, $civilDate, 'rotation');
                }

                // Scheduled rest day in rotation
                return new ResolvedShiftData(
                    shift: null,
                    shiftDate: $civilDate,
                    isWorkingDay: false,
                    isRestDay: true,
                    isHoliday: false,
                    holidayName: null,
                    startTime: null,
                    endTime: null,
                    isOvernight: false,
                    graceInMinutes: 0,
                    graceOutMinutes: 0,
                    resolutionSource: 'rotation_rest',
                );
            }
        }

        // 6. Check Recurring Weekly Assignment (1=Mon ... 7=Sun)
        $dayOfWeek = (int) $date->dayOfWeekIso;
        $recurring = HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->where('employee_id', $employeeId)
            ->where('assignment_type', ShiftAssignmentType::Recurring)
            ->where('day_of_week', $dayOfWeek)
            ->where('is_cancelled', false)
            ->where(static fn ($dates) => $dates->whereNull('start_date')->orWhereDate('start_date', '<=', $civilDate))
            ->where(static fn ($dates) => $dates->whereNull('end_date')->orWhereDate('end_date', '>=', $civilDate))
            ->with('shift')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->first();

        if ($recurring !== null && $recurring->shift !== null) {
            return $this->buildResolvedShift($recurring->shift, $civilDate, 'recurring', $recurring);
        }

        // 7. Default Rest Day
        return new ResolvedShiftData(
            shift: null,
            shiftDate: $civilDate,
            isWorkingDay: false,
            isRestDay: true,
            isHoliday: false,
            holidayName: null,
            startTime: null,
            endTime: null,
            isOvernight: false,
            graceInMinutes: 0,
            graceOutMinutes: 0,
            resolutionSource: 'rest_day',
        );
    }

    /**
     * Batch-resolve shifts for a set of employees across a date range using preloaded data (no N+1 queries).
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array<string, ResolvedShiftData>>
     */
    public function resolveRosterBatch(int $tenantId, array $employeeIds, string $startDate, string $endDate): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $dates = [];
        foreach (CarbonPeriod::create($startDate, $endDate) as $day) {
            $dates[] = $day->toDateString();
        }

        return $this->resolveRosterDates($tenantId, $employeeIds, $dates);
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  list<string>  $dates
     * @param  array<int, list<string>>  $datesByEmployee
     * @return array<int, array<string, ResolvedShiftData>>
     */
    private function resolveRosterDates(int $tenantId, array $employeeIds, array $dates, array $datesByEmployee = []): array
    {
        if ($dates === []) {
            return array_fill_keys($employeeIds, []);
        }

        $startDate = min($dates);
        $endDate = max($dates);

        $allReallocations = HrShiftReallocation::query()
            ->where('tenant_id', $tenantId)
            ->where(static function ($q) use ($employeeIds): void {
                $q->whereIn('cover_employee_id', $employeeIds)
                    ->orWhereIn('absent_employee_id', $employeeIds);
            })
            ->whereDate('reallocation_date', '>=', $startDate)
            ->whereDate('reallocation_date', '<=', $endDate)
            ->with('shift')
            ->get();

        $reallocations = $allReallocations
            ->filter(static fn (HrShiftReallocation $item): bool => in_array((int) $item->cover_employee_id, $employeeIds, true))
            ->groupBy(static fn (HrShiftReallocation $item): string => $item->cover_employee_id.'|'.CarbonImmutable::parse($item->reallocation_date)->toDateString());

        $absentReallocations = $allReallocations
            ->filter(static fn (HrShiftReallocation $item): bool => in_array((int) $item->absent_employee_id, $employeeIds, true))
            ->groupBy(static fn (HrShiftReallocation $item): string => $item->absent_employee_id.'|'.CarbonImmutable::parse($item->reallocation_date)->toDateString());

        $swapsAsRequester = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('requester_employee_id', $employeeIds)
            ->whereDate('swap_date', '>=', $startDate)
            ->whereDate('swap_date', '<=', $endDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->with(['targetShift', 'schedule'])
            ->get()
            ->groupBy(static fn (HrShiftSwap $item): string => $item->requester_employee_id.'|'.CarbonImmutable::parse($item->swap_date)->toDateString());

        $swapsAsTarget = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('target_employee_id', $employeeIds)
            ->whereDate('target_swap_date', '>=', $startDate)
            ->whereDate('target_swap_date', '<=', $endDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->with(['requesterShift', 'schedule'])
            ->get()
            ->groupBy(static fn (HrShiftSwap $item): string => $item->target_employee_id.'|'.CarbonImmutable::parse($item->target_swap_date)->toDateString());

        $assignments = HrShiftAssignment::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)
            ->where('is_cancelled', false)
            ->where(static fn ($dates) => $dates->whereNull('start_date')->orWhereDate('start_date', '<=', $endDate))
            ->where(static fn ($dates) => $dates->whereNull('end_date')->orWhereDate('end_date', '>=', $startDate))
            ->with('shift')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get()
            ->groupBy('employee_id');

        $rotationAssignments = HrShiftRotationAssignment::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)
            ->where('is_active', true)
            ->whereDate('anchor_date', '<=', $endDate)
            ->where(static function ($q) use ($startDate): void {
                $q->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $startDate);
            })
            ->whereHas('rotation', static fn ($q) => $q->where('status', 'active'))
            ->with(['rotation.steps.shift'])
            ->get()
            ->groupBy('employee_id');

        $employees = HrEmployee::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $employeeIds)
            ->get(['id', 'organization_unit_id', 'joined_date', 'resigned_date'])->keyBy('id');

        $years = array_unique(array_map(static fn (string $date): int => (int) substr($date, 0, 4), $dates));

        $calendars = HrHolidayCalendar::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('calendar_year', $years)
            ->get();

        $holidaysByCalendarAndDate = $calendars->isEmpty()
            ? collect()
            : HrHoliday::query()
                ->where('tenant_id', $tenantId)
                ->whereIn('calendar_id', $calendars->pluck('id')->all())
                ->whereDate('holiday_date', '>=', $startDate)
                ->whereDate('holiday_date', '<=', $endDate)
                ->get()
                ->keyBy(static fn (HrHoliday $holiday): string => $holiday->calendar_id.'|'.CarbonImmutable::parse($holiday->holiday_date)->toDateString());

        $resolvedByEmployee = [];

        foreach ($employeeIds as $employeeId) {
            $empAssignments = $assignments->get($employeeId, collect());
            $empRotations = $rotationAssignments->get($employeeId, collect());
            $employee = $employees->get($employeeId);
            $empOrgUnitIdInt = $employee?->organization_unit_id;
            $empDays = [];

            foreach ($datesByEmployee[$employeeId] ?? $dates as $civilDate) {
                if ($employee === null || ! $employee->isEmployedOn($civilDate)) {
                    $empDays[$civilDate] = $this->outsideEmployment($civilDate);

                    continue;
                }

                $key = $employeeId.'|'.$civilDate;
                $date = CarbonImmutable::parse($civilDate);

                // 1. Shift Reallocation (Cover or Absent)
                $reallocation = $reallocations->get($key)?->first();
                if ($reallocation !== null && $reallocation->shift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($reallocation->shift, $civilDate, 'reallocation');

                    continue;
                }

                if ($absentReallocations->has($key)) {
                    $empDays[$civilDate] = new ResolvedShiftData(
                        shift: null,
                        shiftDate: $civilDate,
                        isWorkingDay: false,
                        isRestDay: false,
                        isHoliday: false,
                        holidayName: null,
                        startTime: null,
                        endTime: null,
                        isOvernight: false,
                        graceInMinutes: 0,
                        graceOutMinutes: 0,
                        resolutionSource: 'reallocation_absent',
                    );

                    continue;
                }

                // 2. Approved Shift Swap
                $swapReq = $swapsAsRequester->get($key)?->first();
                if ($swapReq !== null && $swapReq->targetShift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($swapReq->targetShift, $civilDate, 'swap', hours: $swapReq->schedule?->targetHours());

                    continue;
                }

                $swapTgt = $swapsAsTarget->get($key)?->first();
                if ($swapTgt !== null && $swapTgt->requesterShift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($swapTgt->requesterShift, $civilDate, 'swap', hours: $swapTgt->schedule?->requesterHours());

                    continue;
                }

                // 3. Specific-Date Override
                $specificDate = $empAssignments->first(static fn (HrShiftAssignment $a): bool => $a->assignment_type === ShiftAssignmentType::SpecificDate
                    && $a->start_date !== null
                    && CarbonImmutable::parse($a->start_date)->toDateString() === $civilDate);
                if ($specificDate !== null && $specificDate->shift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($specificDate->shift, $civilDate, 'specific_date', $specificDate);

                    continue;
                }

                // 4. Public Holiday (scoped to employee org-unit calendar or default calendar)
                $calendarId = $this->resolveCalendarIdForYear($calendars, $empOrgUnitIdInt, $date->year);
                $holiday = $calendarId !== null ? $holidaysByCalendarAndDate->get($calendarId.'|'.$civilDate) : null;
                if ($holiday !== null) {
                    $empDays[$civilDate] = new ResolvedShiftData(
                        shift: null,
                        shiftDate: $civilDate,
                        isWorkingDay: false,
                        isRestDay: false,
                        isHoliday: true,
                        holidayName: $holiday->name,
                        startTime: null,
                        endTime: null,
                        isOvernight: false,
                        graceInMinutes: 0,
                        graceOutMinutes: 0,
                        resolutionSource: 'holiday',
                        holidayCompOffEligible: $holiday->is_comp_off_eligible,
                        holidayOvertimeMultiplier: $holiday->overtime_multiplier,
                    );

                    continue;
                }

                // 5. Date-Range Assignment
                $dateRange = $empAssignments->first(static fn (HrShiftAssignment $a): bool => $a->assignment_type === ShiftAssignmentType::DateRange
                    && $a->start_date !== null
                    && $a->end_date !== null
                    && CarbonImmutable::parse($a->start_date)->toDateString() <= $civilDate
                    && CarbonImmutable::parse($a->end_date)->toDateString() >= $civilDate);
                if ($dateRange !== null && $dateRange->shift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($dateRange->shift, $civilDate, 'date_range', $dateRange);

                    continue;
                }

                // 5b. Shift Rotation Assignment (only active rotations)
                $rotationAssignment = $empRotations->first(static fn (HrShiftRotationAssignment $r): bool => $r->rotation !== null
                    && $r->rotation->status === 'active'
                    && CarbonImmutable::parse($r->anchor_date)->toDateString() <= $civilDate
                    && ($r->end_date === null || CarbonImmutable::parse($r->end_date)->toDateString() >= $civilDate));
                if ($rotationAssignment !== null && $rotationAssignment->rotation !== null) {
                    $anchor = CarbonImmutable::parse($rotationAssignment->anchor_date);
                    $dayDiff = $anchor->diffInDays($date);
                    $cycleDays = max(1, (int) $rotationAssignment->rotation->cycle_days);
                    $stepSequence = ($dayDiff % $cycleDays) + 1;

                    $step = $rotationAssignment->rotation->steps->firstWhere('day_sequence', $stepSequence);
                    if ($step !== null) {
                        if ($step->shift !== null) {
                            $empDays[$civilDate] = $this->buildResolvedShift($step->shift, $civilDate, 'rotation');

                            continue;
                        }

                        $empDays[$civilDate] = new ResolvedShiftData(
                            shift: null,
                            shiftDate: $civilDate,
                            isWorkingDay: false,
                            isRestDay: true,
                            isHoliday: false,
                            holidayName: null,
                            startTime: null,
                            endTime: null,
                            isOvernight: false,
                            graceInMinutes: 0,
                            graceOutMinutes: 0,
                            resolutionSource: 'rotation_rest',
                        );

                        continue;
                    }
                }

                // 6. Recurring Weekly Assignment (1=Mon ... 7=Sun)
                $dayOfWeek = (int) $date->dayOfWeekIso;
                $recurring = $empAssignments->first(static fn (HrShiftAssignment $a): bool => $a->assignment_type === ShiftAssignmentType::Recurring
                    && (int) $a->day_of_week === $dayOfWeek
                    && ($a->start_date === null || $a->start_date->toDateString() <= $civilDate)
                    && ($a->end_date === null || $a->end_date->toDateString() >= $civilDate));
                if ($recurring !== null && $recurring->shift !== null) {
                    $empDays[$civilDate] = $this->buildResolvedShift($recurring->shift, $civilDate, 'recurring', $recurring);

                    continue;
                }

                // 7. Default Rest Day
                $empDays[$civilDate] = new ResolvedShiftData(
                    shift: null,
                    shiftDate: $civilDate,
                    isWorkingDay: false,
                    isRestDay: true,
                    isHoliday: false,
                    holidayName: null,
                    startTime: null,
                    endTime: null,
                    isOvernight: false,
                    graceInMinutes: 0,
                    graceOutMinutes: 0,
                    resolutionSource: 'rest_day',
                );
            }

            $resolvedByEmployee[$employeeId] = $empDays;
        }

        return $resolvedByEmployee;
    }

    private function outsideEmployment(string $civilDate): ResolvedShiftData
    {
        return new ResolvedShiftData(
            shift: null,
            shiftDate: $civilDate,
            isWorkingDay: false,
            isRestDay: false,
            isHoliday: false,
            holidayName: null,
            startTime: null,
            endTime: null,
            isOvernight: false,
            graceInMinutes: 0,
            graceOutMinutes: 0,
            resolutionSource: 'outside_employment',
        );
    }

    private function buildResolvedShift(
        HrShift $shift,
        string $civilDate,
        string $source,
        ?HrShiftAssignment $assignment = null,
        ?ShiftHoursData $hours = null,
    ): ResolvedShiftData {
        $startTime = $hours?->startTime ?? (($assignment !== null && $assignment->is_custom_timing && $assignment->custom_start_time !== null)
            ? (string) $assignment->custom_start_time
            : (string) $shift->start_time);

        $endTime = $hours?->endTime ?? (($assignment !== null && $assignment->is_custom_timing && $assignment->custom_end_time !== null)
            ? (string) $assignment->custom_end_time
            : (string) $shift->end_time);

        $overnight = $hours?->isOvernight ?? HrShift::endsOnFollowingDay($startTime, $endTime, ! $assignment?->is_custom_timing && $shift->is_overnight);

        return new ResolvedShiftData(
            shift: $shift,
            shiftDate: $civilDate,
            isWorkingDay: true,
            isRestDay: false,
            isHoliday: false,
            holidayName: null,
            startTime: $startTime,
            endTime: $endTime,
            isOvernight: $overnight,
            graceInMinutes: (int) $shift->grace_in_minutes,
            graceOutMinutes: (int) $shift->grace_out_minutes,
            resolutionSource: $source,
        );
    }

    private function resolveHolidayForEmployee(int $tenantId, ?int $orgUnitId, string $civilDate): ?HrHoliday
    {
        $year = CarbonImmutable::parse($civilDate)->year;
        $calendars = HrHolidayCalendar::query()
            ->where('tenant_id', $tenantId)
            ->where('calendar_year', $year)
            ->get();

        $calendarId = $this->resolveCalendarIdForYear($calendars, $orgUnitId, $year);
        if ($calendarId === null) {
            return null;
        }

        return HrHoliday::query()
            ->where('tenant_id', $tenantId)
            ->where('calendar_id', $calendarId)
            ->whereDate('holiday_date', $civilDate)
            ->first();
    }

    /**
     * @param  Collection<int, HrHolidayCalendar>  $calendars
     */
    private function resolveCalendarIdForYear(Collection $calendars, ?int $orgUnitId, int $year): ?int
    {
        $yearCalendars = $calendars->where('calendar_year', $year);
        if ($yearCalendars->isEmpty()) {
            return null;
        }

        if ($orgUnitId !== null) {
            $orgCalendar = $yearCalendars
                ->where('organization_unit_id', $orgUnitId)
                ->sortByDesc('is_default')
                ->first();

            if ($orgCalendar !== null) {
                return (int) $orgCalendar->id;
            }
        }

        $defaultCalendar = $yearCalendars->whereNull('organization_unit_id')->where('is_default', true)->first();

        return $defaultCalendar !== null ? (int) $defaultCalendar->id : null;
    }
}

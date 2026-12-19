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
use Generator;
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
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\ShiftAssignmentType;
use Modules\Hr\Enums\ShiftStatus;
use Modules\Hr\Enums\ShiftSwapStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrFinalizedRosterDay;
use Modules\Hr\Models\HrHoliday;
use Modules\Hr\Models\HrHolidayCalendar;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrShift;
use Modules\Hr\Models\HrShiftAssignment;
use Modules\Hr\Models\HrShiftBreak;
use Modules\Hr\Models\HrShiftReallocation;
use Modules\Hr\Models\HrShiftRotation;
use Modules\Hr\Models\HrShiftRotationAssignment;
use Modules\Hr\Models\HrShiftRotationStep;
use Modules\Hr\Models\HrShiftSwap;

final class ShiftRosterService
{
    private const COMMITMENT_BATCH_SIZE = 50;

    private const COMMITMENT_BATCH_DAYS = 5000;

    private const SHIFT_ATTENDANCE_POLICY = [
        'grace_in_minutes', 'grace_out_minutes', 'half_day_threshold_minutes', 'full_day_threshold_minutes',
        'is_break_paid', 'auto_deduct_break', 'auto_deduct_break_minutes', 'auto_deduct_threshold_minutes', 'is_flexible',
    ];

    public function __construct(
        private readonly TimezoneResolverInterface $timezones,
        private readonly OrdinaryRosterDates $ordinaryDates,
        private readonly AttendancePeriodService $attendancePeriods,
        private readonly FinalizedRosterService $finalizedRoster,
    ) {}

    public function createShift(int $tenantId, ShiftData $data): HrShift
    {
        return HrShift::query()->create([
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
        ])->refresh();
    }

    public function updateShift(HrShift $shift, ShiftData $data): HrShift
    {
        $fields = [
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
        ];

        return DB::transaction(function () use ($shift, $data, $fields): HrShift {
            $currentHours = new ShiftHoursData($shift->start_time, $shift->end_time, $shift->ends_next_day);
            $newHours = new ShiftHoursData($data->startTime, $data->endTime,
                HrShift::endsOnFollowingDay($data->startTime, $data->endTime, $data->isOvernight));
            $tenantId = (int) $shift->tenant_id;
            $hoursChanged = $currentHours != $newHours;
            $policy = $shift->only(self::SHIFT_ATTENDANCE_POLICY);
            $policyChanged = $policy !== array_replace($policy, array_intersect_key($fields, $policy));
            $checks = [];
            $attendance = [];
            if ($hoursChanged || $policyChanged) {
                $this->attendancePeriods->lockForAttendanceWrite($tenantId);
                $employees = $this->employeesUsingShift($shift, includeFixedHours: $policyChanged);
                $periods = array_fill_keys($employees->modelKeys(), [[null, null]]);
                $checks = $hoursChanged ? $this->captureRosterCommitments($tenantId, $employees, $periods, $shift->organization_unit_id) : [];
                $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$shift->organization_unit_id]);
            }
            $shift->update($fields);
            $this->assertRosterCommitments($tenantId, $checks);
            $this->reconcileRosterAttendance($tenantId, $attendance);

            return $shift->refresh();
        });
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, HrEmployee> */
    private function employeesUsingShift(HrShift $shift, bool $includeFixedHours): Collection
    {
        $shiftId = $shift->id;
        $tenantId = (int) $shift->tenant_id;

        return HrEmployee::query()->forTenant($tenantId)->where(static fn ($affected) => $affected
            ->whereHas('shiftAssignments', static fn ($assignments) => $assignments->where('shift_id', $shiftId)
                ->where('is_cancelled', false)
                ->when(! $includeFixedHours, static fn ($assignments) => $assignments->where(static fn ($timing) => $timing
                    ->where('is_custom_timing', false)->orWhereNull('custom_start_time')->orWhereNull('custom_end_time'))))
            ->orWhereHas('shiftRotationAssignments', static fn ($assignments) => $assignments->where('is_active', true)
                ->whereHas('rotation', static fn ($rotations) => $rotations->where('status', 'active')->whereRelation('steps', 'shift_id', $shiftId)))
            ->orWhereRelation('coverShiftReallocations', 'shift_id', $shiftId)
            ->orWhereHas('requestedShiftSwaps', static fn ($swaps) => $swaps->where('status', ShiftSwapStatus::ManagerApproved)->effectiveForSide(true)
                ->where('target_shift_id', $shiftId)->when(! $includeFixedHours, static fn ($swaps) => $swaps->whereDoesntHave('schedule')))
            ->orWhereHas('receivedShiftSwaps', static fn ($swaps) => $swaps->where('status', ShiftSwapStatus::ManagerApproved)->effectiveForSide(false)
                ->where('requester_shift_id', $shiftId)->when(! $includeFixedHours, static fn ($swaps) => $swaps->whereDoesntHave('schedule'))))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * The caller holds the shift lock and writes its break rule in the same transaction.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public function changeShiftBreakRoster(HrShift $shift, ?int $workspaceId, Closure $write): mixed
    {
        $this->attendancePeriods->lockForAttendanceWrite($shift->tenant_id);
        $employees = $this->employeesUsingShift($shift, includeFixedHours: true);
        $periods = array_fill_keys($employees->modelKeys(), [[null, null]]);
        $attendance = $this->captureRosterAttendance($shift->tenant_id, $employees, $periods, [$workspaceId], $shift);
        $result = $write();
        $this->reconcileRosterAttendance($shift->tenant_id, $attendance, $shift);

        return $result;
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
        $this->attendancePeriods->lockForAttendanceWrite($tenantId);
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
            ->sharedLock()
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
        $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$assignment?->organization_unit_id, $fields['organization_unit_id']]);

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
        $this->reconcileRosterAttendance($tenantId, $attendance);

        return $assignment->refresh();
    }

    public function cancelAssignment(HrShiftAssignment $assignment, string $reason): HrShiftAssignment
    {
        return DB::transaction(function () use ($assignment, $reason): HrShiftAssignment {
            if ($assignment->is_cancelled) {
                throw new InvalidArgumentException('Shift assignment is already cancelled.');
            }

            $tenantId = (int) $assignment->tenant_id;
            $this->attendancePeriods->lockForAttendanceWrite($tenantId);
            $employees = $assignment->employee()->lockForUpdate()->get()->keyBy('id');
            $periods = [
                $assignment->employee_id => [$this->assignmentPeriod($assignment)],
            ];
            $checks = $this->captureRosterCommitments($tenantId, $employees, $periods, $assignment->organization_unit_id);
            $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$assignment->organization_unit_id]);

            $assignment->update([
                'row_version' => $assignment->row_version + 1,
                'is_cancelled' => true,
                'cancellation_reason' => $reason,
            ]);
            $this->assertRosterCommitments($tenantId, $checks);
            $this->reconcileRosterAttendance($tenantId, $attendance);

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
     * @param  array<int, array<int, array{string, ?string, int}|null>>  $rotationChanges
     * @return array<int, array{timezone: string, pairs: array<string, string>, days: list<string>, repeats: list<array{string, ?string, int, int}>, overlaps: array<string, array{string, CarbonImmutable, CarbonImmutable}>, workspaceOverlaps?: array<string, array{string, CarbonImmutable, CarbonImmutable}>}>
     */
    private function captureRosterCommitments(int $tenantId, Collection $employees, array $periods, ?int $workspaceId, array $rotationChanges = [], bool $replacingDatedShifts = false): array
    {
        $checks = [];
        foreach ($employees->chunk(self::COMMITMENT_BATCH_SIZE) as $employeesBatch) {
            $dates = $this->commitmentDates($tenantId, $employeesBatch, $periods, $workspaceId, $rotationChanges);
            foreach ($this->commitmentBatches($dates) as $batch) {
                $roster = $this->commitmentRoster($tenantId, $batch);
                foreach ($batch as $employeeId => $check) {
                    $check['overlaps'] = $this->rosterCommitmentOverlaps($roster[$employeeId], $check['pairs'], $check['timezone'], $replacingDatedShifts ? 'UTC' : null);
                    if ($replacingDatedShifts) {
                        // The replacement can change the type of shift that governs the comparison clock.
                        $check['workspaceOverlaps'] = $this->rosterCommitmentOverlaps($roster[$employeeId], $check['pairs'], $check['timezone'], $check['timezone']);
                    }
                    $checks[$employeeId] = $check;
                }
            }
        }

        return $checks;
    }

    /**
     * @param  Collection<int, HrEmployee>  $employees
     * @param  array<int, list<array{?string, ?string}>>  $periods
     * @param  array<int, array<int, array{string, ?string, int}|null>>  $rotationChanges
     * @return array<int, array{timezone: string, pairs: array<string, string>, days: list<string>, repeats: list<array{string, ?string, int, int}>}>
     */
    private function commitmentDates(int $tenantId, Collection $employees, array $periods, ?int $workspaceId, array $rotationChanges): array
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
            [HrShiftSwap::query()->where('status', ShiftSwapStatus::ManagerApproved)->effectiveForSide(true), 'requester_employee_id', 'swap_date'],
            [HrShiftSwap::query()->where('status', ShiftSwapStatus::ManagerApproved)->effectiveForSide(false), 'target_employee_id', 'target_swap_date'],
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
        foreach ($employees as $employee) {
            $employeeId = $employee->id;
            $pairs = $pairsByEmployee[$employeeId] ?? [];
            $organizationId = $employee->organization_unit_id ?? $workspaceId;
            $sample = $this->ordinaryDates->sample($employee, $periods[$employeeId], $pairs,
                $this->timezones->today($tenantId, $organizationId), $rotationChanges[$employeeId] ?? []);
            $pairs += $sample['pairs'];
            if ($pairs === []) {
                continue;
            }

            ksort($pairs);
            $checks[$employeeId] = [
                'timezone' => $this->timezones->resolve($tenantId, $organizationId),
                'pairs' => $pairs,
                'days' => array_values(array_unique([...array_keys($pairs), ...array_values($pairs)])),
                'repeats' => $sample['repeats'],
            ];
        }

        return $checks;
    }

    /**
     * The caller holds the tenant lock and writes the calendar in the same transaction.
     * Calendar selection can replace a vacation date with the underlying work schedule.
     *
     * @template T
     *
     * @param  list<int>  $years
     * @param  Closure(): T  $write
     * @return T
     */
    public function changeHolidayCalendarRoster(int $tenantId, ?int $organizationId, array $years, Closure $write): mixed
    {
        $dates = HrHoliday::query()->forTenant($tenantId, $organizationId)
            ->whereHas('calendar', static fn ($calendar) => $calendar->forTenant($tenantId, $organizationId)->whereIn('calendar_year', $years)
                ->when($organizationId === null, static fn ($query) => $query->whereNull('organization_unit_id')))
            ->orderBy('id')->sharedLock()->get(['holiday_date'])
            ->map(static fn (HrHoliday $holiday): string => $holiday->holiday_date->toDateString())->unique()->values()->all();

        return $this->changeHolidayRoster($tenantId, $organizationId, $dates, $write);
    }

    /**
     * The caller holds the tenant lock and writes the holiday in the same transaction.
     *
     * @template T
     *
     * @param  list<string>  $dates
     * @param  Closure(): T  $write
     * @return T
     */
    public function changeHolidayRoster(int $tenantId, ?int $organizationId, array $dates, Closure $write): mixed
    {
        if ($dates === []) {
            return $write();
        }

        $employees = HrEmployee::query()->forTenant($tenantId)
            ->when($organizationId !== null, static fn ($query) => $query->where('organization_unit_id', $organizationId))
            ->employedDuring(min($dates), max($dates))->orderBy('id')->lockForUpdate()->get();
        $periods = array_fill_keys($employees->modelKeys(), array_map(static fn (string $date): array => [$date, $date], $dates));
        $checks = $this->captureRosterCommitments($tenantId, $employees, $periods, $organizationId);
        $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$organizationId]);
        $result = $write();
        $this->assertRosterCommitments($tenantId, $checks);
        $this->reconcileRosterAttendance($tenantId, $attendance);

        return $result;
    }

    /**
     * The caller holds the employee lock and saves the proposed attributes in the same transaction.
     *
     * @param  Closure(): mixed  $write
     */
    public function changeEmploymentRoster(HrEmployee $employee, Closure $write): void
    {
        if (! $employee->isDirty(['joined_date', 'resigned_date', 'organization_unit_id', 'department_id', 'status'])) {
            $write();

            return;
        }

        $priorProfile = $employee->newFromBuilder($employee->getRawOriginal());
        $tenantId = $employee->tenant_id;
        $this->finalizedRoster->preserveBeforeProfileChange($priorProfile, $employee,
            fn (array $dates): array => $this->resolveRosterDates($tenantId, [$employee->id], $dates)[$employee->id]);

        $periods = [];
        if ($employee->isDirty('joined_date')) {
            $previous = $employee->getOriginal('joined_date');
            $proposed = $employee->joined_date;
            if ($previous !== null && ($proposed === null || $proposed->lt($previous))) {
                $periods['joined_date'] = [$proposed?->toDateString(), $previous->subDay()->toDateString()];
            }
        }

        if ($employee->isDirty('resigned_date')) {
            $previous = $employee->getOriginal('resigned_date');
            $proposed = $employee->resigned_date;
            if ($previous !== null && ($proposed === null || $proposed->gt($previous))) {
                $periods['resigned_date'] = [$previous->addDay()->toDateString(), $proposed?->toDateString()];
            }
        }
        if ($employee->isDirty('organization_unit_id')) {
            $periods['organization_unit_id'] = [null, null];
        }

        $checks = [];
        foreach ($periods as $field => $period) {
            // Sample the proposed employment span. The roster still reads the stored employee for the baseline.
            $checks[$field] = $this->captureRosterCommitments($employee->tenant_id, collect([$employee]),
                [$employee->id => [$period]], $employee->organization_unit_id);
        }

        $attendancePeriods = $this->employmentAttendancePeriods($priorProfile, $employee);
        $attendance = $attendancePeriods === [] ? [] : $this->captureRosterAttendance($tenantId, collect([$priorProfile]),
            [$employee->id => $attendancePeriods], [$priorProfile->organization_unit_id, $employee->organization_unit_id]);
        $write();
        foreach ($checks as $field => $check) {
            $this->assertRosterCommitments($employee->tenant_id, $check, $field);
        }
        $this->reconcileRosterAttendance($tenantId, $attendance, preserveManualCorrections: true);
    }

    /** @return list<array{?string, ?string}> */
    private function employmentAttendancePeriods(HrEmployee $previous, HrEmployee $proposed): array
    {
        if ($proposed->isDirty('organization_unit_id')) {
            return [[null, null]];
        }

        $periods = [];
        if ($proposed->isDirty('joined_date')) {
            $dates = array_values(array_filter([$previous->joined_date, $proposed->joined_date]));
            $periods[] = [count($dates) === 2 ? min($dates)->toDateString() : null, max($dates)->subDay()->toDateString()];
        }
        if ($proposed->isDirty('resigned_date')) {
            $dates = array_values(array_filter([$previous->resigned_date, $proposed->resigned_date]));
            $periods[] = [min($dates)->addDay()->toDateString(), count($dates) === 2 ? max($dates)->toDateString() : null];
        }

        return $periods;
    }

    /** @param array<int, array{timezone: string, pairs: array<string, string>, days: list<string>, repeats: list<array{string, ?string, int, int}>, overlaps: array<string, array{string, CarbonImmutable, CarbonImmutable}>, workspaceOverlaps?: array<string, array{string, CarbonImmutable, CarbonImmutable}>}> $checks */
    private function assertRosterCommitments(int $tenantId, array $checks, string $errorField = 'schedule'): void
    {
        foreach ($this->commitmentBatches($checks) as $batch) {
            $roster = $this->commitmentRoster($tenantId, $batch);
            foreach ($batch as $employeeId => $check) {
                $proposed = $this->rosterCommitmentOverlaps($roster[$employeeId], $check['pairs'], $check['timezone']);
                foreach ($proposed as $day => [$kind, $start, $end]) {
                    $baseline = $kind === 'scheduled shift' ? $check['overlaps'] : ($check['workspaceOverlaps'] ?? $check['overlaps']);
                    $previous = $baseline[$day] ?? null;
                    if ($previous === null || $start->lessThan($previous[1]) || $end->greaterThan($previous[2])) {
                        $this->rejectRosterOverlap($kind, $day, $check['pairs'][$day], $errorField);
                    }
                }
                foreach ($check['repeats'] as $segment) {
                    $conflict = $this->ordinaryDates->repeatedConflict($segment, $check['overlaps'], $proposed);
                    if ($conflict !== null) {
                        $this->rejectRosterOverlap('scheduled shift', $conflict->toDateString(), $conflict->addDay()->toDateString(), $errorField);
                    }
                }
            }
        }
    }

    private function rejectRosterOverlap(string $kind, string $day, string $followingDay, string $errorField): never
    {
        throw ValidationException::withMessages([
            $errorField => "The roster change would overlap a {$kind} across {$day} and {$followingDay}.",
        ]);
    }

    /**
     * @template T of array{days: list<string>, ...}
     *
     * @param  array<int, T>  $checks
     * @return Generator<int, array<int, T>>
     */
    private function commitmentBatches(array $checks): Generator
    {
        $batch = [];
        $days = 0;
        foreach ($checks as $employeeId => $check) {
            $employeeDays = count($check['days']);
            if ($batch !== [] && (count($batch) === self::COMMITMENT_BATCH_SIZE || $days + $employeeDays > self::COMMITMENT_BATCH_DAYS)) {
                yield $batch;
                $batch = [];
                $days = 0;
            }
            $batch[$employeeId] = $check;
            $days += $employeeDays;
        }
        if ($batch !== []) {
            yield $batch;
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
     * @param  Collection<int, HrEmployee>  $employees
     * @param  array<int, list<array{?string, ?string}>>  $periods
     * @param  list<?int>  $workspaces
     * @return array<int, array{days: list<string>, protected: array<string, bool>, workspaces: array<string, ?int>, schedule: array<string, array>}>
     */
    private function captureRosterAttendance(int $tenantId, Collection $employees, array $periods, array $workspaces, ?HrShift $breakShift = null): array
    {
        $checks = $this->attendancePeriods->rosterAttendanceDays($tenantId, $employees, $periods, $workspaces);
        $breaks = $this->shiftBreakPolicies($breakShift, $checks);
        foreach ($this->commitmentBatches($checks) as $batch) {
            foreach ($this->commitmentRoster($tenantId, $batch) as $employeeId => $roster) {
                foreach ($roster as $date => $shift) {
                    $workspace = $batch[$employeeId]['workspaces'][$date];
                    $checks[$employeeId]['schedule'][$date] = $this->attendanceSchedule($shift, $breakShift, $breaks[$workspace ?? 0] ?? []);
                }
            }
        }

        return $checks;
    }

    /** @param array<int, array{days: list<string>, protected: array<string, bool>, workspaces: array<string, ?int>, schedule: array<string, array>}> $checks */
    private function reconcileRosterAttendance(int $tenantId, array $checks, ?HrShift $breakShift = null, bool $preserveManualCorrections = false): void
    {
        $breaks = $this->shiftBreakPolicies($breakShift, $checks);
        $refresh = [];
        foreach ($this->commitmentBatches($checks) as $batch) {
            foreach ($this->commitmentRoster($tenantId, $batch) as $employeeId => $roster) {
                foreach ($roster as $date => $shift) {
                    $before = $batch[$employeeId]['schedule'][$date];
                    $workspace = $batch[$employeeId]['workspaces'][$date];
                    $after = $this->attendanceSchedule($shift, $breakShift, $breaks[$workspace ?? 0] ?? []);
                    if ($before === $after) {
                        continue;
                    }
                    $protected = $batch[$employeeId]['protected'][$date] ?? null;
                    if ($protected === false && $preserveManualCorrections) {
                        continue;
                    }
                    if ($protected === true || ($protected === false && $before['shift'] !== $after['shift'])) {
                        $detail = $protected ? "Attendance for {$date} is finalized." : "Attendance for {$date} has an approved manual correction.";
                        throw ValidationException::withMessages(['schedule' => "{$detail} Its scheduled shift cannot be changed."]);
                    }
                    // The source label alone does not change calculated attendance.
                    if ($before['shift'] !== $after['shift']) {
                        $refresh[$employeeId][] = $date;
                    }
                }
            }
        }

        if ($refresh !== []) {
            // The attendance engine uses this service to resolve the saved schedule.
            $engine = app(AttendanceCalculationEngine::class);
            foreach ($refresh as $employeeId => $dates) {
                foreach ($dates as $date) {
                    $engine->recalculateDailyRecord($tenantId, $employeeId, $date);
                }
            }
        }
    }

    /**
     * @param  array<int, array{workspaces: array<string, ?int>, ...}>  $checks
     * @return array<int, list<array{string, ?string, ?string, int, bool, bool}>>
     */
    private function shiftBreakPolicies(?HrShift $shift, array $checks): array
    {
        if ($shift === null || $checks === []) {
            return [];
        }

        $workspaces = array_unique(array_merge(...array_map('array_values', array_column($checks, 'workspaces'))), SORT_REGULAR);
        $breaks = $shift->breaks()->orderBy('id')->get();
        $policies = [];
        foreach ($workspaces as $workspace) {
            $policies[$workspace ?? 0] = $breaks->filter(static fn (HrShiftBreak $break): bool => $break->organization_unit_id === null
                || $break->organization_unit_id === $workspace)->map->attendancePolicy()->values()->all();
        }

        return $policies;
    }

    /**
     * @param  list<array{string, ?string, ?string, int, bool, bool}>  $breaks
     * @return array{source: string, shift: array}
     */
    private function attendanceSchedule(ResolvedShiftData $shift, ?HrShift $breakShift, array $breaks): array
    {
        $hours = $shift->hours();

        return [
            'source' => $shift->resolutionSource,
            'shift' => [
                $shift->shift?->id, $hours?->startTime, $hours?->endTime, $shift->isOvernight,
                $shift->isWorkingDay, $shift->isRestDay, $shift->isHoliday,
                $shift->shift?->only(self::SHIFT_ATTENDANCE_POLICY),
                $shift->shift?->id === $breakShift?->id ? $breaks : [],
                $shift->holidayCompOffEligible, $shift->holidayOvertimeMultiplier,
            ],
        ];
    }

    /**
     * @param  array<string, ResolvedShiftData>  $roster
     * @param  array<string, string>  $pairs
     * @return array<string, array{string, CarbonImmutable, CarbonImmutable}>
     */
    private function rosterCommitmentOverlaps(array $roster, array $pairs, string $timezone, ?string $comparisonTimezone = null): array
    {
        $overlaps = [];
        foreach ($pairs as $date => $followingDate) {
            $left = $roster[$date];
            $right = $roster[$followingDate];
            $sources = [$left->resolutionSource, $right->resolutionSource];
            $kind = match (true) {
                in_array('reallocation', $sources, true) => 'cover shift',
                in_array('swap', $sources, true) => 'shift swap',
                default => 'scheduled shift',
            };
            if (! $left->isOvernight) {
                continue;
            }

            // Compare both shifts as actual instants when one retains its original workspace timezone.
            $retainsTimezone = $left->scheduleTimezone !== null || $right->scheduleTimezone !== null;
            $comparisonZone = $retainsTimezone ? $timezone : ($comparisonTimezone ?? ($kind === 'scheduled shift' ? 'UTC' : $timezone));
            $leftStart = $left->scheduledStart($comparisonZone);
            $leftEnd = $left->scheduledEnd($comparisonZone);
            $rightStart = $right->scheduledStart($comparisonZone);
            $rightEnd = $right->scheduledEnd($comparisonZone);
            if ($leftStart === null || $leftEnd === null || $rightStart === null || $rightEnd === null) {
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

        $this->attendancePeriods->lockForAttendanceWrite($tenantId);
        $employees = $this->lockSwapEmployees($tenantId, $data->requesterEmployeeId, $data->targetEmployeeId, $data->organizationUnitId);
        if ($requesterUserId !== null && $employees->firstWhere('id', $data->requesterEmployeeId)?->user_id !== $requesterUserId) {
            throw new AuthorizationException('You can only request shift swaps for your own employee record.');
        }
        $this->assertSwapAttendanceIsOpen($tenantId, $data->organizationUnitId, [
            $data->requesterEmployeeId => $data->swapDate,
            $data->targetEmployeeId => $data->targetSwapDate,
        ]);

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

        $tenantId = (int) $swap->tenant_id;
        $attendance = [];
        if ($approve) {
            $this->attendancePeriods->lockForAttendanceWrite($tenantId);
            $employees = $this->lockSwapEmployees($tenantId, $swap->requester_employee_id, $swap->target_employee_id, $swap->organization_unit_id);
            $dates = [
                $swap->requester_employee_id => $swap->swap_date->toDateString(),
                $swap->target_employee_id => $swap->target_swap_date->toDateString(),
            ];
            $this->assertSwapAttendanceIsOpen($tenantId, $swap->organization_unit_id, $dates);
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
            $periods = array_map(static fn (string $date): array => [[$date, $date]], $dates);
            $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$swap->organization_unit_id]);
        }

        $swap->update([
            'row_version' => $swap->row_version + 1,
            'status' => $approve ? ShiftSwapStatus::ManagerApproved : ShiftSwapStatus::ManagerRejected,
            'manager_actioned_by' => $managerUserId,
            'manager_actioned_at' => now(),
            'manager_notes' => $notes,
        ]);
        $this->reconcileRosterAttendance($tenantId, $attendance);

        return $swap->refresh();
    }

    /** @param array<int, string> $dates */
    private function assertSwapAttendanceIsOpen(int $tenantId, ?int $workspaceId, array $dates): void
    {
        $days = $this->swapAttendanceDays($workspaceId, $dates);
        $protected = $this->attendancePeriods->protectedRosterDays($tenantId, $days, locking: true);
        if ($protected !== []) {
            $date = $days[array_key_first($protected)]['date'];
            throw ValidationException::withMessages(['schedule' => "Attendance for {$date} is finalized. A shift swap requires open attendance on both dates."]);
        }
    }

    /**
     * @param  Collection<int, HrShiftSwap>  $swaps
     * @return array<int, true>
     */
    public function protectedSwapApprovals(int $tenantId, Collection $swaps): array
    {
        $days = [];
        $swapIds = [];
        foreach ($swaps->where('status', ShiftSwapStatus::PeerAccepted) as $swap) {
            foreach ($this->swapAttendanceDays($swap->organization_unit_id, [
                $swap->requester_employee_id => $swap->swap_date->toDateString(),
                $swap->target_employee_id => $swap->target_swap_date->toDateString(),
            ]) as $day) {
                $swapIds[count($days)] = $swap->id;
                $days[] = $day;
            }
        }
        $protected = [];
        foreach (array_keys($this->attendancePeriods->protectedRosterDays($tenantId, $days)) as $key) {
            $protected[$swapIds[$key]] = true;
        }

        return $protected;
    }

    /**
     * @param  array<int, string>  $dates
     * @return list<array{date: string, workspace: ?int, employees: list<int>}>
     */
    private function swapAttendanceDays(?int $workspaceId, array $dates): array
    {
        $days = [];
        foreach ($dates as $employeeId => $date) {
            $days[] = ['date' => $date, 'workspace' => $workspaceId, 'employees' => [$employeeId]];
        }

        return $days;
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

    public function reverseApprovedSwap(int $tenantId, ?int $workspaceId, int $swapId, int $expectedVersion, int $actorId, string $reason): ?HrShiftSwap
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $swapId, $expectedVersion, $actorId, $reason): ?HrShiftSwap {
            $this->attendancePeriods->lockForAttendanceWrite($tenantId);
            $swap = HrShiftSwap::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($swapId);
            if ($swap->row_version !== $expectedVersion) {
                return null;
            }

            return $this->restoreFutureSwapShifts($swap, $actorId, $reason);
        }, attempts: 3);
    }

    public function hasFutureSwapDate(HrShiftSwap $swap): bool
    {
        $today = $this->timezones->todayDateString($swap->tenant_id, $swap->organization_unit_id);

        return max($swap->swap_date->toDateString(), $swap->target_swap_date->toDateString()) > $today;
    }

    /** Restore future shifts while retaining the approved exchange and any earlier side. */
    private function restoreFutureSwapShifts(HrShiftSwap $swap, int $actorId, string $reason): HrShiftSwap
    {
        if ($swap->status !== ShiftSwapStatus::ManagerApproved || $swap->reversal()->exists()) {
            throw ValidationException::withMessages(['schedule' => 'Only an approved swap without a prior reversal can be reversed.']);
        }

        $tenantId = $swap->tenant_id;
        $employees = HrEmployee::query()->forTenant($tenantId)->whereKey([$swap->requester_employee_id, $swap->target_employee_id])
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $today = $this->timezones->todayDateString($tenantId, $swap->organization_unit_id);
        $restore = [];
        $periods = [];
        foreach ([
            'requester_restored' => [$swap->requester_employee_id, $swap->swap_date->toDateString()],
            'target_restored' => [$swap->target_employee_id, $swap->target_swap_date->toDateString()],
        ] as $field => [$employeeId, $date]) {
            $employee = $employees[$employeeId];
            $restore[$field] = $date > $today
                && ! $this->attendancePeriods->includesAny($employee, [$date])
                && $employee->attendanceRecords()->where('attendance_date', $date)
                    ->where(static fn ($records) => $records->where('lock_status', '!=', AttendanceLockStatus::Open)
                        ->orWhereNotNull('first_punch_in')->orWhereNotNull('last_punch_out')->orWhereHas('punches')
                        ->orWhereHas('manualOverride')->orWhere('is_regularized', true))
                    ->sharedLock()->first(['id']) === null;
            if ($restore[$field]) {
                $periods[$employeeId][] = [$date, $date];
            }
        }
        if ($periods === []) {
            throw ValidationException::withMessages(['schedule' => 'Neither side can be restored. Only future shifts without recorded attendance are eligible.']);
        }

        $checks = $this->captureRosterCommitments($tenantId, $employees->only(array_keys($periods)), $periods,
            $swap->organization_unit_id, replacingDatedShifts: true);
        $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$swap->organization_unit_id]);
        $swap->reversal()->create($restore + [
            'tenant_id' => $tenantId,
            'reversed_by' => $actorId,
            'reason' => $reason,
            'reversed_at' => now(),
        ]);
        $swap->increment('row_version');
        $this->assertRosterCommitments($tenantId, $checks);
        $this->reconcileRosterAttendance($tenantId, $attendance);

        return $swap->fresh(['schedule', 'reversal']);
    }

    public function reallocateCover(int $tenantId, ShiftReallocationData $data): HrShiftReallocation
    {
        return DB::transaction(function () use ($tenantId, $data): HrShiftReallocation {
            $this->attendancePeriods->lockForAttendanceWrite($tenantId);
            $employees = $this->assertReallocationAllowed($tenantId, $data);
            $periods = array_fill_keys($employees->modelKeys(), [[$data->reallocationDate, $data->reallocationDate]]);
            $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$data->organizationUnitId]);

            $reallocation = HrShiftReallocation::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $data->organizationUnitId,
                'absent_employee_id' => $data->absentEmployeeId,
                'cover_employee_id' => $data->coverEmployeeId,
                'shift_id' => $data->shiftId,
                'reallocation_date' => $data->reallocationDate,
                'reason_code' => $data->reasonCode,
                'notes' => $data->notes,
                'reallocated_by' => $data->reallocatedBy,
            ]);
            $this->reconcileRosterAttendance($tenantId, $attendance);

            return $reallocation->refresh();
        }, attempts: 3);
    }

    /** The caller locks and version-checks the reallocation inside the write transaction. */
    public function changeReallocation(HrShiftReallocation $reallocation, ?ShiftReallocationData $proposed = null): void
    {
        $tenantId = (int) $reallocation->tenant_id;
        $this->attendancePeriods->lockForAttendanceWrite($tenantId);
        $oldDate = $reallocation->reallocation_date->toDateString();
        $periods = [
            $reallocation->absent_employee_id => [[$oldDate, $oldDate]],
            $reallocation->cover_employee_id => [[$oldDate, $oldDate]],
        ];
        if ($proposed !== null) {
            foreach ([$proposed->absentEmployeeId, $proposed->coverEmployeeId] as $employeeId) {
                $periods[$employeeId][] = [$proposed->reallocationDate, $proposed->reallocationDate];
            }
        }

        $employees = HrEmployee::query()->forTenant($tenantId)->whereKey(array_keys($periods))->orderBy('id')->lockForUpdate()->get();
        $this->assertCoverAttendanceIsOpen($tenantId, $reallocation->organization_unit_id, $oldDate,
            [$reallocation->absent_employee_id, $reallocation->cover_employee_id]);
        if ($proposed !== null) {
            $this->assertReallocationAllowed($tenantId, $proposed, $reallocation->id);
        }
        $checks = $this->captureRosterCommitments($tenantId, $employees, $periods,
            $reallocation->organization_unit_id ?? $proposed?->organizationUnitId, replacingDatedShifts: true);
        $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods,
            [$reallocation->organization_unit_id, $proposed?->organizationUnitId]);

        if ($proposed === null) {
            $reallocation->delete();
        } else {
            $reallocation->update([
                'absent_employee_id' => $proposed->absentEmployeeId,
                'cover_employee_id' => $proposed->coverEmployeeId,
                'shift_id' => $proposed->shiftId,
                'reallocation_date' => $proposed->reallocationDate,
                'reason_code' => $proposed->reasonCode,
                'notes' => $proposed->notes,
                'row_version' => $reallocation->row_version + 1,
            ]);
        }

        $this->assertRosterCommitments($tenantId, $checks);
        $this->reconcileRosterAttendance($tenantId, $attendance);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, HrEmployee> */
    public function assertReallocationAllowed(int $tenantId, ShiftReallocationData $data, ?int $currentId = null): Collection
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
        $this->assertCoverAttendanceIsOpen($tenantId, $data->organizationUnitId, $data->reallocationDate, $participants);
        if ($employees->contains(fn (HrEmployee $employee): bool => ! $employee->isEmployedOn($data->reallocationDate))) {
            throw new InvalidArgumentException('Both participants must be employed on the reallocation date.');
        }
        $shift = HrShift::query()->forTenant($tenantId, $data->organizationUnitId)->sharedLock()->findOrFail($data->shiftId);
        if ($shift->status !== ShiftStatus::Active) {
            throw new InvalidArgumentException('Cannot reallocate an inactive shift.');
        }
        if (HrShiftSwap::query()->forTenant($tenantId)->where('status', ShiftSwapStatus::ManagerApproved)
            ->forParticipantsOn($participants, $data->reallocationDate)->exists()) {
            throw new InvalidArgumentException('A participant has an approved shift swap on the reallocation date.');
        }

        $timezone = $this->timezones->resolve($tenantId, $data->organizationUnitId);
        $window = $this->buildResolvedShift($shift, $data->reallocationDate, 'reallocation');
        [$start, $end] = $this->scheduledBounds($window, $timezone);
        if (HrLeaveRequest::query()->where('employee_id', $data->coverEmployeeId)
            ->approvedWithin($start->toDateString(), $end->subMicrosecond()->toDateString())->exists()) {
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

        return $employees;
    }

    /** @param list<int> $employeeIds */
    private function assertCoverAttendanceIsOpen(int $tenantId, ?int $workspaceId, string $date, array $employeeIds): void
    {
        $days = [['date' => $date, 'workspace' => $workspaceId, 'employees' => $employeeIds]];
        if ($this->attendancePeriods->protectedRosterDays($tenantId, $days, locking: true) !== []) {
            throw ValidationException::withMessages(['schedule' => "Attendance for {$date} is finalized. Shift cover can only be changed on dates with open attendance."]);
        }
    }

    /**
     * @param  Collection<int, HrShiftReallocation>  $reallocations
     * @return array<int, true>
     */
    public function protectedReallocations(int $tenantId, Collection $reallocations): array
    {
        $days = $reallocations->mapWithKeys(static fn (HrShiftReallocation $item): array => [$item->id => [
            'date' => $item->reallocation_date->toDateString(),
            'workspace' => $item->organization_unit_id,
            'employees' => [$item->absent_employee_id, $item->cover_employee_id],
        ]]);

        return $this->attendancePeriods->protectedRosterDays($tenantId, $days->all());
    }

    private function assertIncomingSwapFits(int $tenantId, int $employeeId, string $timezone, ResolvedShiftData $incoming): void
    {
        [$start, $end] = $this->scheduledBounds($incoming, $timezone);
        if (HrLeaveRequest::query()->where('employee_id', $employeeId)
            ->approvedWithin($start->toDateString(), $end->subMicrosecond()->toDateString())->exists()) {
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
        }, $status !== $rotation->status || ($status === 'active' && $cycleDays !== $rotation->cycle_days),
            ['cycle_days' => $cycleDays, 'status' => $status]);
    }

    public function addRotationStep(HrShiftRotation $rotation, int $daySequence, ?int $shiftId, ?string $notes = null): HrShiftRotationStep
    {
        return DB::transaction(function () use ($rotation, $daySequence, $shiftId, $notes): HrShiftRotationStep {
            $rotation = HrShiftRotation::query()->lockForUpdate()->findOrFail($rotation->id);
            $this->assertRotationStepAllowed($rotation, $daySequence, $shiftId);

            return $this->changeRotationPattern($rotation, function () use ($rotation, $daySequence, $shiftId, $notes): HrShiftRotationStep {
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
        $this->assertRotationStepAllowed($rotation, $day, $shiftId, $step->id);

        return $this->changeRotationPattern($rotation, function () use ($rotation, $step, $day, $shiftId, $notes): HrShiftRotationStep {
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
     * @param  array{cycle_days: int, status: string}|null  $proposedPattern
     * @return T
     */
    private function changeRotationPattern(HrShiftRotation $rotation, Closure $write, bool $affectsRoster, ?array $proposedPattern = null): mixed
    {
        return DB::transaction(function () use ($rotation, $write, $affectsRoster, $proposedPattern): mixed {
            if (! $affectsRoster) {
                return $write();
            }

            $tenantId = (int) $rotation->tenant_id;
            $this->attendancePeriods->lockForAttendanceWrite($tenantId);
            $this->lockRotationShifts($rotation);
            $assignments = $rotation->assignments()->where('is_active', true)->orderBy('id')->lockForUpdate()
                ->get(['id', 'employee_id', 'anchor_date', 'end_date']);
            $periods = [];
            $changes = [];
            foreach ($assignments as $assignment) {
                $anchor = $assignment->anchor_date->toDateString();
                $end = $assignment->end_date?->toDateString();
                $periods[$assignment->employee_id][] = [$anchor, $end];
                if ($proposedPattern !== null) {
                    $changes[$assignment->employee_id][$assignment->id] = $proposedPattern['status'] === 'active'
                        ? [$anchor, $end, $proposedPattern['cycle_days']]
                        : null;
                }
            }
            $employees = HrEmployee::query()->forTenant($tenantId)->whereKey(array_keys($periods))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $checks = $this->captureRosterCommitments($tenantId, $employees, $periods, $rotation->organization_unit_id, $changes);
            $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$rotation->organization_unit_id]);
            $result = $write();
            $this->assertRosterCommitments($tenantId, $checks);
            $this->reconcileRosterAttendance($tenantId, $attendance);

            return $result;
        }, attempts: 3);
    }

    private function assertRotationStepAllowed(HrShiftRotation $rotation, int $daySequence, ?int $shiftId, ?int $current = null): void
    {
        if ($shiftId !== null && ! HrShift::query()->forTenant((int) $rotation->tenant_id, $rotation->organization_unit_id)
            ->when($rotation->organization_unit_id === null, static fn ($query) => $query->whereNull('organization_unit_id'))
            ->whereKey($shiftId)->where('status', ShiftStatus::Active)->sharedLock()->first(['id'])) {
            throw ValidationException::withMessages(['shift_id' => 'Choose an active shift in the rotation’s workspace.']);
        }

        if ($daySequence < 1 || $daySequence > $rotation->cycle_days || $rotation->steps()->where('day_sequence', $daySequence)
            ->when($current !== null, static fn ($query) => $query->whereKeyNot($current))->exists()) {
            throw ValidationException::withMessages(['day_sequence' => 'Choose an unused day within the rotation’s cycle.']);
        }
    }

    private function lockRotationShifts(HrShiftRotation $rotation): void
    {
        HrShift::query()->forTenant((int) $rotation->tenant_id)->whereRelation('rotationSteps', 'shift_rotation_id', $rotation->id)
            ->orderBy('id')->sharedLock()->get(['id']);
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
            $this->attendancePeriods->lockForAttendanceWrite($tenantId);
            $rotation = HrShiftRotation::query()->forTenant($tenantId, $organizationUnitId)->lockForUpdate()->findOrFail($rotationId);
            $this->lockRotationShifts($rotation);
            $employee = HrEmployee::query()->forTenant($tenantId, $organizationUnitId)->lockForUpdate()->findOrFail($employeeId);
            $this->assertRotationAssignmentAllowed($employee, $rotation, $anchorDate, $endDate);
            $employees = collect([$employeeId => $employee]);
            $periods = [$employeeId => [[$anchorDate, $endDate]]];
            $checks = $this->captureRosterCommitments($tenantId, $employees, $periods, $organizationUnitId,
                [$employeeId => [PHP_INT_MAX => [$anchorDate, $endDate, $rotation->cycle_days]]]);
            $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$organizationUnitId]);

            $assignment = $employee->shiftRotationAssignments()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $employee->organization_unit_id,
                'shift_rotation_id' => $rotationId,
                'anchor_date' => $anchorDate,
                'end_date' => $endDate,
                'is_active' => true,
            ]);
            $this->assertRosterCommitments($tenantId, $checks);
            $this->reconcileRosterAttendance($tenantId, $attendance);

            return $assignment->refresh();
        }, attempts: 3);
    }

    /** @param array{shift_rotation_id?: int, anchor_date?: string, end_date?: string|null, is_active?: bool} $data */
    public function changeRotationAssignment(int $tenantId, ?int $workspaceId, int $assignmentId, int $expectedVersion, array $data): ?HrShiftRotationAssignment
    {
        $reference = HrShiftRotationAssignment::query()->forTenant($tenantId, $workspaceId)->findOrFail($assignmentId);
        $rotationId = (int) ($data['shift_rotation_id'] ?? $reference->shift_rotation_id);

        return DB::transaction(function () use ($tenantId, $workspaceId, $assignmentId, $expectedVersion, $data, $reference, $rotationId): ?HrShiftRotationAssignment {
            $this->attendancePeriods->lockForAttendanceWrite($tenantId);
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
            if ($isActive) {
                $this->lockRotationShifts($rotation);
            }
            $employeeQuery = HrEmployee::query()->forTenant($tenantId, $isActive ? $workspaceId : null)->lockForUpdate();
            $employee = $isActive ? $employeeQuery->findOrFail($assignment->employee_id) : $employeeQuery->find($assignment->employee_id);

            $this->assertRotationAssignmentAllowed($employee, $rotation, $anchorDate, $endDate, $isActive, $assignment->id);
            $checks = [];
            $attendance = [];
            if ($employee !== null && ($assignment->is_active || $isActive)) {
                $prospective = $isActive ? [$anchorDate, $endDate, $rotation->cycle_days] : null;
                $employees = collect([$employee->id => $employee]);
                $periods = [
                    $employee->id => [[$assignment->anchor_date->toDateString(), $assignment->end_date?->toDateString()], [$anchorDate, $endDate]],
                ];
                $checks = $this->captureRosterCommitments($tenantId, $employees, $periods, $workspaceId,
                    [$employee->id => [$assignment->id => $prospective]]);
                $attendance = $this->captureRosterAttendance($tenantId, $employees, $periods, [$assignment->organization_unit_id, $workspaceId]);
            }
            $assignment->update([
                'shift_rotation_id' => $rotationId,
                'anchor_date' => $anchorDate,
                'end_date' => $endDate,
                'is_active' => $isActive,
                'row_version' => $assignment->row_version + 1,
            ]);
            $this->assertRosterCommitments($tenantId, $checks);
            $this->reconcileRosterAttendance($tenantId, $attendance);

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
        $finalized = HrFinalizedRosterDay::query()->forTenant($tenantId)
            ->where('employee_id', $employeeId)->where('roster_date', $civilDate)->first();
        if ($finalized !== null) {
            return $finalized->resolvedShift();
        }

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
            ->effectiveForSide(true)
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
            ->effectiveForSide(false)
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
            ->orderBy('id')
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
     * @param  Collection<int, Collection<string, HrFinalizedRosterDay>>|null  $finalizedDays
     * @return array<int, array<string, ResolvedShiftData>>
     */
    public function resolveRosterBatch(int $tenantId, array $employeeIds, string $startDate, string $endDate, ?Collection $finalizedDays = null): array
    {
        if ($employeeIds === []) {
            return [];
        }

        $dates = [];
        foreach (CarbonPeriod::create($startDate, $endDate) as $day) {
            $dates[] = $day->toDateString();
        }

        return $this->resolveRosterDates($tenantId, $employeeIds, $dates, finalizedDays: $finalizedDays);
    }

    /**
     * @param  list<int>  $employeeIds
     * @return Collection<int, Collection<string, HrFinalizedRosterDay>>
     */
    public function finalizedRosterDays(int $tenantId, array $employeeIds, string $start, string $end): Collection
    {
        return HrFinalizedRosterDay::query()->forTenant($tenantId)->whereIn('employee_id', $employeeIds)->betweenDates($start, $end)->get()
            ->groupBy('employee_id')->map(static fn (Collection $days): Collection => $days
            ->keyBy(static fn (HrFinalizedRosterDay $day): string => $day->roster_date->toDateString()));
    }

    /**
     * @param  list<int>  $employeeIds
     * @param  list<string>  $dates
     * @param  array<int, list<string>>  $datesByEmployee
     * @param  Collection<int, Collection<string, HrFinalizedRosterDay>>|null  $finalizedDays
     * @return array<int, array<string, ResolvedShiftData>>
     */
    private function resolveRosterDates(int $tenantId, array $employeeIds, array $dates, array $datesByEmployee = [], ?Collection $finalizedDays = null): array
    {
        if ($dates === []) {
            return array_fill_keys($employeeIds, []);
        }

        $startDate = min($dates);
        $endDate = max($dates);
        $finalizedDays ??= $this->finalizedRosterDays($tenantId, $employeeIds, $startDate, $endDate);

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
            ->effectiveForSide(true)
            ->with(['targetShift', 'schedule'])
            ->get()
            ->groupBy(static fn (HrShiftSwap $item): string => $item->requester_employee_id.'|'.CarbonImmutable::parse($item->swap_date)->toDateString());

        $swapsAsTarget = HrShiftSwap::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('target_employee_id', $employeeIds)
            ->whereDate('target_swap_date', '>=', $startDate)
            ->whereDate('target_swap_date', '<=', $endDate)
            ->where('status', ShiftSwapStatus::ManagerApproved)
            ->effectiveForSide(false)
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
            ->orderBy('id')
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
            ->orderBy('id')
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
            $employeeFinalizedDays = $finalizedDays->get($employeeId);
            $empDays = [];

            foreach ($datesByEmployee[$employeeId] ?? $dates as $civilDate) {
                $finalized = $employeeFinalizedDays?->get($civilDate);
                if ($finalized !== null) {
                    $empDays[$civilDate] = $finalized->resolvedShift();

                    continue;
                }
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
            ->orderBy('id')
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

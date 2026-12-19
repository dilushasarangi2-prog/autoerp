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

use Modules\Core\Services\DecimalMath;
use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Services\LeaveManagementService;

/**
 * @phpstan-type AttendanceTotals array{
 *     worked_days: string,
 *     absent_days: string,
 *     unpaid_leave_days: string,
 *     overtime_minutes: int,
 *     overtime_hours: string,
 *     double_time_hours: string,
 *     holiday_overtime_minutes_by_multiplier: array<string, int>
 * }
 */
final class PayrollAttendanceIntegrationService
{
    private const DAY_SCALE = 2;

    private const MINUTES_PER_HOUR = 60;

    public function __construct(
        private readonly LeaveManagementService $leaves,
        private readonly DecimalMath $math,
    ) {}

    /** @return AttendanceTotals */
    public function aggregateAttendance(int $tenantId, int $employeeId, string $startDate, string $endDate, ?int $workspaceId = null): array
    {
        return $this->aggregateForEmployees($tenantId, [$employeeId => ['start' => $startDate, 'end' => $endDate]], $workspaceId)[$employeeId];
    }

    /**
     * @param  non-empty-array<int, array{start: string, end: string}>  $employmentWindows
     * @return array<int, AttendanceTotals>
     */
    public function aggregateForEmployees(int $tenantId, array $employmentWindows, ?int $workspaceId): array
    {
        $inWorkspace = static fn ($query) => $query->where(static fn ($scope) => $scope
            ->where('organization_unit_id', $workspaceId)->orWhereNull('organization_unit_id'));
        $start = min(array_column($employmentWindows, 'start'));
        $end = max(array_column($employmentWindows, 'end'));
        $employeeIds = array_keys($employmentWindows);

        $records = HrAttendanceRecord::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)
            ->when($workspaceId !== null, $inWorkspace)
            ->whereDate('attendance_date', '>=', $start)
            ->whereDate('attendance_date', '<=', $end)
            ->with('holidayRate')
            ->get()->groupBy('employee_id');

        $leaves = HrLeaveRequest::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_id', $employeeIds)
            ->when($workspaceId !== null, $inWorkspace)
            ->where('status', LeaveRequestStatus::Approved)
            ->whereDate('start_date', '<=', $end)
            ->whereDate('end_date', '>=', $start)
            ->with(['days', 'leaveType'])
            ->get()->groupBy('employee_id');

        $totals = [];
        foreach ($employmentWindows as $employeeId => $window) {
            $totals[$employeeId] = $this->sumAttendance($records->get($employeeId, []), $leaves->get($employeeId, []), $window['start'], $window['end']);
        }

        return $totals;
    }

    /**
     * @param  iterable<int, HrAttendanceRecord>  $records
     * @param  iterable<int, HrLeaveRequest>  $leaves
     * @return AttendanceTotals
     */
    private function sumAttendance(iterable $records, iterable $leaves, string $startDate, string $endDate): array
    {
        $leaveCoverage = [];
        $unpaidDays = '0.00';
        foreach ($leaves as $leave) {
            if ($leave->start_date->toDateString() > $endDate || $leave->end_date->toDateString() < $startDate) {
                continue;
            }
            $isPaid = $leave->days->first()?->is_paid ?? $leave->leaveType?->is_paid ?? true;
            foreach ($this->leaves->recordedLeaveDays($leave) as $date => $fraction) {
                if ($date < $startDate || $date > $endDate) {
                    continue;
                }
                $leaveCoverage[$date] = $this->math->add($leaveCoverage[$date] ?? '0.00', $fraction, self::DAY_SCALE);
                if (! $isPaid) {
                    $unpaidDays = $this->math->add($unpaidDays, $fraction, self::DAY_SCALE);
                }
            }
        }

        $workedDays = '0.00';
        $absentDays = '0.00';
        $overtimeMinutes = 0;
        $doubleTimeMinutes = 0;
        $holidayOvertimeMinutes = [];

        foreach ($records as $record) {
            $date = $record->attendance_date->toDateString();
            if ($date < $startDate || $date > $endDate) {
                continue;
            }
            $coverage = $leaveCoverage[$date] ?? '0.00';
            $remaining = $this->math->sub('1.00', $coverage, self::DAY_SCALE);
            $worked = match ($record->holidayRate !== null ? AttendanceStatus::Holiday : $record->status) {
                AttendanceStatus::Present, AttendanceStatus::Late => '1.00',
                AttendanceStatus::HalfDay => $record->scheduled_minutes > 0 && $this->math->isPositive($coverage, self::DAY_SCALE)
                    ? $this->math->round($this->math->div($record->total_worked_minutes, $record->scheduled_minutes), self::DAY_SCALE)
                    : '0.50',
                default => '0.00',
            };
            if ($this->math->isPositive($remaining, self::DAY_SCALE)) {
                $worked = $this->math->compare($worked, $remaining, self::DAY_SCALE) <= 0 ? $worked : $remaining;
                $workedDays = $this->math->add($workedDays, $worked, self::DAY_SCALE);
                if ($record->holidayRate === null && in_array($record->status, [AttendanceStatus::HalfDay, AttendanceStatus::Absent], true)) {
                    $absentDays = $this->math->add($absentDays, $this->math->sub($remaining, $worked, self::DAY_SCALE), self::DAY_SCALE);
                }
            }

            $overtimeMinutes += (int) $record->overtime_minutes;
            $premiumMinutes = (int) $record->double_time_minutes;
            if ($premiumMinutes > 0) {
                $multiplier = $record->holidayRate?->multiplier ?? '2.00';
                $holidayOvertimeMinutes[$multiplier] = ($holidayOvertimeMinutes[$multiplier] ?? 0) + $premiumMinutes;
                $doubleTimeMinutes += $premiumMinutes;
            }
        }

        ksort($holidayOvertimeMinutes, SORT_NUMERIC);

        return [
            'worked_days' => $workedDays,
            'absent_days' => $absentDays,
            'unpaid_leave_days' => $unpaidDays,
            'overtime_minutes' => $overtimeMinutes,
            'overtime_hours' => $this->overtimeHours($overtimeMinutes),
            'double_time_hours' => $this->overtimeHours($doubleTimeMinutes),
            'holiday_overtime_minutes_by_multiplier' => $holidayOvertimeMinutes,
        ];
    }

    public function overtimeHours(int $minutes): string
    {
        return $this->math->div($minutes, self::MINUTES_PER_HOUR, self::DAY_SCALE);
    }
}

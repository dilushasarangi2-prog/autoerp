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
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\DTOs\ResolvedShiftData;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Models\HrAttendancePeriodClosure;
use Modules\Hr\Models\HrEmployee;

final class FinalizedRosterService
{
    public function __construct(private readonly TimezoneResolverInterface $timezones) {}

    /**
     * The caller holds the attendance and employee locks and writes the profile in the same transaction.
     *
     * @param  Closure(list<string>): array<string, ResolvedShiftData>  $resolve
     */
    public function preserveBeforeProfileChange(HrEmployee $previous, HrEmployee $proposed, Closure $resolve): void
    {
        $scopeChanged = $previous->organization_unit_id !== $proposed->organization_unit_id
            || $previous->department_id !== $proposed->department_id
            || $previous->status !== $proposed->status;
        $dates = [];
        $include = static function (string $date) use ($previous, $proposed, $scopeChanged, &$dates): void {
            $wasEmployed = $previous->isEmployedOn($date);
            if ($wasEmployed !== $proposed->isEmployedOn($date) || ($wasEmployed && $scopeChanged)) {
                $dates[$date] = true;
            }
        };

        $closures = HrAttendancePeriodClosure::query()->forTenant($previous->tenant_id)
            ->when($previous->organization_unit_id !== null, static fn (Builder $closures) => $closures->where(
                static fn (Builder $scope) => $scope->whereNull('organization_unit_id')->orWhere('organization_unit_id', $previous->organization_unit_id),
            ))
            ->sharedLock()->get(['start_date', 'end_date']);
        foreach ($closures as $closure) {
            $start = $closure->start_date;
            $end = $closure->end_date;
            if ($previous->joined_date !== null && $proposed->joined_date !== null) {
                $start = max($start, min($previous->joined_date->toDateString(), $proposed->joined_date->toDateString()));
            }
            if ($previous->resigned_date !== null && $proposed->resigned_date !== null) {
                $end = min($end, max($previous->resigned_date->toDateString(), $proposed->resigned_date->toDateString()));
            }
            if ($start <= $end) {
                foreach (CarbonPeriod::create(CarbonImmutable::parse($start, 'UTC'), CarbonImmutable::parse($end, 'UTC')) as $date) {
                    $include($date->toDateString());
                }
            }
        }
        foreach ($previous->attendanceRecords()->where('lock_status', AttendanceLockStatus::Finalized)->sharedLock()->get(['attendance_date']) as $record) {
            $include($record->attendance_date->toDateString());
        }

        $timezone = null;
        foreach (array_chunk(array_keys($dates), 180) as $batch) {
            $existing = $previous->finalizedRosterDays()->whereIn('roster_date', $batch)->get(['roster_date'])
                ->map(static fn ($day): string => $day->roster_date->toDateString())->all();
            $missing = array_values(array_diff($batch, $existing));
            if ($missing === []) {
                continue;
            }

            $timezone ??= $this->timezones->resolve($previous->tenant_id, $previous->organization_unit_id);
            foreach ($resolve($missing) as $date => $shift) {
                $previous->finalizedRosterDays()->create([
                    'tenant_id' => $previous->tenant_id,
                    'organization_unit_id' => $previous->organization_unit_id,
                    'department_id' => $previous->department_id,
                    'shift_id' => $shift->shift?->id,
                    'roster_date' => $date,
                    'visible_in_roster' => $previous->isEmployedOn($date),
                    'schedule' => $this->recordedSchedule($shift, $timezone),
                ]);
            }
        }
    }

    private function recordedSchedule(ResolvedShiftData $shift, string $timezone): array
    {
        return [
            'shift' => $shift->shift?->only([
                'id', 'tenant_id', 'organization_unit_id', 'code', 'name', 'color',
                'grace_in_minutes', 'grace_out_minutes', 'half_day_threshold_minutes', 'full_day_threshold_minutes',
                'is_break_paid', 'auto_deduct_break', 'auto_deduct_break_minutes', 'auto_deduct_threshold_minutes', 'is_flexible',
            ]),
            'working' => $shift->isWorkingDay,
            'rest' => $shift->isRestDay,
            'holiday' => $shift->isHoliday,
            'holiday_name' => $shift->holidayName,
            'start_time' => $shift->startTime,
            'end_time' => $shift->endTime,
            'overnight' => $shift->isOvernight,
            'grace_in' => $shift->graceInMinutes,
            'grace_out' => $shift->graceOutMinutes,
            'timezone' => $timezone,
            'source' => $shift->resolutionSource,
            'comp_off' => $shift->holidayCompOffEligible,
            'holiday_multiplier' => $shift->holidayOvertimeMultiplier,
        ];
    }
}

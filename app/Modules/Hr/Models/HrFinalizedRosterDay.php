<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\DTOs\ResolvedShiftData;
use Modules\Hr\Models\Concerns\ScopesHrTenant;

final class HrFinalizedRosterDay extends TenantOwnedModel
{
    use ScopesHrTenant;

    protected $table = 'hr_finalized_roster_days';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();
        $preventChanges = static function (): never {
            throw new LogicException('Finalized roster days are immutable.');
        };
        self::updating($preventChanges);
        self::deleting($preventChanges);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'employee_id' => 'integer',
            'organization_unit_id' => 'integer',
            'department_id' => 'integer',
            'shift_id' => 'integer',
            'roster_date' => 'date:Y-m-d',
            'visible_in_roster' => 'boolean',
            'schedule' => 'array',
        ]);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'employee_id');
    }

    public function scopeBetweenDates(Builder $query, string $start, string $end): Builder
    {
        return $query->whereBetween('roster_date', [$start, $end]);
    }

    public function resolvedShift(): ResolvedShiftData
    {
        $schedule = $this->schedule;
        $shift = $schedule['shift'] === null ? null : (new HrShift)->newFromBuilder($schedule['shift']);

        return new ResolvedShiftData(
            shift: $shift,
            shiftDate: $this->roster_date->toDateString(),
            isWorkingDay: $schedule['working'],
            isRestDay: $schedule['rest'],
            isHoliday: $schedule['holiday'],
            holidayName: $schedule['holiday_name'],
            startTime: $schedule['start_time'],
            endTime: $schedule['end_time'],
            isOvernight: $schedule['overnight'],
            graceInMinutes: $schedule['grace_in'],
            graceOutMinutes: $schedule['grace_out'],
            resolutionSource: $schedule['source'],
            holidayCompOffEligible: $schedule['comp_off'],
            holidayOvertimeMultiplier: $schedule['holiday_multiplier'],
            scheduleTimezone: $schedule['timezone'] ?? null,
        );
    }
}

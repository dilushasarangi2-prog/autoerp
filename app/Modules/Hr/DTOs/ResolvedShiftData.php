<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\DTOs;

use Carbon\CarbonImmutable;
use Modules\Hr\Models\HrShift;

final readonly class ResolvedShiftData
{
    public function __construct(
        public ?HrShift $shift,
        public string $shiftDate,
        public bool $isWorkingDay,
        public bool $isRestDay,
        public bool $isHoliday,
        public ?string $holidayName,
        public ?string $startTime,
        public ?string $endTime,
        public bool $isOvernight,
        public int $graceInMinutes,
        public int $graceOutMinutes,
        public string $resolutionSource, // 'reallocation', 'swap', 'specific_date', 'date_range', 'recurring', 'holiday', 'rest_day'
        public bool $holidayCompOffEligible = false,
        public ?string $holidayOvertimeMultiplier = null,
        public ?string $scheduleTimezone = null,
    ) {}

    public function hours(): ?ShiftHoursData
    {
        return $this->startTime === null || $this->endTime === null
            ? null
            : new ShiftHoursData($this->startTime, $this->endTime, $this->isOvernight);
    }

    public function scheduledStart(string $timezone): ?CarbonImmutable
    {
        return $this->startTime === null ? null : CarbonImmutable::parse("{$this->shiftDate} {$this->startTime}", $this->scheduleTimezone ?? $timezone);
    }

    public function scheduledEnd(string $timezone): ?CarbonImmutable
    {
        if ($this->endTime === null) {
            return null;
        }

        // Advance the civil date before resolving the end time in the workspace.
        $endDate = $this->isOvernight
            ? CarbonImmutable::parse($this->shiftDate, 'UTC')->addDay()->toDateString()
            : $this->shiftDate;

        return CarbonImmutable::parse("{$endDate} {$this->endTime}", $this->scheduleTimezone ?? $timezone);
    }
}

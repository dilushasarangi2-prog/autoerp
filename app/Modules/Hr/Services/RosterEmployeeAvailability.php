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
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\DTOs\ShiftHoursData;
use Modules\Hr\Enums\EmployeeAvailabilityStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeAvailability;

final class RosterEmployeeAvailability
{
    public function __construct(private readonly TimezoneResolverInterface $timezones) {}

    /**
     * @param  array<string, array{HrEmployee, string, ?int, ShiftHoursData}>  $shifts
     * @return array<string, true>
     */
    public function unavailable(int $tenantId, array $shifts): array
    {
        $nowByWorkspace = [];
        $windows = [];
        foreach ($shifts as $key => [$employee, $date, $workspace, $hours]) {
            $now = $nowByWorkspace[$workspace ?? 0] ??= $this->timezones->now($tenantId, $workspace);
            [$start, $end] = $hours->scheduledBounds($date, $now->tzName);
            if ($end->greaterThanOrEqualTo($now) && $employee->isEmployedOn($date) && $employee->isEmployedOn($end->toDateString())) {
                $windows[$key] = [$employee, $start, $end];
            }
        }
        if ($windows === []) {
            return [];
        }

        $employees = collect(array_column($windows, 0))->pluck('id')->unique()->all();
        $starts = array_column($windows, 1);
        $ends = array_column($windows, 2);
        $firstDay = min(array_map(static fn (CarbonImmutable $date): string => $date->toDateString(), $starts));
        $lastDay = max(array_map(static fn (CarbonImmutable $date): string => $date->toDateString(), $ends));
        $entries = HrEmployeeAvailability::query()->where('tenant_id', $tenantId)->whereIn('employee_id', $employees)
            ->where(static fn (Builder $rules) => $rules
                ->where(static fn (Builder $entries) => $entries->dailyEntries()->whereBetween('availability_date', [$firstDay, $lastDay]))
                ->orWhere(static fn (Builder $entries) => $entries->blockingBetween(min($starts), max($ends))))
            ->orderBy('id')->get(['id', 'employee_id', 'availability_date', 'availability_status', 'starts_at', 'ends_at'])
            ->groupBy('employee_id');

        $unavailable = [];
        foreach ($windows as $key => [$employee, $start, $end]) {
            if ($employee->status !== EmployeeStatus::Active || $this->hasConflict($employee, $entries->get($employee->id, collect()), $start, $end)) {
                $unavailable[$key] = true;
            }
        }

        return $unavailable;
    }

    /** @param Collection<int, HrEmployeeAvailability> $entries */
    private function hasConflict(HrEmployee $employee, Collection $entries, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        $daily = $entries->filter(static fn (HrEmployeeAvailability $entry): bool => $entry->starts_at === null && $entry->ends_at === null)
            ->keyBy(static fn (HrEmployeeAvailability $entry): string => $entry->availability_date->toDateString());
        for ($date = $start->startOfDay(); $date->lessThanOrEqualTo($end); $date = $date->addDay()) {
            $status = $daily->get($date->toDateString())?->availability_status ?? $employee->availability_status;
            if ($status !== EmployeeAvailabilityStatus::Available) {
                return true;
            }
        }

        return $entries->contains(static fn (HrEmployeeAvailability $entry): bool => ($entry->starts_at !== null || $entry->ends_at !== null)
            && ($entry->starts_at === null || $entry->starts_at->lessThanOrEqualTo($end))
            && ($entry->ends_at === null || $entry->ends_at->greaterThanOrEqualTo($start)));
    }
}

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
use Modules\Hr\Enums\ShiftAssignmentType;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrHoliday;

final class OrdinaryRosterDates
{
    /**
     * Find adjacent-date pairs that could change when an ordinary assignment or its
     * template changes. The actual selection of shifts is left to the roster resolver.
     *
     * @param  list<array{?string, ?string}>  $affectedPeriods
     * @param  array<string, string>  $commitmentPairs
     * @param  array<int, array{string, ?string, int}|null>  $rotationChanges  Proposed windows by assignment ID. Null removes a window.
     * @return array{pairs: array<string, string>, repeats: list<array{string, ?string, int, int}>}
     */
    public function sample(HrEmployee $employee, array $affectedPeriods, array $commitmentPairs, CarbonImmutable $today, array $rotationChanges): array
    {
        $joined = $employee->joined_date?->toDateString();
        $lastPair = $employee->resigned_date === null ? null : $this->shiftDate($employee->resigned_date->toDateString(), -1);
        $ranges = [];
        foreach ($affectedPeriods as [$start, $end]) {
            $firstPair = $start === null ? $joined : max($this->shiftDate($start, -1), $joined);
            $through = $end === null || $lastPair === null ? ($end ?? $lastPair) : min($end, $lastPair);
            if ($firstPair === null || $through === null || $firstPair <= $through) {
                $ranges[] = [$firstPair, $through];
            }
        }
        if ($ranges === []) {
            return ['pairs' => [], 'repeats' => []];
        }
        // Single dates and short runs can check both boundaries without loading pattern definitions.
        if (array_all($ranges, fn (array $range): bool => $range[0] !== null && $range[1] !== null && $this->shiftDate($range[0], 6) >= $range[1])) {
            $pairs = [];
            foreach ($ranges as [$first, $through]) {
                for ($date = $first; $date <= $through; $date = $this->shiftDate($date, 1)) {
                    $pairs[$date] = $this->shiftDate($date, 1);
                }
            }

            return ['pairs' => $pairs, 'repeats' => []];
        }

        $boundaries = [];
        $assignments = $employee->shiftAssignments()->where('is_cancelled', false)
            ->get(['assignment_type', 'start_date', 'end_date']);
        foreach ($assignments as $assignment) {
            $start = $assignment->start_date?->toDateString();
            $end = $assignment->assignment_type === ShiftAssignmentType::SpecificDate ? $start : $assignment->end_date?->toDateString();
            $this->markPeriod($boundaries, $start, $end);
        }

        $currentRotations = $employee->shiftRotationAssignments()->where('is_active', true)
            ->whereHas('rotation', static fn ($patterns) => $patterns->where('status', 'active'))
            ->with('rotation:id,cycle_days')->orderBy('id')->get(['id', 'shift_rotation_id', 'anchor_date', 'end_date'])
            ->mapWithKeys(static fn ($rotation) => [$rotation->id => [
                $rotation->anchor_date->toDateString(), $rotation->end_date?->toDateString(), $rotation->rotation->cycle_days,
            ]])->all();
        $proposedRotations = array_filter(array_replace($currentRotations, $rotationChanges));
        ksort($proposedRotations);
        foreach ([...$currentRotations, ...$proposedRotations] as [$start, $end]) {
            $this->markPeriod($boundaries, $start, $end);
        }

        $holidays = HrHoliday::query()->forTenant($employee->tenant_id)
            ->whereHas('calendar', static fn ($calendar) => $calendar->where(static fn ($scope) => $scope
                ->where(static fn ($default) => $default->whereNull('organization_unit_id')->where('is_default', true))
                ->when($employee->organization_unit_id !== null, static fn ($scope) => $scope->orWhere('organization_unit_id', $employee->organization_unit_id))))
            ->when($joined !== null, static fn ($query) => $query->where('holiday_date', '>=', $joined))
            ->when($employee->resigned_date !== null, static fn ($query) => $query->where('holiday_date', '<=', $employee->resigned_date->toDateString()))
            ->pluck('holiday_date');
        $absences = $employee->absentShiftReallocations()->pluck('reallocation_date');
        foreach ([...$holidays, ...$absences, ...array_keys($commitmentPairs), ...array_values($commitmentPairs)] as $exception) {
            $date = CarbonImmutable::parse($exception, 'UTC')->toDateString();
            $this->markPeriod($boundaries, $date, $date);
        }

        // A change that starts on day N can affect the pair starting the previous day.
        $cuts = array_keys($boundaries);
        sort($cuts);
        $pairs = [];
        $repeats = [];
        foreach ($ranges as [$first, $through]) {
            $inside = array_values(array_filter($cuts, static fn (string $date) => ($first === null || $date > $first) && ($through === null || $date <= $through)));
            $earliestCut = $inside[0] ?? null;
            $start = $first ?? match (true) {
                $earliestCut !== null => $this->shiftDate($earliestCut, -7),
                $through !== null => $this->shiftDate($through, -6),
                default => $today->toDateString(),
            };
            $segments = [$start, ...$inside];
            foreach ($segments as $index => $segment) {
                $next = $segments[$index + 1] ?? ($through === null ? null : $this->shiftDate($through, 1));
                $before = $this->periodOn($currentRotations, $segment);
                $after = $this->periodOn($proposedRotations, $segment);
                $sampleDays = max($before, $after);
                $day = CarbonImmutable::parse($segment, 'UTC');
                for ($i = 0; $i < $sampleDays && ($next === null || $day->toDateString() < $next); $i++) {
                    $following = $day->addDay();
                    $pairs[$day->toDateString()] = $following->toDateString();
                    $day = $following;
                }
                if ($sampleDays % min($before, $after) !== 0 && ($next === null || $day->toDateString() < $next)) {
                    $repeats[] = [$segment, $next, $before, $after];
                }
            }
        }

        return ['pairs' => $pairs, 'repeats' => $repeats];
    }

    /** @param array<int, array{string, ?string, int}> $rotations */
    private function periodOn(array $rotations, string $date): int
    {
        foreach ($rotations as [$start, $end, $days]) {
            if ($start <= $date && ($end === null || $end >= $date)) {
                $cycle = max(1, $days);

                return $cycle % 7 === 0 ? $cycle : $cycle * 7;
            }
        }

        return 7;
    }

    /**
     * Look for a new or extended overlap after the sampled days. Inside the segment
     * the same two ordinary schedules repeat on the civil clock until the next cut.
     *
     * @param  array{string, ?string, int, int}  $segment
     * @param  array<string, array{string, CarbonImmutable, CarbonImmutable}>  $previous
     * @param  array<string, array{string, CarbonImmutable, CarbonImmutable}>  $proposed
     */
    public function repeatedConflict(array $segment, array $previous, array $proposed): ?CarbonImmutable
    {
        [$first, $end, $oldPeriod, $newPeriod] = $segment;
        $start = CarbonImmutable::parse($first, 'UTC');
        $shared = $this->greatestCommonDivisor($oldPeriod, $newPeriod);
        $combined = intdiv($oldPeriod, $shared) * $newPeriod;
        $limit = $end === null ? $combined : min($combined, (int) $start->diffInDays(CarbonImmutable::parse($end, 'UTC')));
        $sampleDays = max($oldPeriod, $newPeriod);
        $witness = $limit;
        $oldTimes = $this->civilOverlaps($start, $oldPeriod, $previous);
        // Each proposed phase can only meet previous phases with the same residue.
        // Their common interval lets us skip proposals that fit every possible phase.
        $common = array_fill(0, $shared, ['00:00:00', '24:00:00']);
        for ($i = 0; $i < $oldPeriod; $i++) {
            [$from, $to] = $oldTimes[$i] ?? ['24:00:00', '00:00:00'];
            $residue = $i % $shared;
            $common[$residue] = [max($common[$residue][0], $from), min($common[$residue][1], $to)];
        }

        foreach ($this->civilOverlaps($start, $newPeriod, $proposed) as $phase => [$from, $to]) {
            if ($from >= $common[$phase % $shared][0] && $to <= $common[$phase % $shared][1]) {
                continue;
            }
            $offset = $phase + intdiv($sampleDays - $phase + $newPeriod - 1, $newPeriod) * $newPeriod;
            for (; $offset < $witness; $offset += $newPeriod) {
                $baseline = $oldTimes[$offset % $oldPeriod] ?? null;
                if ($baseline === null || $from < $baseline[0] || $to > $baseline[1]) {
                    $witness = $offset;
                    break;
                }
            }
        }

        return $witness < $limit ? $start->addDays($witness) : null;
    }

    /**
     * @param  array<string, array{string, CarbonImmutable, CarbonImmutable}>  $overlaps
     * @return array<int, array{string, string}>
     */
    private function civilOverlaps(CarbonImmutable $day, int $period, array $overlaps): array
    {
        $phases = [];
        for ($i = 0; $i < $period; $i++, $day = $day->addDay()) {
            $overlap = $overlaps[$day->toDateString()] ?? null;
            if ($overlap !== null) {
                $phases[$i] = [$overlap[1]->format('H:i:s'), $overlap[2]->format('H:i:s')];
            }
        }

        return $phases;
    }

    private function greatestCommonDivisor(int $left, int $right): int
    {
        while ($right !== 0) {
            [$left, $right] = [$right, $left % $right];
        }

        return $left;
    }

    /** @param array<string, true> $boundaries */
    private function markPeriod(array &$boundaries, ?string $start, ?string $end): void
    {
        if ($start !== null) {
            $boundaries[$start] = $boundaries[$this->shiftDate($start, -1)] = true;
        }
        if ($end !== null) {
            $boundaries[$end] = $boundaries[$this->shiftDate($end, 1)] = true;
        }
    }

    private function shiftDate(string $date, int $days): string
    {
        return CarbonImmutable::parse($date, 'UTC')->addDays($days)->toDateString();
    }
}

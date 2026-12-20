<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Modules\Core\Services\DecimalMath;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Models\Agreement;

final class RentalDriverPricing
{
    public function __construct(private readonly DecimalMath $math) {}

    /** @return array{amount: string, formula: string, days?: int, daily_rate?: string} */
    public function forPeriod(Agreement $agreement, CarbonImmutable $from, CarbonImmutable $until, ?string $quotedRate = null): array
    {
        $rate = $quotedRate ?? (string) ($agreement->terms['driver_rate'] ?? '0');
        $from = $from->startOfDay();
        $end = $until->startOfDay()->addDay();
        if (! $this->math->isPositive($rate)) {
            return ['amount' => '0.000000', 'formula' => ''];
        }
        if ($agreement->basis === RentalBasis::Daily) {
            $days = (int) $from->diffInDays($end);

            return ['amount' => $this->math->mul($rate, $days), 'formula' => "{$days} days × {$rate}/day", 'days' => $days, 'daily_rate' => $rate];
        }

        $anchor = $agreement->starts_on !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d', $agreement->starts_on->format('Y-m-d'), $from->getTimezone())->startOfDay()
            : $from;
        $offset = ($from->year - $anchor->year) * 12 + $from->month - $anchor->month;
        if ($anchor->addMonthsNoOverflow($offset)->greaterThan($from)) {
            $offset--;
        }

        $total = '0.000000';
        $segments = [];
        while (($cycleStart = $anchor->addMonthsNoOverflow($offset))->lessThan($end)) {
            $cycleEnd = $anchor->addMonthsNoOverflow(++$offset);
            $segFrom = $cycleStart->max($from);
            $segEnd = $cycleEnd->min($end);
            $days = (int) $segFrom->diffInDays($segEnd);
            $denominator = (int) $cycleStart->diffInDays($cycleEnd);
            $before = $this->math->div($this->math->mul($rate, (int) $cycleStart->diffInDays($segFrom)), $denominator);
            $through = $this->math->div($this->math->mul($rate, (int) $cycleStart->diffInDays($segEnd)), $denominator);
            $total = $this->math->add($total, $this->math->sub($through, $before));
            $segments[] = "{$days}/{$denominator} days (".$segFrom->toDateString().' to '.$segEnd->subDay()->toDateString().')';
        }

        $formula = count($segments) > 4
            ? "{$rate} per agreement month across ".count($segments).' billing periods'
            : $rate.'/month × ('.implode(' + ', $segments).')';

        return ['amount' => $total, 'formula' => $formula];
    }
}

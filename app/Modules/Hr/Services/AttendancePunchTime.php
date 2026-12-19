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
use InvalidArgumentException;

final class AttendancePunchTime
{
    private const SECONDS_PER_DAY = 86400;

    public static function parse(string $value, string $timezone): CarbonImmutable
    {
        $fields = date_parse($value);
        if ($fields['error_count'] > 0 || $fields['warning_count'] > 0
            || $fields['year'] === false || $fields['month'] === false || $fields['day'] === false) {
            throw new InvalidArgumentException('Enter a valid punch date and time.');
        }

        $instant = CarbonImmutable::parse($value, $timezone);
        if (in_array($fields['zone_type'] ?? null, [1, 2], true)) {
            return $instant;
        }

        $wallTime = sprintf(
            '%04d-%02d-%02d %02d:%02d:%02d',
            $fields['year'], $fields['month'], $fields['day'], $fields['hour'] ?: 0, $fields['minute'] ?: 0, $fields['second'] ?: 0,
        );
        if ($wallTime !== $instant->toDateTimeString()) {
            throw new InvalidArgumentException('Punch time does not exist in the configured timezone. Verify the source timestamp.');
        }

        $seconds = $instant->getTimestamp();
        $wallSeconds = $seconds + $instant->getOffset();
        $transitions = $instant->getTimezone()->getTransitions($seconds - self::SECONDS_PER_DAY, $seconds + self::SECONDS_PER_DAY);
        $previousOffset = null;
        foreach ($transitions ?: [] as $transition) {
            if ($previousOffset !== null
                && $wallSeconds >= $transition['ts'] + $transition['offset']
                && $wallSeconds < $transition['ts'] + $previousOffset) {
                throw new InvalidArgumentException('Punch time occurs twice in the configured timezone. Include the UTC offset from the source.');
            }
            $previousOffset = $transition['offset'];
        }

        return $instant;
    }

    public static function forStorage(CarbonImmutable $instant): CarbonImmutable
    {
        $storage = $instant->setTimezone(date_default_timezone_get());
        if (CarbonImmutable::parse($storage->toDateTimeString(), $storage->getTimezone())->getTimestamp() !== $instant->getTimestamp()) {
            throw new InvalidArgumentException('The application storage timezone cannot represent this punch instant. Review the server timezone.');
        }

        return $storage;
    }
}

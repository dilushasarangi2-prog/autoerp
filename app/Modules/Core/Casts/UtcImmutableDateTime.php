<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Core\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** @implements CastsAttributes<CarbonImmutable, DateTimeInterface|string|int|float> */
final class UtcImmutableDateTime implements CastsAttributes
{
    public bool $withoutObjectCaching = true;

    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        $format = $model->getDateFormat();
        $parsed = is_string($value) ? CarbonImmutable::createFromFormat('!'.$format, $value, 'UTC') : false;

        return $parsed instanceof CarbonImmutable
            ? $parsed
            : CarbonImmutable::parse((string) $value, 'UTC')->utc();
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $instant = match (true) {
            $value instanceof DateTimeInterface => CarbonImmutable::instance($value)->utc(),
            is_numeric($value) => CarbonImmutable::createFromTimestamp($value, 'UTC'),
            default => CarbonImmutable::parse((string) $value, 'UTC')->utc(),
        };

        return $instant->format($model->getDateFormat());
    }
}

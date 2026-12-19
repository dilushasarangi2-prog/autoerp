<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Auth\Casts;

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
        // Auth stores UTC clock values without an offset.
        return $value === null
            ? null
            : CarbonImmutable::createFromFormat('!'.$model->getDateFormat(), $value, 'UTC');
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $instant = is_numeric($value)
            ? CarbonImmutable::createFromTimestamp($value, 'UTC')
            : CarbonImmutable::parse($value, 'UTC')->utc();

        return $instant->format($model->getDateFormat());
    }
}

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

final readonly class ShiftHoursData
{
    public string $startTime;

    public string $endTime;

    public function __construct(string $startTime, string $endTime, public bool $isOvernight)
    {
        $this->startTime = str_pad($startTime, 8, ':00');
        $this->endTime = str_pad($endTime, 8, ':00');
    }
}

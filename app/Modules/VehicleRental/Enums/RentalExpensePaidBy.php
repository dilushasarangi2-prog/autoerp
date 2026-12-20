<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Enums;

enum RentalExpensePaidBy: string
{
    case Company = 'company';
    case Owner = 'owner';
    case DriverEmployee = 'driver_employee';

    public function label(): string
    {
        return match ($this) {
            self::Company => 'Company',
            self::Owner => 'Vehicle Owner',
            self::DriverEmployee => 'Driver / Employee',
        };
    }
}

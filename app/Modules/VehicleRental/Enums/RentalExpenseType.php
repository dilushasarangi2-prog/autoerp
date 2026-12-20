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

enum RentalExpenseType: string
{
    case Fuel = 'fuel';
    case Toll = 'toll';
    case Parking = 'parking';
    case Maintenance = 'maintenance';
    case Cleaning = 'cleaning';
    case Fine = 'fine';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Fuel => 'Fuel',
            self::Toll => 'Toll Fee',
            self::Parking => 'Parking Fee',
            self::Maintenance => 'Maintenance / Repair',
            self::Cleaning => 'Cleaning / Detailing',
            self::Fine => 'Traffic Fine',
            self::Other => 'Other Expense',
        };
    }
}

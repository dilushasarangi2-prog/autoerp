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

enum AgreementAdjustmentPartyScope: string
{
    case Customer = 'customer';
    case Owner = 'owner';
    case Both = 'both';

    public function label(): string
    {
        return match ($this) {
            self::Customer => 'Customer Only',
            self::Owner => 'Owner Only',
            self::Both => 'Both Customer & Owner',
        };
    }
}

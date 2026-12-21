<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Enums;

enum RentalBalanceStatus: string
{
    case Receivable = 'Receivable';
    case Payable = 'Payable';
    case Credit = 'Net credit';
    case Settled = 'Settled';
    case Review = 'Needs reconciliation';
}

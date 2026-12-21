<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Enums;

enum CustomerReportType: string
{
    case BalanceReview = 'balance_review';
    case Statement = 'customer_copy';
}

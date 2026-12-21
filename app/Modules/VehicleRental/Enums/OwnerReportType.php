<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Enums;

enum OwnerReportType: string
{
    case Summary = 'summary';
    case Withholding = 'wht_ledger';
    case PaymentAllocations = 'statement_detail_1';
    case BillBreakdown = 'statement_detail_2';
    case OwnerStatement = 'owner_statement';
    case VehicleStatement = 'vehicle_statement';

    case BalanceReview = 'balance_review';
    case OwnerCopy = 'owner_copy';

    public function isStatement(): bool
    {
        return in_array($this, [self::OwnerStatement, self::VehicleStatement, self::BalanceReview, self::OwnerCopy], true);
    }
}

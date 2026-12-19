<?php

declare(strict_types=1);

namespace Modules\Payroll\Enums;

enum ApitSchedule03Basis: string
{
    case Annual = 'annual';
    case CombinedMonthly = 'combined_monthly';
}

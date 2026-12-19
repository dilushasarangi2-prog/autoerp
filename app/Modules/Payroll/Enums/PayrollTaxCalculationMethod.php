<?php

declare(strict_types=1);

namespace Modules\Payroll\Enums;

enum PayrollTaxCalculationMethod: string
{
    case Marginal = 'marginal';
    case WholeIncome = 'whole_income';
}

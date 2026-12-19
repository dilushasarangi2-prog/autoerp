<?php

declare(strict_types=1);

namespace Modules\Payroll\Enums;

enum PayrollTaxablePayBasis: string
{
    case AfterEmployeeContributions = 'after_employee_contributions';
    case BeforeEmployeeContributions = 'before_employee_contributions';
}

<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Enums;

enum SalaryComponentType: string
{
    case Earning = 'earning';
    case NonCashBenefit = 'non_cash_benefit';
    case Deduction = 'deduction';
    case Statutory = 'statutory';
    case EmployerContribution = 'employer_contribution';

    public const STRUCTURE_TYPES = [self::Earning, self::NonCashBenefit, self::Deduction];

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

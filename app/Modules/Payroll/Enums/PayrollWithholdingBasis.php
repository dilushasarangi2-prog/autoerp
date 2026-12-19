<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Enums;

enum PayrollWithholdingBasis: string
{
    case PayRun = 'pay_run';
    case CalendarMonth = 'calendar_month';
    case AssessmentYear = 'assessment_year';
    case EmployerCalendarMonth = 'employer_calendar_month';
    case EmployerLumpSum = 'employer_lump_sum';

    public function isMonthly(): bool
    {
        return $this === self::CalendarMonth || $this === self::EmployerCalendarMonth;
    }

    public function isEmployerPaid(): bool
    {
        return $this === self::EmployerCalendarMonth || $this === self::EmployerLumpSum;
    }
}

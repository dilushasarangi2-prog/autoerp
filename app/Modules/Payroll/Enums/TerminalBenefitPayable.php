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

use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitEvent;

enum TerminalBenefitPayable: string
{
    case Award = 'award';
    case EmployeeRelease = 'employee_release';
    case IrdRemittance = 'ird_remittance';

    public function amount(PayrollTerminalBenefit $benefit, PayrollTerminalBenefitEvent $source): string
    {
        return match ($this) {
            self::Award => $benefit->assessment['cash_after_retention'],
            self::EmployeeRelease => $source->release_amount,
            self::IrdRemittance => $source->remit_amount,
        };
    }

    public function role(): FinanceAccountRoleCode
    {
        return $this === self::IrdRemittance ? FinanceAccountRoleCode::WithholdingPayable : FinanceAccountRoleCode::SalariesPayable;
    }

    public function journalLineNumber(PayrollTerminalBenefitEvent $source): int
    {
        // Older journals retain the same line order but only label the held liability.
        return $this === self::IrdRemittance && $source->release_amount !== '0.00' ? 3 : 2;
    }
}

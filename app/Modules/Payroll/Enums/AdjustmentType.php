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

enum AdjustmentType: string
{
    case Addition = 'addition';
    case Deduction = 'deduction';
    case RetroPay = 'retro_pay';
    case Reimbursement = 'reimbursement';
    case EmployerExpenseReimbursement = 'employer_expense_reimbursement';
    case EligibleMedicalReimbursement = 'eligible_medical_reimbursement';
    case Correction = 'correction';
    case Bonus = 'bonus';

    public function label(): string
    {
        return match ($this) {
            self::Addition => 'Addition',
            self::Deduction => 'Deduction',
            self::RetroPay => 'Retroactive pay',
            self::Reimbursement => 'Reimbursement',
            self::EmployerExpenseReimbursement => 'Employer expense reimbursement',
            self::EligibleMedicalReimbursement => 'Eligible medical reimbursement',
            self::Correction => 'Deduction correction',
            self::Bonus => 'Bonus',
        };
    }

    public function isExcludedReimbursement(): bool
    {
        return $this === self::EmployerExpenseReimbursement || $this === self::EligibleMedicalReimbursement;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

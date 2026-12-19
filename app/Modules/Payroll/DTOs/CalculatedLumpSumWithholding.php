<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\DTOs;

final readonly class CalculatedLumpSumWithholding
{
    /**
     * @param  array<string, int|string|null>  $evidence
     * @param  list<array{source_payslip_id: int, taxable_pay: string, withheld: string}>  $sources
     * @param  array{threshold_from: string, threshold_to: ?string, rate_percentage: string, fixed_deduction: string}  $formula
     */
    public function __construct(
        public string $amount,
        public array $evidence,
        public array $sources,
        public array $formula,
        public bool $employerPaid = false,
        public ?array $arrearsCredit = null,
    ) {}
}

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

final readonly class CalculatedWithholding
{
    /**
     * @param array{
     *     tax_table_id: ?int, withholding_assignment_id: ?int, tax_table_code: ?string,
     *     assessment_reference: ?string, taxable_pay_basis: string, taxable_pay: string
     * } $source
     * @param null|array{
     *     tax_table_id: int, payer_workspace_id: ?int, previous_payslip_id: ?int, month_start: string,
     *     sequence: int, taxable_pay_basis: string, cumulative_taxable: string, cumulative_withholding: string
     * } $monthlyEvidence
     * @param  array{threshold_from: string, threshold_to: ?string, rate_percentage: string, fixed_deduction: string}|null  $formula
     * @param null|array{
     *     payer_workspace_id: ?int, year_start: string, opening_through: ?string, opening_taxable_pay: string,
     *     opening_withheld: string, opening_reference: ?string, cumulative_taxable_pay: string, withheld_before: string, tax_due: string
     * } $annualEvidence
     * @param  list<array{source_payslip_id: int, taxable_pay: string, withheld: string}>  $annualSources
     */
    public function __construct(
        public string $amount,
        public string $taxableBase,
        public array $source,
        public ?array $monthlyEvidence = null,
        public ?array $formula = null,
        public ?array $annualEvidence = null,
        public array $annualSources = [],
        public bool $employerPaid = false,
    ) {}
}

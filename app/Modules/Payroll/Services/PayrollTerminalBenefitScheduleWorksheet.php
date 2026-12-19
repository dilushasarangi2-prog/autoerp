<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\Enums\TerminalBenefitScheduleEvidenceStatus;
use Modules\Payroll\Models\PayrollTerminalBenefit;

final class PayrollTerminalBenefitScheduleWorksheet
{
    private const COLUMNS = [
        'Serial No. of Pay Sheet', 'Name of Employee with Initials', 'Employment From Date', 'Employment To Date',
        'Once and for all Cash Payment', 'Once and for all Non-cash Benefits', 'Total Once and for all Payment',
        'Total Retained', 'Direction Serial No.', 'Date of Direction', 'Tax Deducted', 'Date of Payment',
        'Employee NIC', 'Employee Passport No.', 'Employee TIN',
    ];

    public function __construct(
        private readonly PayrollTerminalBenefitAnnualReview $annual,
        private readonly DecimalMath $math,
    ) {}

    /** @param resource $output */
    public function write($output, int $tenantId, array $workspaceIds, int $year, int $employerAssessment): void
    {
        PayrollApitWorksheetCsv::put($output, self::COLUMNS);
        $hasAwards = false;
        foreach ($this->annual->schedule02Assessments($tenantId, $workspaceIds, $year, $employerAssessment) as [$benefit, $row]) {
            PayrollApitWorksheetCsv::put($output, $this->worksheetRow($benefit, $row, $year));
            $hasAwards = true;
        }
        if (! $hasAwards) {
            throw ValidationException::withMessages(['employer_assessment' => 'There are no active posted awards for this employer and assessment year.']);
        }
    }

    private function worksheetRow(PayrollTerminalBenefit $benefit, array $row, int $year): array
    {
        $issue = $this->filingIssue($benefit, $row, $year);
        if ($issue !== null) {
            throw ValidationException::withMessages(['employer_assessment' => $row['reference'].'. '.$issue]);
        }

        $review = $benefit->scheduleEvidence;
        $identity = $review->identityRevision->identity;
        $hasDirection = $row['resolution_action'] === 'direction';

        return [
            $review->evidence['pay_sheet_serial'],
            $review->evidence['name_with_initials'],
            $review->service_from->format('m/d/Y'),
            $benefit->termination_date->format('m/d/Y'),
            $row['gross_cash'],
            $row['non_cash'],
            $this->math->add($row['gross_cash'], $row['non_cash'], 2),
            $this->math->isPositive($row['assessed_retention']) ? $row['assessed_retention'] : null,
            $hasDirection ? $row['resolution_reference'] : null,
            PayrollApitWorksheetCsv::date($row['direction_issued_date']),
            $this->math->isPositive($row['ird_remitted']) ? $row['ird_remitted'] : null,
            PayrollApitWorksheetCsv::date($row['remittance_dates'][0] ?? null),
            $identity['identity_type'] === 'nic' ? $identity['identity_number'] : null,
            $identity['identity_type'] === 'passport' ? $identity['identity_number'] : null,
            $identity['tin'] ?? null,
        ];
    }

    public function filingIssue(PayrollTerminalBenefit $benefit, array $row, int $year): ?string
    {
        if ($row['schedule_checks'] !== []) {
            return 'Resolve the Schedule 02 checks in annual review.';
        }
        if ($row['schedule_employee_evidence'] !== TerminalBenefitScheduleEvidenceStatus::Current->value) {
            return 'Review the current Schedule 02 employee evidence.';
        }
        $review = $benefit->scheduleEvidence;
        $identity = $review->identityRevision->identity;
        $tin = $identity['tin'] ?? null;
        if ($tin === null && ($identity['tin_not_required_year'] ?? null) !== $year) {
            return 'Review the employee TIN or the exception for the selected assessment year.';
        }
        $direction = null;
        if ($row['resolution_action'] === 'direction') {
            $direction = $row['resolution_reference'];
            if (blank($direction) || mb_strlen($direction) > 10 || $row['direction_issued_date'] === null) {
                return 'Verify the direction issue date and the serial of up to 10 characters.';
            }
        }
        foreach ([$review->evidence['pay_sheet_serial'], $review->evidence['name_with_initials'], $direction, $identity['identity_number'], $tin] as $field) {
            if (! PayrollApitWorksheetCsv::safeText($field)) {
                return 'Correct the unsupported characters in the reviewed filing fields.';
            }
        }

        return null;
    }
}

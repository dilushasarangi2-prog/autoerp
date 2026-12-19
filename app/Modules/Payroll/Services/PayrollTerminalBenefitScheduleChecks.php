<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\Enums\TerminalBenefitScheduleEvidenceStatus;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Models\PayrollTerminalBenefit;

final class PayrollTerminalBenefitScheduleChecks
{
    public function __construct(
        private readonly PayrollTerminalBenefitScheduleEvidence $evidence,
        private readonly DecimalMath $math,
    ) {}

    /** @param Builder<PayrollTerminalBenefit> $visible Awards for one verified employer in authorized workspaces. */
    public function duplicates(Builder $visible): array
    {
        $first = [];
        $issues = [];
        $awards = $visible->whereIn('status', [TerminalBenefitStatus::Posted, TerminalBenefitStatus::Resolved])
            ->whereHas('scheduleEvidence')->select(['id', 'employee_id', 'status'])
            ->with([
                'employerEvidence' => fn (HasOne $payer) => $payer->select($payer->getRelated()->qualifyColumns(['id', 'terminal_benefit_id'])),
                'employeeForFiling:id',
                'employeeForFiling.currentTaxIdentityReview' => fn (HasOne $identity) => $identity->select($identity->getRelated()->qualifyColumns(['id', 'employee_id'])),
                'scheduleEvidence.identityRevision:id,identity',
            ]);

        foreach ($awards->lazyById(200) as $award) {
            if ($this->evidence->state($award) !== TerminalBenefitScheduleEvidenceStatus::Current) {
                continue;
            }
            $review = $award->scheduleEvidence;
            $identity = $review->identityRevision->identity;
            $keys = [
                'duplicate_pay_sheet' => $review->evidence['pay_sheet_serial'],
                'duplicate_nic' => $identity['identity_type'] === 'nic' ? $identity['identity_number'] : null,
                'duplicate_passport' => $identity['identity_type'] === 'passport' ? $identity['identity_number'] : null,
                'duplicate_tin' => $identity['tin'] ?? null,
            ];
            foreach ($keys as $issue => $value) {
                if (blank($value)) {
                    continue;
                }
                $key = hash('sha256', $issue.':'.mb_strtolower(trim($value)));
                if (isset($first[$key])) {
                    $issues[$first[$key]][$issue] = $issue;
                    $issues[$award->id][$issue] = $issue;
                } else {
                    $first[$key] = $award->id;
                }
            }
        }

        return array_map(array_values(...), $issues);
    }

    public function settlementIssues(array $row): array
    {
        if (! in_array($row['status'], [TerminalBenefitStatus::Posted->value, TerminalBenefitStatus::Resolved->value], true)) {
            return [];
        }

        return array_keys(array_filter([
            'award_outside_year' => $row['award_spans_assessment_years'],
            'remittance_outside_year' => $row['remittance_outside_assessment_year'],
            'split_remittance' => count($row['remittance_dates']) > 1,
            'direction_window' => $row['direction_late'] || $row['resolution_action'] === 'expiry',
            'pending_direction' => $row['direction_deadline'] !== null && $row['resolution_action'] === null,
            'award_cash_outstanding' => $this->math->isPositive($row['employee_cash_due']),
            'tax_outstanding' => $row['ird_payable'] !== null && $this->math->compare($row['ird_remitted'], $row['ird_payable']) < 0,
        ]));
    }
}

<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Services\EmployeeTaxIdentityService;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollTerminalBenefit;

final class PayrollApitCertificateReview
{
    public function __construct(
        private readonly PayrollPayRunEmployerEvidence $employers,
        private readonly EmployeeTaxIdentityService $employeeIdentity,
        private readonly PayrollApitCertificateEvidence $certificateEvidence,
        private readonly PayrollApitPaidEvidence $paidEvidence,
        private readonly PayrollApitOpeningEvidence $openingEvidence,
        private readonly DecimalMath $math,
    ) {}

    /** @param list<int> $accessibleWorkspaces */
    public function review(PayrollPayslip $anchor, string $today, array $accessibleWorkspaces, int $page, int $perPage, bool $forIssuance = false, ?string $remittedThrough = null): array
    {
        $workspace = $anchor->organization_unit_id;
        $employee = $anchor->employee;
        $payout = $anchor->payRun->period->payout_date->toDateString();
        $start = PayrollAssessmentYearWithholdingService::startsOn($payout);
        $end = PayrollAssessmentYearWithholdingService::endsOn($start);

        $paid = PayrollPayslip::query()->forTenant($anchor->tenant_id)
            ->where('employee_id', $anchor->employee_id)->where('status', PayslipStatus::Paid)
            ->whereHas('payRun.period', fn (Builder $periods) => $periods->whereBetween('payout_date', [$start, min($today, $end)]));
        $unassignedPayroll = (clone $paid)->forWorkspaceEvidence($anchor->tenant_id, $workspace)->whereNull('organization_unit_id')->exists();
        $anchorEvidence = $anchor->payRun->employerEvidence;
        $anchorConfirmed = $anchorEvidence?->confirmedFor($payout) ?? false;
        $workspaces = $anchorConfirmed ? array_values(array_unique([$workspace, ...$accessibleWorkspaces])) : [$workspace];
        $outside = $forIssuance ? (clone $paid)->where(fn (Builder $query) => $query->whereNull('organization_unit_id')
            ->orWhereNotIn('organization_unit_id', $workspaces)) : null;
        $otherPayroll = ! $anchorConfirmed && (clone $paid)->whereIn('organization_unit_id', $accessibleWorkspaces)
            ->where('organization_unit_id', '!=', $workspace)->exists();
        $paid->whereIn('organization_unit_id', $workspaces);
        $employer = $this->employers->profileFor($anchor);
        $tin = $employer['tin'] ?? null;
        $tin = PayrollPayRunEmployerEvidence::validTin($tin) ? $tin : null;
        $identityRevision = $this->employeeIdentity->current($employee);
        $identity = $identityRevision?->identity;
        $employmentEvidence = $tin === null ? [] : $this->certificateEvidence
            ->latestForEmployees($anchor->tenant_id, $start, $tin, [$anchor->employee_id], $workspaces)[$anchor->employee_id] ?? [];
        $evidence = $employmentEvidence[$workspace] ?? null;
        $evidenceDetails = $evidence?->activeEvidence();
        $employerChanged = $evidence === null && $this->certificateEvidence->hasRecordedEvidence($anchor->tenant_id, $anchor->organization_unit_id, $start, $anchor->employee_id);
        $employmentPeriods = [];
        $serials = [];
        foreach ($employmentEvidence as $unit => $revision) {
            $record = $revision->activeEvidence();
            if ($record !== null) {
                $employmentPeriods[$unit] = $record;
            }
        }
        $externalRegisters = array_filter(array_column($employmentPeriods, 'external_register'));
        $classifications = [];
        $review = [];
        if (! $anchorConfirmed) {
            $review[] = 'Verify the employer for this payment against its original records. The workspace totals are provisional.';
        }
        if ($identity === null) {
            $review[] = 'Record a reviewed employee tax identity in HR.';
        } elseif ($identity['identity_type'] !== 'nic') {
            $review[] = 'Confirm with the IRD how to report the employee’s passport on the applicable T-10 form.';
        }
        if ($identity !== null && ! isset($identity['tin']) && ($identity['tin_not_required_year'] ?? null) !== (int) substr($start, 0, 4)) {
            $review[] = 'The review of why a TIN is not required must cover this assessment year.';
        }
        if ($employerChanged) {
            $review[] = 'Record the classification and pay-sheet serial for this paying employer. Earlier employer reviews stay with their original payments.';
        } elseif ($evidenceDetails === null) {
            $review[] = 'Record the employee’s reviewed employment classification and pay-sheet serial for this assessment year.';
        }
        if ($otherPayroll) {
            $review[] = 'This employee also has paid payroll in another workspace you can access. Confirm the legal employer’s full coverage.';
        }
        if ($unassignedPayroll) {
            $review[] = 'Confirm the legal employer for older paid payslips without a paying workspace.';
        }
        if (PayrollTerminalBenefit::query()->inWorkspace($anchor->tenant_id, $workspace)
            ->where('employee_id', $employee->id)->whereIn('status', [TerminalBenefitStatus::Posted, TerminalBenefitStatus::Resolved])
            ->where(fn (Builder $dates) => $dates->whereBetween('termination_date', [$start, $end])
                ->orWhereBetween('retention_date', [$start, min($today, $end)])
                ->orWhereHas('payments', fn (Builder $payments) => $payments->whereBetween('payment_date', [$start, min($today, $end)])))
            ->exists()) {
            $review[] = 'Review terminal benefits separately for this employee.';
        }

        $totals = array_fill_keys([
            'taxable_cash', 'taxable_non_cash', 'tax_on_tax', 'excluded_benefits', 'gross_taxable_remuneration',
            'employee_withholding', 'arrears_credit', 'remitted', 'unmatched',
        ], '0.000000');
        $serviceFrom = null;
        $serviceThrough = null;
        $rows = [];
        $count = 0;
        $incomplete = 0;
        $serviceEvidenceMissing = false;
        $unverified = false;
        $different = false;
        $crossWorkspace = false;
        $sources = [];
        $openings = [];
        $selectedOpening = null;
        foreach ($paid->with([
            ...$this->paidEvidence->relations($remittedThrough ?? $today),
            'payRun.employerEvidence',
            'employmentSource:payslip_id,effective_start,effective_end',
            'assessmentYearWithholding:id,payslip_id,opening_through,opening_taxable_pay,opening_withheld,opening_reference',
        ])->lazyById(100) as $slip) {
            $payoutDate = $slip->payRun->period->payout_date->toDateString();
            $payerEvidence = $slip->payRun->employerEvidence;
            $confirmed = $payerEvidence?->confirmedFor($payoutDate) ?? false;
            $sameEmployer = $confirmed && $payerEvidence->employer['tin'] === $tin;
            $sameWorkspace = $slip->organization_unit_id === $workspace;
            if (! $sameWorkspace && ! $sameEmployer) {
                $unverified = $unverified || ! $confirmed;

                continue;
            }

            $belongsToOtherEmployer = $confirmed && ! $sameEmployer && $tin !== null;
            $included = $anchorConfirmed ? $sameEmployer : ! $belongsToOtherEmployer;
            $different = $different || $belongsToOtherEmployer;
            $unverified = $unverified || ! $confirmed;
            $crossWorkspace = $crossWorkspace || ! $sameWorkspace;
            $record = $employmentPeriods[$slip->organization_unit_id] ?? null;
            $classification = $included ? PayrollApitCertificateEvidence::classificationOn($record['periods'] ?? [], $payoutDate) : null;
            $amounts = $this->paidEvidence->amounts($slip, $employee);
            $openingNeedsReview = false;
            if ($included) {
                $opening = $this->openingEvidence->snapshot($slip->assessmentYearWithholding);
                if ($opening !== null) {
                    $prior = $confirmed && $this->openingEvidence->isReviewedPriorEmployer($opening, $record, $identityRevision?->id);
                    $details = $record['opening_review'] ?? null;
                    $editable = $slip->id === $anchor->id && isset($details['payments']) && $details['snapshot'] === $opening;
                    $external = $editable && $confirmed && $this->openingEvidence->reviewedEmployerPayroll($opening, $record, $identityRevision?->id) !== null;
                    unset($opening['source_reference']);
                    if (! $prior) {
                        $openings[] = $opening + ['id' => $slip->assessmentYearWithholding->id];
                        $openingNeedsReview = true;
                    }
                    if ($slip->id === $anchor->id) {
                        $selectedOpening = $opening + [
                            'prior_employer_reviewed' => $prior,
                            'external_payroll_reviewed' => $external,
                            'external_payroll' => $editable ? [
                                'evidence_reference' => $details['evidence_reference'],
                                'payments' => array_map(static fn (array $payment): array => Arr::except($payment, ['classification', 'gross_taxable_remuneration']), $details['payments']),
                            ] : null,
                        ];
                    }
                }
                $classifications[$classification ?? 'missing'] = true;
                if ($record !== null) {
                    $serials[$record['pay_sheet_serial']] = true;
                }
                if ($forIssuance) {
                    $sources[] = [
                        'payslip_id' => $slip->id,
                        'payout_date' => $payoutDate,
                        'journal_id' => $slip->payRun->finance_journal_id,
                        'employer_revision_id' => $payerEvidence?->id,
                        'employment_revision_id' => ($employmentEvidence[$slip->organization_unit_id] ?? null)?->id,
                        'remittance_ids' => $slip->apitRemittances->modelKeys(),
                    ];
                }
            }
            if ($included && $amounts === null) {
                $incomplete++;
            } elseif ($included) {
                foreach ($amounts as $field => $amount) {
                    $totals[$field] = $this->math->add($totals[$field], $amount);
                }
            }

            if ($included && ! $slip->payRun->pay_run_type->isOffCycle()) {
                $from = $slip->employmentSource?->effective_start->toDateString();
                $through = $slip->employmentSource?->effective_end->toDateString();
                if ($from === null || $through === null) {
                    $serviceEvidenceMissing = true;
                } else {
                    $serviceFrom = $serviceFrom === null ? $from : min($serviceFrom, $from);
                    $serviceThrough = $serviceThrough === null ? $through : max($serviceThrough, $through);
                }
            }

            if ($count >= ($page - 1) * $perPage && $count < $page * $perPage) {
                $rows[] = [
                    'payslip_id' => $sameWorkspace ? $slip->id : null,
                    'payslip_number' => $slip->payslip_number,
                    'payout_date' => $payoutDate,
                    'other_workspace' => ! $sameWorkspace,
                    'employer_scope' => $belongsToOtherEmployer ? 'different' : ($confirmed ? 'confirmed' : 'unverified'),
                    'included_in_totals' => $included,
                    'employment_classification' => $classification,
                    'opening_needs_review' => $openingNeedsReview,
                    'amounts' => $amounts,
                ];
            }
            $count++;
        }
        if ($incomplete > 0) {
            $review[] = 'Reconcile the marked payslips against their original payroll and posted LKR journals before using the assessment totals.';
        }
        if ($anchorConfirmed && $unverified) {
            $review[] = 'Payments with an unverified employer are excluded from these totals. Review their original payer records.';
        }
        if ($different) {
            $review[] = 'Payments verified for a different employer are excluded from these totals.';
        }
        if (count($serials) > 1) {
            $review[] = 'Source workspaces use different pay-sheet serials. Confirm the serial to report for this employer.';
        }
        if ($this->math->isPositive($totals['unmatched'])) {
            $review[] = 'Match any outstanding APIT payments to the supporting Finance journals.';
        }
        if ($openings !== []) {
            $review[] = 'Review the earlier withholding balance. Verify another employer’s T-10 on the payslip that used the balance, or prepare from external payroll for the same employer.';
        }
        if ($externalRegisters !== []) {
            $review[] = 'Prepare from external payroll to include the payments in the reviewed payroll register on the T-10.';
        }
        if ($serviceEvidenceMissing || $serviceFrom === null || $serviceFrom < $start || $serviceThrough > $end) {
            $review[] = 'Confirm the period of service covered by the payroll evidence for this assessment year.';
        }
        if ($employmentPeriods !== [] && isset($classifications['missing'])) {
            $review[] = 'Employment evidence does not cover every payroll payout date shown in this review.';
        }
        if (isset($classifications['primary'], $classifications['secondary'])) {
            $review[] = 'Payroll includes both primary and secondary employment. Confirm the IRD certificate treatment for the separate periods.';
        }

        $result = [
            'payslip_id' => $anchor->id,
            'payslip_number' => $anchor->payslip_number,
            'payout_date' => $payout,
            'assessment_start' => $start,
            'assessment_end' => $end,
            'reviewed_through' => $today,
            'employee' => $employee->only(['display_name', 'employee_number']),
            'employer_name' => $employer['legal_name'] ?? null,
            'employer_tin_ending' => $tin === null ? null : substr($tin, -4),
            'employer_token' => $this->certificateEvidence->employerToken($anchor->tenant_id, $anchor->organization_unit_id, $tin),
            'employer_evidence' => $anchorEvidence === null ? null : $this->employers->display($anchorEvidence),
            'employer_confirmed' => $anchorConfirmed,
            'includes_other_workspaces' => $crossWorkspace,
            'employee_tin_ending' => isset($identity['tin']) ? substr($identity['tin'], -4) : null,
            'employee_tin_not_required_year' => $identity['tin_not_required_year'] ?? null,
            'employee_identity_type' => $identity['identity_type'] ?? null,
            'employee_identity_version' => $identity === null ? null : $identityRevision->row_version,
            'employment_classification' => count($classifications) === 1 && ! isset($classifications['missing']) ? array_key_first($classifications) : null,
            'employment_evidence' => $evidence === null ? null : $this->certificateEvidence->display($evidence->loadMissing('reviewer:id,first_name,last_name'), $tin),
            'employment_evidence_employer_changed' => $employerChanged,
            'recorded_service_from' => $serviceFrom,
            'recorded_service_through' => $serviceThrough,
            'requires_external_payroll' => $openings !== [] || $externalRegisters !== [],
            'opening_balance' => $selectedOpening,
            'external_register' => PayrollApitCertificateEvidence::editableExternalRegister($evidenceDetails),
            'external_register_current' => $this->openingEvidence->reviewedExternalRegister($evidenceDetails, $identityRevision?->id) !== null,
            'totals' => $incomplete === 0 ? $totals : null,
            'review' => $review,
            'payslips' => new LengthAwarePaginator($rows, $count, $perPage, $page),
        ];

        if ($forIssuance) {
            $result['issuance'] = [
                'coverage_incomplete' => $unverified || $this->missingCoverage($outside, $tin),
                'employer' => $anchorConfirmed ? $employer : null,
                'employee' => $identity,
                'identity_revision_id' => $identityRevision?->id,
                'serial' => count($serials) === 1 ? (string) array_key_first($serials) : null,
                'sources' => $sources,
                'openings' => $openings,
                'external_registers' => $externalRegisters,
            ];
        }

        return $result;
    }

    /** @param Builder<PayrollPayslip> $outside */
    private function missingCoverage(Builder $outside, ?string $tin): bool
    {
        foreach ($outside->with(['payRun.period:id,payout_date', 'payRun.employerEvidence'])->lazyById(100) as $slip) {
            $evidence = $slip->payRun->employerEvidence;
            $payout = $slip->payRun->period->payout_date->toDateString();
            if (! ($evidence?->confirmedFor($payout) ?? false) || $evidence->employer['tin'] === $tin) {
                return true;
            }
        }

        return false;
    }
}

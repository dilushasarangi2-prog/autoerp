<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Core\Contracts\OrganizationUnitDirectoryInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Enums\ApitEmploymentClassification;
use Modules\Payroll\Enums\ApitSchedule03Basis;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollPayslip;

final class PayrollApitAnnualReview
{
    private const MONTHLY_THRESHOLD = '150000.00';

    private const ANNUAL_THRESHOLD = '1800000.00';

    private const THRESHOLD_REVIEW_YEARS = [2025, 2026];

    private const AMOUNTS = ['taxable_cash', 'taxable_non_cash', 'excluded_benefits', 'gross_taxable_remuneration', 'tax_on_tax'];

    private const COMMON_COLUMNS = ['Serial No. of Pay Sheet', 'Name of Employee with Initials', 'Designation',
        'Employment From Date', 'Employment To Date', 'Cash Payment', 'Non-Cash Benefits', 'Total Remuneration'];

    public function __construct(
        private readonly PayrollApitPaidEvidence $paidEvidence,
        private readonly PayrollApitCertificateEvidence $employmentEvidence,
        private readonly PayrollApitOpeningEvidence $openingEvidence,
        private readonly OrganizationUnitDirectoryInterface $units,
        private readonly DecimalMath $math,
        private readonly PayrollApitStatement $statement,
    ) {}

    /** @param list<int> $workspaces */
    public function review(ApitEmployerYear $year, array $workspaces, int $page, int $perPage): array
    {
        [$metadata, $employees] = $this->collect($year, $workspaces);
        $labels = array_column($this->units->summaries($year->tenant, $workspaces), 'name', 'id');

        return $metadata + $this->summarize($employees, $labels, $page, $perPage);
    }

    public function paidEmployerYear(PayrollPayslip $anchor): ApitEmployerYear
    {
        $employer = PayrollPayRunEmployerEvidence::confirmedPayerFor($anchor) ?? abort(422, 'Confirm the paying employer in the APIT certificate review before opening its annual payroll review.');
        $start = PayrollAssessmentYearWithholdingService::startsOn($anchor->payRun->period->payout_date->toDateString());

        return new ApitEmployerYear($anchor->tenant_id, $anchor->organization_unit_id, $start, $employer['tin'], $employer['legal_name']);
    }

    public function statement(ApitEmployerYear $scope, array $workspaces, bool $includeTerminal): array
    {
        [$metadata, $employees] = $this->collect($scope, $workspaces, includeStatement: true);

        return $this->statement->draft($scope, $workspaces, $metadata, $employees, $includeTerminal);
    }

    /**
     * @param  list<int>  $workspaces
     * @param  resource  $output
     */
    public function writeWorksheet(ApitEmployerYear $year, array $workspaces, string $schedule, $output): void
    {
        [$metadata, $employees] = $this->collect($year, $workspaces);
        abort_unless($metadata['worksheets_supported'], 422, 'The annual worksheet layout has not been verified for this assessment year.');
        abort_if(array_filter($metadata['coverage']) !== [], 422, 'Resolve the annual review’s payroll coverage checks before downloading a worksheet.');
        $includeWithholding = $schedule === '01';
        $target = $includeWithholding ? 'schedule_01' : 'schedule_03_candidate';
        $columns = $includeWithholding
            ? ['Total Tax Exempt / Excluded Income', 'Tax deducted under Primary Employment', 'Tax deducted under Secondary Employment', 'Total Tax Deducted']
            : ['Tax Exempt / Excluded Income', 'Primary Employment / Secondary Employment', 'Employee Address'];
        PayrollApitWorksheetCsv::put($output, [...self::COMMON_COLUMNS, ...$columns, 'Employee NIC', 'Employee Passport No.', 'Employee TIN']);

        $payments = 0;
        foreach ($employees as $employee) {
            $code = $employee['employee_number'];
            abort_if($employee['schedule'] === 'review' || isset($employee['checks']['external_payroll']) || isset($employee['checks']['external_payroll_overlap'])
                || isset($employee['checks']['employment_classification']),
                422, "Resolve the annual payroll or schedule checks for employee $code before downloading a worksheet.");
            if ($employee['schedule'] !== $target) {
                continue;
            }
            abort_if($employee['checks'] !== [], 422, "Resolve the Schedule $schedule checks for employee $code in the annual review before downloading.");
            PayrollApitWorksheetCsv::put($output, $this->worksheetRow($employee, $includeWithholding));
            $payments++;
        }
        abort_if($payments === 0, 422, "No reviewed employee rows are available for Schedule $schedule.");
    }

    private function worksheetRow(array $employee, bool $includeWithholding): array
    {
        $filing = reset($employee['filing']);
        $identity = $employee['identity'];
        $amounts = $employee['amounts'];
        $cash = $this->math->round($amounts['taxable_cash'], 2);
        $benefits = $this->math->round($this->math->add($amounts['taxable_non_cash'], $amounts['tax_on_tax']), 2);
        $primary = $this->math->round($employee['tax']['primary'], 2);
        $secondary = $this->math->round($employee['tax']['secondary'], 2);
        $scheduleAmounts = $includeWithholding ? [$primary, $secondary, $this->math->add($primary, $secondary, 2)]
            : [$employee['schedule_03_context']['classification'] === ApitEmploymentClassification::Secondary->value
                ? 'Secondary Employment' : 'Primary Employment', $filing['address']];

        return [
            array_key_first($employee['serials']), $filing['name_with_initials'], $filing['designation'],
            PayrollApitWorksheetCsv::date($filing['employment_from']), PayrollApitWorksheetCsv::date($filing['employment_through']),
            $cash, $benefits, $this->math->add($cash, $benefits, 2), $this->math->round($amounts['excluded_benefits'], 2),
            ...$scheduleAmounts,
            $identity['identity_type'] === 'nic' ? $identity['identity_number'] : null,
            $identity['identity_type'] === 'passport' ? $identity['identity_number'] : null,
            $identity['tin'] ?? null,
        ];
    }

    private function collect(ApitEmployerYear $scope, array $workspaces, bool $includeStatement = false): array
    {
        $start = $scope->start;
        $end = PayrollAssessmentYearWithholdingService::endsOn($start);
        $tin = $scope->tin;
        $paid = PayrollPayslip::query()->forTenant($scope->tenant)->where('status', PayslipStatus::Paid)
            ->whereHas('payRun', fn (Builder $runs) => $runs->where('status', PayRunStatus::Paid)
                ->whereHas('period', fn (Builder $periods) => $periods->whereBetween('payout_date', [$start, $end])));

        $coverage = $this->outsideCoverage(clone $paid, $workspaces, $tin);
        $employees = [];
        $unverified = 0;
        $paid->whereIn('organization_unit_id', $workspaces)->with([
            ...$this->paidEvidence->relations(), 'payRun.employerEvidence', 'assessmentYearWithholding',
            'employee:id,display_name,employee_number', 'employee.currentTaxIdentityReview', 'employmentSource:payslip_id,effective_start,effective_end',
        ])->chunkById(100, function (Collection $slips) use ($scope, $start, $tin, $includeStatement, &$employees, &$unverified): void {
            $included = $slips->filter(function (PayrollPayslip $slip) use ($tin, &$unverified): bool {
                $employer = PayrollPayRunEmployerEvidence::confirmedPayerFor($slip);
                $unverified += $employer === null ? 1 : 0;

                return ($employer['tin'] ?? null) === $tin;
            });
            if ($included->isEmpty()) {
                return;
            }
            $records = $this->employmentEvidence->latestForEmployees($scope->tenant, $start, $tin,
                $included->pluck('employee_id')->unique()->values()->all(), $included->pluck('organization_unit_id')->unique()->values()->all());
            foreach ($included as $slip) {
                $employee = $slip->employee;
                $employees[$employee->id] ??= $this->employeeRow($employee, $includeStatement);
                $evidence = $records[$employee->id][$slip->organization_unit_id] ?? null;
                $this->addPayment($employees[$employee->id], $slip, $evidence?->activeEvidence());
            }
        });
        foreach ($this->employmentEvidence->latestExternalRegisters($scope->tenant, $start, $tin, $workspaces) as $revision) {
            $sourceEmployee = $revision->employee;
            $employees[$revision->employee_id] ??= $this->employeeRow($sourceEmployee, $includeStatement);
            $employee = &$employees[$revision->employee_id];
            if ($revision->organization_unit_id === $scope->workspace) {
                $employee['workspace_register_employee_id'] = $revision->employee_id;
            }
            $evidence = $revision->activeEvidence();
            $this->addEmploymentEvidence($employee, $revision->organization_unit_id, $evidence);
            $register = $this->openingEvidence->reviewedExternalRegister($evidence, $employee['identity_revision_id']);
            if ($register === null) {
                $employee['checks']['external_payroll'] = true;
            } else {
                $employee['external_reviews']['register:'.$revision->organization_unit_id] = $register;
                $employee['regular_payment'] = true;
            }
            unset($employee);
        }
        $coverage['external_register_outside_access'] = $this->employmentEvidence
            ->latestExternalRegisters($scope->tenant, $start, $tin, $workspaces, outsideAccess: true)->valid();
        $year = (int) substr($start, 0, 4);
        $duplicates = $this->duplicateFields($employees);
        foreach ($employees as $id => &$employee) {
            $this->includeExternalPayroll($employee);
            $employee['schedule'] = $this->schedule($employee, $year);
            $employee['checks'] += ($duplicates[$id] ?? []) + $this->checks($employee, $year);
        }
        unset($employee);
        usort($employees, fn (array $a, array $b): int => [$a['employee_name'], $a['employee_number']] <=> [$b['employee_name'], $b['employee_number']]);

        $metadata = [
            'assessment_start' => $start,
            'assessment_end' => $end,
            'employer_name' => $scope->legalName,
            'employer_tin_ending' => substr($tin, -4),
            'coverage' => $coverage + ['unverified_visible_payments' => $unverified],
            'worksheets_supported' => in_array($year, self::THRESHOLD_REVIEW_YEARS, true),
        ];

        return [$metadata, $employees];
    }

    private function outsideCoverage(Builder $paid, array $workspaces, string $tin): array
    {
        $verified = false;
        $unknown = false;
        foreach ($paid->where(fn (Builder $slips) => $slips->whereNull('organization_unit_id')->orWhereNotIn('organization_unit_id', $workspaces))
            ->select('id', 'organization_unit_id', 'pay_run_id')->with('payRun.period:id,payout_date', 'payRun.employerEvidence')->lazyById(100) as $slip) {
            $employer = PayrollPayRunEmployerEvidence::confirmedPayerFor($slip);
            $verified = $verified || ($employer['tin'] ?? null) === $tin;
            $unknown = $unknown || $employer === null;
            if ($verified && $unknown) {
                break;
            }
        }

        return ['confirmed_payroll_outside_access' => $verified, 'unverified_payroll_outside_access' => $unknown];
    }

    private function employeeRow(HrEmployee $employee, bool $includeStatement): array
    {
        $identity = $employee->currentTaxIdentityReview;

        return [
            'employee_number' => $employee->employee_number,
            'employee_name' => $employee->display_name,
            'payment_count' => 0,
            'external_payment_count' => 0,
            'amounts' => array_fill_keys(self::AMOUNTS, '0.000000'),
            'tax' => ['primary' => '0.000000', 'secondary' => '0.000000', 'unclassified' => '0.000000'],
            'identity' => $identity?->identity,
            'identity_revision_id' => $identity?->id,
            'filing' => [],
            'service_from' => null,
            'service_through' => null,
            'months' => [], 'categories' => [], 'serials' => [], 'workspaces' => [], 'checks' => [],
            'posted_payouts' => [], 'external_reviews' => [],
            'last_payout' => null,
            'regular_payment' => false,
            'prior_employer_payroll' => [],
            'has_withheld_payment' => false,
        ] + ($includeStatement ? ['statement_months' => []] : []);
    }

    private function addPayment(array &$employee, PayrollPayslip $slip, ?array $evidence): void
    {
        $employee['payment_count']++;
        if (! $slip->payRun->pay_run_type->isOffCycle()) {
            $employee['regular_payment'] = true;
            if ($source = $slip->employmentSource) {
                $payout = $slip->payRun->period->payout_date->toDateString();
                $start = PayrollAssessmentYearWithholdingService::startsOn($payout);
                $from = max($source->effective_start->toDateString(), $start);
                $through = min($source->effective_end->toDateString(), PayrollAssessmentYearWithholdingService::endsOn($start));
                if ($from <= $through) {
                    $employee['service_from'] = min($employee['service_from'] ?? $from, $from);
                    $employee['service_through'] = max($employee['service_through'] ?? $through, $through);
                }
            }
        }
        $this->addEmploymentEvidence($employee, $slip->organization_unit_id, $evidence);
        $payout = $slip->payRun->period->payout_date->toDateString();
        $employee['posted_payouts'][$payout] = true;
        $classification = PayrollApitCertificateEvidence::classificationOn($evidence['periods'] ?? [], $payout) ?? 'unclassified';
        $employee['categories'][$classification] = true;
        $opening = $this->openingEvidence->snapshot($slip->assessmentYearWithholding);
        if ($opening !== null) {
            if ($this->openingEvidence->isReviewedPriorEmployer($opening, $evidence, $employee['identity_revision_id'])) {
                $payer = $evidence['opening_review']['prior_employer_tin'];
                $previous = $employee['prior_employer_payroll'][$payer] ?? '0';
                if (! isset($employee['prior_employer_payroll'][$payer]) || $this->math->compare($opening['taxable_pay'], $previous) > 0) {
                    $employee['prior_employer_payroll'][$payer] = $opening['taxable_pay'];
                }
            } elseif ($external = $this->openingEvidence->reviewedEmployerPayroll($opening, $evidence, $employee['identity_revision_id'])) {
                $employee['external_reviews'][$slip->organization_unit_id] = $external;
            } else {
                $employee['checks']['external_payroll'] = true;
            }
        }

        $amounts = $this->paidEvidence->amounts($slip, $slip->employee);
        if ($amounts === null) {
            $employee['checks']['payment_evidence'] = true;

            return;
        }
        $this->addAmounts($employee, $amounts, $payout, $classification);
    }

    private function addEmploymentEvidence(array &$employee, int $workspace, ?array $evidence): void
    {
        $employee['workspaces'][$workspace] = true;
        $employee['filing'][$workspace] = $evidence['filing'] ?? null;
        if (filled($evidence['pay_sheet_serial'] ?? null)) {
            $employee['serials'][$evidence['pay_sheet_serial']] = true;
        } else {
            $employee['checks']['pay_sheet_serial'] = true;
        }
    }

    private function includeExternalPayroll(array &$employee): void
    {
        $payments = [];
        foreach ($employee['external_reviews'] as $review) {
            foreach ($review['payments'] as $payment) {
                $date = $payment['payout_date'];
                $entry = $payment + ['register_reference' => $review['evidence_reference']];
                if (isset($employee['posted_payouts'][$date]) || (isset($payments[$date]) && $payments[$date] !== $entry)) {
                    $employee['checks']['external_payroll_overlap'] = true;

                    return;
                }
                $payments[$date] = $entry;
            }
        }
        if (isset($employee['checks']['external_payroll']) || isset($employee['checks']['payment_evidence'])) {
            return;
        }
        $employee['external_payment_count'] = count($payments);
        foreach ($payments as $date => $payment) {
            $employee['categories'][$payment['classification']] = true;
            $this->addAmounts($employee, $payment, $date, $payment['classification']);
        }
    }

    private function addAmounts(array &$employee, array $amounts, string $payout, string $classification): void
    {
        $employee['last_payout'] = max($employee['last_payout'] ?? $payout, $payout);
        foreach (self::AMOUNTS as $field) {
            $employee['amounts'][$field] = $this->math->add($employee['amounts'][$field], $amounts[$field]);
        }
        $employee['tax'][$classification] = $this->math->sum([$employee['tax'][$classification], $amounts['tax_on_tax'], $amounts['employee_withholding']]);
        $employee['has_withheld_payment'] = $employee['has_withheld_payment']
            || ! $this->math->isZero($amounts['tax_on_tax']) || ! $this->math->isZero($amounts['employee_withholding']);
        $month = substr($payout, 0, 7);
        $employee['months'][$month] = $this->math->sum([$employee['months'][$month] ?? '0', $amounts['gross_taxable_remuneration'], $amounts['excluded_benefits']]);
        if (! isset($employee['statement_months'])) {
            return;
        }
        $slice = $employee['statement_months'][$month] ?? [];
        foreach (['taxable_cash' => $amounts['taxable_cash'],
            'taxable_benefits' => $this->math->add($amounts['taxable_non_cash'], $amounts['tax_on_tax']),
            'excluded_benefits' => $amounts['excluded_benefits'],
            'tax_deducted' => $this->math->add($amounts['tax_on_tax'], $amounts['employee_withholding']),
        ] as $field => $amount) {
            $slice[$field] = $this->math->add($slice[$field] ?? '0', $amount);
        }
        $employee['statement_months'][$month] = $slice;
    }

    private function checks(array $employee, int $year): array
    {
        $schedule = $employee['schedule'];
        $identity = $employee['identity'];
        $serial = (string) array_key_first($employee['serials']);
        $checks = array_filter([
            'employment_classification' => isset($employee['categories']['unclassified']),
            'pay_sheet_serial' => count($employee['serials']) !== 1,
            'tax_identity' => $identity === null,
            'employee_tin' => ! PayrollPayRunEmployerEvidence::validTin($identity['tin'] ?? null)
                && (($schedule === 'schedule_01' && $year >= 2025) || ($identity['tin_not_required_year'] ?? null) !== $year),
            'zero_tax_review' => $schedule === 'review' && ! isset($employee['checks']['payment_evidence'])
                && ! isset($employee['checks']['filing_threshold_basis']),
        ]);
        if ($schedule === 'review' || ! in_array($year, self::THRESHOLD_REVIEW_YEARS, true)) {
            return $checks;
        }
        if ($serial !== '' && (mb_strlen($serial) > 10 || ! PayrollApitWorksheetCsv::safeText($serial))) {
            $checks['filing_serial_format'] = true;
        }
        foreach ([...$employee['amounts'], ...$employee['tax']] as $amount) {
            if ($this->math->compare($amount, '0') < 0) {
                $checks['filing_amounts'] = true;
                break;
            }
        }
        $compare = ['name_with_initials', 'designation', 'employment_from', 'employment_through'];
        if ($schedule === 'schedule_03_candidate') {
            $compare[] = 'address';
        }
        $baseline = null;
        foreach ($employee['filing'] as $filing) {
            if ($filing === null || $filing['identity_revision_id'] !== $employee['identity_revision_id']) {
                $checks['filing_particulars'] = true;

                continue;
            }
            $particulars = array_intersect_key($filing + ['address' => null], array_flip($compare));
            $baseline ??= $particulars;
            if ($baseline != $particulars) {
                $checks['filing_branch_conflict'] = true;
            }
            if ($employee['service_from'] !== null && ($filing['employment_from'] > $employee['service_from']
                || $filing['employment_through'] < $employee['service_through'])) {
                $checks['filing_service_dates'] = true;
            }
            if ($schedule === 'schedule_03_candidate') {
                if (blank($filing['address'] ?? null)) {
                    $checks['filing_address'] = true;
                }
                if (! $filing['below_threshold_confirmed']) {
                    $checks['filing_threshold'] = true;
                }
            }
        }

        return $checks;
    }

    private function summarize(array $employees, array $workspaces, int $page, int $perPage): array
    {
        $totals = ['gross_taxable_remuneration' => '0.000000', 'primary' => '0.000000', 'secondary' => '0.000000', 'unclassified' => '0.000000'];
        $counts = ['schedule_01' => 0, 'schedule_03_candidate' => 0, 'review' => 0];
        $unreconciled = 0;
        $rows = [];
        foreach ($employees as $employee) {
            $counts[$employee['schedule']]++;
            $unreconciledPayment = isset($employee['checks']['payment_evidence']);
            $employee['checks'] = array_keys($employee['checks']);
            $employee['workspaces'] = array_values(array_intersect_key($workspaces, $employee['workspaces']));
            if ($unreconciledPayment) {
                $unreconciled++;
                $employee['amounts'] = null;
                $employee['tax'] = null;
            } else {
                $totals['gross_taxable_remuneration'] = $this->math->add($totals['gross_taxable_remuneration'], $employee['amounts']['gross_taxable_remuneration']);
                foreach ($employee['tax'] as $category => $amount) {
                    $totals[$category] = $this->math->add($totals[$category], $amount);
                }
            }
            $rows[] = array_intersect_key($employee, array_flip([
                'employee_number', 'employee_name', 'payment_count', 'external_payment_count', 'workspaces', 'schedule', 'checks', 'amounts', 'tax', 'schedule_03_context',
                'workspace_register_employee_id',
            ]));
        }

        return [
            'totals' => $totals,
            'schedule_counts' => $counts,
            'unreconciled_employees' => $unreconciled,
            'employees' => new LengthAwarePaginator(array_slice($rows, ($page - 1) * $perPage, $perPage), count($rows), $perPage, $page),
        ];
    }

    private function schedule(array &$employee, int $year): string
    {
        if (isset($employee['checks']['payment_evidence'])) {
            return 'review';
        }
        $tax = $this->math->sum($employee['tax']);
        if ($this->math->isPositive($tax)) {
            return 'schedule_01';
        }

        $gross = $this->math->sum($employee['months']);
        $classification = array_key_first($employee['categories']);
        if (! in_array($year, self::THRESHOLD_REVIEW_YEARS, true) || ! $employee['regular_payment'] || ! $this->math->isZero($tax) || $employee['has_withheld_payment']
            || count($employee['categories']) !== 1 || $classification === 'unclassified'
            || isset($employee['checks']['external_payroll']) || isset($employee['checks']['external_payroll_overlap']) || ! $this->math->isPositive($gross)) {
            return 'review';
        }
        $highestMonth = array_reduce($employee['months'], fn (string $highest, string $amount): string => $this->math->compare($amount, $highest) > 0 ? $amount : $highest, '0');
        $isPrimary = $classification === ApitEmploymentClassification::Primary->value;
        $limit = $isPrimary ? self::ANNUAL_THRESHOLD : self::MONTHLY_THRESHOLD;
        $minimum = $isPrimary ? $this->math->sum([$gross, ...$employee['prior_employer_payroll']]) : $highestMonth;
        if ($this->math->compare($minimum, $limit) >= 0) {
            return 'review';
        }
        $basis = $isPrimary ? ApitSchedule03Basis::Annual : ApitSchedule03Basis::CombinedMonthly;
        $employee['schedule_03_context'] = [
            'classification' => $classification,
            'employer_gross' => $gross,
            'employer_peak' => $highestMonth,
            'payout_through' => $employee['last_payout'],
            'basis' => $basis->value,
        ];
        $explicitReview = array_filter(array_column($employee['filing'], 'threshold_review')) !== [];
        if (! $explicitReview && $isPrimary && $employee['prior_employer_payroll'] === [] && $this->math->compare($highestMonth, self::MONTHLY_THRESHOLD) < 0) {
            return 'schedule_03_candidate';
        }
        if ($this->hasThresholdReview($employee, $minimum, $limit)) {
            return 'schedule_03_candidate';
        }
        $employee['checks']['filing_threshold_basis'] = true;

        return 'review';
    }

    private function hasThresholdReview(array $employee, string $minimum, string $limit): bool
    {
        $context = $employee['schedule_03_context'];
        $verifiedAmount = null;
        foreach ($employee['filing'] as $filing) {
            $review = $filing['threshold_review'] ?? null;
            if ($review === null || $filing['identity_revision_id'] !== $employee['identity_revision_id']
                || $review['basis'] !== $context['basis'] || $review['payout_through'] !== $context['payout_through']
                || $this->math->compare($review['employer_gross'], $context['employer_gross']) !== 0
                || ($review['basis'] === ApitSchedule03Basis::CombinedMonthly->value
                    && (! isset($review['employer_peak']) || $this->math->compare($review['employer_peak'], $context['employer_peak']) !== 0))
                || $this->math->compare($review['reviewed_gross'], $minimum) < 0 || $this->math->compare($review['reviewed_gross'], $limit) >= 0
                || ($verifiedAmount !== null && $this->math->compare($review['reviewed_gross'], $verifiedAmount) !== 0)) {
                return false;
            }
            $verifiedAmount = $review['reviewed_gross'];
        }

        return $verifiedAmount !== null;
    }

    private function duplicateFields(array $employees): array
    {
        $first = [];
        $duplicates = [];
        foreach ($employees as $id => $employee) {
            $identity = $employee['identity'];
            $fields = [
                'duplicate_serial' => array_keys($employee['serials']),
                'duplicate_identity' => isset($identity['identity_type'], $identity['identity_number']) ? [$identity['identity_type'].':'.$identity['identity_number']] : [],
                'duplicate_tin' => isset($identity['tin']) ? [$identity['tin']] : [],
            ];
            foreach ($fields as $check => $values) {
                foreach ($values as $value) {
                    $key = hash('sha256', $check.':'.mb_strtolower(trim((string) $value)));
                    if (isset($first[$key]) && $first[$key] !== $id) {
                        $duplicates[$id][$check] = $duplicates[$first[$key]][$check] = true;
                    } else {
                        $first[$key] = $id;
                    }
                }
            }
        }

        return $duplicates;
    }
}

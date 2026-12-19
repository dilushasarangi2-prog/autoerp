<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\JournalStatus;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Enums\ApitEmploymentClassification;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollApitRemittance;

final class PayrollApitStatement
{
    private const PRIMARY_2025_CEILINGS = ['1800000.00', '2800000.00', '3300000.00', '3800000.00', '4300000.00', null];

    private const YEAR_ROW = ['employee_count' => 0, 'gross' => '0.00', 'tax_deducted' => '0.00'];

    private const MONTH_ROW = ['excluded' => '0.00', 'gross' => '0.00', 'tax_deducted' => '0.00', 'recorded_remittance' => '0.00'];

    private const PAYOUT_FIELDS = ['taxable_cash', 'taxable_benefits', 'excluded_benefits', 'tax_deducted'];

    public function __construct(
        private readonly DecimalMath $math,
        private readonly PayrollTerminalBenefitStatement $terminalBenefits,
        private readonly PayrollApitPaymentReviews $paymentReviews,
    ) {}

    public function draft(ApitEmployerYear $scope, array $workspaces, array $review, array $employees, bool $includeTerminal): array
    {
        $start = CarbonImmutable::parse($scope->start, 'UTC');
        $months = [];
        for ($month = $start; $month < $start->addYear(); $month = $month->addMonth()) {
            $months[$month->format('Y-m')] = ['month' => $month->format('Y-m')] + self::MONTH_ROW;
        }
        $annual = array_fill_keys(['A', 'B', 'C', 'D'], self::YEAR_ROW);
        $bands = $scope->start === '2025-04-01'
            ? array_map(fn (?string $ceiling): array => ['upper_limit' => $ceiling] + self::YEAR_ROW, self::PRIMARY_2025_CEILINGS)
            : null;
        $unresolved = 0;
        $mixed = 0;
        foreach ($employees as $employee) {
            if ($employee['checks'] !== [] || $employee['schedule'] === 'review') {
                $unresolved++;

                continue;
            }
            if (count($employee['categories']) !== 1) {
                $mixed++;

                continue;
            }
            $withheld = $employee['schedule'] === 'schedule_01';
            $row = match (true) {
                ! $withheld => 'A',
                isset($employee['categories'][ApitEmploymentClassification::Primary->value]) => 'B',
                default => 'C',
            };
            $gross = $this->math->add($this->math->round($employee['amounts']['taxable_cash'], 2),
                $this->math->round($this->math->add($employee['amounts']['taxable_non_cash'], $employee['amounts']['tax_on_tax']), 2), 2);
            $tax = $this->math->round($this->math->sum($employee['tax']), 2);
            $this->addEmployee($annual[$row], $gross, $tax);
            $this->addEmployee($annual['D'], $gross, $tax);
            if ($withheld) {
                $this->addMonths($months, $employee['statement_months']);
            }
            if ($row === 'B' && $bands !== null) {
                foreach ($bands as &$band) {
                    if ($band['upper_limit'] === null || $this->math->compare($gross, $band['upper_limit']) <= 0) {
                        $this->addEmployee($band, $gross, $tax);

                        break;
                    }
                }
                unset($band);
            }
        }

        $remittances = $this->remittances($scope, $workspaces, $review['assessment_end']);
        foreach ($months as $key => &$month) {
            $month['recorded_remittance'] = $this->math->round($remittances['amounts'][$key] ?? '0', 2);
        }
        unset($month);
        $total = self::MONTH_ROW;
        foreach (array_keys($total) as $field) {
            $total[$field] = $this->math->sum(array_column($months, $field), 2);
        }

        $terminalRemittances = $includeTerminal ? $this->terminalBenefits->remittances($scope, $workspaces, $review['assessment_end']) : null;
        $terminal = $terminalRemittances === null ? null : $this->terminalBenefits->draft($scope, $workspaces, $terminalRemittances);
        $months = array_values($months);
        $payments = null;
        if ($terminal !== null) {
            $annual['E'] = $terminal['annual'];
            $annual['F'] = [
                'employee_count' => null,
                'gross' => $this->math->add($annual['D']['gross'], $annual['E']['gross'], 2),
                'tax_deducted' => $this->math->add($annual['D']['tax_deducted'], $annual['E']['tax_deducted'], 2),
            ];
            $payments = $this->paymentReviews->comparison($scope, $workspaces, $remittances, $terminalRemittances);
        }

        return [
            'annual' => $annual,
            'primary_bands' => $bands,
            'months' => $months,
            'monthly_total' => $total,
            'unresolved_employees' => $unresolved,
            'mixed_employment_employees' => $mixed,
            'payroll_coverage_issue' => array_filter($review['coverage']) !== [],
            'remittance_coverage_issue' => $remittances['incomplete'],
            'terminal' => $terminal,
            'payment_reviews' => $payments,
            'verified_payments_total' => $payments !== null && ! in_array(null, array_column($payments, 'regular_verified'), true)
                ? ['regular' => $this->math->sum(array_column($payments, 'regular_verified'), 2),
                    'terminal' => $this->math->sum(array_column($payments, 'terminal_verified'), 2)]
                : null,
            'worksheets_supported' => $review['worksheets_supported'],
        ];
    }

    public function paymentComparison(ApitEmployerYear $scope, array $workspaces, string $month): array
    {
        $through = PayrollAssessmentYearWithholdingService::endsOn($scope->start);
        $regular = $this->remittances($scope, $workspaces, $through);
        $terminal = $this->terminalBenefits->remittances($scope, $workspaces, $through);

        return $this->paymentReviews->comparison($scope, $workspaces, $regular, $terminal, $month)[$month];
    }

    private function addEmployee(array &$row, string $gross, string $tax): void
    {
        $row['employee_count']++;
        $row['gross'] = $this->math->add($row['gross'], $gross, 2);
        $row['tax_deducted'] = $this->math->add($row['tax_deducted'], $tax, 2);
    }

    private function addMonths(array &$months, array $payouts): void
    {
        ksort($payouts);
        $unrounded = $rounded = array_fill_keys(self::PAYOUT_FIELDS, '0');
        foreach ($payouts as $key => $payout) {
            $amounts = [];
            // Allocate each month's change in rounded cumulative amounts so annual totals match the employee worksheet.
            foreach (self::PAYOUT_FIELDS as $field) {
                $unrounded[$field] = $this->math->add($unrounded[$field], $payout[$field]);
                $next = $this->math->round($unrounded[$field], 2);
                $amounts[$field] = $this->math->sub($next, $rounded[$field], 2);
                $rounded[$field] = $next;
            }
            $months[$key]['gross'] = $this->math->sum([$months[$key]['gross'], $amounts['taxable_cash'], $amounts['taxable_benefits']], 2);
            $months[$key]['excluded'] = $this->math->add($months[$key]['excluded'], $amounts['excluded_benefits'], 2);
            $months[$key]['tax_deducted'] = $this->math->add($months[$key]['tax_deducted'], $amounts['tax_deducted'], 2);
        }
    }

    private function remittances(ApitEmployerYear $scope, array $workspaces, string $through): array
    {
        $amounts = [];
        $incomplete = false;
        $records = PayrollApitRemittance::query()->forTenant($scope->tenant)->active()
            ->whereBetween('remittance_date', [$scope->start, $through])->whereRelation('journal', 'status', JournalStatus::Posted)
            ->select('id', 'payslip_id', 'remittance_date', 'amount')
            ->with(['payslip:id,organization_unit_id,pay_run_id,status', 'payslip.payRun:id,organization_unit_id,pay_period_id,status',
                'payslip.payRun.period:id,payout_date', 'payslip.payRun.employerEvidence']);
        foreach ($records->lazyById(200) as $record) {
            $slip = $record->payslip;
            $payer = $slip?->status === PayslipStatus::Paid && $slip->payRun?->status === PayRunStatus::Paid
                ? PayrollPayRunEmployerEvidence::confirmedPayerFor($slip) : null;
            if ($payer === null || ($payer['tin'] === $scope->tin && ! in_array($slip->organization_unit_id, $workspaces, true))) {
                $incomplete = true;

                continue;
            }
            if ($payer['tin'] === $scope->tin) {
                $month = $record->remittance_date->format('Y-m');
                $amounts[$month] = $this->math->add($amounts[$month] ?? '0', $record->amount);
            }
        }

        return ['amounts' => $amounts, 'incomplete' => $incomplete];
    }

    /** @param resource $output */
    public function write($output, array $draft): void
    {
        $terminal = $draft['terminal'];
        abort_unless($draft['worksheets_supported'] && ! $draft['payroll_coverage_issue']
            && $draft['unresolved_employees'] === 0 && $draft['mixed_employment_employees'] === 0
            && ($terminal === null || (! $terminal['award_coverage_issue'] && $terminal['unresolved_awards'] === 0
                && $terminal['awards_without_one_cash_month'] === 0)), 422,
            'Resolve the regular payroll and terminal-benefit checks before exporting the annual statement reconciliation.');
        PayrollApitWorksheetCsv::put($output, [$terminal === null ? 'Part I – Regular payroll' : 'Part I – Annual totals',
            'Employees', 'Gross remuneration (LKR)', 'APIT deducted (LKR)']);
        $labels = ['A – No APIT deducted', 'B – Primary employment', 'C – Secondary employment', 'D – Regular payroll total',
            'E – Terminal benefits', 'F – Statement total'];
        foreach (array_values($draft['annual']) as $index => $row) {
            PayrollApitWorksheetCsv::put($output, [$labels[$index], $row['employee_count'], $row['gross'], $row['tax_deducted']]);
        }
        if ($draft['primary_bands'] !== null) {
            PayrollApitWorksheetCsv::put($output, []);
            PayrollApitWorksheetCsv::put($output, ['Primary employment band', 'Upper limit (LKR)', 'Employees', 'Gross taxable remuneration (LKR)', 'APIT deducted (LKR)']);
            foreach ($draft['primary_bands'] as $index => $row) {
                PayrollApitWorksheetCsv::put($output, [$index + 1, $row['upper_limit'] ?? 'No upper limit', $row['employee_count'], $row['gross'], $row['tax_deducted']]);
            }
        } else {
            PayrollApitWorksheetCsv::put($output, ['Check the published primary employment bands for this assessment year.']);
        }
        PayrollApitWorksheetCsv::put($output, []);
        $columns = ['Part II – Month', 'A – Excluded remuneration (LKR)', 'B – Gross taxable remuneration (LKR)',
            'C – APIT deducted (LKR)', 'D – Matched regular remittances for review (LKR)'];
        if ($terminal !== null) {
            array_push($columns, 'E – Terminal benefits (LKR)', 'F – Terminal APIT deducted (LKR)', 'G – Matched terminal remittances for review (LKR)',
                'D – Verified IRD regular payments (LKR)', 'G – Verified IRD terminal payments (LKR)');
        }
        PayrollApitWorksheetCsv::put($output, $columns);
        $benefits = $terminal === null ? [] : [...$terminal['months'], $terminal['monthly_total']];
        $payments = $draft['payment_reviews'];
        foreach ([...$draft['months'], ['month' => 'Total'] + $draft['monthly_total']] as $index => $row) {
            $line = [$row['month'], $row['excluded'], $row['gross'], $row['tax_deducted'],
                $draft['remittance_coverage_issue'] ? null : $row['recorded_remittance']];
            if ($terminal !== null) {
                array_push($line, $benefits[$index]['gross'], $benefits[$index]['tax_deducted'],
                    $terminal['remittance_coverage_issue'] ? null : $benefits[$index]['recorded_remittance']);
                $review = $payments[$row['month']] ?? null;
                array_push($line, $row['month'] === 'Total' ? ($draft['verified_payments_total']['regular'] ?? null) : $review['regular_verified'],
                    $row['month'] === 'Total' ? ($draft['verified_payments_total']['terminal'] ?? null) : $review['terminal_verified']);
            }
            PayrollApitWorksheetCsv::put($output, $line);
        }
        $remittanceColumns = $terminal === null ? 'column D' : 'columns D and G';
        PayrollApitWorksheetCsv::put($output, ["Reconcile actual remittances for $remittanceColumns against the IRD records, including any payments made outside AutoERP."]);
        if ($payments !== null) {
            PayrollApitWorksheetCsv::put($output, ['Use the verified IRD columns for review against the statement. Complete all twelve monthly reviews before using the verified annual total.']);
        }
    }
}

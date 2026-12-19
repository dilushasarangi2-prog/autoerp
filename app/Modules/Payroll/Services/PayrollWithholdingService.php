<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CalculatedWithholding;
use Modules\Payroll\Enums\PayrollTaxablePayBasis;
use Modules\Payroll\Enums\PayrollWithholdingBasis;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollEmployeeWithholdingAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollTaxTable;

final class PayrollWithholdingService
{
    public function __construct(
        private readonly PayrollTaxService $tax,
        private readonly DecimalMath $math,
        private readonly PayrollAssessmentYearWithholdingService $assessmentYear,
    ) {}

    /**
     * @param  list<int>  $employeeIds
     * @return Closure(HrEmployee, string, string): CalculatedWithholding
     */
    public function prepare(PayrollPayPeriod $period, ?int $payrollWorkspace, array $employeeIds): Closure
    {
        $payout = $period->payout_date;
        $month = $payout->copy()->startOfMonth();
        $assignments = PayrollEmployeeWithholdingAssignment::query()->forTenant($period->tenant_id)
            ->whereIn('employee_id', $employeeIds)->effectiveOn($payout->toDateString())
            ->with(['taxTable.effectiveDate', 'taxTable.brackets.fixedDeduction', 'taxTable.calculationPolicy', 'opening'])
            ->get();
        $annualEmployeeIds = $assignments->filter(fn (PayrollEmployeeWithholdingAssignment $assignment) => $assignment->taxTable?->withholdingBasis() === PayrollWithholdingBasis::AssessmentYear)->pluck('employee_id')->unique()->values()->all();
        $assignments = $assignments->groupBy('employee_id');
        $annualHistory = $annualEmployeeIds === [] ? new Collection : $this->assessmentYear->history($period, $annualEmployeeIds);
        $paidAssessments = $this->assessmentYear->paidAssessments($period, $employeeIds);
        $history = PayrollPayslip::query()
            ->where('tenant_id', $period->tenant_id)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', PayslipStatus::Paid)
            ->whereHas('payRun', fn (Builder $runs) => $runs
                ->whereIn('pay_run_type', [PayRunType::Standard, PayRunType::Correction])
                ->whereHas('period', fn (Builder $periods) => $periods
                    ->where('payout_date', '>=', $month->toDateString())
                    ->where('payout_date', '<', $month->copy()->addMonth()->toDateString())))
            ->with(['monthlyWithholding', 'payRun:id,pay_period_id', 'payRun.period:id,payout_date'])
            ->withExists('employerPaidApit')
            ->get(['id', 'employee_id', 'organization_unit_id', 'pay_run_id'])
            ->groupBy('employee_id');

        $tables = [];

        return function (HrEmployee $employee, string $income, string $employeeContributions) use ($period, $payrollWorkspace, $payout, $month, $history, $annualHistory, $paidAssessments, $assignments, &$tables): CalculatedWithholding {
            $workspace = $payrollWorkspace ?? $employee->organization_unit_id;
            $workspaceKey = $workspace ?? 'tenant';
            $employeeAssignments = $assignments->get($employee->id, new Collection);
            $local = $employeeAssignments->whereStrict('organization_unit_id', $workspace);
            if ($local->count() > 1) {
                $this->invalidAssignment($employee, 'More than one withholding assignment applies on the payout date.');
            }
            $assignment = $local->first();
            if ($assignment === null && $employeeAssignments->isNotEmpty()) {
                $this->invalidAssignment($employee, 'Record a reviewed withholding assignment in this paying workspace.');
            }
            if ($assignment !== null) {
                $table = $assignment->taxTable;
                if ($table === null || ! $table->is_active || $table->startsOn() > $payout->toDateString()
                    || ($table->organization_unit_id !== null && $table->organization_unit_id !== $workspace)) {
                    $this->invalidAssignment($employee, 'The assigned tax table is unavailable on the payout date.');
                }
                $this->tax->ensureBrackets($table);
            } else {
                if (! array_key_exists($workspaceKey, $tables)) {
                    $tables[$workspaceKey] = $this->tax->applicableTable($period->tenant_id, $payout->toDateString(), $workspace);
                }
                $table = $tables[$workspaceKey];
            }

            if ($table?->withholdingBasis() === PayrollWithholdingBasis::EmployerLumpSum) {
                $this->invalidAssignment($employee, 'Select a regular-pay schedule. Employer-paid lump-sum tables apply to off-cycle payroll.');
            }

            $taxableBasis = $table?->taxablePayBasis() ?? PayrollTaxablePayBasis::AfterEmployeeContributions;
            $taxable = $taxableBasis === PayrollTaxablePayBasis::BeforeEmployeeContributions
                ? $income : $this->math->sub($income, $employeeContributions, 4);
            $source = [
                'tax_table_id' => $table?->id,
                'tax_table_code' => $table?->code,
                'withholding_assignment_id' => $assignment?->id,
                'assessment_reference' => $assignment?->assessment_reference,
                'taxable_pay_basis' => $taxableBasis->value,
                'taxable_pay' => $this->math->normalize($taxable),
            ];
            $employeeAssessments = $paidAssessments->get($employee->id, new Collection);
            if ($table?->withholdingBasis() === PayrollWithholdingBasis::AssessmentYear) {
                if ($assignment === null) {
                    $this->invalidAssignment($employee, 'Select an employee-specific assessment-year schedule.');
                }

                return $this->assessmentYear->calculate(
                    $employee, $table, $payout->toDateString(), $taxable, $source, $assignment->opening,
                    $annualHistory->get($employee->id, new Collection), $employeeAssessments,
                );
            }
            $this->assessmentYear->assertContinuedBasis($employee, $table === null ? $workspace : $table->organization_unit_id, $payout->toDateString(), $employeeAssessments);

            return $this->calculate(
                $employee, $table, $workspace, $taxable, $taxableBasis, $payout->toDateString(), $month->toDateString(),
                $history->get($employee->id, new Collection), $source,
            );
        };
    }

    /**
     * @param  Collection<int, PayrollPayslip>  $history
     * @param  array{tax_table_id: ?int, withholding_assignment_id: ?int, tax_table_code: ?string, assessment_reference: ?string, taxable_pay_basis: string, taxable_pay: string}  $source
     */
    private function calculate(
        HrEmployee $employee,
        ?PayrollTaxTable $table,
        ?int $workspace,
        string $taxable,
        PayrollTaxablePayBasis $taxableBasis,
        string $payoutDate,
        string $month,
        Collection $history,
        array $source,
    ): CalculatedWithholding {
        if (! $table?->withholdingBasis()->isMonthly()) {
            $overlapsMonthlyPayer = $history->contains(static function (PayrollPayslip $slip) use ($workspace): bool {
                $evidence = $slip->monthlyWithholding;

                return $evidence !== null && ($workspace === null || $evidence->payer_workspace_id === null || $evidence->payer_workspace_id === $workspace);
            });
            if ($overlapsMonthlyPayer) {
                $this->conflictingHistory($employee, 'Calendar-month withholding has already been used in this paying scope. Keep that basis through this month or reconcile the posted runs.');
            }

            $assessment = $this->tax->assessUsingTable($table, $taxable);

            return new CalculatedWithholding($assessment->amount, $taxable, $source, formula: $assessment->formula);
        }

        $payer = $table->organization_unit_id;
        $employerPaid = $table->withholdingBasis()->isEmployerPaid();
        $previous = null;
        foreach ($history as $slip) {
            $evidence = $slip->monthlyWithholding;
            $inPayerScope = $payer === null || $slip->organization_unit_id === $payer
                || ($evidence !== null && ($evidence->payer_workspace_id === null || $evidence->payer_workspace_id === $payer))
                || ($evidence === null && $slip->organization_unit_id === null);
            if (! $inPayerScope) {
                continue;
            }

            if ($evidence === null || $evidence->payer_workspace_id !== $payer || $evidence->tax_table_id !== $table->id) {
                $this->conflictingHistory($employee, 'The month already has regular pay under a different withholding basis or table. Review those payments before recalculating.');
            }
            if ($evidence->taxable_pay_basis !== $taxableBasis) {
                $this->conflictingHistory($employee, 'The month already has regular pay that used a different taxable pay basis. Keep the original basis through this month or reconcile the posted runs.');
            }
            if ((bool) $slip->employer_paid_apit_exists !== $employerPaid) {
                $this->conflictingHistory($employee, 'Keep the recorded treatment for who pays APIT through the end of this month.');
            }
            if ($slip->payRun->period->payout_date->toDateString() > $payoutDate) {
                $this->conflictingHistory($employee, 'A regular payment with a later payout date is already posted this month. Reverse the later payment before recalculating.');
            }
            if ($previous === null || $evidence->sequence > $previous->sequence) {
                $previous = $evidence;
            }
        }

        $cumulative = $this->math->add($previous?->cumulative_taxable ?? '0', $this->math->isPositive($taxable) ? $taxable : '0');
        $assessment = $this->tax->assessUsingTable($table, $cumulative);
        $withheld = $assessment->amount;
        $amount = $this->math->sub($withheld, $previous?->cumulative_withholding ?? '0');
        if ($this->math->compare($amount, '0') < 0) {
            $this->conflictingHistory($employee, 'The new calculation is below the amount already withheld this month. Review the posted payments before continuing.');
        }

        return new CalculatedWithholding($amount, $taxable, $source, [
            'tax_table_id' => $table->id,
            'payer_workspace_id' => $payer,
            'previous_payslip_id' => $previous?->payslip_id,
            'month_start' => $month,
            'sequence' => ($previous?->sequence ?? 0) + 1,
            'taxable_pay_basis' => $taxableBasis->value,
            'cumulative_taxable' => $cumulative,
            'cumulative_withholding' => $withheld,
        ], $assessment->formula, employerPaid: $employerPaid);
    }

    private function conflictingHistory(HrEmployee $employee, string $guidance): never
    {
        throw ValidationException::withMessages([
            'withholding_history' => "Review withholding for employee {$employee->employee_number}. {$guidance}",
        ]);
    }

    private function invalidAssignment(HrEmployee $employee, string $guidance): never
    {
        throw ValidationException::withMessages([
            'withholding_assignment' => "Review the withholding assignment for employee {$employee->employee_number}. {$guidance}",
        ]);
    }
}

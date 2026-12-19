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

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CalculatedLineItemDTO;
use Modules\Payroll\DTOs\CalculatedPayslipDTO;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayslipItem;
use Modules\Payroll\Models\PayrollRetroactivePaySource;

final class PayrollOffCycleCalculationService
{
    public function __construct(private readonly DecimalMath $math, private readonly PayrollLumpSumWithholdingService $lumpSum) {}

    /** @param Collection<int, PayrollAdjustment> $adjustments */
    public function calculate(
        PayrollEmployeeSalaryAssignment $assignment,
        Collection $adjustments,
        CreateOffCyclePayRunData $inputs,
        PayrollPayPeriod $period,
        int $payingWorkspace,
        HrEmployee $employeeRecord,
    ): CalculatedPayslipDTO {
        $gross = '0.000000';
        $excludedReimbursements = '0.000000';
        $deductions = '0.000000';
        $items = [];
        foreach ($adjustments as $adjustment) {
            $type = $adjustment->adjustment_type;
            $excluded = $type->isExcludedReimbursement();
            $deduction = in_array($type, [AdjustmentType::Deduction, AdjustmentType::Correction], true);
            if ($deduction) {
                $deductions = $this->math->add($deductions, (string) $adjustment->amount);
            } else {
                $gross = $this->math->add($gross, (string) $adjustment->amount);
            }
            if ($excluded) {
                $excludedReimbursements = $this->math->add($excludedReimbursements, (string) $adjustment->amount);
            }
            $items[] = new CalculatedLineItemDTO(
                itemType: $excluded ? PayslipItemType::ExcludedReimbursement : PayslipItemType::Adjustment,
                itemCode: $excluded ? $type->value : 'OFF_CYCLE_'.$type->value,
                itemName: $type->label(),
                rate: (string) $adjustment->amount,
                hoursOrQuantity: '1.00',
                amount: (string) $adjustment->amount,
                isTaxable: ! $deduction && ! $excluded,
                isStatutory: false,
                calculationBasis: $adjustment->reason,
            );
        }

        $employee = $this->math->normalize($inputs->employeeContribution);
        $employer = $this->math->normalize($inputs->employerContribution);
        if (($inputs->withholdingTax === null) === ($inputs->lumpSum === null)) {
            throw ValidationException::withMessages(['withholding_tax' => 'Provide either a reviewed withholding amount or a lump-sum projection.']);
        }
        if ($inputs->lumpSum?->arrearsCredit !== null) {
            $this->assertArrearsAdjustments($adjustments, $inputs->lumpSum->arrearsCredit['prior_periods']);
        }
        $taxableGross = $this->math->sub($gross, $excludedReimbursements);
        if ($inputs->lumpSum !== null && ! $this->math->isPositive($taxableGross) && $this->math->isPositive($excludedReimbursements)) {
            throw ValidationException::withMessages(['withholding_tax' => 'Use a reviewed withholding amount of zero for excluded reimbursements.']);
        }
        $assessment = $inputs->lumpSum === null ? null : $this->lumpSum->calculate($period, $payingWorkspace, $employeeRecord, $taxableGross, $inputs->lumpSum);
        $tax = $assessment?->employerPaid ? $this->math->normalize('0') : ($assessment?->amount ?? $this->math->normalize($inputs->withholdingTax));
        if ($this->math->compare($employee, '0') < 0 || $this->math->compare($employer, '0') < 0 || $this->math->compare($tax, '0') < 0
            || trim($inputs->assessmentReference) === '') {
            throw ValidationException::withMessages(['assessment_reference' => 'Provide the reviewed assessment reference and nonnegative amounts.']);
        }
        if ($this->math->isPositive($excludedReimbursements) && $this->math->compare($tax, $taxableGross) > 0) {
            throw ValidationException::withMessages(['withholding_tax' => 'Withholding cannot exceed the taxable payments on this run.']);
        }
        if ($this->math->isPositive($excludedReimbursements) && ! $this->math->isPositive($taxableGross)
            && ($this->math->isPositive($employee) || $this->math->isPositive($employer))) {
            throw ValidationException::withMessages(['employee_contribution' => 'Use zero employee and employer contributions for a run containing only excluded reimbursements.']);
        }
        $requiredDeductions = $this->math->add($employee, $this->math->add($tax, $deductions));
        if ($this->math->compare($gross, '0') <= 0 || $this->math->compare($requiredDeductions, $gross) > 0) {
            throw ValidationException::withMessages(['adjustments' => 'The selected earnings must cover all deductions and employee withholdings.']);
        }

        $reviewedAmounts = [
            [PayslipItemType::Tax, PayrollPayslipItem::OFF_CYCLE_TAX, $assessment === null ? 'Reviewed withholding tax' : 'Lump-sum withholding tax', $tax],
            [PayslipItemType::EmployeeStatutory, 'OFF_CYCLE_STATUTORY_EE', 'Reviewed employee contributions', $employee],
            [PayslipItemType::EmployerStatutory, 'OFF_CYCLE_STATUTORY_ER', 'Reviewed employer contributions', $employer],
        ];
        if ($assessment?->employerPaid) {
            $reviewedAmounts = [
                ...$reviewedAmounts,
                [PayslipItemType::Tax, PayrollPayslipItem::EMPLOYER_PAID_APIT, 'APIT paid by employer', $assessment->amount],
            ];
        }
        foreach ($reviewedAmounts as [$kind, $code, $label, $amount]) {
            $items[] = new CalculatedLineItemDTO(
                itemType: $kind, itemCode: $code, itemName: $label, rate: $amount, hoursOrQuantity: '1.00',
                amount: $amount, isTaxable: false, isStatutory: $kind !== PayslipItemType::Tax,
                calculationBasis: $inputs->assessmentReference,
            );
        }

        return new CalculatedPayslipDTO(
            employeeId: $assignment->employee_id,
            salaryStructureId: $assignment->salary_structure_id,
            eligibleDays: '0.00', standardDays: '0.00', workedDays: '0.00', unpaidLeaveDays: '0.00', absentDays: '0.00',
            overtimeHours: '0.00', doubleTimeHours: '0.00', baseSalary: '0.000000', proratedBasicSalary: '0.000000',
            grossPay: $gross, totalAllowances: '0.000000', totalDeductions: $deductions,
            employeeStatutoryDeductions: $employee, employerStatutoryContributions: $employer, taxDeduction: $tax,
            netPay: $this->math->sub($gross, $requiredDeductions), paymentMethod: $assignment->payment_method->value,
            items: $items, adjustmentVersions: $inputs->adjustmentVersions, lumpSumWithholding: $assessment,
        );
    }

    /** @param Collection<int, PayrollAdjustment> $adjustments */
    private function assertArrearsAdjustments(Collection $adjustments, array $periods): void
    {
        if ($adjustments->contains(fn (PayrollAdjustment $adjustment) => $adjustment->adjustment_type !== AdjustmentType::RetroPay)) {
            throw ValidationException::withMessages(['adjustments' => 'Select only qualifying prior-year retroactive pay in the credit assessment.']);
        }

        $adjustments->loadMissing(['retroactivePaySources.dayAllocation', 'retroactivePaySources.historicalPayslip:id,period_end']);
        foreach ($adjustments->flatMap->retroactivePaySources as $source) {
            $this->assertSourceInArrearsPeriods($source, $periods);
        }
    }

    private function assertSourceInArrearsPeriods(PayrollRetroactivePaySource $source, array $periods): void
    {
        $amounts = $source->dayAllocation?->amounts_by_date;
        $from = $source->covered_from->toDateString();
        $dates = $amounts ? array_keys($amounts) : collect(CarbonImmutable::parse($from)->daysUntil($source->historicalPayslip->period_end))
            ->map(fn (CarbonImmutable $day) => $day->toDateString())->all();
        if (collect($dates)->every(fn (string $date) => collect($periods)
            ->contains(fn (array $period) => $date >= $period['start_date'] && $date <= $period['end_date']))) {
            return;
        }

        throw ValidationException::withMessages(['lump_sum.arrears_credit.prior_periods' => 'The reviewed periods must cover the dates on the selected retroactive pay sources.']);
    }
}

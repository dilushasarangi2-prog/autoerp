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

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CalculatedLineItemDTO;
use Modules\Payroll\DTOs\CalculatedPayslipDTO;
use Modules\Payroll\DTOs\CalculatedWithholding;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\CalculationType;
use Modules\Payroll\Enums\LoanType;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Enums\SalaryComponentType;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipItem;
use Modules\Payroll\Models\PayrollSalaryStructure;

/**
 * @phpstan-import-type EmploymentProration from PayrollProrationService
 * @phpstan-import-type StatutoryAmounts from PayrollStatutoryService
 */
final class PayrollCalculationEngine
{
    private const MINUTES_PER_HOUR = 60;

    public function __construct(
        private readonly PayrollProrationService $prorationService,
        private readonly PayrollAttendanceIntegrationService $attendanceService,
        private readonly PayrollStatutoryService $statutoryService,
        private readonly PayrollWithholdingService $withholding,
        private readonly PayrollLoanService $loanService,
        private readonly DecimalMath $math,
    ) {}

    /**
     * @param  EmploymentProration|null  $proration
     * @param  (Closure(HrEmployee, string, string): CalculatedWithholding)|null  $withholding
     */
    public function calculateForEmployee(
        HrEmployee $employee,
        PayrollPayPeriod $period,
        PayrollSalaryStructure $structure,
        PayrollEmployeeSalaryAssignment $assignment,
        ?array $proration = null,
        ?int $payrollWorkspaceId = null,
        ?Closure $withholding = null,
    ): ?CalculatedPayslipDTO {
        $tenantId = (int) $employee->tenant_id;
        $payrollWorkspaceId ??= $period->organization_unit_id;
        $proration ??= $this->prorationService->calculateProration($employee, $period);

        if (! $proration['is_eligible']) {
            return null;
        }

        $baseSalary = (string) $assignment->base_salary;
        $standardDays = $proration['standard_days'];
        $hasWorkingDays = $this->math->isPositive($standardDays);
        $dailyRate = $hasWorkingDays ? $this->math->div($baseSalary, $standardDays, 4) : '0.0000';

        $hourlyRate = bccomp((string) $assignment->hourly_rate, '0.0000', 4) > 0
            ? (string) $assignment->hourly_rate
            : ($hasWorkingDays ? $this->math->div($baseSalary, $this->math->mul($standardDays, 8), 4) : '0.0000');

        $proratedBasic = $this->prorationService->prorateAmount($baseSalary, $proration['eligible_days'], $standardDays);

        /** @var list<CalculatedLineItemDTO> $items */
        $items = [];

        // 1. Basic Salary Line Item
        $items[] = new CalculatedLineItemDTO(
            itemType: PayslipItemType::Earning,
            itemCode: 'BASIC',
            itemName: 'Basic Salary',
            rate: $dailyRate,
            hoursOrQuantity: $proration['eligible_days'],
            amount: $proratedBasic,
            isTaxable: true,
            isStatutory: true,
            calculationBasis: $proration['proration_reason'] ?? 'Standard full-period basic salary',
        );

        // 2. Attendance & Leave Aggregations
        $attendance = $this->attendanceService->aggregateAttendance(
            $tenantId,
            (int) $employee->id,
            $proration['effective_start'],
            $proration['effective_end'],
            $payrollWorkspaceId,
        );

        $unpaidLeaveDeduction = '0.0000';
        if (bccomp($attendance['unpaid_leave_days'], '0.00', 2) > 0) {
            $unpaidLeaveDeduction = bcmul($attendance['unpaid_leave_days'], $dailyRate, 4);
            $items[] = new CalculatedLineItemDTO(
                itemType: PayslipItemType::Deduction,
                itemCode: PayrollPayslipItem::UNPAID_LEAVE,
                itemName: 'Unpaid Leave Deduction',
                rate: $dailyRate,
                hoursOrQuantity: $attendance['unpaid_leave_days'],
                amount: $unpaidLeaveDeduction,
                isTaxable: true,
                isStatutory: false,
                calculationBasis: sprintf('%s unpaid days @ %s/day', $attendance['unpaid_leave_days'], $dailyRate),
            );
        }

        $absenceDeduction = '0.0000';
        if (bccomp($attendance['absent_days'], '0.00', 2) > 0) {
            $absenceDeduction = bcmul($attendance['absent_days'], $dailyRate, 4);
            $items[] = new CalculatedLineItemDTO(
                itemType: PayslipItemType::Deduction,
                itemCode: PayrollPayslipItem::ABSENCE_DEDUCTION,
                itemName: 'Unexcused Absence Deduction',
                rate: $dailyRate,
                hoursOrQuantity: $attendance['absent_days'],
                amount: $absenceDeduction,
                isTaxable: true,
                isStatutory: false,
                calculationBasis: sprintf('%s absent days @ %s/day', $attendance['absent_days'], $dailyRate),
            );
        }

        // 3. Overtime Earnings
        $normalOtRate = $this->math->mul($hourlyRate, '1.5', 4);
        $normalOtAmount = '0.0000';
        $normalMinutes = $attendance['overtime_minutes'];
        if ($normalMinutes > 0) {
            $normalOtAmount = $this->math->div($this->math->mul($normalMinutes, $normalOtRate, 4), self::MINUTES_PER_HOUR, 4);
            $items[] = new CalculatedLineItemDTO(
                itemType: PayslipItemType::Overtime,
                itemCode: PayrollPayslipItem::NORMAL_OVERTIME,
                itemName: 'Overtime (1.5x)',
                rate: $normalOtRate,
                hoursOrQuantity: $attendance['overtime_hours'],
                amount: $normalOtAmount,
                isTaxable: true,
                isStatutory: false,
                calculationBasis: "{$normalMinutes} minutes @ {$normalOtRate}/hr (1.5x)",
            );
        }

        $holidayOvertimeAmount = '0.0000';
        foreach ($attendance['holiday_overtime_minutes_by_multiplier'] as $multiplier => $minutes) {
            $hours = $this->attendanceService->overtimeHours($minutes);
            $rate = $this->math->mul($hourlyRate, (string) $multiplier, 4);
            $amount = $this->math->div($this->math->mul($minutes, $rate, 4), self::MINUTES_PER_HOUR, 4);
            $holidayOvertimeAmount = bcadd($holidayOvertimeAmount, $amount, 4);
            $items[] = new CalculatedLineItemDTO(
                itemType: PayslipItemType::Overtime,
                itemCode: PayrollPayslipItem::holidayOvertimeCode((string) $multiplier),
                itemName: "Holiday/Rest Day Overtime ({$multiplier}x)",
                rate: $rate,
                hoursOrQuantity: $hours,
                amount: $amount,
                isTaxable: true,
                isStatutory: false,
                calculationBasis: "{$minutes} minutes @ {$rate}/hr ({$multiplier}x)",
            );
        }

        $structurePay = $this->calculateStructurePay($structure, $proratedBasic, $proration['eligible_days'], $standardDays);
        $items = [...$items, ...$structurePay['items']];

        // 5. Pending Adjustments (Retro-pay, bonuses, corrections)
        $adjustments = PayrollAdjustment::query()
            ->forTenant($tenantId, $payrollWorkspaceId)
            ->where('employee_id', $employee->id)
            ->where('status', AdjustmentStatus::Pending->value)
            ->where('adjustment_type', '!=', AdjustmentType::Bonus)
            ->notScheduledForOffCycle()
            ->where(function ($q) use ($period): void {
                $q->whereNull('effective_pay_period_id')
                    ->orWhere('effective_pay_period_id', $period->id);
            })
            ->get();

        $adjustmentAdditions = '0.0000';
        $adjustmentDeductions = '0.0000';
        $excludedReimbursements = '0.0000';
        $adjustmentVersions = [];

        foreach ($adjustments as $adjustment) {
            $adjustmentVersions[(int) $adjustment->id] = (int) $adjustment->row_version;
            $adjAmount = (string) $adjustment->amount;
            $type = $adjustment->adjustment_type;

            if ($type->isExcludedReimbursement()) {
                $adjustmentAdditions = $this->math->add($adjustmentAdditions, $adjAmount, 4);
                $excludedReimbursements = $this->math->add($excludedReimbursements, $adjAmount, 4);
                $items[] = new CalculatedLineItemDTO(
                    itemType: PayslipItemType::ExcludedReimbursement, itemCode: $type->value, itemName: $type->label(),
                    rate: $adjAmount, hoursOrQuantity: '1.00', amount: $adjAmount, isTaxable: false, isStatutory: false,
                    calculationBasis: $adjustment->reason,
                );

                continue;
            }

            if (in_array($type, [AdjustmentType::Addition, AdjustmentType::RetroPay, AdjustmentType::Reimbursement], true)) {
                $adjustmentAdditions = bcadd($adjustmentAdditions, $adjAmount, 4);
                $items[] = new CalculatedLineItemDTO(
                    itemType: PayslipItemType::Adjustment,
                    itemCode: 'ADJ_'.$adjustment->adjustment_type->value,
                    itemName: 'Adjustment: '.$adjustment->adjustment_type->value,
                    rate: $adjAmount,
                    hoursOrQuantity: '1.00',
                    amount: $adjAmount,
                    isTaxable: true,
                    isStatutory: false,
                    calculationBasis: $adjustment->reason,
                );
            } else {
                $adjustmentDeductions = bcadd($adjustmentDeductions, $adjAmount, 4);
                $items[] = new CalculatedLineItemDTO(
                    itemType: PayslipItemType::Adjustment,
                    itemCode: 'ADJ_DED_'.$adjustment->adjustment_type->value,
                    itemName: 'Adjustment Deduction: '.$adjustment->adjustment_type->value,
                    rate: $adjAmount,
                    hoursOrQuantity: '1.00',
                    amount: $adjAmount,
                    isTaxable: false,
                    isStatutory: false,
                    calculationBasis: $adjustment->reason,
                );
            }
        }

        // 5b. Active Loans and Salary Advances
        $activeLoans = $this->loanService->getActiveLoansForEmployee($tenantId, (int) $employee->id, (int) $period->id, $payrollWorkspaceId);
        $loanDeductions = '0.0000';
        foreach ($activeLoans as $loan) {
            $remaining = (string) $loan->balance_remaining;
            $deduction = $this->loanService->calculatedInstallment($loan);

            if ($this->math->compare($deduction, '0') <= 0) {
                continue;
            }

            $loanDeductions = $this->math->add($loanDeductions, $deduction);
            $isAdvance = $loan->loan_type === LoanType::Advance;
            $items[] = new CalculatedLineItemDTO(
                itemType: PayslipItemType::Deduction,
                itemCode: $isAdvance ? PayrollPayslipItem::SALARY_ADVANCE_RECOVERY : PayrollPayslipItem::LOAN_REPAYMENT,
                itemName: ($isAdvance ? 'Salary Advance Recovery: ' : 'Loan Installment: ').$loan->loan_reference,
                rate: $deduction,
                hoursOrQuantity: '1.00',
                amount: $deduction,
                isTaxable: false,
                isStatutory: false,
                calculationBasis: sprintf('%s installment. Balance before deduction: %s', $loan->loan_reference, $remaining),
                loanId: (int) $loan->id,
                loanVersion: $loan->row_version,
            );
        }

        // 6. Gross Pay
        // Gross = Prorated Basic + Allowances + Normal OT + Double OT + Adjustment Additions
        $grossPay = bcadd($proratedBasic, $structurePay['allowances'], 4);
        $grossPay = bcadd($grossPay, $normalOtAmount, 4);
        $grossPay = bcadd($grossPay, $holidayOvertimeAmount, 4);
        $grossPay = bcadd($grossPay, $adjustmentAdditions, 4);

        // 7. Statutory Contributions
        $workspaceId = $payrollWorkspaceId ?? $employee->organization_unit_id;
        $statutoryResult = $this->statutoryService->calculateStatutory($tenantId, $structurePay['statutory_base'], $proratedBasic, $workspaceId);
        $employeeStatutory = $statutoryResult['total_employee_deduction'];
        $employerStatutory = $statutoryResult['total_employer_contribution'];
        foreach ($statutoryResult['items'] as $statutoryItem) {
            $items[] = $statutoryItem;
        }

        // 8. Total Deductions
        // Total Deductions = Unpaid Leave + Absent Deduction + Structure Deductions + Adjustment Deductions + Loan Deductions
        $totalDeductions = bcadd($unpaidLeaveDeduction, $absenceDeduction, 4);
        $totalDeductions = bcadd($totalDeductions, $structurePay['deductions'], 4);
        $totalDeductions = bcadd($totalDeductions, $adjustmentDeductions, 4);
        $totalDeductions = bcadd($totalDeductions, $loanDeductions, 4);

        $withholding ??= $this->withholding->prepare($period, $payrollWorkspaceId, [$employee->id]);
        $tax = $this->calculateWithholding(
            $withholding, $employee,
            $grossPay, $structurePay['taxable_non_cash_benefits'],
            $this->math->add($structurePay['non_taxable_allowances'], $excludedReimbursements, 4),
            $this->math->add($unpaidLeaveDeduction, $absenceDeduction, 4), $employeeStatutory,
        );
        $taxDeduction = $tax['withholding']->employerPaid ? $this->math->normalize('0') : $tax['withholding']->amount;
        $items = [...$items, ...$tax['items']];

        // 10. Net Pay
        // Net Pay = Gross Pay - Total Deductions - Employee Statutory - Tax Deduction
        $netPay = bcsub($grossPay, $totalDeductions, 4);
        $netPay = bcsub($netPay, $employeeStatutory, 4);
        $netPay = bcsub($netPay, $taxDeduction, 4);

        if ($this->math->compare($netPay, '0') < 0) {
            throw ValidationException::withMessages(['net_pay' => "Employee {$employee->employee_number} has deductions and withholdings above gross cash pay. Review the amounts before recalculating."]);
        }

        return new CalculatedPayslipDTO(
            employeeId: (int) $employee->id,
            salaryStructureId: (int) $structure->id,
            eligibleDays: $proration['eligible_days'],
            standardDays: $proration['standard_days'],
            workedDays: $attendance['worked_days'],
            unpaidLeaveDays: $attendance['unpaid_leave_days'],
            absentDays: $attendance['absent_days'],
            overtimeHours: $attendance['overtime_hours'],
            doubleTimeHours: $attendance['double_time_hours'],
            baseSalary: $baseSalary,
            proratedBasicSalary: $proratedBasic,
            grossPay: $grossPay,
            totalAllowances: $structurePay['allowances'],
            totalDeductions: $totalDeductions,
            employeeStatutoryDeductions: $employeeStatutory,
            employerStatutoryContributions: $employerStatutory,
            taxDeduction: $taxDeduction,
            netPay: $netPay,
            paymentMethod: $assignment->payment_method->value,
            items: $items,
            adjustmentVersions: $adjustmentVersions,
            effectiveEmploymentStart: $proration['effective_start'],
            effectiveEmploymentEnd: $proration['effective_end'],
            withholding: $tax['withholding'],
        );
    }

    /**
     * @param  Collection<int, PayrollPayslip>  $payslips
     * @param  array<int, PayrollSalaryStructure>  $structures
     */
    public function assertCurrentSetup(Collection $payslips, array $structures, PayrollPayPeriod $period, ?int $payrollWorkspaceId, string $action): void
    {
        $calculators = [];
        $withholding = $this->withholding->prepare($period, $payrollWorkspaceId, $payslips->pluck('employee_id')->all());
        foreach ($payslips as $payslip) {
            $employee = $payslip->employee;
            $workspace = $payrollWorkspaceId ?? $employee->organization_unit_id;
            $calculateContributions = $calculators[$workspace ?? 'shared'] ??= $this->statutoryService->calculatorForWorkspace($period->tenant_id, $workspace);

            $change = $this->changedSetup($payslip, $structures[$employee->id], $calculateContributions, $withholding);
            if ($change !== null) {
                throw ValidationException::withMessages([
                    'payroll_setup' => "Changes to {$change} affect payroll for employee {$employee->employee_number}. Review the setup and {$action}.",
                ]);
            }
        }
    }

    /**
     * @param  Closure(string, string): StatutoryAmounts  $calculateContributions
     * @param  Closure(HrEmployee, string, string): CalculatedWithholding  $calculateTax
     */
    private function changedSetup(PayrollPayslip $payslip, PayrollSalaryStructure $structure, Closure $calculateContributions, Closure $calculateTax): ?string
    {
        $basic = $payslip->prorated_basic_salary;
        $setup = $this->calculateStructurePay($structure, $basic, $payslip->eligible_days, $payslip->standard_days);
        $componentItems = $payslip->items->whereNotNull('salary_component_id');
        if (! $this->configurationItemsMatch($setup['items'], $componentItems)
            || $this->math->compare($setup['allowances'], $payslip->total_allowances) !== 0) {
            return 'salary structure';
        }

        $contributions = $calculateContributions($setup['statutory_base'], $basic);
        $savedContributions = $payslip->items->whereIn('item_type', [PayslipItemType::EmployeeStatutory, PayslipItemType::EmployerStatutory]);
        if (! $this->configurationItemsMatch($contributions['items'], $savedContributions)
            || $this->math->compare($contributions['total_employee_deduction'], $payslip->employee_statutory_deductions) !== 0
            || $this->math->compare($contributions['total_employer_contribution'], $payslip->employer_statutory_contributions) !== 0) {
            return 'statutory contributions';
        }

        $attendanceDeductions = $payslip->items
            ->where('item_type', PayslipItemType::Deduction)->whereNull('salary_component_id')
            ->whereIn('item_code', [PayrollPayslipItem::UNPAID_LEAVE, PayrollPayslipItem::ABSENCE_DEDUCTION]);
        $attendanceDeduction = $attendanceDeductions->reduce(
            fn (string $total, PayrollPayslipItem $item): string => $this->math->add($total, $item->amount, 4), '0',
        );
        $excludedReimbursements = $this->math->sum($payslip->items->whereStrict('item_type', PayslipItemType::ExcludedReimbursement)->pluck('amount'), 4);
        $withholding = $this->calculateWithholding(
            $calculateTax, $payslip->employee, $payslip->gross_pay, $setup['taxable_non_cash_benefits'],
            $this->math->add($setup['non_taxable_allowances'], $excludedReimbursements, 4), $attendanceDeduction,
            $contributions['total_employee_deduction'],
        );
        $assessment = $withholding['withholding'];
        $recordedSource = $payslip->withholdingSource?->attributesToArray();
        $sameSource = $recordedSource === null ? $assessment->source['withholding_assignment_id'] === null
            : $this->matchesWithholdingEvidence($assessment->source, $recordedSource);
        if (! $sameSource
            || ! $this->matchesWithholdingEvidence($assessment->monthlyEvidence, $payslip->monthlyWithholding?->attributesToArray())
            || ! $this->matchesWithholdingEvidence($assessment->annualEvidence, $payslip->assessmentYearWithholding?->attributesToArray())
            || $assessment->annualSources !== $payslip->assessmentYearSources->map->only(['source_payslip_id', 'taxable_pay', 'withheld'])->all()
            || ! $this->matchesWithholdingEvidence($assessment->formula, $payslip->withholdingFormula?->attributesToArray())
            || ! $this->configurationItemsMatch($withholding['items'], $payslip->items->where('item_type', PayslipItemType::Tax))
            || $this->math->compare($assessment->employerPaid ? '0' : $assessment->amount, $payslip->tax_deduction) !== 0) {
            return 'withholding';
        }

        return null;
    }

    private function matchesWithholdingEvidence(?array $expected, ?array $recorded): bool
    {
        if ($expected === null || $recorded === null) {
            return $expected === $recorded;
        }

        return collect($expected)->every(fn ($value, $key) => array_key_exists($key, $recorded) && $recorded[$key] === $value);
    }

    /**
     * @param  list<CalculatedLineItemDTO>  $expected
     * @param  Collection<int, PayrollPayslipItem>  $recorded
     */
    private function configurationItemsMatch(array $expected, Collection $recorded): bool
    {
        if (count($expected) !== $recorded->count()) {
            return false;
        }

        $byCode = $recorded->keyBy('item_code');
        foreach ($expected as $item) {
            $saved = $byCode->get($item->itemCode);
            if ($saved === null || $item->itemType !== $saved->item_type || $item->itemName !== $saved->item_name
                || $item->salaryComponentId !== $saved->salary_component_id || $item->isTaxable !== $saved->is_taxable
                || $item->isStatutory !== $saved->is_statutory
                || $this->math->compare($item->rate, $saved->rate) !== 0
                || $this->math->compare($item->amount, $saved->amount) !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{
     *     allowances: string, taxable_non_cash_benefits: string, non_taxable_allowances: string, deductions: string,
     *     statutory_base: string, items: list<CalculatedLineItemDTO>
     * }
     */
    private function calculateStructurePay(PayrollSalaryStructure $structure, string $proratedBasic, string $eligibleDays, string $standardDays): array
    {
        $items = [];
        $totalAllowances = '0.0000';
        $nonTaxableAllowances = '0.0000';
        $taxableNonCashBenefits = '0.0000';
        $structureDeductions = '0.0000';
        $statutoryBase = $proratedBasic;
        $componentAmounts = [];

        foreach ($structure->items as $structItem) {
            $component = $structItem->component;
            if ($component === null || ! $component->is_active) {
                continue;
            }

            $calcType = $structItem->calculation_type;
            if (! in_array($component->type, SalaryComponentType::STRUCTURE_TYPES, true)
                || ! in_array($calcType, [CalculationType::Fixed, CalculationType::Percentage], true)) {
                throw ValidationException::withMessages(['salary_structure' => "Component {$component->code} requires a supported earning, non-cash benefit, or deduction with a fixed amount or percentage."]);
            }

            if ($calcType === CalculationType::Fixed) {
                $amount = $this->prorationService->prorateAmount((string) $structItem->amount_or_rate, $eligibleDays, $standardDays);
            } else {
                $basisId = $structItem->percentage_basis_component_id;
                $basisAmount = $basisId === null ? $proratedBasic : ($componentAmounts[$basisId] ?? null);
                if ($basisAmount === null) {
                    throw ValidationException::withMessages(['salary_structure' => "Component {$component->code} needs an active calculation basis earlier in the salary structure."]);
                }
                $amount = $this->math->div($this->math->mul($basisAmount, (string) $structItem->amount_or_rate), '100', 4);
            }
            $componentAmounts[$component->id] = $amount;

            if (bccomp($amount, '0.0000', 4) <= 0) {
                continue;
            }

            $itemType = match ($component->type) {
                SalaryComponentType::Earning => PayslipItemType::Allowance,
                SalaryComponentType::NonCashBenefit => PayslipItemType::NonCashBenefit,
                SalaryComponentType::Deduction => PayslipItemType::Deduction,
            };
            $isStatutory = $itemType !== PayslipItemType::Deduction && $component->is_statutory_base;
            if ($isStatutory) {
                $statutoryBase = $this->math->add($statutoryBase, $amount, 4);
            }
            if ($itemType === PayslipItemType::Allowance) {
                $totalAllowances = bcadd($totalAllowances, $amount, 4);
                if (! $component->is_taxable) {
                    $nonTaxableAllowances = $this->math->add($nonTaxableAllowances, $amount, 4);
                }
            } elseif ($itemType === PayslipItemType::Deduction) {
                $structureDeductions = bcadd($structureDeductions, $amount, 4);
            } elseif ($component->is_taxable) {
                $taxableNonCashBenefits = $this->math->add($taxableNonCashBenefits, $amount, 4);
            }
            $items[] = new CalculatedLineItemDTO(
                itemType: $itemType,
                itemCode: $component->code,
                itemName: $component->name,
                rate: (string) $structItem->amount_or_rate,
                hoursOrQuantity: '1.00',
                amount: $amount,
                isTaxable: (bool) $component->is_taxable,
                isStatutory: $isStatutory,
                calculationBasis: sprintf('Structure %s (%s)', $itemType === PayslipItemType::Deduction ? 'Deduction' : $component->code, $calcType->value),
                salaryComponentId: (int) $component->id,
            );
        }

        return [
            'allowances' => $totalAllowances,
            'taxable_non_cash_benefits' => $taxableNonCashBenefits,
            'non_taxable_allowances' => $nonTaxableAllowances,
            'deductions' => $structureDeductions,
            'statutory_base' => $statutoryBase,
            'items' => $items,
        ];
    }

    /**
     * @param  Closure(HrEmployee, string, string): CalculatedWithholding  $calculateTax
     * @return array{withholding: CalculatedWithholding, items: list<CalculatedLineItemDTO>}
     */
    private function calculateWithholding(
        Closure $calculateTax,
        HrEmployee $employee,
        string $grossPay,
        string $taxableNonCashBenefits,
        string $nonTaxableCash,
        string $attendanceDeduction,
        string $employeeStatutory,
    ): array {
        $excludedFromTax = $this->math->add($nonTaxableCash, $attendanceDeduction, 4);
        $income = $this->math->sub($this->math->add($grossPay, $taxableNonCashBenefits, 4), $excludedFromTax, 4);
        $result = $calculateTax($employee, $income, $employeeStatutory);
        $amount = $result->amount;
        $scope = $result->annualEvidence !== null ? 'assessment-year' : ($result->monthlyEvidence !== null ? 'calendar-month' : 'full');
        $basis = $result->formula !== null
            ? sprintf('%s%% of %s taxable pay less %s', $result->formula['rate_percentage'], $scope, $result->formula['fixed_deduction'])
            : ($scope === 'full'
                ? sprintf('Progressive Tax on base %s', $result->taxableBase)
                : "Progressive tax on {$scope} taxable pay less withholding already paid");
        $items = [];
        if ($result->employerPaid || $this->math->isPositive($amount, 4)) {
            $items[] = new CalculatedLineItemDTO(
                itemType: PayslipItemType::Tax,
                itemCode: $result->employerPaid ? PayrollPayslipItem::EMPLOYER_PAID_APIT : 'PAYE_TAX',
                itemName: $result->employerPaid ? 'APIT paid by employer' : 'Withholding Tax (PAYE/APIT)',
                rate: $amount,
                hoursOrQuantity: '1.00',
                amount: $amount,
                isTaxable: false,
                isStatutory: false,
                calculationBasis: $basis,
            );
        }

        return ['withholding' => $result, 'items' => $items];
    }
}

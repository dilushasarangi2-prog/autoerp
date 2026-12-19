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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\DTOs\CalculatedPayslipDTO;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\DTOs\PayrollLumpSumProjection;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\LoanRepaymentStatus;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollApitRemittance;
use Modules\Payroll\Models\PayrollEmployeeLoan;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollLoanRepayment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipAdjustmentSource;
use Modules\Payroll\Models\PayrollPayslipArrearsCredit;
use Modules\Payroll\Models\PayrollPayslipAssessmentYearSource;
use Modules\Payroll\Models\PayrollPayslipAssessmentYearWithholding;
use Modules\Payroll\Models\PayrollPayslipEmploymentSource;
use Modules\Payroll\Models\PayrollPayslipItem;
use Modules\Payroll\Models\PayrollPayslipLoanSource;
use Modules\Payroll\Models\PayrollPayslipLumpSumWithholding;
use Modules\Payroll\Models\PayrollPayslipMonthlyWithholding;
use Modules\Payroll\Models\PayrollPayslipSalarySource;
use Modules\Payroll\Models\PayrollPayslipWithholdingFormula;
use Modules\Payroll\Models\PayrollPayslipWithholdingSource;
use Modules\Payroll\Models\PayrollRetroactivePaySource;
use Modules\Payroll\Models\PayrollSalaryStructure;
use Modules\Tenant\Models\TenantModel;

/** @phpstan-import-type AttendanceTotals from PayrollAttendanceIntegrationService */
final class PayRunExecutionService
{
    public function __construct(
        private readonly PayrollCalculationEngine $calculationEngine,
        private readonly PayrollJournalPostingService $journalPostingService,
        private readonly PayrollLoanService $loanService,
        private readonly DecimalMath $math,
        private readonly PayrollOffCycleCalculationService $offCycleCalculation,
        private readonly PayrollProrationService $proration,
        private readonly TimezoneResolverInterface $timezones,
        private readonly PayrollAttendanceIntegrationService $attendance,
        private readonly PayrollWithholdingService $withholding,
        private readonly PayrollAssessmentYearWithholdingService $assessmentYearWithholding,
        private readonly PayrollLumpSumWithholdingService $lumpSumWithholding,
        private readonly PayrollPayRunEmployerEvidence $employerEvidence,
    ) {}

    public function createPayRun(
        int $tenantId,
        int $payPeriodId,
        ?int $structureId = null,
        string $type = 'standard',
        ?string $notes = null,
        ?int $userId = null,
        ?int $workspaceId = null,
    ): PayrollPayRun {
        $runType = PayRunType::from($type);
        if ($runType === PayRunType::Correction) {
            throw ValidationException::withMessages(['pay_run_type' => 'Start a correction from the reversed pay run.']);
        }
        if ($runType->isOffCycle()) {
            throw ValidationException::withMessages(['pay_run_type' => 'Use the off-cycle workflow to select adjustments and record the reviewed amounts.']);
        }

        return DB::transaction(function () use ($tenantId, $workspaceId, $payPeriodId, $structureId, $runType, $notes, $userId): PayrollPayRun {
            $period = PayrollPayPeriod::query()->forTenant($tenantId, $workspaceId)->sharedLock()->findOrFail($payPeriodId);
            $payingWorkspace = $period->organization_unit_id ?? $workspaceId;
            $period->assertOpenForWorkspace($payingWorkspace);
            if ($structureId !== null) {
                $baseCurrencyId = $this->lockBaseCurrency($tenantId);
                $this->assertSelectedStructureMatchesPeriod($period, $payingWorkspace, $structureId, $baseCurrencyId);
            }

            return $this->createDraftRun($period, $structureId, $runType, $notes, $userId, $payingWorkspace);
        });
    }

    public function createReplacement(int $tenantId, int $originalRunId, int $userId, int $expectedVersion, ?int $workspaceId = null): PayrollPayRun
    {
        return DB::transaction(function () use ($tenantId, $originalRunId, $userId, $expectedVersion, $workspaceId): PayrollPayRun {
            $original = PayrollPayRun::query()->ownedByWorkspace($tenantId, $workspaceId)->lockForUpdate()->findOrFail($originalRunId);
            $this->assertExpectedVersion($original, $expectedVersion);
            abort_unless($original->status === PayRunStatus::Reversed, 409, 'Reverse the original pay run before starting a replacement.');
            abort_unless(in_array($original->pay_run_type, [PayRunType::Standard, PayRunType::Correction], true), 409,
                'A standard replacement requires a reversed standard or correction run.');
            abort_unless($original->payslips()->exists(), 409, 'The reversed run has no payslips to replace.');

            $existing = $original->replacements()->with('replacement')
                ->whereHas('replacement', fn ($run) => $run->whereNotIn('status', [PayRunStatus::Reversed, PayRunStatus::Cancelled]))
                ->first();
            if ($existing !== null) {
                return $existing->replacement;
            }

            $replacement = $this->createDraftRun(
                $this->lockOpenPeriod($original), $original->salary_structure_id, PayRunType::Correction, null, $userId, $original->organization_unit_id,
            );
            $original->replacements()->create(['tenant_id' => $tenantId, 'replacement_pay_run_id' => $replacement->id]);

            return $replacement;
        });
    }

    public function createOffCycleRun(int $tenantId, ?int $workspaceId, int $userId, CreateOffCyclePayRunData $inputs): PayrollPayRun
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $userId, $inputs): PayrollPayRun {
            $period = PayrollPayPeriod::query()->forTenant($tenantId, $workspaceId)->lockForUpdate()->findOrFail($inputs->payPeriodId);
            if (! $inputs->type->isOffCycle() || $inputs->adjustmentVersions === []) {
                throw ValidationException::withMessages(['pay_period_id' => 'Choose an open pay period and select adjustments for the off-cycle payment.']);
            }
            $period->assertOpenForWorkspace($period->organization_unit_id ?? $workspaceId);
            $baseCurrencyId = $this->lockBaseCurrency($tenantId);

            $adjustments = PayrollAdjustment::query()->forTenant($tenantId, $workspaceId)->whereKey(array_keys($inputs->adjustmentVersions))
                ->orderBy('id')->lockForUpdate()->get();
            abort_if($adjustments->count() !== count($inputs->adjustmentVersions), 409, 'One or more selected adjustments are no longer available.');
            $employeeId = $adjustments->first()->employee_id;

            foreach ($adjustments as $adjustment) {
                abort_if($adjustment->employee_id !== $employeeId || $adjustment->status !== AdjustmentStatus::Pending
                    || $adjustment->row_version !== $inputs->adjustmentVersions[$adjustment->id]
                    || ($adjustment->effective_pay_period_id !== null && $adjustment->effective_pay_period_id !== $period->id), 409,
                    'Select current pending adjustments for one employee and the chosen pay period.');
                if (($inputs->type === PayRunType::Bonus) !== ($adjustment->adjustment_type === AdjustmentType::Bonus)) {
                    throw ValidationException::withMessages(['adjustments' => 'Bonus runs accept bonus adjustments. Select other adjustments for a supplementary run.']);
                }
            }

            $availableCount = PayrollAdjustment::query()->whereKey($adjustments->modelKeys())->notScheduledForOffCycle()->count();
            abort_if($availableCount !== $adjustments->count(), 409, 'At least one selected adjustment is already part of an active off-cycle run.');

            $employee = HrEmployee::query()->forTenant($tenantId)->findOrFail($employeeId);
            $postingWorkspaceId = $period->organization_unit_id ?? $workspaceId ?? $employee->organization_unit_id;
            if ($postingWorkspaceId === null) {
                throw ValidationException::withMessages(['pay_period_id' => 'Choose a workspace for posting the off-cycle payment.']);
            }
            if ($employee->organization_unit_id !== null && $employee->organization_unit_id !== $postingWorkspaceId) {
                $this->assertHistoricalOffCycleScope($adjustments, $postingWorkspaceId, $inputs->type);
            }
            $assignments = PayrollEmployeeSalaryAssignment::query()->forTenant($tenantId, $postingWorkspaceId)
                ->whereBelongsTo($employee, 'employee')
                ->effectiveDuring($period->period_start->toDateString(), $period->period_end->toDateString())
                ->limit(2)->get();
            if ($assignments->count() !== 1) {
                throw ValidationException::withMessages(['adjustments' => 'The selected employee needs one effective salary assignment in the paying workspace for the payment method.']);
            }

            $this->assertRetroactiveCurrencies($adjustments->modelKeys(), $baseCurrencyId);
            $calculated = $this->offCycleCalculation->calculate($assignments->first(), $adjustments, $inputs, $period, $postingWorkspaceId, $employee);
            $run = $this->createDraftRun($period, $calculated->salaryStructureId, $inputs->type, $inputs->assessmentReference, $userId, $postingWorkspaceId);
            $this->storeCalculatedPayslip($run, $period, $calculated);
            $run->update([
                'status' => PayRunStatus::Calculated,
                'total_gross_pay' => $calculated->grossPay,
                'total_deductions' => $calculated->totalDeductions,
                'total_employee_statutory' => $calculated->employeeStatutoryDeductions,
                'total_employer_statutory' => $calculated->employerStatutoryContributions,
                'total_tax' => $calculated->taxDeduction,
                'total_net_pay' => $calculated->netPay,
                'total_employees' => 1,
                'calculated_at' => now(),
            ]);

            return $run->fresh(['period', 'structure', 'payslips.items']);
        });
    }

    /** @param Collection<int, PayrollAdjustment> $adjustments */
    private function assertHistoricalOffCycleScope(Collection $adjustments, int $workspaceId, PayRunType $type): void
    {
        if ($type !== PayRunType::Supplementary
            || PayrollAdjustment::query()->whereKey($adjustments->modelKeys())->supportedByPaidWorkspace($workspaceId)->count() !== $adjustments->count()) {
            throw ValidationException::withMessages(['adjustments' => 'For a transferred employee, select arrears linked to paid payslips in the paying workspace.']);
        }
    }

    public function discardOffCycleDraft(int $tenantId, int $id, int $expectedVersion, ?int $workspaceId = null): void
    {
        DB::transaction(function () use ($tenantId, $id, $expectedVersion, $workspaceId): void {
            $run = PayrollPayRun::query()->ownedByWorkspace($tenantId, $workspaceId)->lockForUpdate()->findOrFail($id);
            $this->assertExpectedVersion($run, $expectedVersion);
            abort_unless($run->pay_run_type->isOffCycle() && $run->status->canCancel(), 409,
                'Only an unapproved off-cycle draft can be discarded.');
            $run->period()->sharedLock()->firstOrFail();
            $this->removeDraftPayslips($run);
            $run->delete();
        });
    }

    public function cancelPayRun(int $tenantId, int $payRunId, int $actorId, int $expectedVersion, string $reason, ?int $workspaceId = null): PayrollPayRun
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Enter a reason for cancelling the run.']);
        }

        return DB::transaction(function () use ($tenantId, $payRunId, $actorId, $expectedVersion, $reason, $workspaceId): PayrollPayRun {
            $run = PayrollPayRun::query()->ownedByWorkspace($tenantId, $workspaceId)->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($run, $expectedVersion);
            abort_unless($run->status->canCancel(), 409, 'Only an unapproved pay run can be cancelled.');
            $run->period()->sharedLock()->firstOrFail();
            abort_if($run->payslips()->where('status', '!=', PayslipStatus::Draft->value)->exists(), 409,
                'This run contains finalized payslips and cannot be cancelled.');
            $this->removeDraftPayslips($run);
            $run->update(['status' => PayRunStatus::Cancelled]);
            $run->cancellation()->create([
                'tenant_id' => $tenantId,
                'actor_id' => $actorId,
                'reason' => $reason,
                'cancelled_at' => now(),
            ]);

            return $run->fresh(['period', 'cancellation']);
        });
    }

    private function lockOpenPeriod(PayrollPayRun $run): PayrollPayPeriod
    {
        $period = $run->period()->sharedLock()->firstOrFail();
        $period->assertOpenForWorkspace($run->organization_unit_id);
        $run->setRelation('period', $period);

        return $period;
    }

    private function createDraftRun(PayrollPayPeriod $period, ?int $structureId, PayRunType $type, ?string $notes, ?int $userId, ?int $workspaceId = null): PayrollPayRun
    {
        $runNumber = sprintf('PR-%s-%s', CarbonImmutable::parse($period->period_start)->format('Ym'), strtoupper(bin2hex(random_bytes(3))));

        return PayrollPayRun::create([
            'tenant_id' => $period->tenant_id,
            'organization_unit_id' => $workspaceId ?? $period->organization_unit_id,
            'pay_run_number' => $runNumber,
            'pay_period_id' => $period->id,
            'salary_structure_id' => $structureId,
            'pay_run_type' => $type,
            'status' => PayRunStatus::Draft,
            'notes' => $notes,
            'calculated_by' => $userId,
        ]);
    }

    public function calculatePayRun(int $payRunId, int $userId, ?int $expectedVersion = null): PayrollPayRun
    {
        return DB::transaction(function () use ($payRunId, $userId, $expectedVersion): PayrollPayRun {
            /** @var PayrollPayRun $payRun */
            $payRun = PayrollPayRun::query()->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($payRun, $expectedVersion);
            abort_if($payRun->pay_run_type->isOffCycle(), 409, 'Discard this unapproved off-cycle run and create a new one with the reviewed inputs.');

            if (! $payRun->status->canCancel()) {
                throw new LogicException(sprintf('Cannot recalculate a pay run with status "%s".', $payRun->status->value));
            }

            $period = $this->lockOpenPeriod($payRun);
            $baseCurrencyId = $this->lockBaseCurrency($payRun->tenant_id);
            $replaces = $this->originalRunForCorrection($payRun);
            if ($replaces === null && $payRun->salary_structure_id !== null) {
                $this->assertSelectedStructureMatchesPeriod($period, $payRun->organization_unit_id, $payRun->salary_structure_id, $baseCurrencyId);
            }

            $this->removeDraftPayslips($payRun);

            $workspaceId = $payRun->organization_unit_id;
            $assignmentsByEmployee = $this->salaryAssignmentCandidates($payRun, $period, $replaces)
                ->with('structure.items.component')
                ->withWhereHas('employee', static fn ($employees) => $employees
                    ->when($replaces !== null, static fn ($historical) => $historical->withTrashed())
                    ->when($replaces === null && $workspaceId !== null, static fn ($scoped) => $scoped->where('organization_unit_id', $workspaceId)))
                ->orderBy('id')->get()->groupBy('employee_id');
            $withholding = $this->withholding->prepare($period, $workspaceId ?? $period->organization_unit_id, $assignmentsByEmployee->keys()->all());

            $totalGross = '0.0000';
            $totalDeductions = '0.0000';
            $totalEeStatutory = '0.0000';
            $totalErStatutory = '0.0000';
            $totalTax = '0.0000';
            $totalNet = '0.0000';
            $calculatedEmployeeIds = [];
            $calculatedAdjustmentVersions = [];

            foreach ($assignmentsByEmployee as $assignments) {
                $employee = $assignments->first()->employee ?? throw new LogicException('Salary assignment employee not found.');
                $proration = $this->proration->calculateProration($employee, $period);
                if (! $proration['is_eligible']) {
                    continue;
                }

                $eligibleAssignments = $this->salaryAssignmentsDuring($assignments, $proration['effective_start'], $proration['effective_end']);
                if ($replaces === null && ! $this->matchesStandardRun($payRun, $period, $eligibleAssignments)) {
                    continue;
                }
                $assignment = $this->requireSalaryAssignment($eligibleAssignments, $employee, $proration['effective_start'], $proration['effective_end']);
                $structure = $this->requireCompatibleStructure($assignment, $employee, $period, $baseCurrencyId);
                $calculated = $this->calculationEngine->calculateForEmployee($employee, $period, $structure, $assignment, $proration, $workspaceId, $withholding);
                $this->storeCalculatedPayslip($payRun, $period, $calculated, $assignment);

                $totalGross = bcadd($totalGross, $calculated->grossPay, 4);
                $totalDeductions = bcadd($totalDeductions, $calculated->totalDeductions, 4);
                $totalEeStatutory = bcadd($totalEeStatutory, $calculated->employeeStatutoryDeductions, 4);
                $totalErStatutory = bcadd($totalErStatutory, $calculated->employerStatutoryContributions, 4);
                $totalTax = bcadd($totalTax, $calculated->taxDeduction, 4);
                $totalNet = bcadd($totalNet, $calculated->netPay, 4);
                $calculatedEmployeeIds[] = $employee->id;
                $calculatedAdjustmentVersions += $calculated->adjustmentVersions;
            }

            $this->assertRetroactiveCurrencies(array_keys($calculatedAdjustmentVersions), $baseCurrencyId);
            if ($replaces !== null) {
                $this->assertReplacementCoversEligibleEmployees($replaces, $period, $calculatedEmployeeIds);
            }

            $payRun->update([
                'status' => PayRunStatus::Calculated,
                'total_gross_pay' => $totalGross,
                'total_deductions' => $totalDeductions,
                'total_employee_statutory' => $totalEeStatutory,
                'total_employer_statutory' => $totalErStatutory,
                'total_tax' => $totalTax,
                'total_net_pay' => $totalNet,
                'total_employees' => count($calculatedEmployeeIds),
                'calculated_by' => $userId,
                'calculated_at' => now(),
            ]);

            return $payRun->fresh(['period', 'structure', 'payslips.items']);
        });
    }

    /** @param list<int> $calculatedEmployeeIds */
    private function assertReplacementCoversEligibleEmployees(PayrollPayRun $original, PayrollPayPeriod $period, array $calculatedEmployeeIds): void
    {
        $missing = $original->payslips()->whereNotIn('employee_id', $calculatedEmployeeIds)->with('employee')->get(['id', 'employee_id']);
        foreach ($missing as $slip) {
            $employee = $slip->employee ?? throw new LogicException('Historical payslip employee not found.');
            if ($this->proration->calculateProration($employee, $period)['is_eligible']) {
                throw ValidationException::withMessages([
                    'salary_assignments' => "The replacement is missing a salary assignment for employee {$employee->employee_number}. Review the assignment in the original paying workspace.",
                ]);
            }
        }
    }

    private function removeDraftPayslips(PayrollPayRun $payRun): void
    {
        // Remove existing draft payslips and line items
        $draftPayslipIds = $payRun->payslips()
            ->where('status', PayslipStatus::Draft->value)
            ->pluck('id');

        if ($draftPayslipIds->isNotEmpty()) {
            PayrollPayslipArrearsCredit::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipLumpSumWithholding::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipAssessmentYearSource::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipAssessmentYearWithholding::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipWithholdingFormula::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipWithholdingSource::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipMonthlyWithholding::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipSalarySource::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipEmploymentSource::query()
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipLoanSource::query()
                ->whereHas('item', static fn ($items) => $items->whereIn('payslip_id', $draftPayslipIds))
                ->with('item:id,payslip_id', 'item.payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipAdjustmentSource::query()
                ->where('tenant_id', $payRun->tenant_id)
                ->whereIn('payslip_id', $draftPayslipIds)
                ->with('payslip:id,status')
                ->get()
                ->each->delete();

            PayrollPayslipItem::query()
                ->where('tenant_id', $payRun->tenant_id)
                ->whereIn('payslip_id', $draftPayslipIds)
                ->delete();

            PayrollPayslip::query()
                ->whereIn('id', $draftPayslipIds)
                ->delete();
        }
    }

    private function storeCalculatedPayslip(
        PayrollPayRun $payRun,
        PayrollPayPeriod $period,
        CalculatedPayslipDTO $calculated,
        ?PayrollEmployeeSalaryAssignment $assignment = null,
    ): void {
        $payslipNumber = sprintf('PS-%s-%04d', $payRun->pay_run_number, $calculated->employeeId);

        /** @var PayrollPayslip $payslip */
        $payslip = $payRun->payslips()->create([
            'tenant_id' => $payRun->tenant_id,
            'organization_unit_id' => $payRun->organization_unit_id,
            'payslip_number' => $payslipNumber,
            'employee_id' => $calculated->employeeId,
            'salary_structure_id' => $calculated->salaryStructureId,
            'period_start' => $period->period_start,
            'period_end' => $period->period_end,
            'status' => PayslipStatus::Draft,
            'eligible_days' => $calculated->eligibleDays,
            'standard_days' => $calculated->standardDays,
            'worked_days' => $calculated->workedDays,
            'unpaid_leave_days' => $calculated->unpaidLeaveDays,
            'absent_days' => $calculated->absentDays,
            'overtime_hours' => $calculated->overtimeHours,
            'double_time_hours' => $calculated->doubleTimeHours,
            'base_salary' => $calculated->baseSalary,
            'prorated_basic_salary' => $calculated->proratedBasicSalary,
            'gross_pay' => $calculated->grossPay,
            'total_allowances' => $calculated->totalAllowances,
            'total_deductions' => $calculated->totalDeductions,
            'employee_statutory_deductions' => $calculated->employeeStatutoryDeductions,
            'employer_statutory_contributions' => $calculated->employerStatutoryContributions,
            'tax_deduction' => $calculated->taxDeduction,
            'net_pay' => $calculated->netPay,
            'payment_method' => $calculated->paymentMethod,
        ]);

        if ($calculated->effectiveEmploymentStart !== null && $calculated->effectiveEmploymentEnd !== null) {
            $payslip->employmentSource()->create([
                'tenant_id' => $payRun->tenant_id,
                'effective_start' => $calculated->effectiveEmploymentStart,
                'effective_end' => $calculated->effectiveEmploymentEnd,
            ]);
        }

        if ($assignment !== null) {
            $payslip->salarySource()->create([
                'tenant_id' => $payRun->tenant_id,
                'salary_assignment_id' => $assignment->id,
                'hourly_rate' => $assignment->hourly_rate,
            ]);
        }

        if ($calculated->withholding !== null) {
            $payslip->withholdingSource()->create($calculated->withholding->source + ['tenant_id' => $payRun->tenant_id]);
        }
        if ($calculated->withholding?->formula !== null) {
            $payslip->withholdingFormula()->create($calculated->withholding->formula + ['tenant_id' => $payRun->tenant_id]);
        }

        $monthlyEvidence = $calculated->withholding?->monthlyEvidence;
        if ($monthlyEvidence !== null) {
            $payslip->monthlyWithholding()->create($monthlyEvidence + ['tenant_id' => $payRun->tenant_id]);
        }

        $annualEvidence = $calculated->withholding?->annualEvidence;
        if ($annualEvidence !== null) {
            $payslip->assessmentYearWithholding()->create($annualEvidence + ['tenant_id' => $payRun->tenant_id]);
        }
        if ($calculated->lumpSumWithholding !== null) {
            $payslip->lumpSumWithholding()->create($calculated->lumpSumWithholding->evidence + ['tenant_id' => $payRun->tenant_id]);
            $payslip->withholdingFormula()->create($calculated->lumpSumWithholding->formula + ['tenant_id' => $payRun->tenant_id]);
            if ($calculated->lumpSumWithholding->arrearsCredit !== null) {
                $payslip->arrearsCredit()->create($calculated->lumpSumWithholding->arrearsCredit + ['tenant_id' => $payRun->tenant_id]);
            }
        }
        $yearSources = $calculated->lumpSumWithholding?->sources ?? $calculated->withholding?->annualSources ?? [];
        foreach ($yearSources as $source) {
            $payslip->assessmentYearSources()->create($source + ['tenant_id' => $payRun->tenant_id]);
        }

        foreach ($calculated->items as $item) {
            $savedItem = $payslip->items()->create([
                'tenant_id' => $payRun->tenant_id,
                'organization_unit_id' => $payRun->organization_unit_id,
                'salary_component_id' => $item->salaryComponentId,
                'item_type' => $item->itemType,
                'item_code' => $item->itemCode,
                'item_name' => $item->itemName,
                'rate' => $item->rate,
                'hours_or_quantity' => $item->hoursOrQuantity,
                'amount' => $item->amount,
                'is_taxable' => $item->isTaxable,
                'is_statutory' => $item->isStatutory,
                'calculation_basis' => $item->calculationBasis === null ? null : Str::limit($item->calculationBasis, 255),
            ]);

            if ($item->loanId !== null) {
                $savedItem->loanSource()->create([
                    'tenant_id' => $payRun->tenant_id,
                    'loan_id' => $item->loanId,
                    'loan_version' => $item->loanVersion,
                ]);
            }
        }

        foreach ($calculated->adjustmentVersions as $adjustmentId => $version) {
            $payslip->adjustmentSources()->create([
                'tenant_id' => $payRun->tenant_id,
                'adjustment_id' => $adjustmentId,
                'adjustment_version' => $version,
            ]);
        }
    }

    public function approvePayRun(int $payRunId, int $userId, ?int $expectedVersion = null): PayrollPayRun
    {
        return DB::transaction(function () use ($payRunId, $userId, $expectedVersion): PayrollPayRun {
            /** @var PayrollPayRun $payRun */
            $payRun = PayrollPayRun::query()->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($payRun, $expectedVersion);

            if ($payRun->status !== PayRunStatus::Calculated && $payRun->status !== PayRunStatus::Verified) {
                throw new LogicException(sprintf('Pay run in status "%s" cannot be approved.', $payRun->status->value));
            }
            $period = $this->lockOpenPeriod($payRun);
            $baseCurrencyId = $this->lockBaseCurrency($payRun->tenant_id, exclusive: $payRun->pay_run_type->isOffCycle());
            $payslips = $this->loadPayslipsForReview($payRun, $period, $baseCurrencyId);
            $this->assertReviewedOffCycleInputs($payRun, $payslips);
            $this->lockIncludedAdjustments($payRun, $payslips, $baseCurrencyId);
            $this->lockIncludedLoans($payRun, $payslips);

            // Update all child payslips to Approved
            PayrollPayslip::query()
                ->where('pay_run_id', $payRun->id)
                ->update(['status' => PayslipStatus::Approved->value]);

            $payRun->update([
                'status' => PayRunStatus::Approved,
                'approved_by' => $userId,
                'approved_at' => now(),
            ]);

            return $payRun->fresh();
        });
    }

    public function payPayRun(int $payRunId, int $userId, ?int $expectedVersion = null): PayrollPayRun
    {
        return DB::transaction(function () use ($payRunId, $userId, $expectedVersion): PayrollPayRun {
            /** @var PayrollPayRun $payRun */
            $payRun = PayrollPayRun::query()->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($payRun, $expectedVersion);

            if ($payRun->status !== PayRunStatus::Approved) {
                throw new LogicException(sprintf('Only approved pay runs can be paid. Current status: "%s".', $payRun->status->value));
            }
            $period = $this->lockOpenPeriod($payRun);
            // An off-cycle payment can change history without passing through the regular employee locks.
            $baseCurrencyId = $this->lockBaseCurrency($payRun->tenant_id, exclusive: $payRun->pay_run_type->isOffCycle());
            $payslips = $this->loadPayslipsForReview($payRun, $period, $baseCurrencyId, posting: true);
            $this->assertReviewedOffCycleInputs($payRun, $payslips);
            $duplicateSalaryEmployee = $this->employeeWithPaidBasicSalary($payRun, $payslips);
            $adjustments = $this->lockIncludedAdjustments($payRun, $payslips, $baseCurrencyId);
            $loans = $this->lockIncludedLoans($payRun, $payslips);
            abort_if($duplicateSalaryEmployee !== null, 409, "Employee {$duplicateSalaryEmployee}'s basic salary has already been paid in an overlapping period. Review the paid run before posting a replacement.");

            // Post General Ledger journal entries
            $employerPaidApit = $this->math->sum($payslips->flatMap(fn (PayrollPayslip $slip) => $slip->items
                ->where('item_type', PayslipItemType::Tax)->where('item_code', PayrollPayslipItem::EMPLOYER_PAID_APIT)->pluck('amount')));
            $employerExpenses = $this->math->sum($payslips->flatMap(fn (PayrollPayslip $slip) => $slip->items
                ->whereStrict('item_type', PayslipItemType::ExcludedReimbursement)
                ->where('item_code', AdjustmentType::EmployerExpenseReimbursement->value)->pluck('amount')));
            $journalId = $this->journalPostingService->postPayRun($payRun, $userId, $employerPaidApit, $employerExpenses);

            // Update all payslips to Paid
            PayrollPayslip::query()
                ->where('pay_run_id', $payRun->id)
                ->update(['status' => PayslipStatus::Paid->value]);

            $payoutDate = $period->payout_date->toDateString();
            $this->employerEvidence->capture($payRun, $payoutDate, $userId);

            foreach ($payslips as $slip) {
                foreach ($slip->adjustmentSources as $source) {
                    $adjustments->get($source->adjustment_id)->update([
                        'status' => AdjustmentStatus::Applied->value,
                        'applied_payslip_id' => $slip->id,
                    ]);
                }

                foreach ($slip->items as $item) {
                    if ($item->loanSource !== null) {
                        $loan = $loans->get($item->loanSource->loan_id);
                        $this->loanService->recordDeduction($loan, (string) $item->amount, (int) $payRun->id, (int) $slip->id, $payoutDate);
                    }
                }
            }

            $payRun->update([
                'status' => PayRunStatus::Paid,
                'finance_journal_id' => $journalId,
                'paid_by' => $userId,
                'paid_at' => now(),
            ]);

            return $payRun->fresh();
        });
    }

    public function postingBlocker(PayrollPayRun $payRun, bool $hasPayslips): ?string
    {
        if ($hasPayslips && ($this->math->isPositive($payRun->total_gross_pay)
            || $this->math->isPositive($payRun->total_employer_statutory))) {
            return null;
        }

        $problem = $hasPayslips ? 'This pay run has no amounts to post.' : 'No employee payslips were calculated.';
        $recovery = match (true) {
            $payRun->status === PayRunStatus::Approved => 'Reverse the approval before continuing.',
            $payRun->pay_run_type->isOffCycle() => 'Review the source adjustments and cancel the run if there is no payment to post.',
            ! $hasPayslips => 'Review employment dates and salary assignments, then recalculate or cancel the run.',
            default => 'Review salary amounts and adjustments, then recalculate or cancel the run.',
        };

        return $problem.' '.$recovery;
    }

    private function assertReadyToPost(PayrollPayRun $payRun, bool $hasPayslips): void
    {
        $blocker = $this->postingBlocker($payRun, $hasPayslips);
        if ($blocker !== null) {
            throw ValidationException::withMessages(['pay_run' => $blocker]);
        }
    }

    public function reversePayRun(int $payRunId, int $userId, string $reason, ?int $expectedVersion = null): PayrollPayRun
    {
        return DB::transaction(function () use ($payRunId, $userId, $reason, $expectedVersion): PayrollPayRun {
            /** @var PayrollPayRun $payRun */
            $payRun = PayrollPayRun::query()->lockForUpdate()->findOrFail($payRunId);
            $this->assertExpectedVersion($payRun, $expectedVersion);

            if (! in_array($payRun->status, [PayRunStatus::Approved, PayRunStatus::Paid], true)) {
                throw new LogicException(sprintf('Only approved or paid pay runs can be reversed. Current status: "%s".', $payRun->status->value));
            }
            $this->lockOpenPeriod($payRun);
            // Serialize reversal of a predecessor with calculation and posting of its successor.
            TenantModel::query()->whereKey($payRun->tenant_id)->lockForUpdate()->firstOrFail(['id']);

            $payslipIds = $payRun->payslips()->orderBy('id')->lockForUpdate()->pluck('id');
            $remittances = PayrollApitRemittance::query()->forTenant($payRun->tenant_id)->whereIn('payslip_id', $payslipIds);
            abort_if(PayrollApitRemittance::lockActive($remittances)->isNotEmpty(), 409, 'Remove the APIT remittance matches before reversing this payroll.');
            $dependentWithholding = PayrollPayslipMonthlyWithholding::query()
                ->whereIn('previous_payslip_id', $payslipIds)->whereRelation('payslip', 'status', PayslipStatus::Paid)->exists();
            abort_if($dependentWithholding, 409, 'A posted payment used this run for calendar-month withholding. Reverse the dependent payment first.');
            $dependentAssessment = PayrollPayslipAssessmentYearSource::query()
                ->whereIn('source_payslip_id', $payslipIds)->whereRelation('payslip', 'status', PayslipStatus::Paid)->exists();
            abort_if($dependentAssessment, 409, 'A posted payment used this run for assessment-year withholding. Reverse the dependent payment first.');
            $dependentAdjustment = PayrollAdjustment::query()
                ->where('status', AdjustmentStatus::Applied)
                ->whereHas('retroactivePaySources', fn ($sources) => $sources->whereIn('historical_payslip_id', $payslipIds))
                ->lockForUpdate()
                ->first(['id']);
            abort_if($dependentAdjustment !== null, 409, 'A paid retroactive adjustment depends on this run. Reverse the dependent pay run before reversing its source.');

            // Reset applied adjustments back to pending
            $appliedAdjustments = PayrollAdjustment::query()
                ->whereHas('appliedPayslip', fn ($q) => $q->where('pay_run_id', $payRun->id))
                ->where('status', AdjustmentStatus::Applied)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($appliedAdjustments as $adjustment) {
                $adjustment->update([
                    'status' => AdjustmentStatus::Pending->value,
                    'applied_payslip_id' => null,
                ]);
            }

            $repayments = PayrollLoanRepayment::query()
                ->where('pay_run_id', $payRun->id)
                ->where('status', LoanRepaymentStatus::Deducted)
                ->orderBy('payroll_employee_loan_id')
                ->orderBy('id')
                ->get();
            foreach ($repayments as $repayment) {
                $this->loanService->reverseRepayment($repayment, 'Pay run '.$payRun->pay_run_number.' reversed: '.$reason);
            }

            if ($payRun->finance_journal_id !== null) {
                $reversalDate = $this->timezones->todayDateString($payRun->tenant_id, $payRun->organization_unit_id);
                $this->journalPostingService->reversePayRun($payRun, $reversalDate, $userId, $reason);
            }

            // Update payslips to reversed
            PayrollPayslip::query()
                ->where('pay_run_id', $payRun->id)
                ->update(['status' => PayslipStatus::Reversed->value]);

            $payRun->update([
                'status' => PayRunStatus::Reversed,
                'reversed_by' => $userId,
                'reversed_at' => now(),
                'reversal_reason' => $reason,
            ]);

            return $payRun->fresh();
        });
    }

    /**
     * @param  Collection<int, PayrollPayslip>  $payslips
     * @return Collection<int, PayrollAdjustment>
     */
    private function lockIncludedAdjustments(PayrollPayRun $payRun, Collection $payslips, ?int $baseCurrencyId): Collection
    {
        $ids = $payslips->flatMap(static fn (PayrollPayslip $slip) => $slip->adjustmentSources->pluck('adjustment_id'));
        $retroactiveSources = PayrollRetroactivePaySource::query()->whereIn('adjustment_id', $ids)->get();
        $historicalPayslips = PayrollPayslip::query()->forWorkspaceEvidence($payRun->tenant_id, $payRun->organization_unit_id)
            ->whereKey($retroactiveSources->pluck('historical_payslip_id')->unique()->all())
            ->with(['structure' => fn ($structures) => $structures->withTrashed()->select(['id', 'currency_id'])])
            ->orderBy('id')->lockForUpdate()->get(['id', 'employee_id', 'status', 'salary_structure_id', 'payslip_number'])->keyBy('id');
        $retroactiveSourcesByAdjustment = $retroactiveSources->groupBy('adjustment_id');
        $adjustments = PayrollAdjustment::query()
            ->forTenant((int) $payRun->tenant_id, $payRun->organization_unit_id)
            ->whereKey($ids->unique()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($payslips as $slip) {
            $lineCount = $slip->items->whereInStrict('item_type', [PayslipItemType::Adjustment, PayslipItemType::ExcludedReimbursement])->count();
            abort_if($lineCount !== $slip->adjustmentSources->count(), 409,
                'This pay run has adjustment lines without matching source records. Recalculate a draft run, or reverse an approved run and create a replacement.');

            foreach ($slip->adjustmentSources as $source) {
                $adjustment = $adjustments->get($source->adjustment_id);
                abort_if($adjustment === null
                    || $adjustment->employee_id !== $slip->employee_id
                    || $adjustment->row_version !== $source->adjustment_version
                    || $adjustment->status !== AdjustmentStatus::Pending
                    || $adjustment->applied_payslip_id !== null
                    || ($adjustment->effective_pay_period_id !== null && $adjustment->effective_pay_period_id !== $payRun->pay_period_id), 409,
                    'An adjustment on this pay run changed. Recalculate a draft run, or reverse an approved run and create a replacement.');

                foreach ($retroactiveSourcesByAdjustment->get($source->adjustment_id, []) as $retroactiveSource) {
                    $historical = $historicalPayslips->get($retroactiveSource->historical_payslip_id);
                    abort_if($historical === null || $historical->status !== PayslipStatus::Paid || $historical->employee_id !== $slip->employee_id, 409,
                        'A historical payslip included in retroactive pay has changed. Cancel and calculate the adjustment again.');
                    if ($historical->structure?->usesBaseCurrency($baseCurrencyId) === false) {
                        $this->rejectForeignArrears($historical->payslip_number);
                    }
                }
            }
        }

        return $adjustments;
    }

    /** @param list<int> $adjustmentIds */
    private function assertRetroactiveCurrencies(array $adjustmentIds, ?int $baseCurrencyId): void
    {
        if ($adjustmentIds === []) {
            return;
        }

        $conflict = PayrollRetroactivePaySource::query()->whereIn('adjustment_id', $adjustmentIds)
            ->whereHas('historicalPayslip.structure', fn (Builder $structures) => $structures->withTrashed()
                ->whereNotNull('currency_id')->when($baseCurrencyId !== null, fn (Builder $currency) => $currency->where('currency_id', '!=', $baseCurrencyId)))
            ->with('historicalPayslip:id,payslip_number')
            ->orderBy('id')->first(['id', 'historical_payslip_id']);
        if ($conflict !== null) {
            $this->rejectForeignArrears($conflict->historicalPayslip->payslip_number);
        }
    }

    private function rejectForeignArrears(string $payslipNumber): never
    {
        throw ValidationException::withMessages([
            'payroll_currency' => "Payslip {$payslipNumber} used a different salary currency. Review the original payment and cancel this arrears adjustment before payroll continues.",
        ]);
    }

    /**
     * @param  Collection<int, PayrollPayslip>  $payslips
     * @return Collection<int, PayrollEmployeeLoan>
     */
    private function lockIncludedLoans(PayrollPayRun $payRun, Collection $payslips): Collection
    {
        $items = $payslips->flatMap(static fn (PayrollPayslip $slip) => $slip->items);
        $ids = $items->pluck('loanSource.loan_id')->filter()->values();
        abort_if($ids->duplicates()->isNotEmpty(), 409, 'This pay run contains more than one deduction for the same loan or salary advance. Recalculate or replace the run.');

        $loans = PayrollEmployeeLoan::query()
            ->forTenant((int) $payRun->tenant_id, $payRun->organization_unit_id)
            ->whereKey($ids->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($payslips as $slip) {
            foreach ($slip->items as $item) {
                $source = $item->loanSource;
                abort_if($item->isLoanDeduction() !== ($source !== null), 409,
                    'This pay run has a loan or salary advance deduction without a matching source record. Recalculate a draft run, or reverse an approved run and create a replacement.');
                if ($source === null) {
                    continue;
                }

                $loan = $loans->get($source->loan_id);
                abort_if($loan === null || (int) $loan->employee_id !== $slip->employee_id, 409,
                    'The loan or salary advance no longer matches this payslip. Recalculate or replace the run.');
                $this->loanService->assertCanRecordDeduction($loan, (string) $item->amount, $source->loan_version);
            }
        }

        return $loans;
    }

    private function assertExpectedVersion(PayrollPayRun $payRun, ?int $expectedVersion): void
    {
        if ($expectedVersion !== null && (int) $payRun->row_version !== $expectedVersion) {
            abort(409, 'Pay run was changed by someone else. Reload before saving.');
        }
    }

    private function originalRunForCorrection(PayrollPayRun $payRun): ?PayrollPayRun
    {
        if ($payRun->pay_run_type !== PayRunType::Correction) {
            return null;
        }

        $original = $payRun->replacementSource()->sharedLock()->first()?->original()->sharedLock()->first();
        abort_if($original?->status !== PayRunStatus::Reversed || $original->pay_period_id !== $payRun->pay_period_id, 409,
            'This correction needs a link to its reversed source run. Start the replacement from the original run.');

        return $original;
    }

    /** @return Builder<PayrollEmployeeSalaryAssignment> */
    private function effectiveSalaryAssignments(PayrollPayRun $payRun, PayrollPayPeriod $period): Builder
    {
        return PayrollEmployeeSalaryAssignment::query()->forTenant($payRun->tenant_id, $payRun->organization_unit_id)
            ->effectiveDuring($period->period_start->toDateString(), $period->period_end->toDateString());
    }

    /** @return Builder<PayrollEmployeeSalaryAssignment> */
    private function salaryAssignmentCandidates(PayrollPayRun $payRun, PayrollPayPeriod $period, ?PayrollPayRun $original): Builder
    {
        $assignments = $this->effectiveSalaryAssignments($payRun, $period);
        if ($original !== null) {
            return $assignments->whereIn('employee_id', $original->payslips()->select('employee_id'));
        }

        $matchingAssignments = $this->effectiveSalaryAssignments($payRun, $period)
            ->whereRelation('structure', 'cycle_type', $period->cycle_type)
            ->when($payRun->salary_structure_id !== null, static fn (Builder $query) => $query->where('salary_structure_id', $payRun->salary_structure_id));

        return $assignments->whereIn('employee_id', $matchingAssignments->select('employee_id'));
    }

    /** @param Collection<int, PayrollEmployeeSalaryAssignment> $assignments */
    private function matchesStandardRun(PayrollPayRun $payRun, PayrollPayPeriod $period, Collection $assignments): bool
    {
        return $assignments->isEmpty() || $assignments->contains(static fn (PayrollEmployeeSalaryAssignment $assignment): bool => $assignment->structure?->cycle_type === $period->cycle_type
            && ($payRun->salary_structure_id === null || $assignment->salary_structure_id === $payRun->salary_structure_id));
    }

    private function lockBaseCurrency(int $tenantId, bool $exclusive = false): ?int
    {
        return TenantModel::query()->whereKey($tenantId)->lock($exclusive)->firstOrFail(['base_currency_id'])->base_currency_id;
    }

    private function assertSelectedStructureMatchesPeriod(PayrollPayPeriod $period, ?int $workspaceId, int $structureId, ?int $baseCurrencyId): void
    {
        $structure = PayrollSalaryStructure::query()->forTenant($period->tenant_id, $workspaceId)->sharedLock()->find($structureId);
        if ($structure === null) {
            throw ValidationException::withMessages(['salary_structure_id' => 'Choose a salary structure available in the paying workspace.']);
        }
        if ($structure->cycle_type !== $period->cycle_type) {
            throw ValidationException::withMessages(['salary_structure_id' => 'The salary structure must use the same pay cycle as the pay period.']);
        }
        if (! $structure->usesBaseCurrency($baseCurrencyId)) {
            throw ValidationException::withMessages(['payroll_currency' => 'Payroll uses the tenant’s base currency. Start a run with a salary structure in that currency.']);
        }
    }

    private function requireCompatibleStructure(PayrollEmployeeSalaryAssignment $assignment, HrEmployee $employee, PayrollPayPeriod $period, ?int $baseCurrencyId, string $action = 'recalculate the pay run'): PayrollSalaryStructure
    {
        $structure = $assignment->structure;
        if ($structure === null || $structure->cycle_type !== $period->cycle_type) {
            throw ValidationException::withMessages([
                'salary_assignments' => "Employee {$employee->employee_number} needs a salary structure with the same pay cycle as this period. Review the employee’s assignment for these dates.",
            ]);
        }
        if (! $structure->usesBaseCurrency($baseCurrencyId)) {
            throw ValidationException::withMessages([
                'payroll_currency' => "Employee {$employee->employee_number} has a salary structure in a different currency. Review the salary assignment in the tenant’s base currency and {$action}.",
            ]);
        }

        return $structure;
    }

    /**
     * @param  Collection<int, PayrollEmployeeSalaryAssignment>  $assignments
     * @return Collection<int, PayrollEmployeeSalaryAssignment>
     */
    private function salaryAssignmentsDuring(Collection $assignments, string $start, string $end): Collection
    {
        return $assignments->filter(static fn (PayrollEmployeeSalaryAssignment $assignment): bool => $assignment->overlapsDates($start, $end));
    }

    /** @param Collection<int, PayrollEmployeeSalaryAssignment> $assignments */
    private function requireSalaryAssignment(Collection $assignments, HrEmployee $employee, string $start, string $end, ?string $action = null): PayrollEmployeeSalaryAssignment
    {
        $assignment = $assignments->first();
        if ($assignments->count() === 1 && $assignment->coversDates($start, $end)) {
            return $assignment;
        }

        $problem = $assignments->count() > 1
            ? "Employee {$employee->employee_number} has more than one active salary assignment from {$start} to {$end}."
            : "Employee {$employee->employee_number} needs a salary assignment covering {$start} to {$end}.";
        $guidance = $action === null ? 'Review the assignment effective dates.' : "Review the assignment effective dates and {$action}.";
        throw ValidationException::withMessages(['salary_assignments' => "{$problem} {$guidance}"]);
    }

    /** @return Collection<int, PayrollPayslip> */
    private function loadPayslipsForReview(PayrollPayRun $payRun, PayrollPayPeriod $period, ?int $baseCurrencyId, bool $posting = false): Collection
    {
        $payslips = $payRun->payslips()->sharedLock()->get();
        $this->assertReadyToPost($payRun, $payslips->isNotEmpty());
        if ($payRun->pay_run_type->isOffCycle()) {
            $this->assessmentYearWithholding->assertOffCycleChronology($period, $payslips);
            $this->lumpSumWithholding->assertChronology($period, $payslips);
            $payslips->load(['items.loanSource', 'adjustmentSources', 'lumpSumWithholding', 'arrearsCredit']);
            foreach ($payslips as $payslip) {
                if ($payslip->lumpSumWithholding !== null) {
                    $this->assertCurrentLumpSumAssessment($payslip, $period);
                }
            }

            return $payslips;
        }

        // Keep the roster discovery queries as locking reads. A nonlocking subquery can open
        // a MariaDB snapshot before the employee lock and hide a concurrent payment.
        $original = $this->originalRunForCorrection($payRun);
        if ($original === null) {
            $structureIds = PayrollSalaryStructure::query()->where('cycle_type', $period->cycle_type)
                ->when($payRun->salary_structure_id !== null, fn (Builder $structures) => $structures->whereKey($payRun->salary_structure_id))
                ->sharedLock()->pluck('id');
            $candidateIds = $this->effectiveSalaryAssignments($payRun, $period)->whereIn('salary_structure_id', $structureIds)
                ->sharedLock()->pluck('employee_id');
        } else {
            $candidateIds = $original->payslips()->sharedLock()->pluck('employee_id');
        }
        $employees = HrEmployee::query()->withTrashed()->whereKey($candidateIds->merge($payslips->pluck('employee_id'))->unique()->values()->all())
            ->orderBy('id')->lock($posting)->get()->keyBy('id');
        $this->lumpSumWithholding->assertChronology($period, $payslips);

        $payslips->load([
            'items.loanSource', 'adjustmentSources', 'employmentSource', 'salarySource', 'monthlyWithholding',
            'assessmentYearWithholding', 'assessmentYearSources', 'withholdingSource', 'withholdingFormula',
        ]);
        $this->assertCurrentRegularPayrollInputs($payRun, $period, $payslips, $employees, $original, $baseCurrencyId);

        return $payslips;
    }

    private function assertCurrentLumpSumAssessment(PayrollPayslip $payslip, PayrollPayPeriod $period): void
    {
        $payslip->load(['employee:id,employee_number', 'payRun:id,pay_run_type', 'assessmentYearSources', 'withholdingSource', 'withholdingFormula']);
        $snapshot = $payslip->lumpSumWithholding;
        $arrears = $payslip->arrearsCredit;
        $projection = new PayrollLumpSumProjection(
            $snapshot->tax_table_id, $snapshot->projected_regular_pay, $snapshot->projected_regular_tax, $snapshot->projected_lump_sum_pay,
            $arrears?->only(['worksheet_reference', 'prior_periods']),
        );
        $taxablePay = $this->assessmentYearWithholding->historicalTaxablePay($payslip, $payslip->employee);
        $current = $this->lumpSumWithholding->calculate($period, $payslip->organization_unit_id, $payslip->employee, $taxablePay, $projection);
        $evidence = $snapshot->attributesToArray();
        $formula = $payslip->withholdingFormula?->only(array_keys($current->formula));
        $employerTax = $payslip->items->firstWhere('item_code', PayrollPayslipItem::EMPLOYER_PAID_APIT);
        if (! collect($current->evidence)->every(fn ($value, $field) => $evidence[$field] === $value)
            || $current->arrearsCredit != $arrears?->only(array_keys($current->arrearsCredit ?? []))
            || $formula !== $current->formula
            || $current->sources !== $payslip->assessmentYearSources->map->only(['source_payslip_id', 'taxable_pay', 'withheld'])->all()
            || $current->employerPaid !== ($employerTax !== null)
            || $this->math->compare($current->amount, $employerTax?->amount ?? $payslip->tax_deduction) !== 0
            || ($current->employerPaid && $this->math->isPositive($payslip->tax_deduction))) {
            $action = $payslip->status === PayslipStatus::Approved ? 'Reverse the approval' : 'Discard the draft';
            throw ValidationException::withMessages(['withholding_history' => "Paid withholding or the tax table changed. {$action} and create a new off-cycle draft."]);
        }
    }

    /**
     * @param  Collection<int, PayrollPayslip>  $payslips
     * @param  Collection<int, HrEmployee>  $employees
     */
    private function assertCurrentRegularPayrollInputs(PayrollPayRun $payRun, PayrollPayPeriod $period, Collection $payslips, Collection $employees, ?PayrollPayRun $original, ?int $baseCurrencyId): void
    {
        $assignmentsByEmployee = $this->effectiveSalaryAssignments($payRun, $period)
            ->with('structure.items.component')->whereIn('employee_id', $employees->modelKeys())->orderBy('id')->get()->groupBy('employee_id');
        $action = $payRun->status === PayRunStatus::Approved
            ? 'reverse this approval and calculate a replacement'
            : 'recalculate the pay run';

        $employmentWindows = [];
        $structures = [];
        foreach ($payslips as $payslip) {
            $employee = $employees->get($payslip->employee_id) ?? throw new LogicException('Payslip employee not found.');
            $payslip->setRelation('employee', $employee);
            if ($original === null && ! $this->belongsToStandardRoster($payRun, $employee)) {
                $this->rejectChangedRoster($payRun, $employee, false);
            }
            $current = $this->proration->calculateProration($employee, $period);
            $source = $payslip->employmentSource;
            if (! $current['is_eligible'] || $current['eligible_days'] !== $payslip->eligible_days
                || ($source !== null && ($source->effective_start->toDateString() !== $current['effective_start']
                    || $source->effective_end->toDateString() !== $current['effective_end']))) {
                throw ValidationException::withMessages([
                    'employment_dates' => "Employment dates changed the payroll calculation for employee {$employee->employee_number}. Review the dates and {$action}.",
                ]);
            }

            $start = $current['effective_start'];
            $end = $current['effective_end'];
            $employmentWindows[$employee->id] = ['start' => $start, 'end' => $end];
            $assignments = $this->salaryAssignmentsDuring($assignmentsByEmployee->get($employee->id, new Collection), $start, $end);
            if ($original === null && ! $this->matchesStandardRun($payRun, $period, $assignments)) {
                $this->rejectChangedRoster($payRun, $employee, false);
            }
            $assignment = $this->requireSalaryAssignment($assignments, $employee, $start, $end, $action);
            $structures[$employee->id] = $this->requireCompatibleStructure($assignment, $employee, $period, $baseCurrencyId, $action);
            $salarySource = $payslip->salarySource;
            $correctBasic = $this->proration->prorateAmount($assignment->base_salary, $current['eligible_days'], $current['standard_days']);
            if ($assignment->salary_structure_id !== $payslip->salary_structure_id || $assignment->base_salary !== $payslip->base_salary
                || $assignment->payment_method !== $payslip->payment_method
                || $this->math->compare($correctBasic, $payslip->prorated_basic_salary) !== 0
                || ($salarySource !== null && ($assignment->id !== $salarySource->salary_assignment_id || $assignment->hourly_rate !== $salarySource->hourly_rate))) {
                throw ValidationException::withMessages([
                    'salary_assignments' => "The salary calculation for employee {$employee->employee_number} is out of date. Review the assignment and {$action}.",
                ]);
            }
        }

        foreach ($employees->except($payslips->pluck('employee_id')->all()) as $employee) {
            if ($original === null && ! $this->belongsToStandardRoster($payRun, $employee)) {
                continue;
            }
            $current = $this->proration->calculateProration($employee, $period);
            if (! $current['is_eligible']) {
                continue;
            }
            $assignments = $this->salaryAssignmentsDuring($assignmentsByEmployee->get($employee->id, new Collection), $current['effective_start'], $current['effective_end']);
            if ($original !== null || $this->matchesStandardRun($payRun, $period, $assignments)) {
                $this->rejectChangedRoster($payRun, $employee, true);
            }
        }

        $workspaceId = $payRun->organization_unit_id ?? $period->organization_unit_id;
        $totals = $this->attendance->aggregateForEmployees($payRun->tenant_id, $employmentWindows, $workspaceId);
        foreach ($payslips as $payslip) {
            if (! $this->attendanceMatches($payslip, $totals[$payslip->employee_id])) {
                throw ValidationException::withMessages([
                    'attendance' => "Attendance or approved leave changed the payroll calculation for employee {$payslip->employee->employee_number}. Review the records and {$action}.",
                ]);
            }
        }

        $this->calculationEngine->assertCurrentSetup($payslips, $structures, $period, $workspaceId, $action);
    }

    private function belongsToStandardRoster(PayrollPayRun $payRun, HrEmployee $employee): bool
    {
        return ! $employee->trashed()
            && ($payRun->organization_unit_id === null || $employee->organization_unit_id === $payRun->organization_unit_id);
    }

    private function rejectChangedRoster(PayrollPayRun $payRun, HrEmployee $employee, bool $missing): never
    {
        $recovery = match (true) {
            $payRun->status !== PayRunStatus::Approved => 'recalculate this run',
            $payRun->pay_run_type === PayRunType::Correction => 'reverse this approval and start a new replacement from the original run',
            default => 'reverse this approval and start a new standard pay run',
        };
        $problem = $missing ? 'now needs to be included in this pay run' : 'is no longer included in this pay run';

        throw ValidationException::withMessages([
            'payroll_coverage' => "Employee {$employee->employee_number} {$problem}. Review the employee and salary assignment, then {$recovery}.",
        ]);
    }

    /** @param AttendanceTotals $totals */
    private function attendanceMatches(PayrollPayslip $payslip, array $totals): bool
    {
        if ($payslip->worked_days !== $totals['worked_days'] || $payslip->absent_days !== $totals['absent_days']
            || $payslip->unpaid_leave_days !== $totals['unpaid_leave_days'] || $payslip->overtime_hours !== $totals['overtime_hours']
            || $payslip->double_time_hours !== $totals['double_time_hours']) {
            return false;
        }

        $expectedOvertime = [];
        if ($totals['overtime_minutes'] > 0) {
            $expectedOvertime[PayrollPayslipItem::NORMAL_OVERTIME] = $totals['overtime_hours'];
        }
        foreach ($totals['holiday_overtime_minutes_by_multiplier'] as $multiplier => $minutes) {
            $expectedOvertime[PayrollPayslipItem::holidayOvertimeCode((string) $multiplier)] = $this->attendance->overtimeHours($minutes);
        }

        $items = $payslip->items->filter(static fn (PayrollPayslipItem $item): bool => $item->item_type === PayslipItemType::Overtime);
        $savedOvertime = $items->pluck('hours_or_quantity', 'item_code')->all();
        ksort($expectedOvertime);
        ksort($savedOvertime);

        return $items->count() === count($savedOvertime) && $savedOvertime === $expectedOvertime;
    }

    private function assertReviewedOffCycleInputs(PayrollPayRun $payRun, Collection $payslips): void
    {
        if (! $payRun->pay_run_type->isOffCycle()) {
            return;
        }

        abort_unless($payslips->count() === 1 && $payslips->first()->items->contains('item_code', PayrollPayslipItem::OFF_CYCLE_TAX), 409,
            'This off-cycle run lacks a reviewed assessment. Replace it through the off-cycle workflow.');
    }

    /** @param Collection<int, PayrollPayslip> $payslips */
    private function employeeWithPaidBasicSalary(PayrollPayRun $payRun, Collection $payslips): ?string
    {
        $employeeIds = $payslips->filter(fn (PayrollPayslip $slip) => $this->math->compare((string) $slip->prorated_basic_salary, '0') > 0)
            ->pluck('employee_id');
        if ($employeeIds->isEmpty()) {
            return null;
        }

        // Serialize the check across different pay runs and pay-period records.
        $employees = HrEmployee::query()->withTrashed()
            ->where('tenant_id', $payRun->tenant_id)
            ->whereKey($employeeIds->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'employee_number'])
            ->keyBy('id');

        $period = $payRun->period;
        $paid = PayrollPayslip::query()
            ->where('tenant_id', $payRun->tenant_id)
            ->whereIn('employee_id', $employeeIds)
            ->where('status', PayslipStatus::Paid)
            ->where('prorated_basic_salary', '>', 0)
            ->whereDate('period_start', '<=', $period->period_end->toDateString())
            ->whereDate('period_end', '>=', $period->period_start->toDateString())
            ->lockForUpdate()
            ->first(['id', 'employee_id']);

        return $paid === null ? null : $employees->get($paid->employee_id)->employee_number;
    }
}

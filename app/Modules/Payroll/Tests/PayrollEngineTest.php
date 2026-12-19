<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Modules\Configuration\Constants\ConfigurationKey;
use Modules\Configuration\Models\OrganizationUnitConfigurationValue;
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Finance\Contracts\FinancePostingInterface;
use Modules\Finance\Contracts\FinanceSourceReversalInterface;
use Modules\Finance\Database\Seeders\FinanceSeeder;
use Modules\Finance\DTOs\AccountingPeriodData;
use Modules\Finance\DTOs\PostingContext;
use Modules\Finance\DTOs\PostingResultData;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Enums\JournalType;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Finance\Models\FinanceLedgerEntry;
use Modules\Finance\Services\AccountingPeriodService;
use Modules\Hr\DTOs\AttendanceAdjustmentData;
use Modules\Hr\DTOs\CreateEmployeeData;
use Modules\Hr\DTOs\HrDepartmentData;
use Modules\Hr\DTOs\LeaveRequestData;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\LeaveDurationType;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrLeaveType;
use Modules\Hr\Services\AttendanceRegularizationService;
use Modules\Hr\Services\EmployeeCreationService;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Hr\Services\HrDepartmentService;
use Modules\Hr\Services\LeaveManagementService;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\DTOs\PayrollLumpSumProjection;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\CalculationType;
use Modules\Payroll\Enums\LoanRepaymentStatus;
use Modules\Payroll\Enums\LoanStatus;
use Modules\Payroll\Enums\LoanType;
use Modules\Payroll\Enums\PayrollCycleType;
use Modules\Payroll\Enums\PayrollPaymentMethod;
use Modules\Payroll\Enums\PayrollTaxablePayBasis;
use Modules\Payroll\Enums\PayrollWithholdingBasis;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Enums\SalaryComponentType;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollEmployeeWithholdingAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipItem;
use Modules\Payroll\Models\PayrollSalaryComponent;
use Modules\Payroll\Models\PayrollSalaryStructure;
use Modules\Payroll\Models\PayrollSalaryStructureItem;
use Modules\Payroll\Models\PayrollStatutoryRule;
use Modules\Payroll\Models\PayrollTaxBracket;
use Modules\Payroll\Models\PayrollTaxTable;
use Modules\Payroll\Services\PayrollAssessmentYearWithholdingService;
use Modules\Payroll\Services\PayrollAuthorizationService;
use Modules\Payroll\Services\PayrollLoanService;
use Modules\Payroll\Services\PayrollPeriodLifecycleService;
use Modules\Payroll\Services\PayrollProrationService;
use Modules\Payroll\Services\PayrollRetroactivePayService;
use Modules\Payroll\Services\PayrollTaxService;
use Modules\Payroll\Services\PayrollWithholdingService;
use Modules\Payroll\Services\PayRunExecutionService;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Models\UserModel;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class PayrollEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustTenantScopedRequestContextFromPayload();
    }

    public function test_proration_engine_for_standard_mid_joiner_and_leaver(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026 Monthly',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 22,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Engineering', $orgUnitId));

            // 1. Standard full-month employee
            $empFull = $this->createEmployee($tenantId, $orgUnitId, 'EMP-FULL', $dept->id, '2025-01-01', null);
            $prorationFull = app(PayrollProrationService::class)->calculateProration($empFull, $period);
            $this->assertTrue($prorationFull['is_eligible']);
            $this->assertSame('22.00', $prorationFull['eligible_days']);
            $this->assertSame('1.0000', $prorationFull['proration_factor']);

            // 2. Mid-period joiner (joined June 15, 2026)
            $empJoiner = $this->createEmployee($tenantId, $orgUnitId, 'EMP-JOIN', $dept->id, '2026-06-15', null);
            $prorationJoiner = app(PayrollProrationService::class)->calculateProration($empJoiner, $period);
            $this->assertTrue($prorationJoiner['is_eligible']);
            $this->assertLessThan(22.0, (float) $prorationJoiner['eligible_days']);
            $this->assertLessThan(1.0, (float) $prorationJoiner['proration_factor']);
            $this->assertSame('Mid-period joiner', $prorationJoiner['proration_reason']);

            // 3. Mid-period leaver (resigned June 10, 2026)
            $empLeaver = $this->createEmployee($tenantId, $orgUnitId, 'EMP-LEAVE', $dept->id, '2025-01-01', '2026-06-10');
            $prorationLeaver = app(PayrollProrationService::class)->calculateProration($empLeaver, $period);
            $this->assertTrue($prorationLeaver['is_eligible']);
            $this->assertLessThan(22.0, (float) $prorationLeaver['eligible_days']);
            $this->assertSame('Mid-period leaver', $prorationLeaver['proration_reason']);

            // 4. Employee joined in July (not eligible for June)
            $empFuture = $this->createEmployee($tenantId, $orgUnitId, 'EMP-FUT', $dept->id, '2026-07-01', null);
            $prorationFuture = app(PayrollProrationService::class)->calculateProration($empFuture, $period);
            $this->assertFalse($prorationFuture['is_eligible']);
        });
    }

    public function test_progressive_tax_engine_calculation(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $taxTable = PayrollTaxTable::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'APIT_2026',
                'name' => 'Progressive Income Tax 2026',
                'effective_year' => 2026,
                'standard_personal_relief' => '100000.0000', // 100k tax-free personal allowance
                'is_active' => true,
            ]);

            // Bracket 1: 0 - 50,000 @ 6%
            PayrollTaxBracket::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'tax_table_id' => $taxTable->id,
                'bracket_order' => 1,
                'threshold_from' => '0.0000',
                'threshold_to' => '50000.0000',
                'rate_percentage' => '6.00',
            ]);

            // Bracket 2: 50,000 - 100,000 @ 12%
            PayrollTaxBracket::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'tax_table_id' => $taxTable->id,
                'bracket_order' => 2,
                'threshold_from' => '50000.0000',
                'threshold_to' => '100000.0000',
                'rate_percentage' => '12.00',
            ]);

            // Bracket 3: Above 100,000 @ 18%
            PayrollTaxBracket::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'tax_table_id' => $taxTable->id,
                'bracket_order' => 3,
                'threshold_from' => '100000.0000',
                'threshold_to' => null,
                'rate_percentage' => '18.00',
            ]);

            $taxService = app(PayrollTaxService::class);

            // Test 1: Under personal relief (90k income) -> 0 tax
            $this->assertSame('0.000000', $taxService->calculateTax($tenantId, '90000.0000', 2026, $orgUnitId));

            // Test 2: 130k income -> net taxable = 30k. Falls entirely in 6% bracket -> 30k * 6% = 1800
            $this->assertSame('1800.000000', $taxService->calculateTax($tenantId, '130000.0000', 2026, $orgUnitId));

            // Test 3: 180k income -> net taxable = 80k. Bracket 1: 50k * 6% = 3000. Bracket 2: 30k * 12% = 3600. Total = 6600
            $this->assertSame('6600.000000', $taxService->calculateTax($tenantId, '180000.0000', 2026, $orgUnitId));

            // Test 4: 250k income -> net taxable = 150k. Bracket 1: 3000. Bracket 2: 6000. Bracket 3: 50k * 18% = 9000. Total = 18000
            $this->assertSame('18000.000000', $taxService->calculateTax($tenantId, '250000.0000', 2026, $orgUnitId));
            $this->assertSame('0.000000', $taxService->calculateTax($tenantId, '250000.0000', 2025, $orgUnitId));
        });
    }

    public function test_pay_run_counts_attendance_and_leave_only_during_employment(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'historical-payroll@example.test']);
            $department = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'HIST-PAY', 'Historical payroll', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'HISTORICAL-EMP', $department->id, '2026-06-08', '2026-06-12');
            $period = PayrollPayPeriod::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'name' => 'June 2026',
                'cycle_type' => PayrollCycleType::Monthly, 'period_start' => '2026-06-01', 'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30', 'total_working_days' => 20,
            ]);
            $structure = PayrollSalaryStructure::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'HIST-STD',
                'name' => 'Historical pay', 'cycle_type' => PayrollCycleType::Monthly, 'is_active' => true,
            ]);
            PayrollEmployeeSalaryAssignment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id, 'base_salary' => '2000.00', 'hourly_rate' => '10.00',
                'payment_method' => PayrollPaymentMethod::BankTransfer, 'effective_from' => '2026-06-01', 'is_active' => true,
            ]);

            foreach ([
                ['2026-06-02', AttendanceStatus::Holiday, 0, 120],
                ['2026-06-08', AttendanceStatus::Present, 60, 0],
                ['2026-06-09', AttendanceStatus::Absent, 0, 0],
                ['2026-06-12', AttendanceStatus::Holiday, 0, 60],
                ['2026-06-16', AttendanceStatus::Absent, 0, 0],
                ['2026-06-17', AttendanceStatus::Present, 120, 0],
            ] as [$date, $status, $overtime, $premium]) {
                $employee->attendanceRecords()->create([
                    'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'attendance_date' => $date,
                    'status' => $status, 'overtime_minutes' => $overtime, 'double_time_minutes' => $premium,
                    'lock_status' => AttendanceLockStatus::Finalized,
                ]);
            }

            $leaveType = HrLeaveType::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'HIST-UNPAID',
                'name' => 'Unpaid leave', 'is_paid' => false, 'status' => 'active',
            ]);
            $leave = HrLeaveRequest::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id, 'start_date' => '2026-06-11', 'end_date' => '2026-06-15',
                'duration_type' => LeaveDurationType::FullDay, 'total_days' => '2.00', 'status' => LeaveRequestStatus::Approved,
                'reason' => 'Recorded before employment dates were corrected',
            ]);
            foreach (['2026-06-11', '2026-06-15'] as $date) {
                $leave->days()->create(['tenant_id' => $tenantId, 'leave_date' => $date, 'days' => '1.00', 'is_paid' => false]);
            }

            $service = app(PayRunExecutionService::class);
            $run = $service->createPayRun($tenantId, $period->id, $structure->id, 'standard', 'Historical salary', $userId);
            $slip = $service->calculatePayRun($run->id, $userId)->payslips()->sole();
            self::assertSame('1.00', $slip->worked_days);
            self::assertSame('1.00', $slip->absent_days);
            self::assertSame('1.00', $slip->unpaid_leave_days);
            self::assertSame('1.00', $slip->overtime_hours);
            self::assertSame('1.00', $slip->double_time_hours);
            self::assertSame('535.000000', $slip->gross_pay);
            self::assertSame('335.000000', $slip->net_pay);
            self::assertSame(6, $employee->attendanceRecords()->count());
            self::assertSame(2, $leave->days()->count());
        });
    }

    public function test_standard_payroll_requires_a_last_employment_day_and_rechecks_it_before_approval_and_payment(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'termination-payroll@example.test']);
            $department = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'FINAL-PAY', 'Final payroll', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'TERMINATION-PAY', $department->id, '2026-05-01', null);
            $period = PayrollPayPeriod::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'name' => 'June 2026',
                'cycle_type' => PayrollCycleType::Monthly, 'period_start' => '2026-06-01', 'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30', 'total_working_days' => 22,
            ]);
            $structure = PayrollSalaryStructure::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'EMP-END-STD',
                'name' => 'Final salary', 'cycle_type' => PayrollCycleType::Monthly, 'is_active' => true,
            ]);
            $allowance = PayrollSalaryComponent::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'FINAL-ALLOWANCE',
                'name' => 'Fixed allowance', 'type' => SalaryComponentType::Earning, 'calculation_type' => CalculationType::Fixed, 'is_active' => true,
            ]);
            $structure->items()->create([
                'tenant_id' => $tenantId, 'salary_component_id' => $allowance->id, 'calculation_type' => CalculationType::Fixed, 'amount_or_rate' => '220.00',
            ]);
            PayrollEmployeeSalaryAssignment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id, 'base_salary' => '2200.00',
                'payment_method' => PayrollPaymentMethod::BankTransfer, 'effective_from' => '2026-05-01', 'is_active' => true,
            ]);

            $service = app(PayRunExecutionService::class);
            $run = $service->createPayRun($tenantId, $period->id, $structure->id, 'standard', 'Final salary', $userId);
            $calculated = $service->calculatePayRun($run->id, $userId);
            $slip = $calculated->payslips()->sole();
            self::assertSame('22.00', $slip->eligible_days);

            $employee->update(['status' => EmployeeStatus::Terminated]);
            try {
                $service->calculatePayRun($run->id, $userId);
                self::fail('Expected payroll to require the missing last employment day.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('TERMINATION-PAY', $exception->errors()['employment_dates'][0]);
            }
            self::assertSame($slip->id, $run->payslips()->sole()->id);
            self::assertSame('2026-06-30', $slip->employmentSource()->sole()->effective_end->toDateString());

            $employee->update(['resigned_date' => '2026-06-14']);
            try {
                $service->approvePayRun($run->id, $userId);
                self::fail('Expected approval to require recalculating the stale payslip.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('recalculate', $exception->errors()['employment_dates'][0]);
            }
            self::assertSame(PayRunStatus::Calculated, $run->refresh()->status);

            $recalculated = $service->calculatePayRun($run->id, $userId);
            $finalSlip = $recalculated->payslips()->sole();
            self::assertSame('10.00', $finalSlip->eligible_days);
            self::assertSame('1000.000000', $finalSlip->prorated_basic_salary);
            self::assertSame('100.000000', $finalSlip->total_allowances);
            $source = $finalSlip->employmentSource()->sole();
            self::assertSame('2026-06-01', $source->effective_start->toDateString());
            self::assertSame('2026-06-14', $source->effective_end->toDateString());

            $finalSlip->update(['prorated_basic_salary' => '999.90']);
            try {
                $service->approvePayRun($run->id, $userId);
                self::fail('Approval accepted basic pay calculated with the earlier rounded ratio.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('recalculate', $exception->errors()['salary_assignments'][0]);
            }
            $recalculated = $service->calculatePayRun($run->id, $userId);
            $source = $recalculated->payslips()->sole()->employmentSource()->sole();
            self::assertSame(PayRunStatus::Approved, $service->approvePayRun($run->id, $userId)->status);

            $employee->update(['resigned_date' => '2026-06-13']);
            try {
                $service->payPayRun($run->id, $userId);
                self::fail('Expected posting to require reversing the stale approval.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('reverse', $exception->errors()['employment_dates'][0]);
            }
            self::assertSame(PayRunStatus::Approved, $run->refresh()->status);
            self::assertNull($run->finance_journal_id);

            $service->reversePayRun($run->id, $userId, 'Correct final employment date');
            self::assertSame('2026-06-14', $source->fresh()->effective_end->toDateString());
            $employee->update(['resigned_date' => '2026-05-29']);
            $replacement = $service->createReplacement($tenantId, $run->id, $userId, $run->fresh()->row_version, $orgUnitId);
            self::assertSame(0, $service->calculatePayRun($replacement->id, $userId)->payslips()->count());
        });
    }

    public function test_regular_payroll_requires_a_single_salary_assignment_covering_employment_in_the_period(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            [$userId, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $orgUnitId);
            $service = app(PayRunExecutionService::class);

            foreach ([
                ['effective_from' => '2026-06-16', 'effective_to' => null],
                ['effective_from' => '2026-06-01', 'effective_to' => '2026-06-15'],
            ] as $dates) {
                $assignment->update($dates);
                try {
                    $actual = $service->calculatePayRun($run->id, $userId)->payslips()->sole()->prorated_basic_salary;
                    self::fail("A partial assignment calculated {$actual} of basic pay.");
                } catch (ValidationException $exception) {
                    self::assertStringContainsString('EMP-DATED-SALARY', $exception->errors()['salary_assignments'][0]);
                    self::assertStringContainsString('2026-06-01 to 2026-06-30', $exception->errors()['salary_assignments'][0]);
                }
                self::assertSame(PayRunStatus::Draft, $run->refresh()->status);
                self::assertSame(0, $run->payslips()->count());
            }

            $otherStructure = PayrollSalaryStructure::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'SECOND-JUNE',
                'name' => 'Second June structure', 'cycle_type' => PayrollCycleType::Monthly, 'is_active' => true,
            ]);
            $otherAssignment = $assignment->replicate()->fill([
                'salary_structure_id' => $otherStructure->id, 'effective_from' => '2026-06-16', 'effective_to' => null,
            ]);
            $otherAssignment->save();
            try {
                $service->calculatePayRun($run->id, $userId);
                self::fail('Filtering on a structure must not hide another assignment during employment.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('more than one', $exception->errors()['salary_assignments'][0]);
            }

            $assignment->employee()->firstOrFail()->update(['resigned_date' => '2026-06-15']);
            $calculated = $service->calculatePayRun($run->id, $userId);
            self::assertSame('11.00', $calculated->payslips()->sole()->eligible_days);
            self::assertSame('1100.000000', $calculated->payslips()->sole()->prorated_basic_salary);
            self::assertSame(PayRunStatus::Approved, $service->approvePayRun($run->id, $userId)->status);
        });
    }

    public function test_regular_payroll_rechecks_salary_inputs_before_approval_and_payment(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            [$userId, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $orgUnitId);
            $service = app(PayRunExecutionService::class);
            $original = $service->calculatePayRun($run->id, $userId)->payslips()->sole();
            $assignment->update(['base_salary' => '2400.00']);
            try {
                $service->approvePayRun($run->id, $userId);
                self::fail('Approval accepted the previously calculated salary.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('recalculate', $exception->errors()['salary_assignments'][0]);
            }
            self::assertSame(PayRunStatus::Calculated, $run->refresh()->status);
            self::assertSame('2200.000000', $original->fresh()->base_salary);

            $recalculated = $service->calculatePayRun($run->id, $userId)->payslips()->sole();
            self::assertSame('2400.000000', $recalculated->base_salary);
            $source = $recalculated->salarySource()->sole();
            self::assertSame($assignment->id, $source->salary_assignment_id);
            self::assertSame('20.000000', $source->hourly_rate);
            $assignment->update(['effective_to' => '2026-06-30', 'bank_name' => 'Updated bank']);
            self::assertSame(PayRunStatus::Approved, $service->approvePayRun($run->id, $userId)->status);

            $assignment->update(['hourly_rate' => '30.00']);
            try {
                $service->payPayRun($run->id, $userId);
                self::fail('Payment accepted the previously calculated hourly input.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('reverse', $exception->errors()['salary_assignments'][0]);
            }
            self::assertSame(PayRunStatus::Approved, $run->refresh()->status);
            self::assertNull($run->finance_journal_id);
            $service->reversePayRun($run->id, $userId, 'Review changed salary inputs');
            self::assertSame('20.000000', $source->fresh()->hourly_rate);
        });
    }

    /** @return array{int, PayrollEmployeeSalaryAssignment, PayrollPayRun} */
    private function salaryAssignmentRun(int $tenantId, int $orgUnitId, bool $sharedPeriod = false): array
    {
        $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'dated-salary@example.test']);
        $department = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DATED-SALARY', 'Dated salary', $orgUnitId));
        $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-DATED-SALARY', $department->id, '2026-05-01', null);
        $period = PayrollPayPeriod::query()->create([
            'tenant_id' => $tenantId, 'organization_unit_id' => $sharedPeriod ? null : $orgUnitId, 'name' => 'June 2026',
            'cycle_type' => PayrollCycleType::Monthly, 'period_start' => '2026-06-01', 'period_end' => '2026-06-30',
            'payout_date' => '2026-06-30', 'total_working_days' => 22,
        ]);
        $structure = PayrollSalaryStructure::query()->create([
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'DATED-JUNE',
            'name' => 'June salary', 'cycle_type' => PayrollCycleType::Monthly, 'is_active' => true,
        ]);
        $assignment = PayrollEmployeeSalaryAssignment::query()->create([
            'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
            'salary_structure_id' => $structure->id, 'base_salary' => '2200.00', 'hourly_rate' => '20.00',
            'payment_method' => PayrollPaymentMethod::BankTransfer, 'effective_from' => '2026-06-01', 'is_active' => true,
        ]);
        $run = app(PayRunExecutionService::class)->createPayRun($tenantId, $period->id, $structure->id, userId: $userId);

        return [$userId, $assignment, $run];
    }

    public function test_an_employee_with_a_salary_assignment_is_not_removed_from_payroll_by_deleting_the_profile(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $employee = $assignment->employee()->sole();

            try {
                app(EmployeeQueryService::class)->delete($employee, $employee->row_version);
                self::fail('Expected payroll to protect the employee from deletion.');
            } catch (ConflictHttpException $exception) {
                self::assertStringContainsString('salary assignment', $exception->getMessage());
            }

            $calculated = app(PayRunExecutionService::class)->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame([$employee->id], $calculated->payslips->pluck('employee_id')->all());
        });
    }

    public function test_end_to_end_batch_pay_run_calculation_with_attendance_and_leaves(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'payroll-user-'.Str::lower(Str::random(8)).'@example.test',
            ]);

            // 1. Setup Period
            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026 Monthly',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 20,
            ]);

            // 2. Setup Statutory Rules (EPF: 8% employee, 12% employer)
            PayrollStatutoryRule::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'EPF',
                'name' => 'Employees Provident Fund',
                'employee_rate_percentage' => '8.00',
                'employer_rate_percentage' => '12.00',
                'is_active' => true,
            ]);

            // 3. Setup Salary Structure
            $basicComp = PayrollSalaryComponent::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'BASIC',
                'name' => 'Basic Salary',
                'type' => SalaryComponentType::Earning,
                'calculation_type' => CalculationType::Fixed,
                'is_taxable' => true,
                'is_statutory_base' => true,
                'is_active' => true,
            ]);

            $transportComp = PayrollSalaryComponent::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'TRANSPORT',
                'name' => 'Transport Allowance',
                'type' => SalaryComponentType::Earning,
                'calculation_type' => CalculationType::Fixed,
                'is_taxable' => true,
                'is_statutory_base' => false,
                'is_active' => true,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'code' => 'STD_STAFF',
                'name' => 'Standard Staff Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            PayrollSalaryStructureItem::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'salary_structure_id' => $structure->id,
                'salary_component_id' => $transportComp->id,
                'calculation_type' => CalculationType::Fixed,
                'amount_or_rate' => '10000.0000',
            ]);

            // 4. Create Employee & Assign Salary ($200,000 base, $1,250/hr)
            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Operations', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-PAY-1', $dept->id, '2025-01-01', null);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '200000.0000',
                'hourly_rate' => '1250.0000',
                'payment_method' => PayrollPaymentMethod::BankTransfer,
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $branchId = (int) OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Branch', 'code' => 'PAY-BRANCH']);
            $branchDept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'PAY-DEPT-BR', 'Branch operations', $branchId));
            foreach (['EMP-PAY-BRANCH' => $branchId, 'EMP-PAY-SHARED' => null] as $number => $assignmentWorkspace) {
                $branchEmployee = $this->createEmployee($tenantId, $branchId, $number, $branchDept->id, '2025-01-01', null);
                PayrollEmployeeSalaryAssignment::query()->create([
                    'tenant_id' => $tenantId,
                    'organization_unit_id' => $assignmentWorkspace,
                    'employee_id' => $branchEmployee->id,
                    'salary_structure_id' => $structure->id,
                    'base_salary' => '1000.00',
                    'effective_from' => '2026-01-01',
                    'is_active' => true,
                ]);
            }

            // 5. Add Attendance Overtime & Absence Records in June
            // 1 day absent (2026-06-05) -> Daily rate = 200,000 / 20 = 10,000 deduction
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-06-05',
                'status' => AttendanceStatus::Absent,
                'lock_status' => AttendanceLockStatus::Finalized,
            ]);

            // 241 normal overtime minutes at 1,875/hour earn 7,531.25.
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-06-08',
                'status' => AttendanceStatus::Present,
                'scheduled_minutes' => 480,
                'total_worked_minutes' => 721,
                'overtime_minutes' => 241,
                'double_time_minutes' => 0,
                'lock_status' => AttendanceLockStatus::Finalized,
            ]);

            // 6. Add 1 Unpaid Leave Day via HrLeaveRequest
            $unpaidLeaveType = HrLeaveType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'UNPAID',
                'name' => 'Leave Without Pay',
                'is_paid' => false,
            ]);

            HrLeaveRequest::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'leave_type_id' => $unpaidLeaveType->id,
                'start_date' => '2026-06-12',
                'end_date' => '2026-06-12',
                'duration_type' => LeaveDurationType::FullDay,
                'total_days' => '1.00',
                'reason' => 'Personal emergency',
                'status' => LeaveRequestStatus::Approved,
            ]);

            HrAttendanceRecord::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-06-01',
                'status' => AttendanceStatus::HalfDay,
                'total_worked_minutes' => 240,
                'lock_status' => AttendanceLockStatus::Finalized,
            ]);
            $firstDayLeave = HrLeaveRequest::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'leave_type_id' => $unpaidLeaveType->id,
                'start_date' => '2026-06-01',
                'end_date' => '2026-06-01',
                'duration_type' => LeaveDurationType::HalfDayAfternoon,
                'total_days' => '0.50',
                'reason' => 'Personal leave on the first day of the period',
                'status' => LeaveRequestStatus::Approved,
            ]);
            $firstDayLeave->days()->create([
                'tenant_id' => $tenantId,
                'leave_date' => '2026-06-01',
                'days' => '0.50',
                'is_paid' => false,
            ]);

            // 7. Add a Pending Bonus Adjustment of $5,000
            PayrollAdjustment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::Addition,
                'amount' => '5000.0000',
                'effective_pay_period_id' => $period->id,
                'status' => AdjustmentStatus::Pending,
                'reason' => 'Performance achievement award',
            ]);

            // 8. Execute Pay Run via PayRunExecutionService
            $executionService = app(PayRunExecutionService::class);
            $payRun = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'June run', $userId);
            $this->assertSame(PayRunStatus::Draft, $payRun->status);

            // 9. Batch Calculate
            $calculatedRun = $executionService->calculatePayRun((int) $payRun->id, $userId);
            $this->assertSame(PayRunStatus::Calculated, $calculatedRun->status);
            $this->assertSame(1, $calculatedRun->total_employees);

            $payslip = $calculatedRun->payslips->first();
            $this->assertNotNull($payslip);
            $this->assertSame($employee->id, $payslip->employee_id);
            $this->assertSame('1.50', (string) $payslip->worked_days);
            $this->assertSame('1.50', (string) $payslip->unpaid_leave_days);
            $this->assertSame('1.00', (string) $payslip->absent_days);
            $overtime = $payslip->items->firstWhere('item_code', 'OT_NORMAL');
            $this->assertSame('7531.250000', $overtime?->amount);

            // Calculations verification:
            // Prorated Basic = 200,000
            // Allowances = 10,000 (Transport)
            // Overtime = 7,531.25 (241 minutes at 1,875/hour)
            // Adjustment Bonus = 5,000
            $this->assertSame('222531.250000', (string) $payslip->gross_pay);

            // Deductions:
            // Unpaid leave (1.5 days at 10,000) = 15,000
            // Absent (1 day @ 10,000) = 10,000
            $this->assertSame('25000.000000', (string) $payslip->total_deductions);

            // Statutory: Basic = 200,000 -> 8% EPF Employee = 16,000.000000. Employer 12% = 24,000.000000
            $this->assertSame('16000.000000', (string) $payslip->employee_statutory_deductions);
            $this->assertSame('24000.000000', (string) $payslip->employer_statutory_contributions);

            $this->assertSame('181531.250000', (string) $payslip->net_pay);

            $duplicate = PayrollEmployeeSalaryAssignment::query()->where('employee_id', $employee->id)->sole()->replicate();
            $duplicate->effective_from = '2026-06-15';
            $duplicate->save();
            try {
                $executionService->calculatePayRun((int) $payRun->id, $userId);
                self::fail('An ambiguous salary assignment must stop recalculation.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('EMP-PAY-1', $exception->errors()['salary_assignments'][0]);
            }
            $this->assertSame($payslip->id, $payRun->payslips()->sole()->id);
            $duplicate->update(['is_active' => false]);

            $transportComp->update(['is_taxable' => false]);
            $taxTable = PayrollTaxTable::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'WORKSPACE_2026',
                'name' => 'Workspace withholding', 'effective_year' => 2026,
            ]);
            $taxTable->brackets()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'bracket_order' => 1,
                'threshold_from' => '0', 'rate_percentage' => '10',
            ]);
            PayrollStatutoryRule::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $branchId, 'code' => 'BRANCH_SOCIAL',
                'name' => 'Branch contribution', 'employee_rate_percentage' => '50', 'employer_rate_percentage' => '0',
            ]);
            $recalculated = $executionService->calculatePayRun($payRun->id, $userId);
            $payslip = $recalculated->payslips->sole();
            $this->assertSame('17153.125000', $payslip->tax_deduction);
            $this->assertSame('16000.000000', $payslip->employee_statutory_deductions);
            $this->assertSame('164378.125000', $payslip->net_pay);

            $transportComp->update(['is_statutory_base' => true]);
            $dependentComponent = PayrollSalaryComponent::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'TRANSPORT_SUPPLEMENT',
                'name' => 'Transport supplement', 'type' => SalaryComponentType::Earning, 'calculation_type' => CalculationType::Percentage,
                'is_taxable' => false, 'is_statutory_base' => false,
            ]);
            $structure->items()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'salary_component_id' => $dependentComponent->id,
                'calculation_type' => CalculationType::Percentage, 'amount_or_rate' => '12.50',
                'percentage_basis_component_id' => $transportComp->id, 'sort_order' => 2,
            ]);
            PayrollStatutoryRule::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'BASIC_ONLY', 'name' => 'Basic contribution',
                'employee_rate_percentage' => '1', 'employer_rate_percentage' => '0', 'applies_to_component_types' => 'base_salary',
            ]);
            $payslip = $executionService->calculatePayRun($payRun->id, $userId)->payslips->sole();
            $this->assertSame('1250.000000', $payslip->items->firstWhere('item_code', 'TRANSPORT_SUPPLEMENT')?->amount);
            $this->assertSame('2000.000000', $payslip->items->firstWhere('item_code', 'BASIC_ONLY_EE')?->amount);
            $this->assertSame('18800.000000', $payslip->employee_statutory_deductions);

            $excess = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::Deduction, 'amount' => '999999.00', 'reason' => 'Synthetic excessive deduction',
            ]);
            try {
                $executionService->calculatePayRun($payRun->id, $userId);
                $this->fail('A negative net payment must be rejected before approval.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('EMP-PAY-1', $exception->errors()['net_pay'][0]);
            }
            $this->assertSame($payslip->id, $payRun->payslips()->sole()->id);
            $excess->update(['status' => AdjustmentStatus::Cancelled]);

            // 10. Approve Pay Run
            $approvedRun = $executionService->approvePayRun((int) $payRun->id, $userId);
            $this->assertSame(PayRunStatus::Approved, $approvedRun->status);
            $this->assertSame(PayslipStatus::Approved, $payslip->refresh()->status);

            // 11. Test Axiom 6 Immutability Guardrails on Approved Record
            $this->expectException(LogicException::class);
            $payslip->update(['gross_pay' => '300000.0000']);
        });
    }

    public function test_pay_run_payment_gl_journal_posting_and_reversal(): void
    {
        $this->withoutMiddleware();
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'payroll-user-'.Str::lower(Str::random(8)).'@example.test',
            ]);

            $journal = FinanceJournalEntry::forceCreate([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'journal_number' => 'JRN-PAYROLL-555',
                'journal_type' => JournalType::General,
                'status' => JournalStatus::Posted,
                'journal_date' => now()->toDateString(),
                'source_module' => 'payroll',
                'source_type' => 'payroll_pay_run',
                'source_id' => 1,
                'source_key' => 'payroll_pay_run:1',
                'total_debit' => '150000.000000',
                'total_credit' => '150000.000000',
            ]);

            // Fake FinancePostingInterface to verify double-entry posting contract
            $fakeFinance = new class($journal->id) implements FinancePostingInterface, FinanceSourceReversalInterface
            {
                public ?PostingContext $lastContext = null;

                public bool $reversed = false;

                public function __construct(private readonly int $journalId) {}

                public function createDraftJournal(PostingContext $request): PostingResultData
                {
                    return new PostingResultData($this->journalId, 'JRN-DRAFT', 'draft', '0.000000', '0.000000');
                }

                public function validatePosting(PostingContext $request): void {}

                public function post(PostingContext $request, ?int $postedBy = null): PostingResultData
                {
                    $this->lastContext = $request;

                    return new PostingResultData($this->journalId, 'JRN-PAYROLL-555', 'posted', '150000.000000', '150000.000000');
                }

                public function postJournal(int $journalId, ?int $postedBy = null): PostingResultData
                {
                    return new PostingResultData($journalId, 'JRN-POSTED', 'posted', '150000.000000', '150000.000000');
                }

                public function reverseJournal(int $journalId, string $reversalDate, ?int $reversedBy = null, ?string $reason = null): PostingResultData
                {
                    $this->reversed = true;

                    return new PostingResultData($this->journalId, 'JRN-REV-556', 'reversed', '150000.000000', '150000.000000');
                }

                public function reverseSource(
                    int $tenantId,
                    ?int $organizationUnitId,
                    string $sourceModule,
                    string $sourceType,
                    int $sourceId,
                    string $reversalDate,
                    ?int $reversedBy = null,
                    ?string $reason = null,
                ): PostingResultData {
                    $this->reversed = true;

                    return new PostingResultData($this->journalId, 'JRN-REV-556', 'reversed', '150000.000000', '150000.000000');
                }
            };

            $this->app->instance(FinancePostingInterface::class, $fakeFinance);
            $this->app->instance(FinanceSourceReversalInterface::class, $fakeFinance);

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 20,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'TECH_1',
                'name' => 'Tech',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'R&D', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-GL-1', $dept->id, '2025-01-01', null);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '150000.0000',
                'hourly_rate' => '937.5000',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $adjustmentScope = [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'effective_pay_period_id' => $period->id,
                'adjustment_type' => AdjustmentType::Addition,
                'status' => AdjustmentStatus::Pending,
            ];
            $included = PayrollAdjustment::query()->create($adjustmentScope + ['amount' => '120.00', 'reason' => 'Original pay adjustment']);
            $executionService = app(PayRunExecutionService::class);
            $payRun = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'GL test', $userId);
            $firstDraft = $executionService->calculatePayRun((int) $payRun->id, $userId)->payslips->sole();
            $this->assertSame($included->id, $firstDraft->adjustmentSources()->sole()->adjustment_id);
            $recalculated = $executionService->calculatePayRun((int) $payRun->id, $userId)->payslips->sole();
            $this->assertNotSame($firstDraft->id, $recalculated->id);
            $this->assertFalse($firstDraft->adjustmentSources()->exists());
            $executionService->approvePayRun((int) $payRun->id, $userId);
            $late = PayrollAdjustment::query()->create($adjustmentScope + ['amount' => '50.00', 'reason' => 'Added after approval']);

            // Payout & GL Post
            $paidRun = $executionService->payPayRun((int) $payRun->id, $userId);
            $this->assertSame(PayRunStatus::Paid, $paidRun->status);
            $this->assertSame($journal->id, $paidRun->finance_journal_id);
            $this->assertSame(AdjustmentStatus::Applied, $included->refresh()->status);
            $this->assertSame(AdjustmentStatus::Pending, $late->refresh()->status);
            $this->assertNull($late->applied_payslip_id);

            // Verify Finance Posting Lines Balance & Semantic Profile Contract
            $this->assertNotNull($fakeFinance->lastContext);
            $this->assertSame('payroll_pay_run', $fakeFinance->lastContext->postingProfileCode);
            $this->assertNotNull($fakeFinance->lastContext->currencyId);
            $totalDebit = '0.000000';
            $totalCredit = '0.000000';
            foreach ($fakeFinance->lastContext->lines as $line) {
                $this->assertNotEmpty($line->profileKey);
                $totalDebit = bcadd($totalDebit, $line->debit, 6);
                $totalCredit = bcadd($totalCredit, $line->credit, 6);
            }
            $this->assertSame($totalDebit, $totalCredit, 'Debits and Credits must balance perfectly.');

            // Reversal
            $reversedRun = $executionService->reversePayRun((int) $payRun->id, $userId, 'Overpaid calculation correction');
            $this->assertSame(PayRunStatus::Reversed, $reversedRun->status);
            $this->assertTrue($fakeFinance->reversed);
            $this->assertSame(PayslipStatus::Reversed, $paidRun->payslips()->first()->status);
            $this->assertSame(AdjustmentStatus::Pending, $included->refresh()->status);
            $this->assertNull($included->applied_payslip_id);
            $this->assertSame(AdjustmentStatus::Pending, $late->refresh()->status);
            $this->assertSame($included->id, $recalculated->adjustmentSources()->sole()->adjustment_id);

            $this->actingAs(UserModel::query()->findOrFail($userId));
            $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->withAnyArgs()
                ->andReturnUsing(static fn (int $actorId, int $scopeTenant, string $permission): bool => $actorId === $userId
                    && $scopeTenant === $tenantId && $permission === PayrollAuthorizationService::VIEW_PAYROLL);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId];
            $replacement = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'Replacement run', $userId);
            $calculated = $executionService->calculatePayRun((int) $replacement->id, $userId);
            $calculated->payslips->sole()->adjustmentSources()->get()->each->delete();
            $this->postJson("/api/v1/payroll/pay-runs/{$replacement->id}/approve", $scope + ['expected_version' => $calculated->row_version])->assertConflict();
            $executionService->calculatePayRun((int) $replacement->id, $userId);
            $approvedReplacement = $executionService->approvePayRun((int) $replacement->id, $userId);

            $cancelUrl = "/api/v1/payroll/adjustments/{$late->id}/cancel";
            $this->patchJson($cancelUrl, $scope)->assertUnprocessable();
            $this->patchJson($cancelUrl, $scope + ['expected_version' => 99])->assertConflict();
            $this->patchJson($cancelUrl, $scope + ['expected_version' => $late->row_version])->assertOk()
                ->assertJsonPath('data.status', 'cancelled');
            $posting = $fakeFinance->lastContext;
            $this->postJson("/api/v1/payroll/pay-runs/{$replacement->id}/pay", $scope + ['expected_version' => $approvedReplacement->row_version])->assertConflict();
            $this->assertSame(PayRunStatus::Approved, $replacement->refresh()->status);
            $this->assertSame($posting, $fakeFinance->lastContext);
            $this->assertSame(AdjustmentStatus::Pending, $included->refresh()->status);
        });
    }

    public function test_lifecycle_guardrails_prevent_mutation_of_approved_payslip_items_and_applied_adjustments(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 20,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'TECH_G',
                'name' => 'Tech Guard',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'R&D', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-GUARD-1', $dept->id, '2025-01-01', null);

            $payRun = PayrollPayRun::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'pay_run_number' => 'PR-GUARD-1',
                'pay_period_id' => $period->id,
                'salary_structure_id' => $structure->id,
                'status' => PayRunStatus::Approved,
            ]);

            $payslip = PayrollPayslip::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'payslip_number' => 'PS-GUARD-1',
                'pay_run_id' => $payRun->id,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'status' => PayslipStatus::Approved,
            ]);

            $item = PayrollPayslipItem::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'payslip_id' => $payslip->id,
                'item_type' => PayslipItemType::Earning,
                'item_code' => 'BASIC',
                'item_name' => 'Basic Salary',
                'rate' => '1000.0000',
                'hours_or_quantity' => '20.00',
                'amount' => '20000.0000',
            ]);

            // Attempting to modify or delete line item on approved payslip throws LogicException
            try {
                $item->update(['amount' => '25000.0000']);
                $this->fail('Expected LogicException on modifying item of approved payslip.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Line items cannot be modified', $e->getMessage());
            }

            try {
                $item->delete();
                $this->fail('Expected LogicException on deleting item of approved payslip.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Line items cannot be deleted', $e->getMessage());
            }

            // Applied adjustment guardrail
            $adjustment = PayrollAdjustment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::Addition,
                'amount' => '2000.0000',
                'status' => AdjustmentStatus::Applied,
                'applied_payslip_id' => $payslip->id,
                'reason' => 'Bonus',
            ]);

            try {
                $adjustment->update(['amount' => '3000.0000']);
                $this->fail('Expected LogicException on modifying applied adjustment.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Applied adjustments cannot be modified directly', $e->getMessage());
            }

            try {
                $adjustment->update(['status' => AdjustmentStatus::Pending, 'amount' => '3000.0000']);
                $this->fail('Expected LogicException on piggybacking amount mutation onto status transition.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Applied adjustments cannot be modified directly', $e->getMessage());
            } finally {
                $adjustment->refresh();
            }

            try {
                $payslip->update(['status' => PayslipStatus::Paid, 'net_pay' => '999999.0000']);
                $this->fail('Expected LogicException on piggybacking net_pay mutation onto payslip status transition.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Approved or Paid payslips cannot be updated directly', $e->getMessage());
            } finally {
                $payslip->refresh();
            }

            try {
                $payRun->update(['status' => PayRunStatus::Paid, 'total_net_pay' => '999999.0000']);
                $this->fail('Expected LogicException on piggybacking total_net_pay mutation onto payRun status transition.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Approved or Paid pay runs cannot have their operational totals modified in place', $e->getMessage());
            } finally {
                $payRun->refresh();
            }

            try {
                $adjustment->delete();
                $this->fail('Expected LogicException on deleting applied adjustment.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Applied adjustments cannot be deleted', $e->getMessage());
            }
        });
    }

    public function test_employee_loan_and_salary_advance_deduction_and_lifecycle_guardrails(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => 'loan-tester-'.Str::lower(Str::random(8)).'@example.test',
        ]);

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId, $userId): void {
            $finance = $this->bindFakeFinance($tenantId, $orgUnitId);
            $loanService = app(PayrollLoanService::class);
            $executionService = app(PayRunExecutionService::class);

            // 1. Setup Employee & Salary
            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Engineering', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-LN-1', $dept->id, '2025-01-01', null);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'LOAN_STRUCT',
                'name' => 'Loan Test Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '100000.0000',
                'hourly_rate' => '625.0000',
                'payment_method' => PayrollPaymentMethod::BankTransfer,
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'July 2026',
                'period_start' => '2026-07-01',
                'period_end' => '2026-07-31',
                'payout_date' => '2026-07-31',
                'total_working_days' => 22,
                'cycle_type' => PayrollCycleType::Monthly,
                'is_closed' => false,
            ]);

            // 2. Apply for Loan: $60,000, 12 months, Installment $5,000
            $loan = $loanService->applyLoan([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'loan_type' => LoanType::Loan,
                'principal_amount' => '60000.0000',
                'annual_interest_rate' => '0.00',
                'term_months' => 12,
                'notes' => 'Home equipment loan',
            ]);

            $this->assertSame(LoanStatus::Draft, $loan->status);
            $this->assertEquals('5000.000000', $loan->monthly_installment);

            // Approve and Disburse Loan
            $loanService->approveLoan($loan, $userId);
            $loanService->disburseLoan($loan, '2026-07-01');
            $this->assertSame(LoanStatus::Active, $loan->status);

            // 3. Apply for Salary Advance: $15,000 (1-month immediate recovery)
            $advance = $loanService->applyLoan([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'loan_type' => LoanType::Advance,
                'principal_amount' => '15000.0000',
                'notes' => 'Medical advance',
            ]);

            $loanService->approveLoan($advance, $userId);
            $loanService->disburseLoan($advance, '2026-07-05');
            $this->assertSame(LoanStatus::Active, $advance->status);

            // 4. Calculate Pay Run
            $payRun = $executionService->createPayRun($tenantId, $period->id, $structure->id, 'standard', 'July run', $userId);
            $calculatedRun = $executionService->calculatePayRun($payRun->id, $userId);

            $this->assertSame(PayRunStatus::Calculated, $calculatedRun->status);
            $payslip = PayrollPayslip::query()->with('items')->where('pay_run_id', $payRun->id)->firstOrFail();

            // Total Deductions should include $5,000 loan installment + $15,000 advance = $20,000
            $this->assertEquals('20000.000000', $payslip->total_deductions);
            // Net Pay = $100,000 - $20,000 = $80,000
            $this->assertEquals('80000.000000', $payslip->net_pay);

            $loanItem = $payslip->items->firstWhere('item_code', 'LOAN_REPAYMENT');
            $advanceItem = $payslip->items->firstWhere('item_code', 'SALARY_ADVANCE_RECOVERY');
            $this->assertNotNull($loanItem);
            $this->assertNotNull($advanceItem);
            $this->assertEquals('5000.000000', $loanItem->amount);
            $this->assertEquals('15000.000000', $advanceItem->amount);
            $loanSource = $loanItem->loanSource()->firstOrFail();
            $this->assertSame($loan->id, $loanSource->loan_id);
            $this->assertSame($loan->row_version, $loanSource->loan_version);
            $loanSource->delete();
            try {
                $executionService->approvePayRun($payRun->id, $userId);
                $this->fail('An unlinked legacy deduction cannot be approved.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('without a matching source record', $exception->getMessage());
            }
            $executionService->calculatePayRun($payRun->id, $userId);

            // 5. Approve & Pay Run
            $overlapping = $executionService->createPayRun($tenantId, $period->id, $structure->id, 'standard', 'Overlapping run', $userId);
            $executionService->calculatePayRun($overlapping->id, $userId);
            $executionService->approvePayRun($overlapping->id, $userId);
            $executionService->approvePayRun($payRun->id, $userId);
            $paidRun = $executionService->payPayRun($payRun->id, $userId);
            $this->assertSame(PayRunStatus::Paid, $paidRun->status);

            // Loan should have remaining balance $55,000 and remain Active
            $loan->refresh();
            $this->assertSame(LoanStatus::Active, $loan->status);
            $this->assertEquals('55000.000000', $loan->balance_remaining);
            $this->assertEquals('5000.000000', $loan->total_paid);

            // Advance should have remaining balance $0.00 and transition to Completed
            $advance->refresh();
            $this->assertSame(LoanStatus::Completed, $advance->status);
            $this->assertEquals('0.000000', $advance->balance_remaining);
            $this->assertEquals('15000.000000', $advance->total_paid);

            $firstPayment = $finance->lastContext;
            try {
                $executionService->payPayRun($overlapping->id, $userId);
                $this->fail('An older approved calculation cannot deduct the same advance again.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('loan or salary advance', $exception->getMessage());
            }
            $this->assertSame($firstPayment, $finance->lastContext);
            $this->assertSame(PayRunStatus::Approved, $overlapping->refresh()->status);
            $this->assertSame('15000.000000', $advance->refresh()->total_paid);
            $this->assertSame(1, $advance->repayments()->count());
            $executionService->reversePayRun($overlapping->id, $userId, 'Replace outdated calculation');
            $replacement = $executionService->createPayRun($tenantId, $period->id, $structure->id, 'standard', 'Replacement run', $userId);
            $replacement = $executionService->calculatePayRun($replacement->id, $userId);
            $this->assertSame('0.000000', $replacement->total_deductions);
            $executionService->approvePayRun($replacement->id, $userId);
            try {
                $executionService->payPayRun($replacement->id, $userId);
                $this->fail('An overlapping run cannot pay the same employee a second basic salary for the period.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('basic salary has already been paid', $exception->getMessage());
            }
            $this->assertSame($firstPayment, $finance->lastContext);
            $executionService->reversePayRun($replacement->id, $userId, 'Replace duplicate salary calculation');

            $overlappingPeriod = PayrollPayPeriod::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'Overlapping payroll dates',
                'period_start' => '2026-07-25',
                'period_end' => '2026-08-10',
                'payout_date' => '2026-08-10',
                'total_working_days' => 12,
                'cycle_type' => PayrollCycleType::Monthly,
            ]);
            $alternateRun = $executionService->createPayRun($tenantId, $overlappingPeriod->id, $structure->id, userId: $userId);
            $executionService->calculatePayRun($alternateRun->id, $userId);
            $executionService->approvePayRun($alternateRun->id, $userId);
            try {
                $executionService->payPayRun($alternateRun->id, $userId);
                $this->fail('An overlapping pay period cannot pay the same employee a second basic salary.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('basic salary has already been paid', $exception->getMessage());
            }
            $this->assertSame($firstPayment, $finance->lastContext);

            // 6. Test Lifecycle Guardrails
            try {
                $loan->delete();
                $this->fail('Expected LogicException on deleting active loan.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Cannot delete loan in "active" status', $e->getMessage());
            }

            try {
                $advance->update(['principal_amount' => '20000.0000']);
                $this->fail('Expected LogicException on altering terms of completed loan.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Cannot alter financial terms of a completed loan', $e->getMessage());
            } finally {
                $advance->refresh();
            }

            try {
                $loan->update(['principal_amount' => '70000.0000']);
                $this->fail('Expected LogicException on altering terms of active loan.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Cannot alter financial terms of an active loan', $e->getMessage());
            } finally {
                $loan->refresh();
            }

            $deductedRepayment = $loan->repayments()->firstOrFail();
            try {
                $deductedRepayment->update(['principal_amount' => '9999.0000']);
                $this->fail('Expected LogicException on modifying deducted loan repayment.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Deducted loan repayment records are immutable audit records', $e->getMessage());
            } finally {
                $deductedRepayment->refresh();
            }

            // 7. Reverse Pay Run
            $reversedRun = $executionService->reversePayRun($payRun->id, $userId, 'Testing reversal');
            $this->assertSame(PayRunStatus::Reversed, $reversedRun->status);
            $loanService->reverseRepayment($deductedRepayment, 'Retried reversal');

            $loan->refresh();
            $this->assertEquals('60000.000000', $loan->balance_remaining);
            $this->assertEquals('0.000000', $loan->total_paid);

            $advance->refresh();
            $this->assertSame(LoanStatus::Active, $advance->status);
            $this->assertEquals('15000.000000', $advance->balance_remaining);
            $this->assertEquals('0.000000', $advance->total_paid);

            $roundedLoan = $loanService->applyLoan([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'loan_type' => LoanType::Loan,
                'principal_amount' => '100.00',
                'term_months' => 3,
            ]);
            $loanService->approveLoan($roundedLoan, $userId);
            $loanService->disburseLoan($roundedLoan, '2026-08-01');
            $historicalDraft = $executionService->createPayRun($tenantId, $period->id, $structure->id, userId: $userId);
            $historical = $executionService->calculatePayRun($historicalDraft->id, $userId);
            $historicalLoanReferences = $historical->payslips->flatMap->items->pluck('item_name')->implode(' ');
            $this->assertStringNotContainsString($roundedLoan->loan_reference, $historicalLoanReferences);
            foreach (['2026-08' => 31, '2026-09' => 30, '2026-10' => 31] as $month => $lastDay) {
                $nextPeriod = PayrollPayPeriod::query()->create([
                    'tenant_id' => $tenantId,
                    'organization_unit_id' => $orgUnitId,
                    'name' => $month,
                    'period_start' => $month.'-01',
                    'period_end' => $month.'-'.$lastDay,
                    'payout_date' => $month.'-'.$lastDay,
                    'total_working_days' => 22,
                    'cycle_type' => PayrollCycleType::Monthly,
                ]);
                $nextRun = $executionService->createPayRun($tenantId, $nextPeriod->id, $structure->id, userId: $userId);
                $executionService->calculatePayRun($nextRun->id, $userId);
                $executionService->approvePayRun($nextRun->id, $userId);
                $executionService->payPayRun($nextRun->id, $userId);
            }

            $roundedLoan->refresh();
            $this->assertSame(LoanStatus::Completed, $roundedLoan->status);
            $this->assertSame('100.000000', $roundedLoan->total_paid);
            $this->assertSame('0.000000', $roundedLoan->balance_remaining);
            $this->assertSame('33.333400', (string) $roundedLoan->repayments()->latest('id')->firstOrFail()->total_repaid);
        });
    }

    public function test_retroactive_pay_arrears_calculation_across_historical_periods(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => 'retro-tester-'.Str::lower(Str::random(8)).'@example.test',
        ]);

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId, $userId): void {
            $this->bindFakeFinance($tenantId, $orgUnitId);
            $executionService = app(PayRunExecutionService::class);
            $retroService = app(PayrollRetroactivePayService::class);

            // 1. Setup Employee & Structure ($100,000 base)
            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Product', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-RETRO-1', $dept->id, '2025-01-01', null);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'RETRO_STRUCT',
                'name' => 'Retro Test Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $assignment = PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '100000.0000',
                'hourly_rate' => '625.0000',
                'payment_method' => PayrollPaymentMethod::BankTransfer,
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            // Past Paid Period (May 2026)
            $mayPeriod = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'May 2026',
                'period_start' => '2026-05-01',
                'period_end' => '2026-05-31',
                'payout_date' => '2026-05-31',
                'total_working_days' => 21,
                'cycle_type' => PayrollCycleType::Monthly,
            ]);

            $mayRun = $executionService->createPayRun($tenantId, $mayPeriod->id, $structure->id, 'standard', 'May Run', $userId);
            $executionService->calculatePayRun($mayRun->id, $userId);
            $executionService->approvePayRun($mayRun->id, $userId);
            $executionService->payPayRun($mayRun->id, $userId);
            $periodLifecycle = app(PayrollPeriodLifecycleService::class);
            $mayPeriod = $periodLifecycle->transition($tenantId, $orgUnitId, $mayPeriod->id, $mayPeriod->refresh()->row_version, true, $userId, 'May payroll completed');

            $mayPayslip = PayrollPayslip::query()->where('pay_run_id', $mayRun->id)->firstOrFail();
            $this->assertEquals('100000.000000', $mayPayslip->gross_pay);

            // Target Upcoming Period (June 2026)
            $junePeriod = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026',
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 22,
                'cycle_type' => PayrollCycleType::Monthly,
                'is_closed' => false,
            ]);

            // 2. Employee gets retroactive salary increment to $130,000 effective from 2026-05-01
            $assignment->update([
                'base_salary' => '130000.0000',
                'effective_from' => '2026-05-01',
            ]);

            // 3. Compute Arrears
            $adjustment = $retroService->calculateSalaryArrears(
                tenantId: $tenantId,
                employeeId: $employee->id,
                effectiveFromDate: '2026-05-01',
                targetPayPeriodId: $junePeriod->id,
                userId: $userId,
            );

            $this->assertNotNull($adjustment);
            $this->assertSame(AdjustmentType::RetroPay, $adjustment->adjustment_type);
            // Difference is $130,000 - $100,000 = $30,000 for May
            $this->assertEquals('30000.000000', $adjustment->amount);
            $this->assertSame(AdjustmentStatus::Pending, $adjustment->status);
            $source = $adjustment->retroactivePaySources()->firstOrFail();
            $this->assertEquals($mayPayslip->id, $source->historical_payslip_id);
            $this->assertSame('30000.000000', $source->amount);
            $this->assertNull($retroService->calculateSalaryArrears($tenantId, $employee->id, '2026-05-01', $junePeriod->id, $userId));

            // Historical May payslip remains strictly immutable!
            $mayPayslip->refresh();
            $this->assertEquals('100000.000000', $mayPayslip->gross_pay);

            // 4. Calculate June Pay Run - should include $130,000 June basic + $30,000 retro adjustment = $160,000 Gross
            $juneRun = $executionService->createPayRun($tenantId, $junePeriod->id, $structure->id, 'standard', 'June Run', $userId);
            $calculatedJune = $executionService->calculatePayRun($juneRun->id, $userId);

            $this->assertEquals('160000.000000', $calculatedJune->total_gross_pay);
            $junePayslip = PayrollPayslip::query()->with('items')->where('pay_run_id', $juneRun->id)->firstOrFail();

            $retroItem = $junePayslip->items->firstWhere('item_code', 'ADJ_retro_pay');
            $this->assertNotNull($retroItem);
            $this->assertEquals('30000.000000', $retroItem->amount);

            $assignment->update(['base_salary' => '135000.0000']);
            $difference = $retroService->calculateSalaryArrears($tenantId, $employee->id, '2026-05-01', $junePeriod->id, $userId);
            $this->assertNotNull($difference);
            $this->assertSame('5000.000000', $difference->amount);
            $adjustment->update(['status' => AdjustmentStatus::Cancelled]);
            $released = $retroService->calculateSalaryArrears($tenantId, $employee->id, '2026-05-01', $junePeriod->id, $userId);
            $this->assertNotNull($released);
            $this->assertSame('30000.000000', $released->amount);

            $executionService->calculatePayRun($juneRun->id, $userId);
            $executionService->approvePayRun($juneRun->id, $userId);
            $executionService->payPayRun($juneRun->id, $userId);
            $periodLifecycle->transition($tenantId, $orgUnitId, $mayPeriod->id, $mayPeriod->row_version, false, $userId, 'Review historical payroll');
            try {
                $executionService->reversePayRun($mayRun->id, $userId, 'Reverse the historical pay run');
                $this->fail('The source run cannot be reversed while its retroactive payment is posted.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $executionService->reversePayRun($juneRun->id, $userId, 'Reverse the dependent retroactive payment');
            $executionService->reversePayRun($mayRun->id, $userId, 'Reverse the historical pay run');

            $juneReplacement = $executionService->createPayRun($tenantId, $junePeriod->id, $structure->id, userId: $userId);
            $executionService->calculatePayRun($juneReplacement->id, $userId);
            try {
                $executionService->approvePayRun($juneReplacement->id, $userId);
                $this->fail('A historical payslip must remain paid before a dependent adjustment can be approved.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('historical payslip included in retroactive pay', $exception->getMessage());
            }
        });
    }

    public function test_retroactive_arrears_follow_paid_employment_and_credit_only_the_same_dates(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $this->bindFakeFinance($tenantId, $orgUnitId);
            [$userId, $assignment, $historicalRun] = $this->salaryAssignmentRun($tenantId, $orgUnitId);
            $employee = $assignment->employee()->sole();
            $employee->update(['joined_date' => '2026-06-03', 'resigned_date' => '2026-06-16', 'status' => EmployeeStatus::Terminated]);

            $execution = app(PayRunExecutionService::class);
            $execution->calculatePayRun($historicalRun->id, $userId);
            $execution->approvePayRun($historicalRun->id, $userId);
            $execution->payPayRun($historicalRun->id, $userId);
            $payslip = $historicalRun->payslips()->sole();
            self::assertSame('10.00', $payslip->eligible_days);
            self::assertSame('1000.000000', $payslip->prorated_basic_salary);

            $target = PayrollPayPeriod::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'name' => 'July 2026 arrears',
                'cycle_type' => PayrollCycleType::Monthly, 'period_start' => '2026-07-01', 'period_end' => '2026-07-31',
                'payout_date' => '2026-07-31', 'total_working_days' => 23,
            ]);
            $arrears = app(PayrollRetroactivePayService::class);
            // Use the frozen employment dates even when HR later amends the employee master record.
            $employee->update(['resigned_date' => '2026-06-30']);
            $assignment->update(['base_salary' => '2508.00']);

            $legacy = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::RetroPay, 'amount' => '215.6000', 'effective_pay_period_id' => $target->id,
                'status' => AdjustmentStatus::Pending, 'reason' => 'Historical arrears with aggregate evidence',
            ]);
            $legacy->retroactivePaySources()->create([
                'tenant_id' => $tenantId, 'historical_payslip_id' => $payslip->id, 'covered_from' => '2026-06-10', 'amount' => '215.6000',
            ]);
            try {
                $arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-10', $target->id, $userId, $orgUnitId);
                self::fail('Legacy arrears for a partial period need review before issuing another adjustment.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($payslip->payslip_number, $exception->errors()['historical_payslips'][0]);
            }
            $legacy->update(['status' => AdjustmentStatus::Cancelled]);

            $later = $arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-10', $target->id, $userId, $orgUnitId);
            self::assertSame('70.000000', $later?->amount);
            $laterSource = $later->retroactivePaySources()->sole();
            self::assertSame($payslip->id, $laterSource->historical_payslip_id);
            self::assertSame('2026-06-10', $laterSource->covered_from->toDateString());
            $dayAllocation = $laterSource->dayAllocation()->sole();
            self::assertCount(7, $dayAllocation->amounts_by_date);
            self::assertSame('10.0000', $dayAllocation->amounts_by_date['2026-06-16']);
            self::assertNull($arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-10', $target->id, $userId, $orgUnitId));
            self::assertNull($arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-17', $target->id, $userId, $orgUnitId));

            $assignment->update(['base_salary' => '2354.00']);
            $earlier = $arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-01', $target->id, $userId, $orgUnitId);
            self::assertSame('35.000000', $earlier?->amount);
            self::assertSame('2026-06-03', $earlier->retroactivePaySources()->sole()->covered_from->toDateString());
            $assignment->update(['base_salary' => '2508.00']);
            $difference = $arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-01', $target->id, $userId, $orgUnitId);
            self::assertSame('35.000000', $difference?->amount);
            self::assertNull($arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-01', $target->id, $userId, $orgUnitId));
            $earlier->update(['status' => AdjustmentStatus::Cancelled]);
            $restored = $arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-01', $target->id, $userId, $orgUnitId);
            self::assertSame('35.000000', $restored?->amount);

            $payment = $execution->createOffCycleRun($tenantId, $orgUnitId, $userId, new CreateOffCyclePayRunData(
                payPeriodId: $target->id, type: PayRunType::Supplementary,
                adjustmentVersions: [$later->id => $later->row_version, $difference->id => $difference->row_version, $restored->id => $restored->row_version],
                employeeContribution: '0.00', employerContribution: '0.00', withholdingTax: '0.00', assessmentReference: 'Reviewed arrears assessment',
            ));
            self::assertSame('140.000000', $payment->total_gross_pay);
            $execution->approvePayRun($payment->id, $userId);
            $execution->payPayRun($payment->id, $userId);
            self::assertSame(AdjustmentStatus::Applied, $later->refresh()->status);
            try {
                $execution->reversePayRun($historicalRun->id, $userId, 'Review source pay');
                self::fail('The historical payslip still supports paid arrears.');
            } catch (HttpException $exception) {
                self::assertSame(409, $exception->getStatusCode());
            }
            $execution->reversePayRun($payment->id, $userId, 'Reverse the supplementary payment');
            self::assertSame(AdjustmentStatus::Pending, $later->refresh()->status);
            $execution->reversePayRun($historicalRun->id, $userId, 'Reverse the historical payment');
            self::assertSame('1000.000000', $payslip->refresh()->prorated_basic_salary);
            self::assertSame('70.000000', $laterSource->refresh()->amount);
            self::assertCount(7, $dayAllocation->refresh()->amounts_by_date);
        });
    }

    public function test_legacy_partial_arrears_require_the_original_employment_dates(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $this->bindFakeFinance($tenantId, $orgUnitId);
            [$userId, $assignment, $historicalRun] = $this->salaryAssignmentRun($tenantId, $orgUnitId);
            $employee = $assignment->employee()->sole();
            $employee->update(['joined_date' => '2026-06-03']);
            $execution = app(PayRunExecutionService::class);
            $execution->calculatePayRun($historicalRun->id, $userId);
            $payslip = $historicalRun->payslips()->sole();
            $payslip->employmentSource()->sole()->delete(); // Simulate a payslip calculated before employment evidence was stored.
            $execution->approvePayRun($historicalRun->id, $userId);
            $execution->payPayRun($historicalRun->id, $userId);

            $target = PayrollPayPeriod::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'name' => 'July 2026',
                'cycle_type' => PayrollCycleType::Monthly, 'period_start' => '2026-07-01', 'period_end' => '2026-07-31',
                'payout_date' => '2026-07-31', 'total_working_days' => 23,
            ]);
            $assignment->update(['base_salary' => '2508.00']);

            $otherWorkspace = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId, 'name' => 'Transferred employee workspace', 'code' => 'TRANSFERRED',
            ]);
            $otherTarget = $target->replicate()->fill([
                'organization_unit_id' => $otherWorkspace, 'name' => 'New workspace August',
                'period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'payout_date' => '2026-08-31',
            ]);
            $otherTarget->save();
            $employee->update(['organization_unit_id' => $otherWorkspace]);
            $assignment->update(['organization_unit_id' => $otherWorkspace]);
            $arrears = app(PayrollRetroactivePayService::class);
            self::assertSame(0, $arrears->lookupEmployees($tenantId, $otherWorkspace, $employee->employee_number, 10)->total());
            self::assertNull($arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-03', $otherTarget->id, $userId, $otherWorkspace));
            $employee->update(['organization_unit_id' => $orgUnitId]);
            $assignment->update(['organization_unit_id' => $orgUnitId]);

            try {
                $arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-03', $target->id, $userId, $orgUnitId);
                self::fail('Automatic arrears must not reconstruct missing historical employment evidence from today’s HR profile.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($payslip->payslip_number, $exception->errors()['historical_payslips'][0]);
            }
            self::assertSame(0, PayrollAdjustment::query()->whereBelongsTo($employee, 'employee')->count());
        });
    }

    public function test_a_shared_pay_period_preserves_workspace_scope_during_calculation_and_replacement(): void
    {
        [$tenantId, $workspaceId] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspaceId): void {
            [$userId, $assignment, $fixture] = $this->salaryAssignmentRun($tenantId, $workspaceId);
            $period = $fixture->period()->sole();
            $period->update(['organization_unit_id' => null]);
            $structure = $assignment->structure()->sole();
            $structure->update(['organization_unit_id' => null]);
            $otherWorkspace = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Other payroll office', 'code' => 'PAY-OTHER']);
            $department = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'PAY-OTHER', 'Other payroll department', $otherWorkspace));
            $otherEmployee = $this->createEmployee($tenantId, $otherWorkspace, 'OTHER-PAYROLL', $department->id, '2026-06-01', null);
            $assignment->replicate()->fill(['organization_unit_id' => $otherWorkspace, 'employee_id' => $otherEmployee->id])->save();
            $otherAdjustment = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $otherWorkspace, 'employee_id' => $assignment->employee_id,
                'adjustment_type' => AdjustmentType::Addition, 'amount' => '26.00', 'status' => AdjustmentStatus::Pending, 'reason' => 'Prior workspace adjustment',
            ]);

            $execution = app(PayRunExecutionService::class);
            $run = $execution->createPayRun($tenantId, $period->id, $structure->id, userId: $userId, workspaceId: $workspaceId);
            $calculated = $execution->calculatePayRun($run->id, $userId);
            self::assertSame($workspaceId, $calculated->organization_unit_id);
            self::assertSame(1, $calculated->total_employees);
            $slip = $calculated->payslips()->sole();
            self::assertSame($workspaceId, $slip->organization_unit_id);
            self::assertSame($assignment->employee_id, $slip->employee_id);
            self::assertFalse($slip->adjustmentSources()->where('adjustment_id', $otherAdjustment->id)->exists());

            $execution->approvePayRun($run->id, $userId);
            $employee = $assignment->employee()->sole();
            $employee->update(['organization_unit_id' => $otherWorkspace]);
            foreach ([[$workspaceId, '2026-06-02', 60], [$otherWorkspace, '2026-06-03', 240]] as [$recordWorkspace, $day, $minutes]) {
                $employee->attendanceRecords()->create([
                    'tenant_id' => $tenantId, 'organization_unit_id' => $recordWorkspace, 'attendance_date' => $day,
                    'status' => AttendanceStatus::Present, 'overtime_minutes' => $minutes, 'lock_status' => AttendanceLockStatus::Finalized,
                ]);
            }
            $reversed = $execution->reversePayRun($run->id, $userId, 'Correct the local payroll');
            $replacement = $execution->createReplacement($tenantId, $run->id, $userId, $reversed->row_version, $workspaceId);
            self::assertSame($workspaceId, $replacement->organization_unit_id);
            $corrected = $execution->calculatePayRun($replacement->id, $userId)->payslips()->sole();
            self::assertSame($assignment->employee_id, $corrected->employee_id);
            self::assertSame('1.00', $corrected->overtime_hours);
            self::assertSame('2230.000000', $corrected->gross_pay);
            $execution->approvePayRun($replacement->id, $userId);
            self::assertFalse(PayrollPayRun::query()->forTenant($tenantId, $otherWorkspace)->whereKey($replacement->id)->exists());

            $reversedCorrection = $execution->reversePayRun($replacement->id, $userId, 'Recheck original assignment');
            $newAttempt = $execution->createReplacement($tenantId, $replacement->id, $userId, $reversedCorrection->row_version, $workspaceId);
            $assignment->update(['is_active' => false]);
            try {
                $execution->calculatePayRun($newAttempt->id, $userId);
                self::fail('A replacement must account for eligible employees from the original run.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('original paying workspace', $exception->errors()['salary_assignments'][0]);
            }
            self::assertSame(PayRunStatus::Draft, $newAttempt->refresh()->status);
        });
    }

    public function test_transferred_employees_can_receive_arrears_from_their_original_paying_workspace(): void
    {
        [$tenantId, $workspaceId] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspaceId): void {
            $this->bindFakeFinance($tenantId, $workspaceId);
            [$userId, $assignment, $historical] = $this->salaryAssignmentRun($tenantId, $workspaceId);
            $execution = app(PayRunExecutionService::class);
            $execution->calculatePayRun($historical->id, $userId);
            $execution->approvePayRun($historical->id, $userId);
            $execution->payPayRun($historical->id, $userId);
            $slip = $historical->payslips()->sole();

            $employee = $assignment->employee()->sole();
            $destination = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'New payroll office', 'code' => 'PAY-DEST']);
            $employee->update(['organization_unit_id' => $destination]);
            $assignment->update(['base_salary' => '2400.00']);
            $target = PayrollPayPeriod::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspaceId, 'name' => 'Original office July',
                'cycle_type' => PayrollCycleType::Monthly, 'period_start' => '2026-07-01', 'period_end' => '2026-07-31',
                'payout_date' => '2026-07-31', 'total_working_days' => 23,
            ]);
            $arrears = app(PayrollRetroactivePayService::class);
            self::assertSame(1, $arrears->lookupEmployees($tenantId, $workspaceId, $employee->employee_number, 20)->total());
            self::assertSame(0, $arrears->lookupEmployees($tenantId, $destination, $employee->employee_number, 20)->total());

            $sharedEmployee = $employee->replicate()->fill(['employee_number' => 'EMP-SHARED-HISTORY', 'display_name' => 'Shared payroll history']);
            $sharedEmployee->save();
            $sharedHistory = $historical->fresh()->replicate()->fill([
                'organization_unit_id' => null, 'pay_run_number' => 'PR-SHARED-HISTORY', 'finance_journal_id' => null,
            ]);
            $sharedHistory->save();
            $slip->replicate()->fill([
                'pay_run_id' => $sharedHistory->id, 'organization_unit_id' => null, 'employee_id' => $sharedEmployee->id,
                'payslip_number' => 'PS-SHARED-HISTORY',
            ])->save();
            self::assertSame(0, $arrears->lookupEmployees($tenantId, $workspaceId, $sharedEmployee->employee_number, 20)->total());
            self::assertSame(1, $arrears->lookupEmployees($tenantId, $destination, $sharedEmployee->employee_number, 20)->total());

            $adjustment = $arrears->calculateSalaryArrears($tenantId, $employee->id, '2026-06-01', $target->id, $userId, $workspaceId);
            self::assertSame('200.000000', $adjustment?->amount);
            self::assertSame($workspaceId, $adjustment->organization_unit_id);
            self::assertSame($slip->id, $adjustment->retroactivePaySources()->sole()->historical_payslip_id);

            $unattributed = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspaceId, 'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::RetroPay, 'amount' => '30.00', 'status' => AdjustmentStatus::Pending,
                'reason' => 'Unlinked older adjustment',
            ]);
            try {
                $execution->createOffCycleRun($tenantId, $workspaceId, $userId, new CreateOffCyclePayRunData(
                    payPeriodId: $target->id, type: PayRunType::Supplementary, adjustmentVersions: [$unattributed->id => $unattributed->row_version],
                    employeeContribution: '0.00', employerContribution: '0.00', withholdingTax: '0.00', assessmentReference: 'Unlinked transfer adjustment',
                ));
                self::fail('Historical payroll at a former workspace requires a paid source.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('linked to paid payslips', $exception->errors()['adjustments'][0]);
            }

            $offCycle = $execution->createOffCycleRun($tenantId, $workspaceId, $userId, new CreateOffCyclePayRunData(
                payPeriodId: $target->id, type: PayRunType::Supplementary,
                adjustmentVersions: [$adjustment->id => $adjustment->row_version],
                employeeContribution: '0.00', employerContribution: '0.00', withholdingTax: '0.00', assessmentReference: 'Reviewed transfer arrears',
            ));
            self::assertSame($workspaceId, $offCycle->organization_unit_id);
            $execution->approvePayRun($offCycle->id, $userId);
            self::assertSame(PayRunStatus::Paid, $execution->payPayRun($offCycle->id, $userId)->status);
            self::assertSame(AdjustmentStatus::Applied, $adjustment->refresh()->status);
            self::assertSame($workspaceId, $slip->refresh()->organization_unit_id);
        });
    }

    public function test_period_closure_waits_for_payroll_work_and_requires_an_audited_reopening_for_corrections(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            $this->bindFakeFinance($tenantId, $workspace);
            [$userId, $assignment, $draft] = $this->salaryAssignmentRun($tenantId, $workspace);
            $period = $draft->period()->sole();
            $lifecycle = app(PayrollPeriodLifecycleService::class);
            $execution = app(PayRunExecutionService::class);
            try {
                $lifecycle->transition($tenantId, $workspace, $period->id, $period->row_version, true, $userId, 'Finish payroll');
                self::fail('A period with an open draft cannot close.');
            } catch (ValidationException $error) {
                self::assertStringContainsString('unfinished', $error->errors()['pay_period_id'][0]);
            }

            $execution->calculatePayRun($draft->id, $userId);
            $cancelled = $execution->cancelPayRun($tenantId, $draft->id, $userId, $draft->fresh()->row_version, 'Duplicate draft', $workspace);
            self::assertSame(PayRunStatus::Cancelled, $cancelled->status);
            self::assertSame('Duplicate draft', $cancelled->cancellation->reason);
            self::assertFalse($cancelled->payslips()->exists());
            $pending = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'employee_id' => $assignment->employee_id,
                'adjustment_type' => AdjustmentType::Addition, 'amount' => '30.00', 'status' => AdjustmentStatus::Pending,
                'effective_pay_period_id' => $period->id, 'reason' => 'Pending correction',
            ]);
            try {
                $lifecycle->transition($tenantId, $workspace, $period->id, $period->row_version, true, $userId, 'Finish payroll');
                self::fail('A period with targeted pending adjustments cannot close.');
            } catch (ValidationException $error) {
                self::assertStringContainsString('pending adjustments', $error->errors()['pay_period_id'][0]);
            }

            $run = $execution->createPayRun($tenantId, $period->id, $assignment->salary_structure_id, userId: $userId, workspaceId: $workspace);
            $execution->calculatePayRun($run->id, $userId);
            $execution->approvePayRun($run->id, $userId);
            $execution->payPayRun($run->id, $userId);
            self::assertSame(AdjustmentStatus::Applied, $pending->refresh()->status);
            $closed = $lifecycle->transition($tenantId, $workspace, $period->id, $period->row_version, true, $userId, 'Payroll posted and reviewed');
            self::assertTrue($closed->is_closed);

            try {
                $execution->reversePayRun($run->id, $userId, 'Check a posted result');
                self::fail('A closed period must reopen before reversing paid payroll.');
            } catch (ValidationException $error) {
                self::assertStringContainsString('closed', $error->errors()['pay_period_id'][0]);
            }
            self::assertSame(PayRunStatus::Paid, $run->refresh()->status);
            self::assertSame(AdjustmentStatus::Applied, $pending->refresh()->status);

            $reopened = $lifecycle->transition($tenantId, $workspace, $period->id, $closed->row_version, false, $userId, 'Review a posted correction');
            $reversed = $execution->reversePayRun($run->id, $userId, 'Review a posted correction');
            $replacement = $execution->createReplacement($tenantId, $run->id, $userId, $reversed->row_version, $workspace);
            $abandoned = $execution->cancelPayRun($tenantId, $replacement->id, $userId, $replacement->fresh()->row_version, 'Reassess correction inputs', $workspace);
            $another = $execution->createReplacement($tenantId, $run->id, $userId, $reversed->row_version, $workspace);
            self::assertNotSame($another->id, $abandoned->id);
            self::assertSame($run->id, $abandoned->replacementSource()->sole()->original_pay_run_id);
            self::assertSame([true, false], $reopened->events()->orderBy('id')->get()->pluck('is_closed')->all());
            self::assertSame($userId, $reopened->events()->latest('id')->value('actor_id'));
        });
    }

    public function test_a_workspace_can_close_its_shared_pay_period_without_closing_other_workspaces(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$userId, $assignment, $fixture] = $this->salaryAssignmentRun($tenantId, $workspace);
            $period = $fixture->period()->sole();
            $period->update(['organization_unit_id' => null]);
            $otherWorkspace = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Second payroll workspace', 'code' => 'PAY-CLOSE-2']);
            $execution = app(PayRunExecutionService::class);
            $execution->cancelPayRun($tenantId, $fixture->id, $userId, $fixture->fresh()->row_version, 'Remove the early draft', $workspace);
            $otherRun = $execution->createPayRun($tenantId, $period->id, userId: $userId, workspaceId: $otherWorkspace);

            $lifecycle = app(PayrollPeriodLifecycleService::class);
            $closed = $lifecycle->transition($tenantId, $workspace, $period->id, $period->row_version, true, $userId, 'Our payroll is complete');
            self::assertFalse($closed->is_closed);
            self::assertTrue($closed->workspace_is_closed);
            self::assertFalse(PayrollPayPeriod::query()->openForWorkspace($workspace)->whereKey($period->id)->exists());
            self::assertTrue(PayrollPayPeriod::query()->openForWorkspace($otherWorkspace)->whereKey($period->id)->exists());
            self::assertSame(PayRunStatus::Calculated, $execution->calculatePayRun($otherRun->id, $userId)->status);

            foreach ([$workspace, null] as $scope) {
                try {
                    $execution->createPayRun($tenantId, $period->id, userId: $userId, workspaceId: $scope);
                    self::fail('Neither the closed workspace nor a tenant-wide run may bypass workspace closure.');
                } catch (ValidationException $error) {
                    self::assertStringContainsString('closed', $error->errors()['pay_period_id'][0]);
                }
            }
            $reopened = $lifecycle->transition($tenantId, $workspace, $period->id, $closed->row_version, false, $userId, 'Review a local correction');
            self::assertFalse($reopened->workspace_is_closed);
            self::assertSame([$workspace, $workspace], $reopened->events()->orderBy('id')->pluck('organization_unit_id')->all());
        });
    }

    public function test_pay_run_posts_to_real_finance_posting_profile_and_reverses(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'payroll-real-gl-'.Str::lower(Str::random(8)).'@example.test',
            ]);
            TenantModel::query()->whereKey($tenantId)->update(['code' => 'AUTOERP']);
            $this->seed(FinanceSeeder::class);

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'July 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-07-01',
                'period_end' => '2026-07-31',
                'payout_date' => '2026-07-31',
                'total_working_days' => 22,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'FIN_REAL_1',
                'name' => 'Finance Real Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Operations', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-REAL-GL-1', $dept->id, '2025-01-01', null);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '120000.000000',
                'hourly_rate' => '681.818182',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $executionService = app(PayRunExecutionService::class);
            $payRun = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'Real Finance GL', $userId);
            $executionService->calculatePayRun((int) $payRun->id, $userId);
            $executionService->approvePayRun((int) $payRun->id, $userId);

            $paidRun = $executionService->payPayRun((int) $payRun->id, $userId);
            $this->assertSame(PayRunStatus::Paid, $paidRun->status);
            $this->assertNotNull($paidRun->finance_journal_id);

            $journal = FinanceJournalEntry::query()->with('lines')->findOrFail($paidRun->finance_journal_id);
            $this->assertSame(JournalStatus::Posted, $journal->status);
            $this->assertSame($journal->total_debit, $journal->total_credit);
            $this->assertSame('120000.000000', (string) $journal->total_debit);
            $this->assertGreaterThanOrEqual(2, $journal->lines->count());

            $reversedRun = $executionService->reversePayRun((int) $payRun->id, $userId, 'Real finance reversal check');
            $this->assertSame(PayRunStatus::Reversed, $reversedRun->status);
            $journal->refresh();
            $this->assertSame(JournalStatus::Reversed, $journal->status);

            $additionalEmployee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-REAL-GL-2', $dept->id, '2025-01-01', null);
            PayrollEmployeeSalaryAssignment::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $additionalEmployee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '95000.000000',
                'hourly_rate' => '500.000000',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);
            $replacement = $executionService->createReplacement($tenantId, $reversedRun->id, $userId, $reversedRun->row_version);
            $this->assertSame($reversedRun->id, $replacement->replacementSource()->firstOrFail()->original_pay_run_id);
            $calculated = $executionService->calculatePayRun($replacement->id, $userId);
            $this->assertSame([$employee->id], $calculated->payslips->pluck('employee_id')->all());
            $executionService->approvePayRun($replacement->id, $userId);
            $repaid = $executionService->payPayRun($replacement->id, $userId);
            $this->assertSame(PayRunStatus::Paid, $repaid->status);
            $this->assertNotSame($paidRun->finance_journal_id, $repaid->finance_journal_id);
            $this->assertSame('120000.000000', (string) $repaid->total_net_pay);

            $additionalPay = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::Addition, 'amount' => '6000.00', 'effective_pay_period_id' => $period->id,
                'reason' => 'Approved additional payment',
            ]);
            $supplementary = $executionService->createOffCycleRun($tenantId, $orgUnitId, $userId, new CreateOffCyclePayRunData(
                payPeriodId: (int) $period->id, type: PayRunType::Supplementary,
                adjustmentVersions: [$additionalPay->id => $additionalPay->row_version], employeeContribution: '25.00',
                employerContribution: '50.00', withholdingTax: '100.00', assessmentReference: 'Reviewed payment assessment',
            ));
            $this->assertSame('6000.000000', $supplementary->total_gross_pay);
            $this->assertSame('5875.000000', $supplementary->total_net_pay);
            $regularDraft = $executionService->createPayRun($tenantId, $period->id, $structure->id, userId: $userId);
            $regularDraft = $executionService->calculatePayRun($regularDraft->id, $userId);
            $this->assertFalse($regularDraft->payslips->firstWhere('employee_id', $employee->id)->items->contains('item_code', 'ADJ_addition'));
            $executionService->approvePayRun($supplementary->id, $userId);
            $supplementary = $executionService->payPayRun($supplementary->id, $userId);
            $supplementaryJournal = FinanceJournalEntry::query()->findOrFail($supplementary->finance_journal_id);
            $this->assertSame('6050.000000', $supplementaryJournal->total_debit);
            $this->assertSame($supplementaryJournal->total_debit, $supplementaryJournal->total_credit);
            $this->assertSame(AdjustmentStatus::Applied, $additionalPay->refresh()->status);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Reversed pay runs cannot be changed.');
            $reversedRun->update(['total_net_pay' => '1.000000']);
        });
    }

    public function test_standard_payroll_uses_the_assignment_cycle_and_rechecks_it_before_posting(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $monthlyAssignment, $seedRun] = $this->salaryAssignmentRun($tenantId, $workspace);
            $employee = $monthlyAssignment->employee()->sole();
            $weeklyEmployee = $this->createEmployee($tenantId, $workspace, 'EMP-WEEKLY', $employee->department_id, '2026-06-01', null);
            $weeklyStructure = $monthlyAssignment->structure()->sole()->replicate()->fill([
                'code' => 'WEEKLY', 'name' => 'Weekly wages', 'cycle_type' => PayrollCycleType::Weekly,
            ]);
            $weeklyStructure->save();
            $monthlyAssignment->replicate()->fill([
                'employee_id' => $weeklyEmployee->id, 'salary_structure_id' => $weeklyStructure->id, 'base_salary' => '500.00',
            ])->save();
            $weeklyPeriod = $seedRun->period()->sole()->replicate()->fill([
                'name' => 'First week of June', 'cycle_type' => PayrollCycleType::Weekly,
                'period_end' => '2026-06-07', 'payout_date' => '2026-06-07', 'total_working_days' => 5,
            ]);
            $weeklyPeriod->save();

            $execution = app(PayRunExecutionService::class);
            $monthly = $execution->createPayRun($tenantId, $seedRun->pay_period_id, userId: $actor, workspaceId: $workspace);
            $monthly = $execution->calculatePayRun($monthly->id, $actor, $monthly->row_version);
            self::assertSame([$employee->id], $monthly->payslips->pluck('employee_id')->all());
            $monthly = $execution->approvePayRun($monthly->id, $actor, $monthly->row_version);

            $weekly = $execution->createPayRun($tenantId, $weeklyPeriod->id, userId: $actor, workspaceId: $workspace);
            $weekly = $execution->calculatePayRun($weekly->id, $actor, $weekly->row_version);
            self::assertSame([$weeklyEmployee->id], $weekly->payslips->pluck('employee_id')->all());
            self::assertSame('500.000000', $weekly->total_gross_pay);
            $weekly = $execution->approvePayRun($weekly->id, $actor, $weekly->row_version);

            try {
                $execution->createPayRun($tenantId, $seedRun->pay_period_id, $weeklyStructure->id, userId: $actor, workspaceId: $workspace);
                self::fail('A monthly run accepted an explicitly selected weekly structure.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('pay cycle', $exception->errors()['salary_structure_id'][0]);
            }

            $monthlyAssignment->update(['salary_structure_id' => $weeklyStructure->id]);
            try {
                $execution->payPayRun($monthly->id, $actor, $monthly->row_version);
                self::fail('Posting accepted an employee reassigned to a different pay cycle.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($employee->employee_number, $exception->errors()['payroll_coverage'][0]);
            }
            self::assertSame(PayRunStatus::Approved, $monthly->refresh()->status);
            self::assertNull($monthly->finance_journal_id);

            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $weekly = $execution->reversePayRun($weekly->id, $actor, 'Recalculate weekly roster', $weekly->row_version);
            $replacement = $execution->createReplacement($tenantId, $weekly->id, $actor, $weekly->row_version, $workspace);
            $replacement = $execution->calculatePayRun($replacement->id, $actor, $replacement->row_version);
            self::assertSame([$weeklyEmployee->id], $replacement->payslips->pluck('employee_id')->all());
            $execution->approvePayRun($replacement->id, $actor, $replacement->row_version);

            $monthly = $execution->reversePayRun($monthly->id, $actor, 'Review pay-cycle correction', $monthly->row_version);
            $replacement = $execution->createReplacement($tenantId, $monthly->id, $actor, $monthly->row_version, $workspace);
            try {
                $execution->calculatePayRun($replacement->id, $actor, $replacement->row_version);
                self::fail('A historical replacement used a weekly salary in a monthly period.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($employee->employee_number, $exception->errors()['salary_assignments'][0]);
                self::assertStringContainsString('pay cycle', $exception->errors()['salary_assignments'][0]);
            }
            self::assertSame(PayRunStatus::Draft, $replacement->refresh()->status);
        });
    }

    public function test_retroactive_arrears_reject_different_salary_and_paid_period_cycles(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $historical] = $this->salaryAssignmentRun($tenantId, $workspace);
            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $historical = $execution->calculatePayRun($historical->id, $actor, $historical->row_version);
            $historical = $execution->approvePayRun($historical->id, $actor, $historical->row_version);
            $historical = $execution->payPayRun($historical->id, $actor, $historical->row_version);
            $paid = $historical->payslips()->sole();
            $target = $historical->period()->sole()->replicate()->fill([
                'name' => 'First week of July', 'cycle_type' => PayrollCycleType::Weekly, 'period_start' => '2026-07-01',
                'period_end' => '2026-07-07', 'payout_date' => '2026-07-07', 'total_working_days' => 5,
            ]);
            $target->save();

            $arrears = app(PayrollRetroactivePayService::class);
            try {
                $arrears->calculateSalaryArrears($tenantId, $assignment->employee_id, '2026-06-01', $target->id, $actor, $workspace);
                self::fail('Arrears accepted an assignment with a different pay cycle from the target period.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('pay cycle', $exception->errors()['employee_id'][0]);
            }

            $weekly = $assignment->structure()->sole()->replicate()->fill([
                'code' => 'WEEKLY-ARREARS', 'name' => 'Weekly salary for July', 'cycle_type' => PayrollCycleType::Weekly,
            ]);
            $weekly->save();
            $assignment->update(['effective_to' => '2026-06-30']);
            $assignment->replicate()->fill([
                'salary_structure_id' => $weekly->id, 'base_salary' => '3000.00', 'effective_from' => '2026-07-01', 'effective_to' => null,
            ])->save();
            try {
                $arrears->calculateSalaryArrears($tenantId, $assignment->employee_id, '2026-06-01', $target->id, $actor, $workspace);
                self::fail('Arrears compared a weekly salary with a paid monthly amount.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($paid->payslip_number, $exception->errors()['target_pay_period_id'][0]);
            }
            self::assertFalse(PayrollAdjustment::query()->where('employee_id', $assignment->employee_id)->exists());
            self::assertSame('2200.000000', $paid->refresh()->base_salary);
        });
    }

    public function test_currency_mismatch_blocks_calculation_approval_and_finance_posting(): void
    {
        [$tenantId, $workspace, $baseCurrency] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace, $baseCurrency): void {
            [$actor, $assignment, $selected] = $this->salaryAssignmentRun($tenantId, $workspace);
            $foreign = CurrencyFixture::create();
            $structure = $assignment->structure()->sole();
            $execution = app(PayRunExecutionService::class);
            $structure->update(['currency_id' => $foreign]);

            try {
                $execution->createPayRun($tenantId, $selected->pay_period_id, $structure->id, userId: $actor, workspaceId: $workspace);
                self::fail('An incompatible structure was accepted for a new run.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('base currency', $exception->errors()['payroll_currency'][0]);
            }

            $run = $execution->createPayRun($tenantId, $selected->pay_period_id, userId: $actor, workspaceId: $workspace);
            try {
                $execution->calculatePayRun($run->id, $actor, $run->row_version);
                self::fail('An unfiltered run calculated a salary denominated in another currency.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('EMP-DATED-SALARY', $exception->errors()['payroll_currency'][0]);
            }
            self::assertSame(PayRunStatus::Draft, $run->refresh()->status);
            self::assertFalse($run->payslips()->exists());

            $structure->update(['currency_id' => $baseCurrency]);
            $run = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            $structure->update(['currency_id' => $foreign]);
            try {
                $execution->approvePayRun($run->id, $actor, $run->row_version);
                self::fail('Approval ignored a foreign-currency structure on the calculation.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('recalculate', $exception->errors()['payroll_currency'][0]);
            }

            $structure->update(['currency_id' => $baseCurrency]);
            $approved = $execution->approvePayRun($run->id, $actor, $run->row_version);
            $structure->update(['currency_id' => $foreign]);
            $finance = $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            try {
                $execution->payPayRun($approved->id, $actor, $approved->row_version);
                self::fail('The posting workflow accepted a foreign-currency salary.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('reverse', $exception->errors()['payroll_currency'][0]);
            }
            self::assertSame(PayRunStatus::Approved, $approved->refresh()->status);
            self::assertNull($finance->lastContext);
            self::assertNull($approved->finance_journal_id);

            $replacementStructure = $structure->replicate()->fill(['code' => 'DATED-BASE', 'name' => 'June base currency', 'currency_id' => null]);
            $replacementStructure->save();
            $assignment->update(['salary_structure_id' => $replacementStructure->id, 'base_salary' => '2300']);
            $reversed = $execution->reversePayRun($approved->id, $actor, 'Review salary denomination', $approved->row_version);
            $corrected = $execution->createReplacement($tenantId, $reversed->id, $actor, $reversed->row_version, $workspace);
            $corrected = $execution->calculatePayRun($corrected->id, $actor, $corrected->row_version);
            $corrected = $execution->approvePayRun($corrected->id, $actor, $corrected->row_version);
            $paid = $execution->payPayRun($corrected->id, $actor, $corrected->row_version);
            self::assertSame('2300.000000', $paid->total_gross_pay);
            self::assertSame($baseCurrency, $finance->lastContext->currencyId);
            self::assertSame('2200.000000', $reversed->payslips()->sole()->base_salary);
            self::assertSame($foreign, $structure->refresh()->currency_id);
        });
    }

    public function test_automatic_arrears_reject_legacy_currency_amounts_even_if_already_queued(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $historical] = $this->salaryAssignmentRun($tenantId, $workspace);
            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $historical = $execution->calculatePayRun($historical->id, $actor, $historical->row_version);
            $historical = $execution->approvePayRun($historical->id, $actor, $historical->row_version);
            $historical = $execution->payPayRun($historical->id, $actor, $historical->row_version);
            $paid = $historical->payslips()->sole();
            $target = $historical->period()->sole()->replicate()->fill([
                'name' => 'July salary arrears', 'period_start' => '2026-07-01', 'period_end' => '2026-07-31', 'payout_date' => '2026-07-31',
            ]);
            $target->save();

            $structure = $assignment->structure()->sole();
            $structure->update(['currency_id' => CurrencyFixture::create()]);
            $arrears = app(PayrollRetroactivePayService::class);
            try {
                $arrears->calculateSalaryArrears($tenantId, $assignment->employee_id, '2026-06-01', $target->id, $actor, $workspace);
                self::fail('Arrears accepted a current salary in a different currency.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('base currency', $exception->errors()['employee_id'][0]);
            }

            $baseStructure = $structure->replicate()->fill(['code' => 'ARREARS-BASE', 'name' => 'Base currency salary', 'currency_id' => null]);
            $baseStructure->save();
            $assignment->update(['effective_to' => '2026-06-30']);
            $assignment->replicate()->fill([
                'salary_structure_id' => $baseStructure->id, 'base_salary' => '2400.00', 'effective_from' => '2026-07-01', 'effective_to' => null,
            ])->save();
            try {
                $arrears->calculateSalaryArrears($tenantId, $assignment->employee_id, '2026-06-01', $target->id, $actor, $workspace);
                self::fail('Arrears compared historical salary in another currency with the current base currency.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($paid->payslip_number, $exception->errors()['target_pay_period_id'][0]);
            }
            self::assertFalse(PayrollAdjustment::query()->where('employee_id', $assignment->employee_id)->exists());

            $legacy = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'employee_id' => $assignment->employee_id,
                'adjustment_type' => AdjustmentType::RetroPay, 'amount' => '200.00',
                'effective_pay_period_id' => $target->id, 'status' => AdjustmentStatus::Pending, 'reason' => 'Legacy salary arrears',
            ]);
            $legacy->retroactivePaySources()->create([
                'tenant_id' => $tenantId, 'historical_payslip_id' => $paid->id, 'covered_from' => '2026-06-01', 'amount' => '200.00',
            ]);
            $run = $execution->createPayRun($tenantId, $target->id, userId: $actor, workspaceId: $workspace);
            $legacyCurrency = $structure->currency_id;
            try {
                $execution->calculatePayRun($run->id, $actor, $run->row_version);
                self::fail('Calculation included already queued arrears supported by a salary in another currency.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($paid->payslip_number, $exception->errors()['payroll_currency'][0]);
            }
            self::assertSame(PayRunStatus::Draft, $run->refresh()->status);
            self::assertFalse($run->payslips()->exists());

            $structure->update(['currency_id' => null]);
            $run = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            $structure->update(['currency_id' => $legacyCurrency]);
            try {
                $execution->approvePayRun($run->id, $actor, $run->row_version);
                self::fail('Approval accepted an already queued arrears adjustment with incompatible salary evidence.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($paid->payslip_number, $exception->errors()['payroll_currency'][0]);
            }
            self::assertSame(AdjustmentStatus::Pending, $legacy->refresh()->status);
            self::assertNull($legacy->applied_payslip_id);
            self::assertSame(PayRunStatus::Calculated, $run->refresh()->status);
        });
    }

    public function test_employer_paid_apit_posts_monthly_and_lump_sum_liabilities_without_reducing_cash_pay(): void
    {
        [$tenantId, $workspace] = $this->scope(seedTenantFinance: true);
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $salary, $april] = $this->salaryAssignmentRun($tenantId, $workspace);
            $salary->update(['base_salary' => '300000', 'effective_from' => '2025-04-01']);
            $salary->employee()->sole()->update(['joined_date' => '2025-04-01']);
            $period = $april->period()->sole();
            $period->update(['period_start' => '2025-04-01', 'period_end' => '2025-04-30', 'payout_date' => '2025-04-30']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $schedule = function (PayrollWithholdingBasis $basis, array $ranges) use ($scope, $tenantId): PayrollTaxTable {
                $table = PayrollTaxTable::query()->create($scope + [
                    'code' => strtoupper($basis->value), 'name' => 'Employer APIT', 'effective_year' => 2025,
                    'is_active' => true, 'standard_personal_relief' => '0',
                ]);
                $table->employeeOnly()->create(['tenant_id' => $tenantId]);
                $table->effectiveDate()->create(['tenant_id' => $tenantId, 'effective_from' => '2025-04-01']);
                $table->calculationPolicy()->create(['tenant_id' => $tenantId, 'withholding_basis' => $basis, 'taxable_pay_basis' => 'before_employee_contributions']);
                foreach ($ranges as $index => [$from, $to, $rate, $offset]) {
                    $bracket = $table->brackets()->create(['tenant_id' => $tenantId, 'bracket_order' => $index + 1, 'threshold_from' => $from, 'threshold_to' => $to, 'rate_percentage' => $rate]);
                    $bracket->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => $offset]);
                }

                return $table;
            };
            $monthly = $schedule(PayrollWithholdingBasis::EmployerCalendarMonth, [
                ['0', '150000', '0', '0'], ['150000', '228333', '6.38', '9570'], ['228333', '262500', '21.95', '45119'],
                ['262500', '294167', '31.58', '70398'], ['294167', '323333', '42.86', '103580'], ['323333', null, '56.25', '146875'],
            ]);
            $annual = $schedule(PayrollWithholdingBasis::EmployerLumpSum, [
                ['0', '1800000', '0', '0'], ['1800000', '2740000', '6.38', '114840'], ['2740000', '3150000', '21.95', '541430'],
                ['3150000', '3530000', '31.58', '844770'], ['3530000', '3880000', '42.86', '1247958'], ['3880000', null, '56.25', '1762500'],
            ]);
            PayrollEmployeeWithholdingAssignment::query()->create($scope + [
                'employee_id' => $salary->employee_id, 'tax_table_id' => $monthly->id,
                'effective_from' => '2025-04-01', 'assessment_reference' => 'Employer undertaking',
            ]);

            $execution = app(PayRunExecutionService::class);
            $post = function (PayrollPayRun $run, string $cash, string $tax, string $ledger) use ($execution, $actor): PayrollPayRun {
                $execution->approvePayRun($run->id, $actor);
                $paid = $execution->payPayRun($run->id, $actor);
                self::assertSame($cash, $paid->total_net_pay);
                self::assertSame('0.000000', $paid->total_tax);
                $slip = $paid->payslips()->sole();
                self::assertSame($tax, $slip->employerPaidApit()->sole()->amount);
                $journal = $paid->financeJournal()->sole();
                self::assertSame($ledger, $journal->total_debit);
                self::assertSame($ledger, $journal->total_credit);
                self::assertTrue($journal->ledgerEntries()->where('credit', $tax)->exists());

                return $paid;
            };
            $april = $post($execution->calculatePayRun($april->id, $actor), '300000.000000', '25000.000000', '325000.000000');
            $journal = $april->financeJournal()->sole();
            $execution->reversePayRun($april->id, $actor, 'Restore the published bonus scenario');
            self::assertSame('325000.000000', $journal->reversals()->sole()->total_debit);
            self::assertSame('25000.000000', $april->payslips()->sole()->employerPaidApit()->sole()->amount);

            $salary->update(['base_salary' => '180000']);
            $replacement = $execution->createReplacement($tenantId, $april->id, $actor, $april->fresh()->row_version, $workspace);
            $post($execution->calculatePayRun($replacement->id, $actor), '180000.000000', '1914.000000', '181914.000000');
            $adjustment = PayrollAdjustment::query()->create($scope + [
                'employee_id' => $salary->employee_id, 'adjustment_type' => AdjustmentType::Bonus,
                'effective_pay_period_id' => $period->id, 'amount' => '600000', 'reason' => 'Employer-paid bonus assessment',
            ]);
            $bonus = $execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                $period->id, PayRunType::Bonus, [$adjustment->id => $adjustment->row_version], '0', '0', null, 'Employer-paid bonus assessment',
                new PayrollLumpSumProjection($annual->id, '1980000', '21054', '0'),
            ));
            $bonus = $post($bonus, '600000.000000', '41422.000000', '641422.000000');
            self::assertSame('1914.000000', $bonus->payslips()->sole()->lumpSumWithholding()->sole()->paid_regular_tax);
        });
    }

    public function test_non_cash_benefits_affect_tax_without_creating_cash_payable(): void
    {
        [$tenantId, $workspace] = $this->scope(currencyCode: 'LKR');
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            $finance = $this->bindFakeFinance($tenantId, $workspace);
            [$actor, $salary, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $salary->update(['base_salary' => '250000']);
            $structure = $salary->structure()->sole();
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $monthly = PayrollTaxTable::query()->create($scope + [
                'name' => 'Monthly APIT', 'code' => 'BENEFIT-APIT', 'effective_year' => 2026, 'standard_personal_relief' => '0', 'is_active' => true,
            ]);
            $monthly->calculationPolicy()->create(['tenant_id' => $tenantId, 'withholding_basis' => 'calendar_month', 'taxable_pay_basis' => 'before_employee_contributions']);
            foreach ([['0', '150000', '0', '0'], ['150000', '233333', '6', '9000'], ['233333', '275000', '18', '37000']] as $index => [$from, $to, $rate, $offset]) {
                $bracket = $monthly->brackets()->create(['tenant_id' => $tenantId, 'bracket_order' => $index + 1, 'threshold_from' => $from, 'threshold_to' => $to, 'rate_percentage' => $rate]);
                $bracket->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => $offset]);
            }
            $execution = app(PayRunExecutionService::class);
            $original = $execution->calculatePayRun($run->id, $actor);
            self::assertSame('250000.000000', $original->total_gross_pay);
            self::assertSame('8000.000000', $original->total_tax);

            foreach ([['VEHICLE', 'Vehicle benefit', true, '10000'], ['EXEMPT-BENEFIT', 'Reviewed exempt benefit', false, '3000']] as $index => [$code, $name, $taxable, $amount]) {
                $component = PayrollSalaryComponent::query()->create($scope + [
                    'code' => $code, 'name' => $name, 'type' => SalaryComponentType::NonCashBenefit, 'calculation_type' => CalculationType::Fixed,
                    'is_taxable' => $taxable, 'is_statutory_base' => false, 'is_active' => true,
                ]);
                $structure->items()->create($scope + [
                    'salary_component_id' => $component->id, 'calculation_type' => CalculationType::Fixed,
                    'amount_or_rate' => $amount, 'sort_order' => $index + 1,
                ]);
            }
            $calculated = $execution->calculatePayRun($run->id, $actor);
            $payslip = $calculated->payslips()->sole();
            self::assertSame('250000.000000', $calculated->total_gross_pay);
            self::assertSame('9800.000000', $calculated->total_tax);
            self::assertSame('240200.000000', $calculated->total_net_pay);
            self::assertSame('260000.000000', $payslip->withholdingSource()->sole()->taxable_pay);
            $benefits = $calculated->nonCashBenefitItems()->get()->keyBy('item_code');
            self::assertCount(2, $benefits);
            self::assertSame('10000.000000', $benefits['VEHICLE']->amount);
            self::assertFalse($benefits['EXEMPT-BENEFIT']->is_taxable);
            self::assertSame('0.000000', $payslip->total_allowances);

            $execution->approvePayRun($calculated->id, $actor);
            $exempt = $structure->items()->where('sort_order', 2)->sole();
            $exempt->update(['amount_or_rate' => '3100']);
            try {
                $execution->payPayRun($calculated->id, $actor);
                self::fail('Payroll posted an approved benefit after its valuation changed.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('payroll_setup', $exception->errors());
            }
            self::assertNull($finance->lastContext);
            $exempt->update(['amount_or_rate' => '3000']);
            $paid = $execution->payPayRun($calculated->id, $actor);
            $lines = collect($finance->lastContext->lines)->keyBy('profileKey');
            self::assertSame('250000.000000', $lines['salaries_expense']->debit);
            self::assertSame('240200.000000', $lines['salaries_payable']->credit);
            self::assertSame('9800.000000', $lines['withholding_payable']->credit);
            $payslip = $paid->payslips()->with(['items', 'payRun'])->sole();
            $payslip->setRelation('withholdingSource', null);
            $year = app(PayrollAssessmentYearWithholdingService::class);
            self::assertSame('260000.000000', $year->historicalTaxablePay($payslip, $salary->employee()->sole()));
        });
    }

    public function test_reviewed_reimbursements_remain_payable_without_increasing_apit_or_future_taxable_pay(): void
    {
        [$tenantId, $workspace] = $this->scope(seedTenantFinance: true, currencyCode: 'LKR');
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $salary, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $rates = [];
            foreach ([PayrollWithholdingBasis::CalendarMonth, PayrollWithholdingBasis::AssessmentYear] as $basis) {
                $table = PayrollTaxTable::query()->create($scope + [
                    'name' => 'Test APIT', 'code' => $basis->value, 'effective_year' => 2026, 'standard_personal_relief' => '0', 'is_active' => true,
                ]);
                if ($basis === PayrollWithholdingBasis::AssessmentYear) {
                    $table->employeeOnly()->create(['tenant_id' => $tenantId]);
                    $table->effectiveDate()->create(['tenant_id' => $tenantId, 'effective_from' => '2026-04-01']);
                }
                $table->calculationPolicy()->create([
                    'tenant_id' => $tenantId, 'withholding_basis' => $basis, 'taxable_pay_basis' => 'before_employee_contributions',
                ]);
                $table->brackets()->create(['tenant_id' => $tenantId, 'bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '10'])
                    ->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => '0']);
                $rates[$basis->value] = $table->id;
            }
            $makeAdjustment = fn (PayrollPayPeriod $period, AdjustmentType $type, string $amount) => PayrollAdjustment::query()->create($scope + [
                'employee_id' => $salary->employee_id, 'adjustment_type' => $type, 'amount' => $amount,
                'effective_pay_period_id' => $period->id, 'reason' => 'Reviewed claim '.$period->name,
            ]);
            $makePeriod = fn (string $month, string $end) => PayrollPayPeriod::query()->create($scope + [
                'name' => $month, 'cycle_type' => PayrollCycleType::Monthly, 'period_start' => $month.'-01',
                'period_end' => $month.'-'.$end, 'payout_date' => $month.'-'.$end, 'total_working_days' => 22,
            ]);
            $execution = app(PayRunExecutionService::class);
            $post = function (PayrollPayRun $run) use ($execution, $actor): PayrollPayRun {
                $execution->approvePayRun($run->id, $actor);

                return $execution->payPayRun($run->id, $actor);
            };
            $june = $run->period()->sole();
            $business = $makeAdjustment($june, AdjustmentType::EmployerExpenseReimbursement, '500');
            $medical = $makeAdjustment($june, AdjustmentType::EligibleMedicalReimbursement, '250');
            $regular = $post($execution->calculatePayRun($run->id, $actor));
            self::assertSame('2950.000000', $regular->total_gross_pay);
            self::assertSame('220.000000', $regular->total_tax);
            self::assertSame('2730.000000', $regular->total_net_pay);
            self::assertSame('2200.000000', $regular->payslips()->sole()->withholdingSource()->sole()->taxable_pay);
            self::assertSame(AdjustmentStatus::Applied, $business->refresh()->status);
            self::assertSame(AdjustmentStatus::Applied, $medical->refresh()->status);
            $journal = $regular->financeJournal()->sole();
            self::assertSame('500.000000', $journal->lines()->where('source_line_type', 'employer_expense_reimbursement')->sole()->debit);
            self::assertSame('2450.000000', $journal->lines()->where('description', 'Payroll Gross Pay for Run '.$regular->pay_run_number)->sole()->debit);
            self::assertSame($journal->total_credit, $journal->total_debit);
            self::assertSame(2, $regular->excludedReimbursementItems()->where('is_taxable', false)->where('is_statutory', false)->count());

            $july = $makePeriod('2026-07', '31');
            $onlyExcluded = $makeAdjustment($july, AdjustmentType::EmployerExpenseReimbursement, '200');
            try {
                $execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                    $july->id, PayRunType::Supplementary, [$onlyExcluded->id => $onlyExcluded->row_version], '0', '0', '1', 'Invalid excluded withholding',
                ));
                self::fail('An excluded-only reimbursement cannot carry employee APIT.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('withholding_tax', $exception->errors());
            }
            $standalone = $post($execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                $july->id, PayRunType::Supplementary, [$onlyExcluded->id => $onlyExcluded->row_version], '0', '0', '0', 'Employer expense only',
            )));
            self::assertSame('200.000000', $standalone->total_net_pay);
            self::assertSame('0.000000', $standalone->total_tax);
            $standaloneJournal = $standalone->financeJournal()->sole();
            self::assertSame('200.000000', $standaloneJournal->total_debit);
            self::assertSame('200.000000', $standaloneJournal->total_credit);

            $annual = new PayrollLumpSumProjection($rates[PayrollWithholdingBasis::AssessmentYear->value], '0', '0', '0');
            $august = $makePeriod('2026-08', '31');
            $reimbursed = $makeAdjustment($august, AdjustmentType::EmployerExpenseReimbursement, '500');
            $taxable = $makeAdjustment($august, AdjustmentType::Reimbursement, '1000');
            $mixed = $post($execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                $august->id, PayRunType::Supplementary, [$reimbursed->id => $reimbursed->row_version, $taxable->id => $taxable->row_version],
                '0', '0', null, 'Mixed reimbursement review', $annual,
            )));
            self::assertSame('1500.000000', $mixed->total_gross_pay);
            self::assertSame('100.000000', $mixed->total_tax);
            self::assertSame('1400.000000', $mixed->total_net_pay);
            $mixedSlip = $mixed->payslips()->with(['items', 'payRun', 'withholdingSource'])->sole();
            $year = app(PayrollAssessmentYearWithholdingService::class);
            self::assertSame('1000.000000', $year->historicalTaxablePay($mixedSlip, $salary->employee()->sole()));
            $review = $mixedSlip->lumpSumWithholding()->sole();
            self::assertSame('3200.000000', $review->estimated_annual_pay);
            self::assertSame('2200.000000', $review->paid_regular_pay);
            self::assertSame('0.000000', $review->paid_lump_sum_pay);

            $september = $makePeriod('2026-09', '30');
            $bonus = $makeAdjustment($september, AdjustmentType::Bonus, '600');
            $later = $execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                $september->id, PayRunType::Bonus, [$bonus->id => $bonus->row_version], '0', '0', null, 'Confirm past taxable pay', $annual,
            ));
            self::assertSame('60.000000', $later->total_tax);
            self::assertSame('1000.000000', $later->lumpSumWithholding()->sole()->paid_lump_sum_pay);
        });
    }

    public function test_salary_arrears_credit_reduces_withholding_and_remains_available_to_later_calculations(): void
    {
        [$tenantId, $workspace] = $this->scope(currencyCode: 'LKR');
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            $this->bindFakeFinance($tenantId, $workspace);
            [$actor, $salary, $fixture] = $this->salaryAssignmentRun($tenantId, $workspace);
            $employee = $salary->employee()->sole();
            $period = $fixture->period()->sole();
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $annual = PayrollTaxTable::query()->create($scope + [
                'name' => 'Annual APIT', 'code' => 'ARREARS-YEAR', 'effective_year' => 2026, 'standard_personal_relief' => '0', 'is_active' => true,
            ]);
            $annual->employeeOnly()->create(['tenant_id' => $tenantId]);
            $annual->effectiveDate()->create(['tenant_id' => $tenantId, 'effective_from' => '2026-04-01']);
            $annual->calculationPolicy()->create(['tenant_id' => $tenantId, 'withholding_basis' => 'assessment_year', 'taxable_pay_basis' => 'before_employee_contributions']);
            foreach ([['0', '1800000', '0', '0'], ['1800000', '2800000', '6', '108000'], ['2800000', '3300000', '18', '444000'], ['3300000', '3800000', '24', '642000'], ['3800000', null, '30', '870000']] as $index => [$from, $to, $rate, $offset]) {
                $bracket = $annual->brackets()->create(['tenant_id' => $tenantId, 'bracket_order' => $index + 1, 'threshold_from' => $from, 'threshold_to' => $to, 'rate_percentage' => $rate]);
                $bracket->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => $offset]);
            }
            $adjustment = PayrollAdjustment::query()->create($scope + [
                'employee_id' => $employee->id, 'adjustment_type' => AdjustmentType::RetroPay,
                'effective_pay_period_id' => $period->id, 'amount' => '900000', 'reason' => 'Backdated promotion',
            ]);
            $priorPeriods = [];
            foreach ([2025 => ['400000', '3000000', '96000', '174000'], 2024 => ['300000', '2300000', '108000', '162000'], 2023 => ['200000', '2000000', '66000', '90000']] as $year => [$arrears, $pay, $paid, $recomputed]) {
                $priorPeriods[] = [
                    'start_date' => $year.'-04-01', 'end_date' => ($year + 1).'-03-31',
                    'arrears' => $arrears, 'taxable_pay' => $pay, 'tax_withheld' => $paid, 'recomputed_tax' => $recomputed,
                ];
            }
            $execution = app(PayRunExecutionService::class);
            $create = fn (array $periods) => $execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                $period->id, PayRunType::Supplementary, [$adjustment->id => $adjustment->row_version], '0', '0', null, 'Promotion review',
                new PayrollLumpSumProjection($annual->id, '3000000', '96000', '0', [
                    'worksheet_reference' => 'Promotion order and reviewed worksheet', 'prior_periods' => $periods,
                ]),
            ));

            $invalid = $priorPeriods;
            $invalid[0]['end_date'] = '2026-04-01';
            $oversized = array_map(fn (array $entry) => array_replace($entry, ['recomputed_tax' => '99999999999999']), $priorPeriods);
            foreach ([$invalid, $oversized] as $invalidPeriods) {
                try {
                    $create($invalidPeriods);
                    self::fail('An arrears credit accepted invalid date or tax evidence.');
                } catch (ValidationException $exception) {
                    self::assertArrayHasKey('lump_sum.arrears_credit.prior_periods', $exception->errors());
                }
            }
            $uncredited = $priorPeriods;
            $uncredited[0]['recomputed_tax'] = '300000';
            $discarded = $create($uncredited);
            self::assertSame('0.000000', $discarded->arrearsCredit()->sole()->credit);
            $execution->discardOffCycleDraft($tenantId, $discarded->id, $discarded->row_version, $workspace);
            self::assertFalse($discarded->arrearsCredit()->exists());

            $fullyCredited = array_map(fn (array $entry) => array_replace($entry, ['recomputed_tax' => $entry['tax_withheld']]), $priorPeriods);
            $capped = $execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                $period->id, PayRunType::Supplementary, [$adjustment->id => $adjustment->row_version], '0', '0', null, 'Promotion review',
                new PayrollLumpSumProjection($annual->id, '3000000', '120000', '0', [
                    'worksheet_reference' => 'Reviewed worksheet with no extra prior-year tax', 'prior_periods' => $fullyCredited,
                ]),
            ));
            self::assertSame('180000.000000', $capped->arrearsCredit()->sole()->credit);
            self::assertSame('0.000000', $capped->total_tax);
            $execution->discardOffCycleDraft($tenantId, $capped->id, $capped->row_version, $workspace);

            $draft = $create($priorPeriods);
            $evidence = $draft->arrearsCredit()->sole();
            self::assertSame('204000.000000', $evidence->current_year_tax);
            self::assertSame('156000.000000', $evidence->prior_year_tax);
            self::assertSame('204000.000000', $evidence->withholding_before_credit);
            self::assertSame('48000.000000', $evidence->credit);
            self::assertSame('156000.000000', $draft->total_tax);
            self::assertSame('744000.000000', $draft->total_net_pay);
            $execution->approvePayRun($draft->id, $actor);
            $paid = $execution->payPayRun($draft->id, $actor);
            self::assertSame(PayRunStatus::Paid, $paid->status);
            self::assertNotNull($paid->finance_journal_id);
            self::assertSame('48000.000000', $paid->arrearsCredit()->sole()->credit);

            $year = app(PayrollAssessmentYearWithholdingService::class);
            $annual->load(['brackets.fixedDeduction', 'calculationPolicy', 'effectiveDate']);
            $laterRegular = $year->calculate(
                $employee, $annual, '2026-07-31', '3000000', [], null,
                $year->history($period, [$employee->id])->get($employee->id), $year->paidAssessments($period, [$employee->id]),
            );
            self::assertSame('96000.000000', $laterRegular->amount);
            self::assertSame('156000.000000', $laterRegular->annualEvidence['withheld_before']);

            $bonus = PayrollAdjustment::query()->create($scope + [
                'employee_id' => $employee->id, 'adjustment_type' => AdjustmentType::Bonus,
                'effective_pay_period_id' => $period->id, 'amount' => '100000', 'reason' => 'Subsequent incentive',
            ]);
            $next = $execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                $period->id, PayRunType::Bonus, [$bonus->id => $bonus->row_version], '0', '0', null, 'Review after arrears',
                new PayrollLumpSumProjection($annual->id, '3000000', '96000', '0'),
            ));
            self::assertSame('30000.000000', $next->total_tax);
            $next->load(['lumpSumWithholding' => fn ($query) => $query->withSum('sourceArrearsCredits as prior_arrears_credits', 'credit')]);
            self::assertEquals(48000, $next->lumpSumWithholding->prior_arrears_credits);
            self::assertSame('156000.000000', $next->lumpSumWithholding->paid_lump_sum_tax);
        });
    }

    public function test_lump_sum_withholding_matches_published_incentives_and_protects_paid_sources(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            $this->bindFakeFinance($tenantId, $workspace);
            [$actor, $salary, $aprilRun] = $this->salaryAssignmentRun($tenantId, $workspace);
            $salary->employee()->sole()->update(['joined_date' => '2025-04-01']);
            $salary->update(['base_salary' => '170000', 'effective_from' => '2025-04-01']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $april = $aprilRun->period()->sole();
            $april->update(['period_start' => '2025-04-01', 'period_end' => '2025-04-30', 'payout_date' => '2025-04-30']);
            $monthly = PayrollTaxTable::query()->create($scope + [
                'name' => 'Monthly APIT', 'code' => 'MONTHLY-APIT', 'effective_year' => 2025, 'standard_personal_relief' => '0', 'is_active' => true,
            ]);
            $monthly->calculationPolicy()->create(['tenant_id' => $tenantId, 'withholding_basis' => 'calendar_month', 'taxable_pay_basis' => 'before_employee_contributions']);
            foreach ([['0', '150000', '0', '0'], ['150000', null, '6', '9000']] as $index => [$from, $to, $rate, $offset]) {
                $bracket = $monthly->brackets()->create(['tenant_id' => $tenantId, 'bracket_order' => $index + 1, 'threshold_from' => $from, 'threshold_to' => $to, 'rate_percentage' => $rate]);
                $bracket->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => $offset]);
            }
            $annual = PayrollTaxTable::query()->create($scope + [
                'name' => 'Annual APIT', 'code' => 'ANNUAL-APIT', 'effective_year' => 2025, 'standard_personal_relief' => '0', 'is_active' => true,
            ]);
            $annual->employeeOnly()->create(['tenant_id' => $tenantId]);
            $annual->effectiveDate()->create(['tenant_id' => $tenantId, 'effective_from' => '2025-04-01']);
            $annual->calculationPolicy()->create(['tenant_id' => $tenantId, 'withholding_basis' => 'assessment_year', 'taxable_pay_basis' => 'before_employee_contributions']);
            foreach ([['0', '1800000', '0', '0'], ['1800000', '2800000', '6', '108000'], ['2800000', '3300000', '18', '444000'], ['3300000', null, '24', '642000']] as $index => [$from, $to, $rate, $offset]) {
                $bracket = $annual->brackets()->create(['tenant_id' => $tenantId, 'bracket_order' => $index + 1, 'threshold_from' => $from, 'threshold_to' => $to, 'rate_percentage' => $rate]);
                $bracket->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => $offset]);
            }

            $execution = app(PayRunExecutionService::class);
            $payRegular = function (PayrollPayRun $run) use ($execution, $actor): void {
                $execution->calculatePayRun($run->id, $actor);
                $execution->approvePayRun($run->id, $actor);
                $paid = $execution->payPayRun($run->id, $actor);
                self::assertSame('1200.000000', $paid->total_tax);
            };
            $createBonus = function (PayrollPayPeriod $period, string $amount, ?PayrollLumpSumProjection $projection) use ($execution, $scope, $actor, $salary): PayrollPayRun {
                $adjustment = PayrollAdjustment::query()->create($scope + [
                    'employee_id' => $salary->employee_id, 'adjustment_type' => AdjustmentType::Bonus,
                    'effective_pay_period_id' => $period->id, 'amount' => $amount, 'reason' => 'Reviewed incentive',
                ]);

                return $execution->createOffCycleRun($scope['tenant_id'], $scope['organization_unit_id'], $actor, new CreateOffCyclePayRunData(
                    $period->id, PayRunType::Bonus, [$adjustment->id => $adjustment->row_version], '0', '0', $projection === null ? '0' : null, 'Reviewed APIT projections', $projection,
                ));
            };
            $payRegular($aprilRun);
            $first = $createBonus($april, '600000', new PayrollLumpSumProjection($annual->id, '1870000', '13200', '0'));
            self::assertSame('36000.000000', $first->total_tax);
            $offset = $annual->brackets()->where('bracket_order', 2)->sole()->fixedDeduction()->sole();
            $offset->update(['amount' => '108001']);
            try {
                $execution->approvePayRun($first->id, $actor);
                self::fail('Approval used a stale lump-sum schedule.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('changed', $exception->errors()['withholding_history'][0]);
            }
            $offset->update(['amount' => '108000']);
            $execution->approvePayRun($first->id, $actor);
            $first = $execution->payPayRun($first->id, $actor);
            $firstSlip = $first->payslips()->sole();

            $periods = [];
            foreach ([5 => '31', 6 => '30', 7 => '31', 8 => '31', 9 => '30', 10 => '31', 11 => '30', 12 => '31'] as $month => $day) {
                $prefix = sprintf('2025-%02d-', $month);
                $period = $april->replicate()->fill(['name' => $prefix.'01', 'period_start' => $prefix.'01', 'period_end' => $prefix.$day, 'payout_date' => $prefix.$day]);
                $period->save();
                $periods[$month] = $period;
                $payRegular($execution->createPayRun($tenantId, $period->id, $salary->salary_structure_id, userId: $actor, workspaceId: $workspace));
            }
            $backdated = $createBonus($periods[11], '500', null);
            $execution->approvePayRun($backdated->id, $actor);
            $second = $createBonus($periods[12], '800000', new PayrollLumpSumProjection($annual->id, '510000', '3600', '0'));
            $secondSlip = $second->payslips()->sole();
            $evidence = $secondSlip->lumpSumWithholding()->sole();
            self::assertSame('133200.000000', $second->total_tax);
            self::assertSame('3440000.000000', $evidence->estimated_annual_pay);
            self::assertSame('183600.000000', $evidence->estimated_annual_tax);
            self::assertSame('1530000.000000', $evidence->paid_regular_pay);
            self::assertSame('10800.000000', $evidence->paid_regular_tax);
            self::assertSame('36000.000000', $evidence->paid_lump_sum_tax);
            self::assertCount(10, $secondSlip->assessmentYearSources()->get());
            self::assertSame('36000.000000', $secondSlip->assessmentYearSources()->where('source_payslip_id', $firstSlip->id)->sole()->withheld);
            $execution->approvePayRun($second->id, $actor);
            $second = $execution->payPayRun($second->id, $actor);
            self::assertSame(PayRunStatus::Paid, $second->status);
            try {
                $execution->payPayRun($backdated->id, $actor);
                self::fail('An earlier bonus changed a posted lump-sum calculation.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('lump-sum', $exception->errors()['withholding_history'][0]);
            }
            try {
                $execution->reversePayRun($first->id, $actor, 'Earlier amount under review');
                self::fail('An earlier bonus was reversed while its credit was in use.');
            } catch (HttpException $exception) {
                self::assertSame(409, $exception->getStatusCode());
            }
            $execution->reversePayRun($second->id, $actor, 'Reverse dependent withholding first');
            $execution->reversePayRun($first->id, $actor, 'Reverse the source bonus');
            self::assertSame(PayRunStatus::Reversed, $first->refresh()->status);
        });
    }

    public function test_assessment_year_withholding_counts_paid_salary_bonus_and_reviewed_opening_once(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            $this->bindFakeFinance($tenantId, $workspace);
            [$actor, $salary, $january] = $this->salaryAssignmentRun($tenantId, $workspace);
            $salary->employee()->sole()->update(['joined_date' => '2025-04-01']);
            $salary->update(['base_salary' => '100000', 'effective_from' => '2025-04-01', 'effective_to' => '2026-02-28']);
            $salary->replicate()->fill(['base_salary' => '200000', 'effective_from' => '2026-03-01', 'effective_to' => null])->save();
            $period = $january->period()->sole();
            $period->update(['name' => 'January', 'period_start' => '2026-01-01', 'period_end' => '2026-01-31', 'payout_date' => '2026-01-31']);
            $februaryPeriod = $period->replicate()->fill(['name' => 'February', 'period_start' => '2026-02-01', 'period_end' => '2026-02-28', 'payout_date' => '2026-02-28']);
            $februaryPeriod->save();
            $marchPeriod = $period->replicate()->fill(['name' => 'March', 'period_start' => '2026-03-01', 'period_end' => '2026-03-31', 'payout_date' => '2026-03-31']);
            $marchPeriod->save();
            $aprilPeriod = $period->replicate()->fill(['name' => 'April', 'period_start' => '2026-04-01', 'period_end' => '2026-04-30', 'payout_date' => '2026-04-30']);
            $aprilPeriod->save();
            PayrollStatutoryRule::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'code' => 'ASSESSMENT-CONTR',
                'name' => 'Assessment employee contributions', 'employee_rate_percentage' => '8',
                'employer_rate_percentage' => '0', 'is_active' => true,
            ]);

            $table = PayrollTaxTable::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'code' => 'APIT-05-2025', 'name' => 'Published assessment year',
                'effective_year' => 2025, 'standard_personal_relief' => '0', 'is_active' => true,
            ]);
            $table->employeeOnly()->create(['tenant_id' => $tenantId]);
            $table->effectiveDate()->create(['tenant_id' => $tenantId, 'effective_from' => '2025-04-01']);
            $table->calculationPolicy()->create([
                'tenant_id' => $tenantId, 'withholding_basis' => PayrollWithholdingBasis::AssessmentYear,
                'taxable_pay_basis' => PayrollTaxablePayBasis::BeforeEmployeeContributions,
            ]);
            foreach ([['0', '1800000', '0', '0'], ['1800000', '2800000', '6', '108000'], ['2800000', '3300000', '18', '444000'],
                ['3300000', '3800000', '24', '642000'], ['3800000', '4300000', '30', '870000'], ['4300000', null, '36', '1128000']] as $index => [$from, $to, $rate, $deduction]) {
                $bracket = $table->brackets()->create(['tenant_id' => $tenantId, 'bracket_order' => $index + 1, 'threshold_from' => $from, 'threshold_to' => $to, 'rate_percentage' => $rate]);
                $bracket->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => $deduction]);
            }

            $assessment = PayrollEmployeeWithholdingAssignment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'employee_id' => $salary->employee_id,
                'tax_table_id' => $table->id, 'effective_from' => '2026-02-01', 'effective_through' => '2026-03-31', 'assessment_reference' => 'Reviewed APIT 05',
            ]);
            $opening = $assessment->opening()->create([
                'tenant_id' => $tenantId, 'covered_through' => '2025-12-31', 'taxable_pay' => '1500000', 'withheld' => '0', 'reference' => 'Verified opening statement',
            ]);

            $execution = app(PayRunExecutionService::class);
            $january = $execution->calculatePayRun($january->id, $actor);
            $execution->approvePayRun($january->id, $actor);
            $january = $execution->payPayRun($january->id, $actor);
            $januarySlip = $january->payslips()->sole();
            self::assertSame('92000.000000', $januarySlip->withholdingSource()->sole()->taxable_pay);

            $createBonus = function (string $amount) use ($execution, $tenantId, $workspace, $salary, $februaryPeriod, $actor): PayrollPayRun {
                $adjustment = PayrollAdjustment::query()->create([
                    'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'employee_id' => $salary->employee_id,
                    'adjustment_type' => AdjustmentType::Bonus, 'amount' => $amount, 'effective_pay_period_id' => $februaryPeriod->id,
                    'reason' => 'Reviewed bonus',
                ]);

                return $execution->createOffCycleRun($tenantId, $workspace, $actor, new CreateOffCyclePayRunData(
                    $februaryPeriod->id, PayRunType::Bonus, [$adjustment->id => $adjustment->row_version], '0', '0', '0', 'Bonus assessment',
                ));
            };
            $bonus = $createBonus('200000');
            $february = $execution->createPayRun($tenantId, $februaryPeriod->id, $salary->salary_structure_id, userId: $actor, workspaceId: $workspace);
            $february = $execution->calculatePayRun($february->id, $actor);
            self::assertSame('0.000000', $february->total_tax);
            $execution->approvePayRun($bonus->id, $actor);
            $bonus = $execution->payPayRun($bonus->id, $actor);

            try {
                $execution->approvePayRun($february->id, $actor);
                self::fail('Approval accepted an assessment that omitted a newly paid bonus.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('withholding', $exception->errors()['payroll_setup'][0]);
            }
            $february = $execution->calculatePayRun($february->id, $actor);
            self::assertSame('6000.000000', $february->total_tax);
            $execution->approvePayRun($february->id, $actor);
            $february = $execution->payPayRun($february->id, $actor);
            $februarySlip = $february->payslips()->sole();
            self::assertSame('1900000.000000', $februarySlip->assessmentYearWithholding()->sole()->cumulative_taxable_pay);
            self::assertSame('100000.000000', $februarySlip->assessmentYearSources()->where('source_payslip_id', $januarySlip->id)->sole()->taxable_pay);

            $lateBonus = $createBonus('50');
            $execution->approvePayRun($lateBonus->id, $actor);
            $march = $execution->createPayRun($tenantId, $marchPeriod->id, $salary->salary_structure_id, userId: $actor, workspaceId: $workspace);
            $opening->update(['reference' => 'Amended opening statement']);
            try {
                $execution->calculatePayRun($march->id, $actor);
                self::fail('Payroll used an opening that changed after a paid assessment.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('opening balance', $exception->errors()['withholding_history'][0]);
            }
            $opening->update(['reference' => 'Verified opening statement']);
            $execution->calculatePayRun($march->id, $actor);
            $execution->approvePayRun($march->id, $actor);
            $march = $execution->payPayRun($march->id, $actor);
            $payslip = $march->payslips()->sole();
            $evidence = $payslip->assessmentYearWithholding()->sole();
            self::assertSame('12000.000000', $march->total_tax);
            self::assertSame('2100000.000000', $evidence->cumulative_taxable_pay);
            self::assertSame('6000.000000', $evidence->withheld_before);
            self::assertSame('18000.000000', $evidence->tax_due);
            self::assertSame('2025-04-01', $evidence->year_start->toDateString());
            self::assertSame([$januarySlip->id, $bonus->payslips()->sole()->id, $februarySlip->id], $payslip->assessmentYearSources()->pluck('source_payslip_id')->all());
            self::assertSame('108000.000000', $payslip->withholdingFormula()->sole()->fixed_deduction);

            try {
                $execution->payPayRun($lateBonus->id, $actor);
                self::fail('A backdated bonus changed a posted annual assessment.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('later payment', $exception->errors()['withholding_history'][0]);
            }
            foreach ([$bonus, $february, $january] as $source) {
                try {
                    $execution->reversePayRun($source->id, $actor, 'Review source pay');
                    self::fail('A source payment was reversed while a paid assessment still cited it.');
                } catch (HttpException $exception) {
                    self::assertSame(409, $exception->getStatusCode());
                    self::assertStringContainsString('assessment-year', $exception->getMessage());
                }
            }
            $april = $execution->createPayRun($tenantId, $aprilPeriod->id, $salary->salary_structure_id, userId: $actor, workspaceId: $workspace);
            $april = $execution->calculatePayRun($april->id, $actor);
            self::assertFalse($april->payslips()->sole()->assessmentYearWithholding()->exists());
            $execution->reversePayRun($march->id, $actor, 'Reverse the dependent March assessment');
            $execution->reversePayRun($february->id, $actor, 'Reverse the dependent February assessment');
            $execution->reversePayRun($bonus->id, $actor, 'Reverse the source bonus');
            self::assertSame(PayRunStatus::Reversed, $bonus->refresh()->status);
        });
    }

    public function test_payroll_honors_the_published_fixed_deductions_and_freezes_the_applied_formula(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $salary, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $salary->update(['base_salary' => '240000']);
            $department = $salary->employee()->sole()->department_id;
            $reviewed = $this->createEmployee($tenantId, $workspace, 'EMP-FIXED-04', $department, '2026-05-01', null);
            $salary->replicate()->fill(['employee_id' => $reviewed->id, 'base_salary' => '100000'])->save();
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $tables = [];
            foreach ([
                'PUBLISHED-01' => [
                    ['0', '150000', '0', '0'], ['150000', '233333', '6', '9000'], ['233333', '275000', '18', '37000'],
                    ['275000', '316667', '24', '53500'], ['316667', '358333', '30', '72500'], ['358333', null, '36', '94000'],
                ],
                'PUBLISHED-04' => [
                    ['0', '83333', '6', '0'], ['83333', '125000', '18', '10000'], ['125000', '166667', '24', '17500'],
                    ['166667', '208333', '30', '27500'], ['208333', null, '36', '40000'],
                ],
            ] as $code => $brackets) {
                $table = PayrollTaxTable::query()->create($scope + [
                    'code' => $code, 'name' => $code, 'effective_year' => 2026, 'is_active' => true,
                ]);
                $table->calculationPolicy()->create([
                    'tenant_id' => $tenantId, 'withholding_basis' => PayrollWithholdingBasis::CalendarMonth,
                    'taxable_pay_basis' => PayrollTaxablePayBasis::BeforeEmployeeContributions,
                ]);
                foreach ($brackets as $offset => [$from, $to, $rate, $fixed]) {
                    $table->brackets()->create($scope + [
                        'bracket_order' => $offset + 1, 'threshold_from' => $from, 'threshold_to' => $to, 'rate_percentage' => $rate,
                    ])->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => $fixed]);
                }
                $tables[$code] = $table;
            }
            $tables['PUBLISHED-04']->employeeOnly()->create(['tenant_id' => $tenantId]);
            PayrollEmployeeWithholdingAssignment::query()->create($scope + [
                'employee_id' => $reviewed->id, 'tax_table_id' => $tables['PUBLISHED-04']->id,
                'effective_from' => '2026-06-01', 'assessment_reference' => 'FIXED-04-VERIFIED',
            ]);
            $math = app(PayrollTaxService::class);
            $table04 = $tables['PUBLISHED-04'];
            self::assertSame('4999.980000', $math->calculateUsingTable($table04, '83333'));
            self::assertSame('4999.941800', $math->calculateUsingTable($table04, '83333.01'));
            self::assertSame('12500.000000', $math->calculateUsingTable($table04, '125000'));
            self::assertSame('12500.002400', $math->calculateUsingTable($table04, '125000.01'));
            self::assertSame('0.000000', $math->calculateUsingTable($tables['PUBLISHED-01'], '150000'));
            self::assertSame('0.000600', $math->calculateUsingTable($tables['PUBLISHED-01'], '150000.01'));
            self::assertSame('0.00', $math->assessUsingTable($tables['PUBLISHED-01'], '0')->formula['rate_percentage']);

            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            $approved = $execution->approvePayRun($calculated->id, $actor, $calculated->row_version);
            $table01 = $tables['PUBLISHED-01'];
            $rate18 = $table01->brackets()->where('bracket_order', 3)->sole();
            $rate24 = $table01->brackets()->where('bracket_order', 4)->sole();
            $rate18->update(['threshold_to' => '280000']);
            $rate24->update(['threshold_from' => '280000']);
            try {
                $execution->payPayRun($approved->id, $actor, $approved->row_version);
                self::fail('Posting accepted an edited withholding formula with the same amount.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('withholding', $exception->errors()['payroll_setup'][0]);
            }
            $rate18->update(['threshold_to' => '275000']);
            $rate24->update(['threshold_from' => '275000']);

            $paid = $execution->payPayRun($approved->id, $actor, $approved->row_version);
            $slips = $paid->payslips()->with('withholdingFormula')->get()->keyBy('employee_id');
            self::assertSame('6200.000000', $slips[$salary->employee_id]->tax_deduction);
            self::assertSame('8000.000000', $slips[$reviewed->id]->tax_deduction);
            self::assertSame('37000.000000', $slips[$salary->employee_id]->withholdingFormula->fixed_deduction);
            self::assertSame('10000.000000', $slips[$reviewed->id]->withholdingFormula->fixed_deduction);
            self::assertSame('14200.000000', $paid->total_tax);
        });
    }

    public function test_whole_income_boundary_can_require_review_of_already_paid_withholding(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $salary, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $salary->update(['base_salary' => '83333']);
            $salary->structure()->sole()->update(['cycle_type' => PayrollCycleType::Weekly]);
            $period = $run->period()->sole();
            $period->update([
                'cycle_type' => PayrollCycleType::Weekly, 'period_end' => '2026-06-07', 'payout_date' => '2026-06-07', 'total_working_days' => 5,
            ]);
            $next = $period->replicate()->fill([
                'name' => 'Second June week', 'period_start' => '2026-06-08', 'period_end' => '2026-06-14', 'payout_date' => '2026-06-14',
            ]);
            $next->save();
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $table = PayrollTaxTable::query()->create($scope + [
                'code' => 'ROUNDING-BOUNDARY', 'name' => 'Rounded boundary rehearsal', 'effective_year' => 2026, 'is_active' => true,
            ]);
            $table->calculationPolicy()->create([
                'tenant_id' => $tenantId, 'withholding_basis' => PayrollWithholdingBasis::CalendarMonth,
                'taxable_pay_basis' => PayrollTaxablePayBasis::BeforeEmployeeContributions,
            ]);
            foreach ([['0', '83333', '6', '0'], ['83333', null, '18', '10000']] as $offset => [$from, $to, $rate, $fixed]) {
                $table->brackets()->create($scope + [
                    'bracket_order' => $offset + 1, 'threshold_from' => $from, 'threshold_to' => $to, 'rate_percentage' => $rate,
                ])->fixedDeduction()->create(['tenant_id' => $tenantId, 'amount' => $fixed]);
            }
            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $draft = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            $approved = $execution->approvePayRun($draft->id, $actor, $draft->row_version);
            $paid = $execution->payPayRun($approved->id, $actor, $approved->row_version);
            self::assertSame('4999.980000', $paid->total_tax);
            $employee = $salary->employee()->sole();
            try {
                app(PayrollWithholdingService::class)->prepare($next, $workspace, [$employee->id])($employee, '0.01', '0');
                self::fail('A rounded published band generated a refund without review.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('below the amount already withheld', $exception->errors()['withholding_history'][0]);
            }
        });
    }

    public function test_regular_payroll_applies_and_preserves_effective_employee_withholding_assignments(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $salary, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $salary->update(['base_salary' => '80000']);
            $department = $salary->employee()->sole()->department_id;
            $nonresident = $this->createEmployee($tenantId, $workspace, 'EMP-REVIEWED-6', $department, '2026-05-01', null);
            $secondary = $this->createEmployee($tenantId, $workspace, 'EMP-REVIEWED-24', $department, '2026-05-01', null);
            $salary->replicate()->fill(['employee_id' => $nonresident->id])->save();
            $salary->replicate()->fill(['employee_id' => $secondary->id])->save();
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $tables = [];
            foreach (['DEFAULT' => ['150000', '6'], 'REVIEWED-6' => ['0', '6'], 'REVIEWED-24' => ['0', '24']] as $code => [$relief, $rate]) {
                $table = PayrollTaxTable::query()->create($scope + [
                    'code' => $code, 'name' => $code, 'effective_year' => 2026, 'standard_personal_relief' => $relief, 'is_active' => true,
                ]);
                $table->brackets()->create($scope + ['bracket_order' => 1, 'threshold_from' => 0, 'rate_percentage' => $rate]);
                if ($code !== 'DEFAULT') {
                    $table->employeeOnly()->create(['tenant_id' => $tenantId]);
                }
                $tables[$code] = $table;
            }
            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $draft = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('0.000000', $draft->total_tax);

            $assignments = [];
            foreach ([$nonresident->id => 'REVIEWED-6', $secondary->id => 'REVIEWED-24'] as $employeeId => $code) {
                $assignments[$employeeId] = PayrollEmployeeWithholdingAssignment::query()->create($scope + [
                    'employee_id' => $employeeId, 'tax_table_id' => $tables[$code]->id,
                    'effective_from' => '2026-06-30', 'effective_through' => '2026-06-30', 'assessment_reference' => 'FILE-'.$code,
                ]);
            }
            try {
                $execution->approvePayRun($draft->id, $actor, $draft->row_version);
                self::fail('Approval accepted stale employee withholding.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('withholding', $exception->errors()['payroll_setup'][0]);
            }
            $draft = $execution->calculatePayRun($draft->id, $actor, $draft->row_version);
            $slips = $draft->payslips()->get()->keyBy('employee_id');
            self::assertSame('0.000000', $slips[$salary->employee_id]->tax_deduction);
            self::assertSame('4800.000000', $slips[$nonresident->id]->tax_deduction);
            self::assertSame('19200.000000', $slips[$secondary->id]->tax_deduction);
            $approved = $execution->approvePayRun($draft->id, $actor, $draft->row_version);
            $assignments[$secondary->id]->update(['assessment_reference' => 'REVISED-DECLARATION']);
            try {
                $execution->payPayRun($approved->id, $actor, $approved->row_version);
                self::fail('Posting accepted an outdated assessment reference.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('withholding', $exception->errors()['payroll_setup'][0]);
            }

            $assignments[$secondary->id]->update(['assessment_reference' => 'FILE-REVIEWED-24']);
            $paid = $execution->payPayRun($approved->id, $actor, $approved->row_version);
            self::assertSame('24000.000000', $paid->total_tax);
            $assignments[$secondary->id]->update(['assessment_reference' => 'LATER-REVIEW']);
            $source = $paid->payslips()->where('employee_id', $secondary->id)->sole()->withholdingSource()->sole();
            self::assertSame($assignments[$secondary->id]->id, $source->withholding_assignment_id);
            self::assertSame('FILE-REVIEWED-24', $source->assessment_reference);
            self::assertSame('REVIEWED-24', $source->tax_table_code);
            self::assertSame('80000.000000', $source->taxable_pay);

            $withholding = app(PayrollWithholdingService::class);
            $payout = $paid->period()->sole();
            $destination = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId, 'code' => 'WH-DESTINATION', 'name' => 'New paying workspace',
            ]);
            try {
                $withholding->prepare($payout, $destination, [$secondary->id])($secondary, '80000', '0');
                self::fail('A different paying workspace silently used default withholding.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('paying workspace', $exception->errors()['withholding_assignment'][0]);
            }

            $payout->payout_date = '2026-07-01';
            $outsideWindow = $withholding->prepare($payout, $workspace, [$secondary->id])($secondary, '80000', '0');
            self::assertSame('0.000000', $outsideWindow->amount);
            self::assertSame('DEFAULT', $outsideWindow->source['tax_table_code']);
            self::assertNull($outsideWindow->source['withholding_assignment_id']);
        });
    }

    public function test_regular_payroll_selects_the_tax_schedule_by_payout_date(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $march] = $this->salaryAssignmentRun($tenantId, $workspace);
            $assignment->employee()->sole()->update(['joined_date' => '2025-01-01']);
            $assignment->update(['effective_from' => '2025-01-01', 'base_salary' => '140000']);
            $period = $march->period()->sole();
            $period->update(['period_start' => '2025-03-01', 'period_end' => '2025-03-31', 'payout_date' => '2025-03-31']);
            $aprilPeriod = $period->replicate()->fill([
                'name' => 'April assessment', 'period_start' => '2025-04-01', 'period_end' => '2025-04-30', 'payout_date' => '2025-04-30',
            ]);
            $aprilPeriod->save();

            $createTable = static function (string $code, string $relief, ?int $scope, ?string $date) use ($tenantId): PayrollTaxTable {
                $owner = ['tenant_id' => $tenantId, 'organization_unit_id' => $scope];
                $table = PayrollTaxTable::query()->create($owner + [
                    'code' => $code, 'name' => $code, 'effective_year' => 2025, 'standard_personal_relief' => $relief, 'is_active' => true,
                ]);
                $table->brackets()->create($owner + ['bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '6']);
                $table->calculationPolicy()->create([
                    'tenant_id' => $tenantId, 'withholding_basis' => PayrollWithholdingBasis::CalendarMonth,
                    'taxable_pay_basis' => PayrollTaxablePayBasis::BeforeEmployeeContributions,
                ]);
                if ($date !== null) {
                    $table->effectiveDate()->create(['tenant_id' => $tenantId, 'effective_from' => $date]);
                }

                return $table;
            };

            $previous = $createTable('EARLIER-BANDS', '100000', $workspace, null);
            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $march = $execution->calculatePayRun($march->id, $actor, $march->row_version);
            $march = $execution->approvePayRun($march->id, $actor, $march->row_version);

            $shared = $createTable('SHARED-APRIL', '125000', null, '2025-04-01');
            $tax = app(PayrollTaxService::class);
            self::assertSame($previous->id, $tax->applicableTable($tenantId, '2025-03-31', $workspace)->id);
            self::assertSame($shared->id, $tax->applicableTable($tenantId, '2025-04-01', $workspace)->id);
            $later = $createTable('WORKSPACE-APRIL', '150000', $workspace, '2025-04-01');
            self::assertSame($later->id, $tax->applicableTable($tenantId, '2025-04-01', $workspace)->id);
            self::assertSame($shared->id, $tax->applicableTable($tenantId, '2025-04-01', null)->id);

            $march = $execution->payPayRun($march->id, $actor, $march->row_version);
            self::assertSame('2400.000000', $march->total_tax);
            self::assertSame($previous->id, $march->payslips()->sole()->monthlyWithholding()->sole()->tax_table_id);

            $april = $execution->createPayRun($tenantId, $aprilPeriod->id, userId: $actor, workspaceId: $workspace);
            $april = $execution->calculatePayRun($april->id, $actor, $april->row_version);
            self::assertSame('0.000000', $april->total_tax);
            self::assertSame($later->id, $april->payslips()->sole()->monthlyWithholding()->sole()->tax_table_id);
        });
    }

    public function test_monthly_withholding_uses_paid_salary_once_and_protects_dependent_reversals(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $first] = $this->salaryAssignmentRun($tenantId, $workspace);
            $assignment->update(['base_salary' => '600.00']);
            $assignment->structure()->sole()->update(['cycle_type' => PayrollCycleType::Weekly]);
            $period = $first->period()->sole();
            $period->update(['cycle_type' => PayrollCycleType::Weekly, 'period_start' => '2026-06-08', 'period_end' => '2026-06-14', 'payout_date' => '2026-06-21', 'total_working_days' => 5]);
            $later = $period->replicate()->fill(['name' => 'Third June week', 'period_start' => '2026-06-15', 'period_end' => '2026-06-21']);
            $later->save();

            $table = PayrollTaxTable::query()->create([
                'tenant_id' => $tenantId, 'code' => 'MONTHLY-REGULAR', 'name' => 'Monthly relief fixture',
                'effective_year' => 2026, 'standard_personal_relief' => '1000.00', 'is_active' => true,
            ]);
            $table->brackets()->create(['tenant_id' => $tenantId, 'bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '10']);
            $policy = $table->calculationPolicy()->create([
                'tenant_id' => $tenantId, 'withholding_basis' => PayrollWithholdingBasis::CalendarMonth,
                'taxable_pay_basis' => PayrollTaxablePayBasis::BeforeEmployeeContributions,
            ]);
            PayrollStatutoryRule::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'code' => 'MONTHLY-CONTR',
                'name' => 'Employee contributions for monthly relief fixture', 'employee_rate_percentage' => '8',
                'employer_rate_percentage' => '0', 'is_active' => true,
            ]);

            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $second = $execution->createPayRun($tenantId, $later->id, userId: $actor, workspaceId: $workspace);
            $first = $execution->calculatePayRun($first->id, $actor, $first->row_version);
            $second = $execution->calculatePayRun($second->id, $actor, $second->row_version);
            $firstReady = $execution->approvePayRun($first->id, $actor, $first->row_version);
            $secondReady = $execution->approvePayRun($second->id, $actor, $second->row_version);
            $firstPaid = $execution->payPayRun($firstReady->id, $actor, $firstReady->row_version);
            $firstSlip = $firstPaid->payslips()->sole();
            self::assertSame('0.000000', $firstPaid->total_tax);
            self::assertSame('48.000000', $firstPaid->total_employee_statutory);
            self::assertSame('600.000000', $firstSlip->monthlyWithholding()->sole()->cumulative_taxable);

            $policy->update(['withholding_basis' => PayrollWithholdingBasis::PayRun]);
            try {
                $execution->payPayRun($secondReady->id, $actor, $secondReady->row_version);
                self::fail('Posting allowed the withholding basis to change during a paid month.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('Keep that basis', $exception->errors()['withholding_history'][0]);
            }
            $policy->update([
                'withholding_basis' => PayrollWithholdingBasis::CalendarMonth,
                'taxable_pay_basis' => PayrollTaxablePayBasis::AfterEmployeeContributions,
            ]);
            try {
                $execution->payPayRun($secondReady->id, $actor, $secondReady->row_version);
                self::fail('Posting allowed the taxable pay basis to change during a paid month.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('different taxable pay basis', $exception->errors()['withholding_history'][0]);
            }
            $policy->update(['taxable_pay_basis' => PayrollTaxablePayBasis::BeforeEmployeeContributions]);

            try {
                $execution->payPayRun($secondReady->id, $actor, $secondReady->row_version);
                self::fail('The second payment reused the monthly relief from a stale approval.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('withholding', $exception->errors()['payroll_setup'][0]);
            }

            $reversed = $execution->reversePayRun($secondReady->id, $actor, 'Include the earlier posted payment', $secondReady->row_version);
            $replacement = $execution->createReplacement($tenantId, $reversed->id, $actor, $reversed->row_version, $workspace);
            $replacement = $execution->calculatePayRun($replacement->id, $actor, $replacement->row_version);
            // Recalculation must safely replace the evidence as well as the draft payslip.
            $replacement = $execution->calculatePayRun($replacement->id, $actor, $replacement->row_version);
            $ready = $execution->approvePayRun($replacement->id, $actor, $replacement->row_version);
            $paid = $execution->payPayRun($ready->id, $actor, $ready->row_version);
            $paidSlip = $paid->payslips()->sole();
            $snapshot = $paidSlip->monthlyWithholding()->sole();
            self::assertSame('20.000000', $paid->total_tax);
            self::assertSame('532.000000', $paidSlip->net_pay);
            self::assertSame(PayrollTaxablePayBasis::BeforeEmployeeContributions, $snapshot->taxable_pay_basis);
            self::assertStringContainsString('calendar-month taxable pay', $paidSlip->items()->where('item_type', PayslipItemType::Tax)->sole()->calculation_basis);
            self::assertSame('1200.000000', $snapshot->cumulative_taxable);
            self::assertSame($firstSlip->id, $snapshot->previous_payslip_id);
            self::assertSame(2, $snapshot->sequence);

            $nextMonth = $period->replicate()->fill(['name' => 'First July week', 'period_start' => '2026-07-01', 'period_end' => '2026-07-07', 'payout_date' => '2026-07-07']);
            $nextMonth->save();
            $july = $execution->createPayRun($tenantId, $nextMonth->id, userId: $actor, workspaceId: $workspace);
            $july = $execution->calculatePayRun($july->id, $actor, $july->row_version);
            $julySnapshot = $july->payslips()->sole()->monthlyWithholding()->sole();
            self::assertNull($julySnapshot->previous_payslip_id);
            self::assertSame('600.000000', $julySnapshot->cumulative_taxable);
            self::assertSame('0.000000', $july->total_tax);

            try {
                $execution->reversePayRun($firstPaid->id, $actor, 'Correct the earlier payment', $firstPaid->row_version);
                self::fail('Reversal removed a payment another posted withholding calculation used.');
            } catch (HttpException $exception) {
                self::assertSame(409, $exception->getStatusCode());
                self::assertStringContainsString('dependent payment first', $exception->getMessage());
            }
            $execution->reversePayRun($paid->id, $actor, 'Reverse the dependent payment first', $paid->row_version);
            $firstReversed = $execution->reversePayRun($firstPaid->id, $actor, 'Correct the earlier payment', $firstPaid->row_version);
            self::assertSame(PayRunStatus::Reversed, $firstReversed->status);
        });
    }

    public function test_regular_payroll_rechecks_calculation_setup_before_approval_and_posting(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $finance = $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $checkApproval = function (PayrollPayRun $calculated, string $setting) use ($execution, $actor): void {
                try {
                    $execution->approvePayRun($calculated->id, $actor, $calculated->row_version);
                    self::fail("Approval accepted a change to {$setting} after calculation.");
                } catch (ValidationException $exception) {
                    $message = $exception->errors()['payroll_setup'][0];
                    self::assertStringContainsString($setting, $message);
                    self::assertStringContainsString('EMP-DATED-SALARY', $message);
                    self::assertStringContainsString('recalculate', $message);
                }
            };

            $run = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            $component = PayrollSalaryComponent::query()->create($scope + [
                'code' => 'SETUP-ALLOWANCE', 'name' => 'Verified allowance', 'type' => SalaryComponentType::Earning,
                'calculation_type' => CalculationType::Fixed, 'is_active' => true, 'is_taxable' => true, 'is_statutory_base' => true,
            ]);
            $assignment->structure()->sole()->items()->create($scope + [
                'salary_component_id' => $component->id, 'calculation_type' => CalculationType::Fixed, 'amount_or_rate' => '150',
            ]);
            $checkApproval($run, 'salary structure');
            $run = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('2350.000000', $run->total_gross_pay);

            $table = PayrollTaxTable::query()->create($scope + [
                'code' => 'SETUP-TAX', 'name' => 'Verified withholding', 'effective_year' => 2026, 'is_active' => true,
            ]);
            $bracket = $table->brackets()->create($scope + ['bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '10']);
            $checkApproval($run, 'withholding');
            $run = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('235.000000', $run->total_tax);

            $rule = PayrollStatutoryRule::query()->create($scope + [
                'code' => 'SETUP-CONTRIBUTION', 'name' => 'Verified contribution', 'employee_rate_percentage' => '10',
                'employer_rate_percentage' => '5', 'is_active' => true,
            ]);
            $checkApproval($run, 'contribution');
            $run = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('235.000000', $run->total_employee_statutory);
            self::assertSame('117.500000', $run->total_employer_statutory);
            self::assertSame('211.500000', $run->total_tax);
            $approved = $execution->approvePayRun($run->id, $actor, $run->row_version);

            $taxPolicy = $table->calculationPolicy()->create([
                'tenant_id' => $tenantId, 'withholding_basis' => PayrollWithholdingBasis::PayRun,
                'taxable_pay_basis' => PayrollTaxablePayBasis::AfterEmployeeContributions,
            ]);
            foreach ([
                [$component, 'is_taxable', false, 'salary structure'],
                [$rule, 'employer_rate_percentage', '8', 'contribution'],
                [$bracket, 'rate_percentage', '12', 'withholding'],
                [$taxPolicy, 'taxable_pay_basis', PayrollTaxablePayBasis::BeforeEmployeeContributions, 'withholding'],
            ] as [$setting, $field, $value, $description]) {
                $previous = $setting->{$field};
                $setting->update([$field => $value]);
                try {
                    $execution->payPayRun($approved->id, $actor, $approved->row_version);
                    self::fail("Posting accepted a change to {$description} after approval.");
                } catch (ValidationException $exception) {
                    $message = $exception->errors()['payroll_setup'][0];
                    self::assertStringContainsString($description, $message);
                    self::assertStringContainsString('reverse', $message);
                }
                self::assertSame($approved->row_version, $run->refresh()->row_version);
                self::assertSame(PayRunStatus::Approved, $run->status);
                self::assertNull($run->finance_journal_id);
                self::assertNull($finance->lastContext);
                $setting->update([$field => $previous]);
            }

            $taxPolicy->update(['taxable_pay_basis' => PayrollTaxablePayBasis::BeforeEmployeeContributions]);
            $reversed = $execution->reversePayRun($approved->id, $actor, 'Recalculate withholding', $approved->row_version);
            $replacement = $execution->createReplacement($tenantId, $reversed->id, $actor, $reversed->row_version, $workspace);
            $replacement = $execution->calculatePayRun($replacement->id, $actor, $replacement->row_version);
            $replacement = $execution->approvePayRun($replacement->id, $actor, $replacement->row_version);
            $paid = $execution->payPayRun($replacement->id, $actor, $replacement->row_version);
            self::assertSame(PayRunStatus::Paid, $paid->status);
            self::assertSame('235.000000', $paid->total_employee_statutory);
            self::assertSame('235.000000', $paid->total_tax);
            self::assertSame('211.500000', $reversed->payslips()->sole()->tax_deduction);
        });
    }

    public function test_review_reads_withholding_and_contributions_once_for_the_workspace(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $first = $assignment->employee()->sole();
            $second = $this->createEmployee($tenantId, $workspace, 'EMP-SECOND-SETUP', $first->department_id, '2026-06-01', null);
            $assignment->replicate()->fill(['employee_id' => $second->id])->save();
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $table = PayrollTaxTable::query()->create($scope + [
                'code' => 'SHARED-REVIEW-TAX', 'name' => 'Shared review tax', 'effective_year' => 2026, 'is_active' => true,
            ]);
            $table->brackets()->create($scope + ['bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '10']);
            PayrollStatutoryRule::query()->create($scope + [
                'code' => 'SHARED-REVIEW-CONTRIBUTION', 'name' => 'Shared review contribution',
                'employee_rate_percentage' => '5', 'employer_rate_percentage' => '6', 'is_active' => true,
            ]);

            $execution = app(PayRunExecutionService::class);
            $run = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame(2, $run->total_employees);

            DB::enableQueryLog();
            try {
                $approved = $execution->approvePayRun($run->id, $actor, $run->row_version);
                $queries = collect(DB::getQueryLog())->pluck('query');
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            self::assertSame(PayRunStatus::Approved, $approved->status);
            self::assertCount(1, $queries->filter(fn (string $sql): bool => str_contains($sql, 'payroll_tax_brackets')));
            self::assertCount(1, $queries->filter(fn (string $sql): bool => str_contains($sql, 'payroll_statutory_rules')));
        });
    }

    public function test_a_standard_run_rechecks_who_is_due_to_be_paid_before_approval_and_posting(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $employee = $assignment->employee()->sole();
            $second = $this->createEmployee($tenantId, $workspace, 'EMP-ADDED-LATE', $employee->department_id, '2026-06-01', null);
            $otherWorkspace = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Destination payroll office', 'code' => 'PAY-DESTINATION']);
            $this->bindFakeFinance($tenantId, $workspace);
            $execution = app(PayRunExecutionService::class);
            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame([$employee->id], $calculated->payslips->pluck('employee_id')->all());

            $assignment->replicate()->fill(['employee_id' => $second->id])->save();
            try {
                $execution->approvePayRun($run->id, $actor, $calculated->row_version);
                self::fail('Approval accepted a standard calculation that omitted a newly assigned employee.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('EMP-ADDED-LATE', $exception->errors()['payroll_coverage'][0]);
                self::assertStringContainsString('recalculate', $exception->errors()['payroll_coverage'][0]);
            }
            self::assertSame($calculated->row_version, $run->refresh()->row_version);

            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertEqualsCanonicalizing([$employee->id, $second->id], $calculated->payslips->pluck('employee_id')->all());
            $approved = $execution->approvePayRun($run->id, $actor, $calculated->row_version);

            $second->update(['organization_unit_id' => $otherWorkspace]);
            try {
                $execution->payPayRun($run->id, $actor, $approved->row_version);
                self::fail('Posting accepted an employee who transferred out of the paying workspace.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('EMP-ADDED-LATE', $exception->errors()['payroll_coverage'][0]);
                self::assertStringContainsString('start a new standard pay run', $exception->errors()['payroll_coverage'][0]);
            }
            self::assertSame(PayRunStatus::Approved, $run->refresh()->status);
            self::assertSame($approved->row_version, $run->row_version);
            self::assertNull($run->finance_journal_id);

            $execution->reversePayRun($run->id, $actor, 'Review change in paying workspace', $run->row_version);
            $fresh = $execution->createPayRun($tenantId, $run->pay_period_id, $run->salary_structure_id, userId: $actor, workspaceId: $workspace);
            $fresh = $execution->calculatePayRun($fresh->id, $actor, $fresh->row_version);
            self::assertSame([$employee->id], $fresh->payslips->pluck('employee_id')->all());
            $fresh = $execution->approvePayRun($fresh->id, $actor, $fresh->row_version);
            self::assertSame(PayRunStatus::Paid, $execution->payPayRun($fresh->id, $actor, $fresh->row_version)->status);
        });
    }

    public function test_review_rechecks_changed_holiday_overtime_and_posting_rechecks_approved_leave(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            TenantModel::query()->whereKey($tenantId)->update(['code' => 'AUTOERP']);
            $this->seed(FinanceSeeder::class);
            [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $employee = $assignment->employee()->sole();
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $workspace];
            $first = $employee->attendanceRecords()->create($scope + [
                'attendance_date' => '2026-06-06', 'status' => AttendanceStatus::Holiday,
                'double_time_minutes' => 30, 'total_worked_minutes' => 30,
            ])->refresh();
            $second = $employee->attendanceRecords()->create($scope + [
                'attendance_date' => '2026-06-13', 'status' => AttendanceStatus::Holiday,
                'double_time_minutes' => 30, 'total_worked_minutes' => 30,
            ])->refresh();
            $first->holidayRate()->create(['tenant_id' => $tenantId, 'multiplier' => '2.00']);
            $second->holidayRate()->create(['tenant_id' => $tenantId, 'multiplier' => '2.50']);

            $execution = app(PayRunExecutionService::class);
            $original = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('2245.000000', $original->total_gross_pay);
            $slip = $original->payslips()->sole();
            self::assertSame('1.00', $slip->double_time_hours);

            $attendance = app(AttendanceRegularizationService::class);
            $attendance->directAdjust($tenantId, new AttendanceAdjustmentData($first->id, AttendanceStatus::Holiday, 0, 0, 'Correct dates of work', $actor), $first->row_version, $workspace);
            $attendance->directAdjust($tenantId, new AttendanceAdjustmentData($second->id, AttendanceStatus::Holiday, 60, 0, 'Correct dates of work', $actor), $second->row_version, $workspace);
            try {
                $execution->approvePayRun($run->id, $actor, $original->row_version);
                self::fail('Payroll approved stale holiday rates after the minutes moved between multipliers.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString($employee->employee_number, $exception->errors()['attendance'][0]);
                self::assertStringContainsString('recalculate', $exception->errors()['attendance'][0]);
            }
            self::assertSame(PayslipStatus::Draft, $slip->refresh()->status);
            self::assertSame($original->row_version, $run->refresh()->row_version);

            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('2250.000000', $calculated->total_gross_pay);
            self::assertSame('1.00', $calculated->payslips()->sole()->double_time_hours);
            $approved = $execution->approvePayRun($run->id, $actor, $calculated->row_version);

            $type = HrLeaveType::query()->create($scope + ['code' => 'PAY-UNPAID', 'name' => 'Unpaid Payroll Test', 'is_paid' => false, 'status' => 'active']);
            $leaves = app(LeaveManagementService::class);
            $leave = $leaves->applyLeave($tenantId, new LeaveRequestData($employee->id, $type->id, '2026-06-30', '2026-06-30', '1.00', 'Unpaid day to record', organizationUnitId: $workspace));
            $leaves->actionLeaveRequest($leave, $actor, true);
            try {
                $execution->payPayRun($run->id, $actor, $approved->row_version);
                self::fail('Payroll posted without rechecking newly approved unpaid leave.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('reverse this approval', $exception->errors()['attendance'][0]);
            }
            self::assertSame(PayRunStatus::Approved, $run->refresh()->status);
            self::assertSame($approved->row_version, $run->row_version);
            self::assertFalse($run->financeJournal()->exists());

            $reversed = $execution->reversePayRun($run->id, $actor, 'Include newly approved unpaid leave', $run->row_version);
            $replacement = $execution->createReplacement($tenantId, $run->id, $actor, $reversed->row_version, $workspace);
            $replacement = $execution->calculatePayRun($replacement->id, $actor, $replacement->row_version);
            self::assertSame('1.00', $replacement->payslips()->sole()->unpaid_leave_days);
            $replacement = $execution->approvePayRun($replacement->id, $actor, $replacement->row_version);
            $paid = $execution->payPayRun($replacement->id, $actor, $replacement->row_version);
            self::assertSame('2150.000000', $paid->total_net_pay);
            self::assertSame(JournalStatus::Posted, $paid->financeJournal()->sole()->status);
            self::assertSame('0.00', $reversed->payslips()->sole()->unpaid_leave_days);
        });
    }

    public function test_review_uses_the_calendar_workspace_for_legacy_unscoped_runs(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $run->update(['organization_unit_id' => null]);
            $anotherWorkspace = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Other attendance workspace', 'code' => 'ATT-OTHER']);
            $assignment->employee()->sole()->attendanceRecords()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $anotherWorkspace, 'attendance_date' => '2026-06-30',
                'status' => AttendanceStatus::Present, 'total_worked_minutes' => 540, 'overtime_minutes' => 60,
            ]);

            $execution = app(PayRunExecutionService::class);
            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('0.00', $calculated->payslips()->sole()->overtime_hours);
            self::assertSame(PayRunStatus::Approved, $execution->approvePayRun($run->id, $actor, $calculated->row_version)->status);
        });
    }

    public function test_empty_payroll_cannot_be_approved_and_legacy_empty_approval_can_be_reversed(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $assignment->update(['effective_from' => '2026-07-01']);
            $execution = app(PayRunExecutionService::class);
            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertFalse($calculated->payslips()->exists());

            try {
                $execution->approvePayRun($run->id, $actor, $calculated->row_version);
                self::fail('Approval accepted a run without payslips.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('No employee payslips', $exception->errors()['pay_run'][0]);
            }
            self::assertSame(PayRunStatus::Calculated, $run->refresh()->status);
            self::assertSame($calculated->row_version, $run->row_version);

            // Represent a run approved by the previous application version.
            $run->update(['status' => PayRunStatus::Approved, 'approved_by' => $actor, 'approved_at' => now()]);
            try {
                $execution->payPayRun($run->id, $actor, $run->row_version);
                self::fail('Posting accepted a previously approved run without payslips.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('Reverse the approval', $exception->errors()['pay_run'][0]);
            }
            self::assertSame(PayRunStatus::Approved, $run->refresh()->status);
            self::assertNull($run->finance_journal_id);

            $reversed = $execution->reversePayRun($run->id, $actor, 'Clear the empty historical approval', $run->row_version);
            self::assertSame(PayRunStatus::Reversed, $reversed->status);
            self::assertFalse(FinanceJournalEntry::query()->exists());
        });
    }

    public function test_payroll_with_no_amounts_stays_unapproved_but_zero_net_pay_can_post(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            TenantModel::query()->whereKey($tenantId)->update(['code' => 'AUTOERP']);
            $this->seed(FinanceSeeder::class);
            [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
            $assignment->update(['base_salary' => '0.00', 'hourly_rate' => '0.00']);
            $execution = app(PayRunExecutionService::class);
            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('0.000000', $calculated->payslips()->sole()->gross_pay);

            try {
                $execution->approvePayRun($run->id, $actor, $calculated->row_version);
                self::fail('Approval accepted a run with no amounts for Finance.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('no amounts to post', $exception->errors()['pay_run'][0]);
            }
            self::assertSame(PayRunStatus::Calculated, $run->refresh()->status);
            self::assertSame(PayslipStatus::Draft, $run->payslips()->sole()->status);
            self::assertFalse(FinanceJournalEntry::query()->exists());

            $assignment->update(['base_salary' => '100.00']);
            $adjustment = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'employee_id' => $assignment->employee_id,
                'effective_pay_period_id' => $run->pay_period_id, 'adjustment_type' => AdjustmentType::Deduction,
                'amount' => '100.00', 'reason' => 'Reviewed recovery equals gross salary',
            ]);
            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            self::assertSame('0.000000', $calculated->total_net_pay);
            self::assertSame('100.000000', $calculated->total_gross_pay);

            $approved = $execution->approvePayRun($run->id, $actor, $calculated->row_version);
            $paid = $execution->payPayRun($run->id, $actor, $approved->row_version);
            self::assertSame(PayRunStatus::Paid, $paid->status);
            self::assertSame(AdjustmentStatus::Applied, $adjustment->refresh()->status);
            $journal = $paid->financeJournal()->sole();
            self::assertSame('100.000000', $journal->total_debit);
            self::assertSame($journal->total_debit, $journal->total_credit);
            self::assertSame(2, $journal->ledgerEntries()->count());
        });
    }

    public function test_tenant_wide_pay_run_posts_and_reverses_in_the_tenant_finance_scope(): void
    {
        [$tenantId, $workspace] = $this->scope(seedTenantFinance: true);
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
            [$actor, , $run] = $this->salaryAssignmentRun($tenantId, $workspace, sharedPeriod: true);
            $execution = app(PayRunExecutionService::class);
            self::assertNull($run->organization_unit_id);
            $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
            $approved = $execution->approvePayRun($run->id, $actor, $calculated->row_version);
            $paid = $execution->payPayRun($run->id, $actor, $approved->row_version);

            $journal = $paid->financeJournal()->sole();
            self::assertNull($journal->organization_unit_id);
            self::assertSame($run->id, (int) $journal->source_id);
            self::assertSame('2200.000000', $journal->total_debit);
            self::assertSame($journal->total_debit, $journal->total_credit);
            self::assertSame(2, $journal->ledgerEntries()->count());

            $reversed = $execution->reversePayRun($run->id, $actor, 'Correct the tenant-wide payroll', $paid->row_version);
            self::assertSame(PayRunStatus::Reversed, $reversed->status);
            self::assertSame(JournalStatus::Reversed, $journal->refresh()->status);
            self::assertNull($journal->reversals()->sole()->organization_unit_id);
        });
    }

    public function test_finance_period_failures_roll_back_payroll_and_reversal_uses_the_civil_date(): void
    {
        [$tenantId, $workspace] = $this->scope();
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            $this->travelTo(CarbonImmutable::parse('2026-06-30T12:05:00Z'), function () use ($tenantId, $workspace): void {
                $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $workspace): void {
                    OrganizationUnitConfigurationValue::query()->create([
                        'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'key' => ConfigurationKey::WORKSPACE_TIMEZONE,
                        'definition_version' => 1, 'value' => json_encode('Pacific/Auckland', JSON_THROW_ON_ERROR), 'value_type' => 'string',
                    ]);
                    TenantModel::query()->whereKey($tenantId)->update(['code' => 'AUTOERP']);
                    $this->seed(FinanceSeeder::class);
                    [$actor, $assignment, $run] = $this->salaryAssignmentRun($tenantId, $workspace);
                    self::assertSame('2026-06-30', now()->toDateString());
                    self::assertSame('2026-07-01', app(TimezoneResolverInterface::class)->todayDateString($tenantId, $workspace));

                    $periods = app(AccountingPeriodService::class);
                    $june = $periods->create(new AccountingPeriodData($tenantId, $workspace, 'FIN-JUNE', 'June', '2026-06-01', '2026-06-30', $actor));
                    $july = $periods->create(new AccountingPeriodData($tenantId, $workspace, 'FIN-JULY', 'July', '2026-07-01', '2026-07-31', $actor));
                    $june = $periods->close($june, $june->row_version, 'Close June accounts', $actor);
                    $july = $periods->close($july, $july->row_version, 'Close July accounts', $actor);

                    $adjustment = PayrollAdjustment::query()->create([
                        'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'employee_id' => $assignment->employee_id,
                        'adjustment_type' => AdjustmentType::Addition, 'amount' => '100.00', 'effective_pay_period_id' => $run->pay_period_id,
                        'reason' => 'Reviewed one-time payment',
                    ]);
                    $loans = app(PayrollLoanService::class);
                    $loan = $loans->applyLoan([
                        'tenant_id' => $tenantId, 'organization_unit_id' => $workspace, 'employee_id' => $assignment->employee_id,
                        'loan_type' => LoanType::Advance, 'principal_amount' => '30.00',
                    ]);
                    $loans->approveLoan($loan, $actor);
                    $loans->disburseLoan($loan, '2026-06-10');

                    $execution = app(PayRunExecutionService::class);
                    $calculated = $execution->calculatePayRun($run->id, $actor, $run->row_version);
                    $approved = $execution->approvePayRun($run->id, $actor, $calculated->row_version);
                    $journalCount = FinanceJournalEntry::query()->count();
                    $ledgerCount = FinanceLedgerEntry::query()->count();
                    try {
                        $execution->payPayRun($run->id, $actor, $approved->row_version);
                        self::fail('Closed June accounting period should block payroll posting.');
                    } catch (InvalidArgumentException $exception) {
                        self::assertStringContainsString('closed accounting period [FIN-JUNE]', $exception->getMessage());
                    }
                    self::assertSame(PayRunStatus::Approved, $run->refresh()->status);
                    self::assertSame($approved->row_version, $run->row_version);
                    self::assertSame(PayslipStatus::Approved, $run->payslips()->sole()->status);
                    self::assertNull($run->finance_journal_id);
                    self::assertSame(AdjustmentStatus::Pending, $adjustment->refresh()->status);
                    self::assertFalse($loan->repayments()->exists());
                    self::assertSame($journalCount, FinanceJournalEntry::query()->count());
                    self::assertSame($ledgerCount, FinanceLedgerEntry::query()->count());

                    $periods->reopen($june, $june->row_version, 'Allow reviewed June payroll', $actor);
                    $paid = $execution->payPayRun($run->id, $actor, $approved->row_version);
                    $journal = $paid->financeJournal()->sole();
                    self::assertSame('2026-06-30', $journal->journal_date->toDateString());
                    self::assertSame('2300.000000', $journal->total_debit);
                    self::assertSame($journal->total_debit, $journal->total_credit);
                    self::assertSame(AdjustmentStatus::Applied, $adjustment->refresh()->status);
                    self::assertSame(LoanStatus::Completed, $loan->refresh()->status);
                    self::assertSame(LoanRepaymentStatus::Deducted, $loan->repayments()->sole()->status);

                    try {
                        $execution->reversePayRun($run->id, $actor, 'Correct reviewed payroll', $paid->row_version);
                        self::fail('Closed July accounting period should block payroll reversal on July 1.');
                    } catch (InvalidArgumentException $exception) {
                        self::assertStringContainsString('closed accounting period [FIN-JULY]', $exception->getMessage());
                    }
                    self::assertSame(PayRunStatus::Paid, $run->refresh()->status);
                    self::assertSame($paid->row_version, $run->row_version);
                    self::assertSame(PayslipStatus::Paid, $run->payslips()->sole()->status);
                    self::assertSame(AdjustmentStatus::Applied, $adjustment->refresh()->status);
                    self::assertSame(LoanStatus::Completed, $loan->refresh()->status);
                    self::assertSame(LoanRepaymentStatus::Deducted, $loan->repayments()->sole()->status);
                    self::assertSame(JournalStatus::Posted, $journal->refresh()->status);
                    self::assertFalse($journal->reversals()->exists());
                    self::assertSame($journalCount + 1, FinanceJournalEntry::query()->count());
                    self::assertSame($ledgerCount + 3, FinanceLedgerEntry::query()->count());

                    $periods->reopen($july, $july->row_version, 'Allow reviewed payroll reversal', $actor);
                    $reversed = $execution->reversePayRun($run->id, $actor, 'Correct reviewed payroll', $paid->row_version);
                    self::assertSame(PayRunStatus::Reversed, $reversed->status);
                    self::assertSame(PayslipStatus::Reversed, $run->payslips()->sole()->status);
                    self::assertSame(AdjustmentStatus::Pending, $adjustment->refresh()->status);
                    self::assertSame(LoanStatus::Active, $loan->refresh()->status);
                    self::assertSame(LoanRepaymentStatus::Reversed, $loan->repayments()->sole()->status);
                    $reversal = $journal->reversals()->with('lines')->sole();
                    self::assertSame('2026-07-01', $reversal->journal_date->toDateString());
                    self::assertSame(JournalStatus::Posted, $reversal->status);
                    self::assertSame(JournalStatus::Reversed, $journal->refresh()->status);
                    $journal->load('lines');
                    self::assertSame($journal->lines->pluck('credit')->all(), $reversal->lines->pluck('debit')->all());
                    self::assertSame($journal->lines->pluck('debit')->all(), $reversal->lines->pluck('credit')->all());
                    self::assertSame($journal->lines->pluck('account_id')->all(), $reversal->lines->pluck('account_id')->all());
                    self::assertSame(3, $reversal->ledgerEntries()->count());
                });
            });
        } finally {
            $this->travelBack();
            date_default_timezone_set($originalTimezone);
        }
    }

    public function test_payroll_journal_posting_throws_when_tenant_base_currency_is_missing(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'payroll-nocur-'.Str::lower(Str::random(8)).'@example.test',
            ]);
            TenantModel::query()->whereKey($tenantId)->update(['base_currency_id' => null]);

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'August 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-08-01',
                'period_end' => '2026-08-31',
                'payout_date' => '2026-08-31',
                'total_working_days' => 21,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'NO_CUR_1',
                'name' => 'No Currency Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Finance', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-NOCUR-1', $dept->id, '2025-01-01', null);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '80000.000000',
                'hourly_rate' => '476.190476',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $executionService = app(PayRunExecutionService::class);
            $payRun = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'Missing Currency', $userId);
            $executionService->calculatePayRun((int) $payRun->id, $userId);
            $executionService->approvePayRun((int) $payRun->id, $userId);

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Tenant base currency must be configured before posting payroll journals.');

            $executionService->payPayRun((int) $payRun->id, $userId);
        });
    }

    private function bindFakeFinance(int $tenantId, int $orgUnitId): object
    {
        $journal = FinanceJournalEntry::forceCreate([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'journal_number' => 'JRN-PAYROLL-TEST-'.Str::upper(Str::random(4)),
            'journal_type' => JournalType::General,
            'status' => JournalStatus::Posted,
            'journal_date' => now()->toDateString(),
            'source_module' => 'payroll',
            'source_type' => 'payroll_pay_run',
            'source_id' => 1,
            'source_key' => 'payroll_pay_run:1',
            'total_debit' => '150000.000000',
            'total_credit' => '150000.000000',
        ]);

        $fakeFinance = new class($journal->id) implements FinancePostingInterface, FinanceSourceReversalInterface
        {
            public ?PostingContext $lastContext = null;

            public bool $reversed = false;

            public function __construct(private readonly int $journalId) {}

            public function createDraftJournal(PostingContext $request): PostingResultData
            {
                return new PostingResultData($this->journalId, 'JRN-DRAFT', 'draft', '0.000000', '0.000000');
            }

            public function validatePosting(PostingContext $request): void {}

            public function post(PostingContext $request, ?int $postedBy = null): PostingResultData
            {
                $this->lastContext = $request;

                return new PostingResultData($this->journalId, 'JRN-PAYROLL-TEST', 'posted', '150000.000000', '150000.000000');
            }

            public function postJournal(int $journalId, ?int $postedBy = null): PostingResultData
            {
                return new PostingResultData($journalId, 'JRN-POSTED', 'posted', '150000.000000', '150000.000000');
            }

            public function reverseJournal(int $journalId, string $reversalDate, ?int $reversedBy = null, ?string $reason = null): PostingResultData
            {
                $this->reversed = true;

                return new PostingResultData($this->journalId, 'JRN-REV-TEST', 'reversed', '150000.000000', '150000.000000');
            }

            public function reverseSource(
                int $tenantId,
                ?int $organizationUnitId,
                string $sourceModule,
                string $sourceType,
                int $sourceId,
                string $reversalDate,
                ?int $reversedBy = null,
                ?string $reason = null,
            ): PostingResultData {
                $this->reversed = true;

                return new PostingResultData($this->journalId, 'JRN-REV-TEST', 'reversed', '150000.000000', '150000.000000');
            }
        };

        $this->app->instance(FinancePostingInterface::class, $fakeFinance);
        $this->app->instance(FinanceSourceReversalInterface::class, $fakeFinance);

        return $fakeFinance;
    }

    private function createEmployee(int $tenantId, int $orgUnitId, string $number, int $departmentId, ?string $joinedDate, ?string $resignedDate): HrEmployee
    {
        return app(EmployeeCreationService::class)->create(new CreateEmployeeData(
            tenantId: $tenantId,
            organizationUnitId: $orgUnitId,
            employeeNumber: $number,
            firstName: $number,
            displayName: $number,
            departmentId: $departmentId,
            joinedDate: $joinedDate,
            resignedDate: $resignedDate,
            status: EmployeeStatus::Active,
        ));
    }

    private function scope(bool $seedTenantFinance = false, ?string $currencyCode = null): array
    {
        $suffix = Str::upper(Str::random(8));
        $currencyId = CurrencyFixture::create([
            'code' => $currencyCode,
            'name' => "Payroll Currency {$suffix}",
            'symbol' => 'P',
        ]);
        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => "TEN-PAY-{$suffix}",
            'name' => "Payroll Tenant {$suffix}",
            'slug' => 'pay-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'base_currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($seedTenantFinance) {
            TenantModel::query()->whereKey($tenantId)->update(['code' => 'AUTOERP']);
            $this->withTenantExecutionContext($tenantId, fn () => $this->seed(FinanceSeeder::class));
        }
        $organizationId = (int) OrganizationUnitFixture::create([
            'tenant_id' => $tenantId,
            'name' => "Payroll Org {$suffix}",
            'code' => "ORG-{$suffix}",
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenantId, $organizationId, $currencyId];
    }
}

<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Tests\Feature\Hr;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Customer\Models\Customer;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrLeaveType;
use Modules\Hr\Models\HrShift;
use Modules\Hr\Models\HrShiftReallocation;
use Modules\Hr\Models\HrShiftSwap;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Hr\Services\ShiftRosterService;
use Modules\Vehicle\Models\Vehicle;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

final class EmployeeBlockerTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_cannot_be_deleted_when_subordinates_report_to_them(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'HR Branch',
                'code' => 'HRB-'.Str::upper(Str::random(4)),
            ]);

            $manager = $this->createEmployee($tenantId, $orgId, 'Manager John', 'EMP-MGR-01');
            $subordinate = $this->createEmployee($tenantId, $orgId, 'Worker Bob', 'EMP-WRK-01', $manager->id);

            $service = app(EmployeeQueryService::class);

            $this->expectException(ConflictHttpException::class);
            $this->expectExceptionMessage('Employee cannot be deleted while other employees report to them.');

            $service->delete($manager, (int) $manager->row_version);
        });
    }

    public function test_employee_cannot_be_deleted_when_assigned_as_supervisor_in_service_jobs(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'Fleet Branch',
                'code' => 'FLT-'.Str::upper(Str::random(4)),
            ]);

            $supervisor = $this->createEmployee($tenantId, $orgId, 'Supervisor Bob', 'EMP-SUP-01');

            $customer = Customer::query()->create([
                'tenant_id' => $tenantId,
                'customer_number' => 'CN-SUP-'.Str::upper(Str::random(6)),
                'customer_type' => 'individual',
                'name' => 'Supervisor Customer',
                'code' => 'CUS-SUP-'.Str::upper(Str::random(6)),
                'status' => 'active',
            ]);

            $vehicle = Vehicle::query()->create([
                'tenant_id' => $tenantId,
                'vehicle_number' => 'VN-SUP-'.Str::upper(Str::random(6)),
                'registration_number' => 'REG-SUP-'.Str::upper(Str::random(6)),
                'status' => 'active',
            ]);

            DB::table('vehicle_service_jobs')->insert([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'job_number' => 'JOB-SUP-'.Str::upper(Str::random(6)),
                'vehicle_id' => $vehicle->getKey(),
                'customer_id' => $customer->getKey(),
                'supervisor_employee_id' => $supervisor->id,
                'job_date' => now()->toDateString(),
                'status' => 'draft',
                'type' => 'full_service',
                'row_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $service = app(EmployeeQueryService::class);

            $this->expectException(ConflictHttpException::class);
            $this->expectExceptionMessage('Employee cannot be deleted while assigned as supervisor in service jobs.');

            $service->delete($supervisor, (int) $supervisor->row_version);
        });
    }

    public function test_employee_cannot_be_deleted_when_assigned_to_service_job_lines(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'Service Branch',
                'code' => 'SVC-'.Str::upper(Str::random(4)),
            ]);

            $technician = $this->createEmployee($tenantId, $orgId, 'Tech Sam', 'EMP-TCH-01');

            $customer = Customer::query()->create([
                'tenant_id' => $tenantId,
                'customer_number' => 'CN-SVC-'.Str::upper(Str::random(6)),
                'customer_type' => 'individual',
                'name' => 'Service Customer',
                'code' => 'CUS-SVC-'.Str::upper(Str::random(6)),
                'status' => 'active',
            ]);

            $vehicle = Vehicle::query()->create([
                'tenant_id' => $tenantId,
                'vehicle_number' => 'VN-SVC-'.Str::upper(Str::random(6)),
                'registration_number' => 'REG-SVC-'.Str::upper(Str::random(6)),
                'status' => 'active',
            ]);

            $jobId = DB::table('vehicle_service_jobs')->insertGetId([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'job_number' => 'JOB-'.Str::upper(Str::random(6)),
                'vehicle_id' => $vehicle->getKey(),
                'customer_id' => $customer->getKey(),
                'job_date' => now()->toDateString(),
                'status' => 'draft',
                'type' => 'full_service',
                'row_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $lineId = DB::table('vehicle_service_job_lines')->insertGetId([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'vehicle_service_job_id' => $jobId,
                'line_number' => 1,
                'line_source_type' => 'labor',
                'description' => 'Brake service',
                'quantity' => '1.0000',
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('vehicle_service_line_employees')->insert([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'vehicle_service_job_id' => $jobId,
                'vehicle_service_job_line_id' => $lineId,
                'employee_id' => $technician->id,
                'role_type' => 'technician',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $service = app(EmployeeQueryService::class);

            $this->expectException(ConflictHttpException::class);
            $this->expectExceptionMessage('Employee cannot be deleted while assigned to service job lines.');

            $service->delete($technician, (int) $technician->row_version);
        });
    }

    public function test_employee_cannot_be_deleted_while_assigned_to_a_rotation(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Roster', 'code' => 'ROSTER']);
            $employee = $this->createEmployee($tenantId, $orgId, 'Rotation employee', 'ROT-EMP');
            $roster = app(ShiftRosterService::class);
            $rotation = $roster->createRotation($tenantId, [
                'organization_unit_id' => $orgId, 'code' => 'ROTATION', 'name' => 'Standard rotation',
            ]);
            $roster->assignRotation($tenantId, $employee->id, $rotation->id, '2026-12-14', organizationUnitId: $orgId);

            $this->expectException(ConflictHttpException::class);
            $this->expectExceptionMessage('Employee cannot be deleted while referenced by HR operations.');
            app(EmployeeQueryService::class)->delete($employee, $employee->row_version);
        });
    }

    public function test_each_employee_in_a_swap_or_reallocation_retains_their_profile(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Roster', 'code' => 'ROSTER']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgId];
            $shift = HrShift::query()->create($scope + ['code' => 'DAY', 'name' => 'Day shift', 'start_time' => '08:00:00', 'end_time' => '16:00:00']);
            $requester = $this->createEmployee($tenantId, $orgId, 'Requester', 'SWAP-REQ');
            $peer = $this->createEmployee($tenantId, $orgId, 'Peer', 'SWAP-TAR');
            $absent = $this->createEmployee($tenantId, $orgId, 'Absent employee', 'REAL-ABS');
            $cover = $this->createEmployee($tenantId, $orgId, 'Cover employee', 'REAL-COV');
            HrShiftSwap::query()->create($scope + [
                'requester_employee_id' => $requester->id, 'target_employee_id' => $peer->id,
                'requester_shift_id' => $shift->id, 'target_shift_id' => $shift->id,
                'swap_date' => '2026-11-29', 'target_swap_date' => '2026-11-30',
                'reason' => 'Archived shift swap',
            ]);
            HrShiftReallocation::query()->create($scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id,
                'shift_id' => $shift->id, 'reallocation_date' => '2026-12-14',
            ]);

            $service = app(EmployeeQueryService::class);
            foreach ([$requester, $peer, $absent, $cover] as $employee) {
                try {
                    $service->delete($employee, $employee->row_version);
                    $this->fail('Expected deletion to be blocked for a roster participant.');
                } catch (ConflictHttpException $exception) {
                    $this->assertStringContainsString('referenced by HR operations', $exception->getMessage());
                }
                $this->assertNotSoftDeleted($employee);
            }
        });
    }

    public function test_accrued_leave_balance_prevents_employee_deletion(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Leave office', 'code' => 'LEAVE']);
            $employee = $this->createEmployee($tenantId, $office, 'Worker with accrued leave', 'BALANCE-EMP');
            $type = HrLeaveType::query()->create(['tenant_id' => $tenantId, 'name' => 'Annual leave', 'code' => 'ANNUAL']);
            $employee->leaveBalances()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $office, 'leave_type_id' => $type->id,
                'calendar_year' => 2026, 'accrued_days' => '3.25', 'current_balance' => '3.25',
            ]);

            $this->expectException(ConflictHttpException::class);
            $this->expectExceptionMessage('Employee cannot be deleted while referenced by HR operations.');
            app(EmployeeQueryService::class)->delete($employee, $employee->row_version);
        });
    }

    public function test_unreferenced_employee_can_be_deleted(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'Office Branch',
                'code' => 'OFF-'.Str::upper(Str::random(4)),
            ]);

            $employee = $this->createEmployee($tenantId, $orgId, 'Solo Worker', 'EMP-SOLO-01');
            $service = app(EmployeeQueryService::class);

            $service->delete($employee, (int) $employee->row_version);

            $this->assertSoftDeleted('hr_employees', ['id' => $employee->id]);
        });
    }

    private function createEmployee(int $tenantId, int $orgId, string $name, string $code, ?int $reportingManagerId = null): HrEmployee
    {
        return HrEmployee::query()->create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgId,
            'employee_number' => $code,
            'code' => $code,
            'first_name' => $name,
            'display_name' => $name,
            'reporting_manager_id' => $reportingManagerId,
            'status' => 'active',
            'row_version' => 1,
        ]);
    }

    private function tenant(): int
    {
        $now = now();
        $code = Str::upper(Str::random(6));

        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => $code,
            'name' => 'HR Test Tenant '.$code,
            'slug' => 'hr-test-tenant-'.strtolower($code),
            'status' => 'active',
            'row_version' => 1,
            'status_reason' => 'Testing HR deletion blockers',
            'status_changed_at' => $now,
            'activated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        ActiveTenantSubscriptionFixture::create($tenantId);

        return $tenantId;
    }
}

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
use Modules\Configuration\Models\OrganizationUnitConfigurationValue;
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\DTOs\PunchData;
use Modules\Hr\DTOs\ShiftAssignmentData;
use Modules\Hr\DTOs\ShiftReallocationData;
use Modules\Hr\DTOs\ShiftSwapData;
use Modules\Hr\DTOs\UpdateEmployeeData;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\LeaveDurationType;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Enums\PunchType;
use Modules\Hr\Enums\ShiftAssignmentType;
use Modules\Hr\Enums\ShiftReallocationReason;
use Modules\Hr\Enums\ShiftStatus;
use Modules\Hr\Enums\ShiftSwapStatus;
use Modules\Hr\Models\HrDepartment;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrHoliday;
use Modules\Hr\Models\HrHolidayCalendar;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrLeaveType;
use Modules\Hr\Models\HrShift;
use Modules\Hr\Models\HrShiftAssignment;
use Modules\Hr\Models\HrShiftBreak;
use Modules\Hr\Models\HrShiftRotation;
use Modules\Hr\Models\HrShiftRotationStep;
use Modules\Hr\Models\HrShiftSwap;
use Modules\Hr\Services\AttendanceCalculationEngine;
use Modules\Hr\Services\AttendancePeriodService;
use Modules\Hr\Services\EmployeeUpdateService;
use Modules\Hr\Services\HrAuthorizationService;
use Modules\Hr\Services\ShiftRosterService;
use Modules\Payroll\Services\PayrollAttendanceIntegrationService;
use Modules\User\Models\UserModel;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class ShiftManagementPhase1ATest extends TestCase
{
    use RefreshDatabase;

    public function test_shift_break_window_can_cross_midnight(): void
    {
        $break = new HrShiftBreak(['start_time' => '23:45', 'end_time' => '00:30']);

        $this->assertFalse($break->includesStartTime('23:44:59'));
        $this->assertTrue($break->includesStartTime('23:45:00'));
        $this->assertTrue($break->includesStartTime('00:15:00'));
        $this->assertFalse($break->includesStartTime('00:30:00'));
    }

    public function test_roster_and_shift_list_expose_the_effective_next_day_end(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'roster-clocks@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Night branch', 'code' => 'ROSTER-CLOCKS']);
            $employee = $this->createEmployee($tenantId, $org, 'Night shift employee', 'ROSTER-CLOCKS-EMP');
            $shift = HrShift::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'code' => 'NIGHT-CLOCKS',
                'name' => 'Night shift', 'start_time' => '22:00', 'end_time' => '06:00', 'is_overnight' => false,
            ]);
            foreach (['2026-12-01' => false, '2026-12-02' => true] as $date => $custom) {
                $employee->shiftAssignments()->create([
                    'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'shift_id' => $shift->id,
                    'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => $date,
                    'is_custom_timing' => $custom, 'custom_start_time' => '09:00', 'custom_end_time' => '12:00',
                ]);
            }

            $scope = "tenant_id={$tenantId}&organization_unit_id={$org}";
            $this->getJson("/api/v1/hr/shifts?{$scope}")->assertOk()
                ->assertJsonPath('data.0.is_overnight', false)
                ->assertJsonPath('data.0.ends_next_day', true);
            $this->getJson("/api/v1/hr/roster?{$scope}&start_date=2026-12-01&end_date=2026-12-02")->assertOk()
                ->assertJsonPath('data.0.days.2026-12-01.shift.ends_next_day', true)
                ->assertJsonPath('data.0.days.2026-12-02.shift.ends_next_day', false);
        });
    }

    public function test_extending_employment_dates_rejects_new_overnight_overlaps(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'employment-handoffs@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Employment handoffs', 'code' => 'EMP-HANDOFF']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $night = HrShift::query()->create($scope + ['code' => 'EMP-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $early = HrShift::query()->create($scope + ['code' => 'EMP-EARLY', 'name' => 'Early', 'start_time' => '05:00', 'end_time' => '13:00']);
            $ending = $this->createEmployee($tenantId, $org, 'Last day handoff', 'EMP-END');
            $ending->update(['resigned_date' => '2026-12-10']);
            $joining = $this->createEmployee($tenantId, $org, 'First day handoff', 'EMP-START');
            $joining->update(['joined_date' => '2026-12-11', 'resigned_date' => '2026-12-12']);

            $assignmentPath = '/api/v1/hr/shift-assignments';
            $earlyAssignment = $this->postJson($assignmentPath, $scope + [
                'employee_id' => $ending->id, 'assignment_type' => 'recurring', 'day_of_week' => 5,
                'shift_id' => $early->id, 'start_date' => '2026-12-01',
            ])->assertCreated()->json('data.id');
            $this->postJson($assignmentPath, $scope + [
                'employee_id' => $ending->id, 'assignment_type' => 'specific_date', 'shift_id' => $night->id, 'start_date' => '2026-12-10',
            ])->assertCreated();
            $this->postJson($assignmentPath, $scope + [
                'employee_id' => $joining->id, 'assignment_type' => 'recurring', 'day_of_week' => 4,
                'shift_id' => $night->id, 'start_date' => '2026-12-01',
            ])->assertCreated();
            $this->postJson($assignmentPath, $scope + [
                'employee_id' => $joining->id, 'assignment_type' => 'specific_date', 'shift_id' => $early->id, 'start_date' => '2026-12-11',
            ])->assertCreated();

            $endingPath = "/api/v1/hr/employees/{$ending->id}";
            $joiningPath = "/api/v1/hr/employees/{$joining->id}";
            $version = $scope + ['row_version' => 1];
            $conflict = 'The roster change would overlap a scheduled shift across 2026-12-10 and 2026-12-11.';
            $this->patchJson($endingPath, $version + ['resigned_date' => '2026-12-11', 'display_name' => 'Proposed name'])
                ->assertUnprocessable()->assertJsonPath('errors.resigned_date.0', $conflict);
            $this->patchJson($endingPath, $version + ['resigned_date' => null])->assertUnprocessable()->assertJsonPath('errors.resigned_date.0', $conflict);
            $this->patchJson($joiningPath, $version + ['joined_date' => '2026-12-10'])->assertUnprocessable()->assertJsonPath('errors.joined_date.0', $conflict);
            $this->patchJson($joiningPath, $version + ['joined_date' => null])->assertUnprocessable()->assertJsonPath('errors.joined_date.0', $conflict);
            $ending->refresh();
            $this->assertSame('2026-12-10', $ending->resigned_date->toDateString());
            $this->assertSame('Last day handoff Staff', $ending->display_name);
            $this->assertSame(1, $ending->row_version);
            $this->assertSame('2026-12-11', $joining->refresh()->joined_date->toDateString());
            $this->assertSame(1, $joining->row_version);

            $this->travelTo(now()->setDate(2026, 12, 19));
            $historyCount = $ending->statusHistories()->count();
            $termination = $version + ['resigned_date' => '2026-12-11', 'status' => 'terminated', 'reason' => 'Employment ended'];
            $this->patchJson("{$endingPath}/status", $termination)->assertUnprocessable()->assertJsonPath('errors.resigned_date.0', $conflict);
            $this->assertSame($historyCount, $ending->statusHistories()->count());
            $this->assertSame(EmployeeStatus::Active, $ending->refresh()->status);
            $this->assertSame(1, $ending->row_version);

            $this->patchJson("{$assignmentPath}/{$earlyAssignment}", $scope + [
                'expected_version' => 1, 'is_custom_timing' => true, 'custom_start_time' => '06:00', 'custom_end_time' => '13:00',
            ])->assertOk();
            $this->patchJson("{$endingPath}/status", $termination)->assertOk()->assertJsonPath('data.status', 'terminated')->assertJsonPath('data.row_version', 2);
            $this->assertSame($historyCount + 1, $ending->statusHistories()->count());
            $this->patchJson($joiningPath, $version + ['joined_date' => '2026-12-13', 'resigned_date' => '2026-12-14'])->assertOk()->assertJsonPath('data.row_version', 2);

            $cover = $this->createEmployee($tenantId, $org, 'Employment cover', 'EMP-COVER');
            $absent = $this->createEmployee($tenantId, $org, 'Absent staff', 'EMP-ABSENT');
            $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id,
                'shift_id' => $night->id, 'reallocation_date' => '2027-01-07',
            ])->assertCreated();
            $coverPath = "/api/v1/hr/employees/{$cover->id}";
            $this->patchJson($coverPath, $version + ['resigned_date' => '2027-01-07'])->assertOk()->assertJsonPath('data.row_version', 2);
            $this->postJson($assignmentPath, $scope + [
                'employee_id' => $cover->id, 'assignment_type' => 'recurring', 'day_of_week' => 5,
                'shift_id' => $early->id, 'start_date' => '2027-01-01',
            ])->assertCreated();
            $this->patchJson($coverPath, $scope + ['row_version' => 2, 'resigned_date' => null])->assertUnprocessable()
                ->assertJsonPath('errors.resigned_date.0', 'The roster change would overlap a cover shift across 2027-01-07 and 2027-01-08.');
        });
    }

    public function test_roster_and_assignment_writes_respect_employment_dates(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenant, 'email' => 'employment-roster@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Roster office', 'code' => 'EMP-DATES']);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $employee = $this->createEmployee($tenant, $org, 'Dated employee', 'DATES-EMP');
            $employee->update(['joined_date' => '2026-12-10', 'resigned_date' => '2026-12-14']);
            $future = $this->createEmployee($tenant, $org, 'Future employee', 'FUTURE-EMP');
            $future->update(['joined_date' => '2026-12-20']);
            $shift = HrShift::query()->create($scope + [
                'code' => 'EMP-DATES', 'name' => 'Day shift', 'start_time' => '09:00', 'end_time' => '17:00',
            ]);
            $assignment = $scope + ['employee_id' => $employee->id, 'shift_id' => $shift->id];

            foreach (['2026-12-09', '2026-12-15'] as $outside) {
                $this->postJson('/api/v1/hr/shift-assignments', $assignment + [
                    'assignment_type' => 'specific_date', 'start_date' => $outside,
                ])->assertUnprocessable();
            }
            $this->postJson('/api/v1/hr/shift-assignments', $assignment + [
                'assignment_type' => 'date_range', 'start_date' => '2026-12-13', 'end_date' => '2026-12-16',
            ])->assertUnprocessable();
            $first = $this->postJson('/api/v1/hr/shift-assignments', $assignment + [
                'assignment_type' => 'specific_date', 'start_date' => '2026-12-10',
            ])->assertCreated();
            $firstId = (int) $first->json('data.id');
            $this->patchJson("/api/v1/hr/shift-assignments/{$firstId}", $scope + [
                'start_date' => '2026-12-09', 'expected_version' => 1,
            ])->assertUnprocessable();
            self::assertSame('2026-12-10', HrShiftAssignment::query()->findOrFail($firstId)->start_date->toDateString());

            $lookup = '/api/v1/hr/employees/lookup/service-available?'.http_build_query($scope);
            $this->getJson($lookup.'&at=2026-12-09T12:00:00Z')->assertOk()->assertJsonCount(0, 'data');
            $this->getJson($lookup.'&at=2026-12-14T12:00:00Z')->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $employee->id);

            $rotation = HrShiftRotation::query()->create($scope + [
                'code' => 'EMP-CYCLE', 'name' => 'Continuous rotation', 'cycle_days' => 1, 'status' => 'active',
            ]);
            $rotation->steps()->create(['tenant_id' => $tenant, 'day_sequence' => 1, 'shift_id' => $shift->id]);
            $rotationAssignment = $scope + ['employee_id' => $employee->id, 'shift_rotation_id' => $rotation->id];
            $this->postJson('/api/v1/hr/shift-rotation-assignments', $rotationAssignment + [
                'anchor_date' => '2026-12-15',
            ])->assertUnprocessable();
            $this->postJson('/api/v1/hr/shift-rotation-assignments', $rotationAssignment + [
                'anchor_date' => '2026-12-07', 'end_date' => '2026-12-17',
            ])->assertCreated();
            $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $employee->id, 'cover_employee_id' => $future->id,
                'shift_id' => $shift->id, 'reallocation_date' => '2026-12-12', 'reason_code' => 'sick_cover',
            ])->assertUnprocessable();

            $employee->shiftAssignments()->create($assignment + [
                'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => '2026-12-09',
            ]);
            $filters = http_build_query($scope + ['start_date' => '2026-12-09', 'end_date' => '2026-12-15']);
            $this->getJson('/api/v1/hr/roster?'.$filters)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.employee.id', $employee->id)
                ->assertJsonPath('data.0.days.2026-12-09.source', 'outside_employment')
                ->assertJsonPath('data.0.days.2026-12-09.shift', null)
                ->assertJsonPath('data.0.days.2026-12-10.is_working', true)
                ->assertJsonPath('data.0.days.2026-12-14.is_working', true)
                ->assertJsonPath('data.0.days.2026-12-15.source', 'outside_employment');

            $roster = app(ShiftRosterService::class);
            self::assertSame('outside_employment', $roster->resolveShift($tenant, $employee->id, '2026-12-09')->resolutionSource);
            self::assertSame('outside_employment', $roster->resolveShift($tenant, $employee->id, '2026-12-15')->resolutionSource);
            self::assertTrue($roster->resolveShift($tenant, $employee->id, '2026-12-10')->isWorkingDay);
        });
    }

    public function test_shift_and_rotation_search_is_scoped_and_paginated(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'roster-search@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-SEARCH']);
            $otherOrg = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Branch', 'code' => 'BR-SEARCH']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgId];

            foreach ([
                'shifts' => ['start_time' => '09:00', 'end_time' => '17:00'],
                'shift-rotations' => ['cycle_days' => 5],
            ] as $route => $definition) {
                $url = "/api/v1/hr/{$route}";
                $this->postJson($url, [...$scope, ...$definition, 'code' => 'EARLY', 'name' => 'Amber opening'])->assertCreated();
                $this->postJson($url, [...$scope, ...$definition, 'code' => 'AMBER-LATE', 'name' => 'Evening'])->assertCreated();
                $this->postJson($url, [...$scope, ...$definition, 'organization_unit_id' => $otherOrg, 'code' => 'BRANCH', 'name' => 'Amber branch'])->assertCreated();

                $filters = [...$scope, 'search' => 'amber', 'per_page' => 1];
                $this->getJson($url.'?'.http_build_query($filters))->assertOk()
                    ->assertJsonPath('total', 2)
                    ->assertJsonPath('data.0.code', 'EARLY');
                $this->getJson($url.'?'.http_build_query([...$filters, 'page' => 2]))->assertOk()
                    ->assertJsonPath('data.0.code', 'AMBER-LATE');
            }
        });
    }

    public function test_shift_soft_delete_unique_code_validation_partial_patch_occ_and_swap_fk_guard(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'shift-admin-'.Str::lower(Str::random(6)).'@example.test',
            ]);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-SH1']);

            // Invalid time format rejected
            $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'BAD-TIME',
                'name' => 'Bad Time',
                'start_time' => '25:99',
                'end_time' => '17:00',
            ])->assertStatus(422);

            // half_day_threshold_minutes > full_day_threshold_minutes rejected
            $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'BAD-THRESH',
                'name' => 'Bad Threshold',
                'start_time' => '09:00',
                'end_time' => '17:00',
                'half_day_threshold_minutes' => 500,
                'full_day_threshold_minutes' => 480,
            ])->assertStatus(422);

            // auto_deduct_break = true with 0 minutes rejected
            $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'BAD-DEDUCT',
                'name' => 'Bad Deduct',
                'start_time' => '09:00',
                'end_time' => '17:00',
                'auto_deduct_break' => true,
                'auto_deduct_break_minutes' => 0,
            ])->assertStatus(422);

            // Create valid shift
            $createRes = $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'SH-REUSE',
                'name' => 'Original Shift',
                'start_time' => '08:30',
                'end_time' => '17:30',
                'grace_in_minutes' => 10,
            ])->assertStatus(201);
            $shiftId = (int) $createRes->json('data.id');

            // Duplicate active code rejected
            $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'SH-REUSE',
                'name' => 'Duplicate Active',
                'start_time' => '09:00',
                'end_time' => '18:00',
            ])->assertStatus(422);

            // PATCH without expected_version -> 422
            $this->patchJson("/api/v1/hr/shifts/{$shiftId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'name' => 'Missing OCC',
            ])->assertStatus(422);

            // PATCH with stale expected_version -> 409
            $this->patchJson("/api/v1/hr/shifts/{$shiftId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 99,
                'name' => 'Stale OCC',
            ])->assertStatus(409);

            // PATCH partial update with valid expected_version -> preserves existing fields
            $this->patchJson("/api/v1/hr/shifts/{$shiftId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'name' => 'Patched Shift Name',
            ])->assertStatus(200)
                ->assertJsonPath('data.name', 'Patched Shift Name')
                ->assertJsonPath('data.code', 'SH-REUSE')
                ->assertJsonPath('data.grace_in_minutes', 10)
                ->assertJsonPath('data.row_version', 2);

            $breakData = [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'name' => 'Lunch',
                'duration_minutes' => 30,
            ];
            $breaksUrl = "/api/v1/hr/shifts/{$shiftId}/breaks";
            $breakId = (int) $this->postJson($breaksUrl, $breakData)->assertCreated()->json('data.id');

            // Soft-delete shift and reuse code
            $this->deleteJson("/api/v1/hr/shifts/{$shiftId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
            ])->assertStatus(204);

            $this->getJson("{$breaksUrl}/{$breakId}?tenant_id={$tenantId}&organization_unit_id={$orgId}")->assertNotFound();
            $this->postJson($breaksUrl, $breakData)->assertNotFound();
            $this->patchJson("{$breaksUrl}/{$breakId}", [...$breakData, 'expected_version' => 1])->assertNotFound();
            $this->deleteJson("{$breaksUrl}/{$breakId}", [...$breakData, 'expected_version' => 1])->assertNotFound();
            $this->assertSame('Lunch', HrShiftBreak::query()->findOrFail($breakId)->name);

            $reusedRes = $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'SH-REUSE',
                'name' => 'Reused Code Shift',
                'start_time' => '09:00',
                'end_time' => '17:00',
            ])->assertStatus(201);
            $reusedId = (int) $reusedRes->json('data.id');

            // Shift referenced by hr_shift_swaps cannot be deleted
            $empA = $this->createEmployee($tenantId, $orgId, 'Swapper A', 'EMP-FK-A', $userId);
            $empB = $this->createEmployee($tenantId, $orgId, 'Swapper B', 'EMP-FK-B');
            $otherShiftRes = $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'SH-OTHER',
                'name' => 'Other Shift',
                'start_time' => '13:00',
                'end_time' => '21:00',
            ])->assertStatus(201);
            $otherShiftId = (int) $otherShiftRes->json('data.id');

            $this->postJson('/api/v1/hr/shift-assignments', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empA->id,
                'shift_id' => $reusedId,
                'assignment_type' => ShiftAssignmentType::SpecificDate->value,
                'start_date' => '2026-12-01',
            ])->assertStatus(201);

            $this->postJson('/api/v1/hr/shift-assignments', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empB->id,
                'shift_id' => $otherShiftId,
                'assignment_type' => ShiftAssignmentType::SpecificDate->value,
                'start_date' => '2026-12-02',
            ])->assertStatus(201);

            $this->postJson('/api/v1/hr/shift-swaps', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'requester_employee_id' => $empA->id,
                'target_employee_id' => $empB->id,
                'swap_date' => '2026-12-01',
                'target_swap_date' => '2026-12-02',
                'reason' => 'Personal',
            ])->assertStatus(201);

            $this->deleteJson("/api/v1/hr/shifts/{$otherShiftId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
            ])->assertStatus(422);
        });
    }

    public function test_shift_breaks_crud_occ_and_attendance_engine_integration(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'breaks-'.Str::lower(Str::random(6)).'@example.test',
            ]);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-BRK']);
            $otherOrg = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Branch', 'code' => 'BR-BRK']);
            $emp = $this->createEmployee($tenantId, $orgId, 'Break Tester', 'EMP-BRK-1');

            $shiftRes = $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'code' => 'BRK-SHIFT',
                'name' => 'Break Shift',
                'start_time' => '09:00',
                'end_time' => '17:30',
                'is_break_paid' => false,
                'auto_deduct_threshold_minutes' => 300,
            ])->assertStatus(201);
            $shiftId = (int) $shiftRes->json('data.id');

            $this->postJson("/api/v1/hr/shifts/{$shiftId}/breaks", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $otherOrg,
                'name' => 'Branch Meal',
                'break_type' => 'meal',
                'duration_minutes' => 45,
            ])->assertCreated();

            // Create paid meal break and mandatory unpaid rest break via API
            $mealRes = $this->postJson("/api/v1/hr/shifts/{$shiftId}/breaks", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'name' => 'Lunch Meal',
                'break_type' => 'meal',
                'start_time' => '12:30',
                'end_time' => '13:00',
                'duration_minutes' => 30,
                'is_paid' => true,
                'is_mandatory' => false,
            ])->assertStatus(201);
            $mealBreakId = (int) $mealRes->json('data.id');

            $this->getJson("/api/v1/hr/shifts/{$shiftId}?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertOk()
                ->assertJsonCount(1, 'data.breaks')
                ->assertJsonPath('data.breaks.0.id', $mealBreakId);
            $this->getJson("/api/v1/hr/shifts?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertOk()
                ->assertJsonCount(1, 'data.0.breaks')
                ->assertJsonPath('data.0.breaks.0.id', $mealBreakId);

            $this->getJson("/api/v1/hr/shifts/{$shiftId}/breaks?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertStatus(200)
                ->assertJsonCount(1, 'data');

            $this->getJson("/api/v1/hr/shifts/{$shiftId}/breaks/{$mealBreakId}?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertStatus(200)
                ->assertJsonPath('data.name', 'Lunch Meal');

            // OCC conflict and valid update
            $this->patchJson("/api/v1/hr/shifts/{$shiftId}/breaks/{$mealBreakId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 99,
                'name' => 'Stale',
            ])->assertStatus(409);

            $this->patchJson("/api/v1/hr/shifts/{$shiftId}/breaks/{$mealBreakId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'name' => 'Paid Lunch Break',
            ])->assertStatus(200)
                ->assertJsonPath('data.name', 'Paid Lunch Break')
                ->assertJsonPath('data.row_version', 2);

            $this->postJson("/api/v1/hr/shifts/{$shiftId}/breaks", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'name' => 'Unpaid Afternoon Meal',
                'break_type' => 'meal',
                'start_time' => '15:30',
                'end_time' => '16:00',
                'duration_minutes' => 15,
                'is_paid' => false,
                'is_mandatory' => false,
            ])->assertCreated();

            // Verify two meal breaks on the same shift receive their scheduled paid and unpaid treatment.
            $this->postJson('/api/v1/hr/shift-assignments', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $emp->id,
                'shift_id' => $shiftId,
                'assignment_type' => ShiftAssignmentType::SpecificDate->value,
                'start_date' => '2026-12-03',
            ])->assertStatus(201);

            $engine = app(AttendanceCalculationEngine::class);
            $engine->recordPunch($tenantId, new PunchData(employeeId: (int) $emp->id, punchType: PunchType::In, punchTime: '2026-12-03 09:00:00'));
            $engine->recordPunch($tenantId, new PunchData(employeeId: (int) $emp->id, punchType: PunchType::MealOut, punchTime: '2026-12-03 12:30:00'));
            $engine->recordPunch($tenantId, new PunchData(employeeId: (int) $emp->id, punchType: PunchType::MealIn, punchTime: '2026-12-03 13:00:00'));
            $engine->recordPunch($tenantId, new PunchData(employeeId: (int) $emp->id, punchType: PunchType::MealOut, punchTime: '2026-12-03 15:30:00'));
            $engine->recordPunch($tenantId, new PunchData(employeeId: (int) $emp->id, punchType: PunchType::MealIn, punchTime: '2026-12-03 15:45:00'));
            $engine->recordPunch($tenantId, new PunchData(employeeId: (int) $emp->id, punchType: PunchType::Out, punchTime: '2026-12-03 17:30:00'));

            $record = $emp->attendanceRecords()->whereDate('attendance_date', '2026-12-03')->firstOrFail();
            $this->assertSame(45, (int) $record->total_break_minutes);
            $this->assertSame(15, (int) $record->unpaid_break_minutes);
            $this->assertSame(495, (int) $record->total_worked_minutes);

            // Delete meal break and add mandatory unpaid 30-min break, test unpunched auto-deduction
            $this->deleteJson("/api/v1/hr/shifts/{$shiftId}/breaks/{$mealBreakId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
            ])->assertStatus(204);

            HrShiftBreak::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'shift_id' => $shiftId,
                'name' => 'Mandatory Unpaid Break',
                'break_type' => 'rest',
                'duration_minutes' => 30,
                'is_paid' => false,
                'is_mandatory' => true,
            ]);

            $this->postJson('/api/v1/hr/shift-assignments', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $emp->id,
                'shift_id' => $shiftId,
                'assignment_type' => ShiftAssignmentType::SpecificDate->value,
                'start_date' => '2026-12-04',
            ])->assertStatus(201);

            $engine->recordPunch($tenantId, new PunchData(employeeId: (int) $emp->id, punchType: PunchType::In, punchTime: '2026-12-04 09:00:00'));
            $engine->recordPunch($tenantId, new PunchData(employeeId: (int) $emp->id, punchType: PunchType::Out, punchTime: '2026-12-04 17:30:00'));

            $record2 = $emp->attendanceRecords()->whereDate('attendance_date', '2026-12-04')->firstOrFail();
            $this->assertSame(30, (int) $record2->total_break_minutes);
            $this->assertSame(30, (int) $record2->unpaid_break_minutes);
            $this->assertSame(480, (int) $record2->total_worked_minutes);
        });
    }

    public function test_shift_swap_ownership_authorization_and_business_rules(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userAId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'emp-a-'.Str::lower(Str::random(6)).'@example.test',
            ]);
            $userBId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'emp-b-'.Str::lower(Str::random(6)).'@example.test',
            ]);
            $managerUserId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'mgr-'.Str::lower(Str::random(6)).'@example.test',
            ]);
            $viewerId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'swap-viewer@example.test']);

            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-SWP']);
            $empA = $this->createEmployee($tenantId, $orgId, 'Emp A', 'EMP-SWP-A', $userAId);
            $empB = $this->createEmployee($tenantId, $orgId, 'Emp B', 'EMP-SWP-B', $userBId);
            $otherOrgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Other branch', 'code' => 'OTHER-SWP']);
            $this->createEmployee($tenantId, $otherOrgId, 'Other branch employee', 'EMP-SWP-OTHER');
            $scope = "tenant_id={$tenantId}&organization_unit_id={$orgId}";

            // Mock PermissionCheckerInterface: userA & userB do NOT have MANAGE_SHIFTS, manager DOES
            $checker = new class($managerUserId) implements PermissionCheckerInterface
            {
                public function __construct(private readonly int $managerId) {}

                public function allows(int $userId, int $tenantId, string $permission): bool
                {
                    if ($permission === HrAuthorizationService::MANAGE_SHIFTS) {
                        return $userId === $this->managerId;
                    }

                    return true;
                }
            };
            $this->app->instance(PermissionCheckerInterface::class, $checker);

            $shiftA = HrShift::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'SWP-A',
                'name' => 'Shift A',
                'start_time' => '08:00:00',
                'end_time' => '16:00:00',
                'status' => ShiftStatus::Active,
            ]);
            $shiftB = HrShift::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'SWP-B',
                'name' => 'Shift B',
                'start_time' => '14:00:00',
                'end_time' => '22:00:00',
                'status' => ShiftStatus::Active,
            ]);

            HrShiftAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empA->id,
                'shift_id' => $shiftA->id,
                'assignment_type' => ShiftAssignmentType::SpecificDate,
                'start_date' => '2026-12-10',
            ]);
            HrShiftAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empB->id,
                'shift_id' => $shiftB->id,
                'assignment_type' => ShiftAssignmentType::SpecificDate,
                'start_date' => '2026-12-11',
            ]);

            // userA cannot request swap on behalf of empB -> 403
            $this->actingAs(UserModel::query()->findOrFail($userAId));
            $this->postJson('/api/v1/hr/shift-swaps', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'requester_employee_id' => $empB->id,
                'target_employee_id' => $empA->id,
                'swap_date' => '2026-12-11',
                'target_swap_date' => '2026-12-10',
                'reason' => 'Unauthorized',
            ])->assertStatus(403);

            // userA cannot swap on a rest day (null shift) -> 422
            $this->postJson('/api/v1/hr/shift-swaps', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'requester_employee_id' => $empA->id,
                'target_employee_id' => $empB->id,
                'swap_date' => '2026-12-12',
                'target_swap_date' => '2026-12-11',
                'reason' => 'Rest day swap',
            ])->assertStatus(422);

            // userA creates valid swap -> 201
            $swapRes = $this->postJson('/api/v1/hr/shift-swaps', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'requester_employee_id' => $empA->id,
                'target_employee_id' => $empB->id,
                'swap_date' => '2026-12-10',
                'target_swap_date' => '2026-12-11',
                'reason' => 'Valid swap',
            ])->assertStatus(201);
            $swapId = (int) $swapRes->json('data.id');

            // Duplicate pending swap for same employee & date rejected -> 422
            $this->postJson('/api/v1/hr/shift-swaps', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'requester_employee_id' => $empA->id,
                'target_employee_id' => $empB->id,
                'swap_date' => '2026-12-10',
                'target_swap_date' => '2026-12-11',
                'reason' => 'Duplicate swap',
            ])->assertStatus(422);

            // List swaps (verifies requesterEmployee eager-load fix) and showSwap
            $this->getJson("/api/v1/hr/shift-swaps?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertStatus(200)
                ->assertJsonPath('data.0.requester_employee.id', $empA->id)
                ->assertJsonPath('can_request_swap', true)
                ->assertJsonPath('data.0.actions', ['respond' => false, 'review' => false, 'withdraw' => true]);

            $this->getJson("/api/v1/hr/shift-swaps/{$swapId}?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertStatus(200)
                ->assertJsonPath('data.id', $swapId);

            $this->getJson("/api/v1/hr/shift-swaps/participants?{$scope}&requester_only=1")
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $empA->id)
                ->assertJsonMissingPath('data.0.user_id')->assertJsonMissingPath('data.0.email');
            $this->getJson("/api/v1/hr/shift-swaps/participants?{$scope}&search=EMP-SWP")
                ->assertOk()->assertJsonCount(2, 'data');

            $this->actingAs(UserModel::query()->findOrFail($viewerId));
            $this->getJson("/api/v1/hr/shift-swaps?{$scope}")->assertOk()
                ->assertJsonPath('can_request_swap', false)
                ->assertJsonPath('data.0.actions', ['respond' => false, 'review' => false, 'withdraw' => false]);
            $this->getJson("/api/v1/hr/shift-swaps/participants?{$scope}&requester_only=1")
                ->assertOk()->assertJsonCount(0, 'data');

            // userA cannot peer-action for empB -> 403
            $this->actingAs(UserModel::query()->findOrFail($userAId));
            $this->patchJson("/api/v1/hr/shift-swaps/{$swapId}/peer-action", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'peer_employee_id' => $empB->id,
                'accept' => true,
            ])->assertStatus(403);

            // userB can peer-action -> 200
            $this->actingAs(UserModel::query()->findOrFail($userBId));
            $this->getJson("/api/v1/hr/shift-swaps/{$swapId}?{$scope}")->assertOk()
                ->assertJsonPath('data.actions', ['respond' => true, 'review' => false, 'withdraw' => false]);
            $this->patchJson("/api/v1/hr/shift-swaps/{$swapId}/peer-action", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'peer_employee_id' => $empB->id,
                'accept' => true,
            ])->assertStatus(200)
                ->assertJsonPath('data.status', ShiftSwapStatus::PeerAccepted->value);

            $this->actingAs(UserModel::query()->findOrFail($managerUserId));
            $this->getJson("/api/v1/hr/shift-swaps/{$swapId}?{$scope}")->assertOk()
                ->assertJsonPath('data.actions', ['respond' => false, 'review' => true, 'withdraw' => true]);

            // userB cannot cancel userA's swap -> 403; userA can cancel with OCC -> 200
            $this->actingAs(UserModel::query()->findOrFail($userBId));
            $this->patchJson("/api/v1/hr/shift-swaps/{$swapId}/cancel", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
            ])->assertStatus(403);

            $this->actingAs(UserModel::query()->findOrFail($userAId));
            $this->patchJson("/api/v1/hr/shift-swaps/{$swapId}/cancel", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
            ])->assertStatus(200)
                ->assertJsonPath('data.status', ShiftSwapStatus::Cancelled->value);
        });
    }

    public function test_swap_preserves_the_agreed_hours_and_rejects_changed_assignments(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'swap-hours@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Roster', 'code' => 'SWAP-HOURS']);
            $requester = $this->createEmployee($tenantId, $org, 'Requester', 'SWAP-HOURS-A');
            $peer = $this->createEmployee($tenantId, $org, 'Peer', 'SWAP-HOURS-B');
            $cover = $this->createEmployee($tenantId, $org, 'Backup', 'SWAP-HOURS-C');
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $template = HrShift::query()->create($scope + [
                'code' => 'SHARED-SWAP', 'name' => 'Shared template', 'start_time' => '08:00', 'end_time' => '16:00',
            ]);
            $assignment = $scope + [
                'shift_id' => $template->id, 'assignment_type' => ShiftAssignmentType::SpecificDate, 'is_custom_timing' => true,
            ];
            $requester->shiftAssignments()->create($assignment + [
                'start_date' => '2026-12-10', 'custom_start_time' => '11:15', 'custom_end_time' => '17:15',
            ]);
            $peerAssignment = $peer->shiftAssignments()->create($assignment + [
                'start_date' => '2026-12-11', 'custom_start_time' => '22:30:25', 'custom_end_time' => '06:00:30',
            ]);

            $requested = $this->postJson('/api/v1/hr/shift-swaps', $scope + [
                'requester_employee_id' => $requester->id, 'target_employee_id' => $peer->id, 'reason' => 'Exchange coverage',
                'swap_date' => '2026-12-10', 'target_swap_date' => '2026-12-11',
            ])->assertCreated();
            $swapPath = '/api/v1/hr/shift-swaps/'.$requested->json('data.id');
            $this->patchJson($swapPath.'/peer-action', $scope + [
                'peer_employee_id' => $peer->id, 'accept' => true, 'expected_version' => 1,
            ])->assertOk();
            $approval = $scope + ['approve' => true, 'expected_version' => 2, 'notes' => 'Hours agreed'];

            $peerAssignment->update(['custom_end_time' => '07:30:30']);
            $this->patchJson($swapPath.'/manager-action', $approval)->assertUnprocessable();
            $this->getJson($swapPath.'?'.http_build_query($scope))->assertOk()
                ->assertJsonPath('data.status', ShiftSwapStatus::PeerAccepted->value)
                ->assertJsonPath('data.row_version', 2)
                ->assertJsonPath('data.schedule.target_end_time', '06:00:30');

            $peerAssignment->update(['custom_end_time' => '06:00:30']);
            $neighbor = $requester->shiftAssignments()->create($assignment + [
                'start_date' => '2026-12-11', 'custom_start_time' => '05:00', 'custom_end_time' => '09:00',
            ]);
            $this->patchJson($swapPath.'/manager-action', $approval)->assertUnprocessable()
                ->assertJsonPath('message', 'The incoming shift overlaps an existing shift on an adjacent date.');
            $neighbor->update(['custom_start_time' => '06:00:30']);
            $this->patchJson($swapPath.'/manager-action', $approval)->assertOk()
                ->assertJsonPath('data.status', ShiftSwapStatus::ManagerApproved->value);

            $this->patchJson('/api/v1/hr/shift-assignments/'.$neighbor->id, $scope + [
                'expected_version' => 1, 'custom_start_time' => '06:00:29',
            ])->assertUnprocessable()->assertJsonPath('errors.schedule.0', 'The roster change would overlap a shift swap across 2026-12-10 and 2026-12-11.');

            foreach ([[$requester->id, $cover->id, '2026-12-10'], [$cover->id, $peer->id, '2026-12-11']] as [$absentId, $coverId, $date]) {
                $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                    'absent_employee_id' => $absentId, 'cover_employee_id' => $coverId,
                    'shift_id' => $template->id, 'reallocation_date' => $date,
                ])->assertUnprocessable()->assertJsonPath('message', 'A participant has an approved shift swap on the reallocation date.');
            }

            $this->patchJson('/api/v1/hr/shifts/'.$template->id, $scope + [
                'expected_version' => 1, 'start_time' => '09:00', 'end_time' => '18:00',
            ])->assertOk()->assertJsonPath('data.row_version', 2);
            $peerAssignment->update(['custom_end_time' => '08:30:30']);
            $roster = app(ShiftRosterService::class);
            $batch = $roster->resolveRosterBatch($tenantId, [$requester->id, $peer->id], '2026-12-10', '2026-12-11');
            foreach ([
                [$requester->id, '2026-12-10', '22:30:25', '06:00:30', true],
                [$peer->id, '2026-12-11', '11:15:00', '17:15:00', false],
            ] as [$employeeId, $day, $start, $end, $overnight]) {
                foreach ([$roster->resolveShift($tenantId, $employeeId, $day), $batch[$employeeId][$day]] as $resolved) {
                    self::assertSame('swap', $resolved->resolutionSource);
                    self::assertSame($start, $resolved->startTime);
                    self::assertSame($end, $resolved->endTime);
                    self::assertSame($overnight, $resolved->isOvernight);
                }
            }

            HrShiftSwap::query()->create($scope + [
                'requester_employee_id' => $requester->id, 'target_employee_id' => $peer->id,
                'requester_shift_id' => $template->id, 'target_shift_id' => $template->id,
                'swap_date' => '2026-12-14', 'target_swap_date' => '2026-12-15',
                'reason' => 'Earlier approval', 'status' => ShiftSwapStatus::ManagerApproved,
            ]);
            $legacy = $roster->resolveShift($tenantId, $peer->id, '2026-12-15');
            $legacyBatch = $roster->resolveRosterBatch($tenantId, [$peer->id], '2026-12-15', '2026-12-15');
            self::assertSame('swap', $legacy->resolutionSource);
            self::assertSame('09:00:00', $legacy->hours()?->startTime);
            self::assertSame($legacy->startTime, $legacyBatch[$peer->id]['2026-12-15']->startTime);
        });
    }

    public function test_cover_rejects_overlapping_shifts_and_cannot_be_offered_for_swap(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'cover-hours@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Cover roster', 'code' => 'COVER-HOURS']);
            $absent = $this->createEmployee($tenantId, $org, 'Absent', 'COVER-HOURS-A');
            $cover = $this->createEmployee($tenantId, $org, 'Cover', 'COVER-HOURS-B');
            $peer = $this->createEmployee($tenantId, $org, 'Peer', 'COVER-HOURS-C');
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $night = HrShift::query()->create($scope + [
                'code' => 'COVER-NIGHT', 'name' => 'Night shift', 'start_time' => '22:00', 'end_time' => '06:00',
            ]);
            $early = HrShift::query()->create($scope + [
                'code' => 'COVER-EARLY', 'name' => 'Early shift', 'start_time' => '05:00', 'end_time' => '13:00',
            ]);
            $neighbor = $cover->shiftAssignments()->create($scope + [
                'shift_id' => $early->id, 'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => '2026-12-11',
            ]);
            $peer->shiftAssignments()->create($scope + [
                'shift_id' => $early->id, 'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => '2026-12-12',
            ]);

            $reallocationPath = '/api/v1/hr/shift-reallocations';
            $coverRequest = $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id,
                'shift_id' => $night->id, 'reallocation_date' => '2026-12-10',
            ];
            $this->postJson($reallocationPath, $coverRequest)->assertUnprocessable()
                ->assertJsonPath('message', 'The cover shift overlaps an existing shift on an adjacent date.');
            $this->getJson($reallocationPath.'?'.http_build_query($scope))->assertOk()->assertJsonCount(0, 'data');

            $neighbor->update(['is_custom_timing' => true, 'custom_start_time' => '06:00', 'custom_end_time' => '13:00']);
            $this->postJson($reallocationPath, $coverRequest)->assertCreated()->assertJsonPath('data.row_version', 1);
            $this->postJson('/api/v1/hr/shift-swaps', $scope + [
                'requester_employee_id' => $cover->id, 'target_employee_id' => $peer->id, 'reason' => 'Exchange coverage',
                'swap_date' => '2026-12-10', 'target_swap_date' => '2026-12-12',
            ])->assertUnprocessable()->assertJsonPath('message', 'A shift assigned as cover must be changed through the cover reallocation.');
        });
    }

    public function test_roster_and_staffing_lists_flag_approved_arrangements_outside_employment(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'staffing-review@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Staffing review', 'code' => 'STAFFING-REVIEW']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $night = HrShift::query()->create($scope + ['code' => 'REVIEW-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $day = HrShift::query()->create($scope + ['code' => 'REVIEW-DAY', 'name' => 'Day shift', 'start_time' => '08:00', 'end_time' => '16:00']);
            $absent = $this->createEmployee($tenantId, $org, 'Absent staff', 'REVIEW-ABSENT');
            $cover = $this->createEmployee($tenantId, $org, 'Cover staff', 'REVIEW-COVER');
            $requested = $this->createEmployee($tenantId, $org, 'Swap requester', 'REVIEW-REQUESTER');
            $target = $this->createEmployee($tenantId, $org, 'Swap target', 'REVIEW-TARGET');

            $coverId = $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id,
                'shift_id' => $night->id, 'reallocation_date' => '2027-01-07',
            ])->assertCreated()->json('data.id');
            foreach ([[$requested, $day, '2027-01-14'], [$target, $night, '2027-01-21']] as [$employee, $shift, $date]) {
                $this->postJson('/api/v1/hr/shift-assignments', $scope + [
                    'employee_id' => $employee->id, 'shift_id' => $shift->id, 'assignment_type' => 'specific_date', 'start_date' => $date,
                ])->assertCreated();
            }
            $service = app(ShiftRosterService::class);
            $swap = $service->requestSwap($tenantId, new ShiftSwapData(
                requesterEmployeeId: $requested->id, targetEmployeeId: $target->id,
                swapDate: '2027-01-14', targetSwapDate: '2027-01-21', reason: 'Staffing review fixture', organizationUnitId: $org,
            ));
            $swap = $service->managerActionSwap($service->peerActionSwap($swap, $target->id, true), $userId, true);
            $approvedVersion = $swap->row_version;

            $coverPath = "/api/v1/hr/shift-reallocations/{$coverId}?".http_build_query($scope);
            $swapPath = "/api/v1/hr/shift-swaps/{$swap->id}?".http_build_query($scope);
            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', []);
            $this->getJson($swapPath)->assertOk()->assertJsonPath('data.staffing_issues', []);
            $this->patchJson("/api/v1/hr/employees/{$cover->id}", $scope + ['row_version' => 1, 'resigned_date' => '2027-01-07'])->assertOk();
            $this->patchJson("/api/v1/hr/employees/{$requested->id}", $scope + ['row_version' => 1, 'resigned_date' => '2027-01-14'])->assertOk();

            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', ['cover_outside_employment'])
                ->assertJsonMissingPath('data.cover_employee.resigned_date');
            $this->getJson('/api/v1/hr/shift-reallocations?'.http_build_query($scope))->assertOk()
                ->assertJsonPath('data.0.staffing_issues', ['cover_outside_employment']);
            $this->getJson($swapPath)->assertOk()->assertJsonPath('data.staffing_issues', ['requester_outside_employment'])
                ->assertJsonPath('data.status', 'manager_approved')->assertJsonMissingPath('data.requester_employee.resigned_date');
            $this->getJson('/api/v1/hr/shift-swaps?'.http_build_query($scope))->assertOk()
                ->assertJsonPath('data.0.staffing_issues', ['requester_outside_employment']);

            foreach ([[$absent->id, '2027-01-07', 'cover_outside_employment'], [$cover->id, '2027-01-07', 'cover_outside_employment'],
                [$target->id, '2027-01-21', 'requester_outside_employment']] as [$employeeId, $date, $issue]) {
                $query = http_build_query($scope + ['employee_ids' => [$employeeId], 'start_date' => $date, 'end_date' => $date]);
                $this->getJson('/api/v1/hr/roster?'.$query)->assertOk()->assertJsonPath("data.0.days.{$date}.staffing_issues", [$issue]);
            }

            $this->patchJson("/api/v1/hr/employees/{$cover->id}", $scope + ['row_version' => 2, 'resigned_date' => '2027-01-06'])->assertOk();
            $query = http_build_query($scope + ['employee_ids' => [$absent->id], 'start_date' => '2027-01-07', 'end_date' => '2027-01-07']);
            $this->getJson('/api/v1/hr/roster?'.$query)->assertOk()->assertJsonPath('data.0.days.2027-01-07.staffing_issues', ['cover_outside_employment'])
                ->assertJsonPath('data.0.days.2027-01-07.source', 'reallocation_absent');
            $this->patchJson("/api/v1/hr/shift-reallocations/{$coverId}", $scope + ['expected_version' => 1, 'cover_employee_id' => $target->id])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', []);
            $this->getJson('/api/v1/hr/roster?'.$query)->assertOk()->assertJsonPath('data.0.days.2027-01-07.staffing_issues', []);
            $this->assertSame(ShiftSwapStatus::ManagerApproved, $swap->refresh()->status);
            $this->assertSame($approvedVersion, $swap->row_version);

            $this->travelTo(now()->setDate(2027, 1, 18));
            $reverse = "/api/v1/hr/shift-swaps/{$swap->id}/reversal";
            $this->postJson($reverse, $scope + ['expected_version' => $approvedVersion, 'reason' => 'Restore the peer’s future shift'])
                ->assertCreated()->assertJsonPath('data.status', 'manager_approved')
                ->assertJsonPath('data.reversal.requester_restored', false)->assertJsonPath('data.reversal.target_restored', true);
            $this->assertSame('swap', $service->resolveShift($tenantId, $requested->id, '2027-01-14')->resolutionSource);
            $this->assertSame('specific_date', $service->resolveShift($tenantId, $target->id, '2027-01-21')->resolutionSource);
            $this->getJson('/api/v1/hr/roster?'.http_build_query($scope + [
                'employee_ids' => [$target->id], 'start_date' => '2027-01-21', 'end_date' => '2027-01-21',
            ]))->assertOk()->assertJsonPath('data.0.days.2027-01-21.staffing_issues', []);
        });
    }

    public function test_roster_flags_leave_approved_after_cover_and_swaps_are_arranged(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 3));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'staffing-leave@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Leave review', 'code' => 'STAFFING-LEAVE']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $night = HrShift::query()->create($scope + ['code' => 'LEAVE-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $untilMidnight = HrShift::query()->create($scope + ['code' => 'LEAVE-MIDNIGHT', 'name' => 'Until midnight', 'start_time' => '20:00', 'end_time' => '00:00']);
            $day = HrShift::query()->create($scope + ['code' => 'LEAVE-DAY', 'name' => 'Day shift', 'start_time' => '08:00', 'end_time' => '16:00']);
            $type = HrLeaveType::query()->create($scope + ['code' => 'STAFFING-UNPAID', 'name' => 'Unpaid', 'is_paid' => false]);
            $absent = $this->createEmployee($tenantId, $org, 'Absent staff', 'LEAVE-ABSENT');
            $cover = $this->createEmployee($tenantId, $org, 'Cover staff', 'LEAVE-COVER', $userId);
            $requester = $this->createEmployee($tenantId, $org, 'Swap requester', 'LEAVE-REQUESTER');
            $target = $this->createEmployee($tenantId, $org, 'Swap peer', 'LEAVE-TARGET');

            foreach ([[$requester, $untilMidnight, '2027-01-14'], [$requester, $day, '2027-01-15'],
                [$target, $night, '2027-01-21'], [$target, $day, '2027-01-22']] as [$employee, $shift, $date]) {
                $this->postJson('/api/v1/hr/shift-assignments', $scope + [
                    'employee_id' => $employee->id, 'shift_id' => $shift->id, 'assignment_type' => 'specific_date', 'start_date' => $date,
                ])->assertCreated();
            }
            $coverId = $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id,
                'shift_id' => $night->id, 'reallocation_date' => '2027-01-07',
            ])->assertCreated()->json('data.id');
            $service = app(ShiftRosterService::class);
            $swap = $service->requestSwap($tenantId, new ShiftSwapData(
                requesterEmployeeId: $requester->id, targetEmployeeId: $target->id,
                swapDate: '2027-01-14', targetSwapDate: '2027-01-21', reason: 'Approved before leave', organizationUnitId: $org,
            ));
            $swap = $service->managerActionSwap($service->peerActionSwap($swap, $target->id, true), $userId, true);
            $coverPath = "/api/v1/hr/shift-reallocations/{$coverId}?".http_build_query($scope);
            $swapPath = "/api/v1/hr/shift-swaps/{$swap->id}?".http_build_query($scope);

            foreach ([[$cover, '2027-01-07'], [$requester, '2027-01-15'], [$target, '2027-01-22']] as [$employee, $date]) {
                $id = $this->postJson('/api/v1/hr/leave-requests', $scope + [
                    'employee_id' => $employee->id, 'leave_type_id' => $type->id,
                    'start_date' => $date, 'end_date' => $date, 'reason' => 'Staffing test leave',
                ])->assertCreated()->json('data.id');
                if ($employee->is($cover)) {
                    $coverLeaveId = $id;
                    $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', []);
                }
                $this->patchJson("/api/v1/hr/leave-requests/{$id}/action", $scope + [
                    'expected_version' => 1, 'approve' => true,
                ])->assertOk();
            }

            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', ['cover_unavailable'])
                ->assertJsonMissing(['reason' => 'Staffing test leave']);
            $this->getJson($swapPath)->assertOk()->assertJsonPath('data.staffing_issues', ['requester_unavailable'])
                ->assertJsonPath('data.status', 'manager_approved')->assertJsonPath('data.row_version', $swap->row_version);
            foreach ([[$absent, '2027-01-07', 'cover_unavailable'], [$target, '2027-01-21', 'requester_unavailable']] as [$employee, $date, $warning]) {
                $query = http_build_query($scope + ['employee_ids' => [$employee->id], 'start_date' => $date, 'end_date' => $date]);
                $this->getJson('/api/v1/hr/roster?'.$query)->assertOk()->assertJsonPath("data.0.days.{$date}.staffing_issues", [$warning]);
            }

            $this->postJson("/api/v1/hr/leave-requests/{$coverLeaveId}/cancel", $scope + [
                'expected_version' => 2, 'reason' => 'Employee is available again',
            ])->assertOk();
            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', []);

            $oldLeave = $cover->leaveRequests()->create($scope + [
                'leave_type_id' => $type->id, 'start_date' => '2027-01-06', 'end_date' => '2027-01-08',
                'total_days' => '1.00', 'status' => LeaveRequestStatus::Approved, 'reason' => 'Recorded leave before the cover shift',
            ]);
            $oldLeave->days()->create(['tenant_id' => $tenantId, 'leave_date' => '2027-01-06', 'days' => '1.00', 'is_paid' => false]);
            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', []);
            $cover->leaveRequests()->create($scope + [
                'leave_type_id' => $type->id, 'start_date' => '2027-01-08', 'end_date' => '2027-01-08',
                'total_days' => '1.00', 'status' => LeaveRequestStatus::Approved, 'reason' => 'Legacy request without recorded days',
            ]);
            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', ['cover_unavailable']);

            $this->postJson("/api/v1/hr/shift-swaps/{$swap->id}/reversal", $scope + [
                'expected_version' => $swap->row_version, 'reason' => 'Arrange coverage for the approved leave',
            ])->assertCreated()->assertJsonPath('data.reversal.requester_restored', true)->assertJsonPath('data.reversal.target_restored', true);
            $this->getJson($swapPath)->assertOk()->assertJsonPath('data.staffing_issues', []);
            $midnightCover = $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $target->id,
                'shift_id' => $untilMidnight->id, 'reallocation_date' => '2027-01-21',
            ])->assertCreated()->json('data.id');
            $this->getJson("/api/v1/hr/shift-reallocations/{$midnightCover}?".http_build_query($scope))
                ->assertOk()->assertJsonPath('data.staffing_issues', []);
        });
    }

    public function test_saved_cover_and_swaps_follow_updated_employee_availability(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 4));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'staffing-availability@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Availability review', 'code' => 'STAFF-AVAIL']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            OrganizationUnitConfigurationValue::query()->create($scope + [
                'key' => 'localization.timezone', 'definition_version' => 1, 'value' => json_encode('Asia/Colombo', JSON_THROW_ON_ERROR), 'value_type' => 'string',
            ]);
            $night = HrShift::query()->create($scope + ['code' => 'AVAIL-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $day = HrShift::query()->create($scope + ['code' => 'AVAIL-DAY', 'name' => 'Day shift', 'start_time' => '08:00', 'end_time' => '16:00']);
            $absent = $this->createEmployee($tenantId, $org, 'Absent', 'AVAIL-ABSENT');
            $cover = $this->createEmployee($tenantId, $org, 'Cover', 'AVAIL-COVER');
            $requester = $this->createEmployee($tenantId, $org, 'Requester', 'AVAIL-REQUESTER');
            $target = $this->createEmployee($tenantId, $org, 'Target', 'AVAIL-TARGET');
            $base = '/api/v1/hr/shift-reallocations';
            $payload = $scope + ['absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id, 'shift_id' => $night->id];
            $coverId = $this->postJson($base, $payload + ['reallocation_date' => '2027-01-07'])->assertCreated()->json('data.id');
            $coverPath = "{$base}/{$coverId}?".http_build_query($scope);

            foreach ([[$requester, $day, '2027-01-14'], [$target, $night, '2027-01-21']] as [$employee, $shift, $date]) {
                $this->postJson('/api/v1/hr/shift-assignments', $scope + [
                    'employee_id' => $employee->id, 'shift_id' => $shift->id, 'assignment_type' => 'specific_date', 'start_date' => $date,
                ])->assertCreated();
            }
            $service = app(ShiftRosterService::class);
            $swap = $service->requestSwap($tenantId, new ShiftSwapData(
                requesterEmployeeId: $requester->id, targetEmployeeId: $target->id,
                swapDate: '2027-01-14', targetSwapDate: '2027-01-21', reason: 'Approved before availability changed', organizationUnitId: $org,
            ));
            $swap = $service->managerActionSwap($service->peerActionSwap($swap, $target->id, true), $userId, true);
            $swapPath = "/api/v1/hr/shift-swaps/{$swap->id}?".http_build_query($scope);
            $recordAvailability = function (HrEmployee $employee, array $entry) use ($scope): void {
                $this->postJson("/api/v1/hr/employees/{$employee->id}/availability", $scope + $entry + [
                    'row_version' => $employee->refresh()->row_version, 'availability_status' => 'unavailable', 'reason' => 'Private availability details',
                ])->assertCreated();
            };

            $recordAvailability($cover, ['availability_date' => '2027-01-08']);
            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', ['cover_unavailable'])
                ->assertJsonMissing(['reason' => 'Private availability details']);
            $query = http_build_query($scope + ['employee_ids' => [$absent->id], 'start_date' => '2027-01-07', 'end_date' => '2027-01-07']);
            $this->getJson('/api/v1/hr/roster?'.$query)->assertOk()->assertJsonPath('data.0.days.2027-01-07.staffing_issues', ['cover_unavailable']);

            $recordAvailability($cover, ['availability_date' => '2027-01-08', 'availability_status' => 'available']);
            $recordAvailability($cover, ['starts_at' => '2027-01-08 06:00:01', 'ends_at' => '2027-01-08 08:00:00']);
            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', []);
            $this->patchJson("{$base}/{$coverId}", $scope + ['expected_version' => 1, 'notes' => 'Available through end of shift'])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $recordAvailability($cover, ['starts_at' => '2027-01-08 06:00:00', 'ends_at' => '2027-01-08 08:00:00']);
            $this->getJson($coverPath)->assertOk()->assertJsonPath('data.staffing_issues', ['cover_unavailable']);

            $recordAvailability($requester, ['starts_at' => '2027-01-15 05:45:00', 'ends_at' => '2027-01-15 06:15:00']);
            $recordAvailability($target, ['starts_at' => '2027-01-21 16:00:01', 'ends_at' => '2027-01-21 17:00:00']);
            $this->getJson($swapPath)->assertOk()->assertJsonPath('data.staffing_issues', ['requester_unavailable'])
                ->assertJsonPath('data.status', 'manager_approved')->assertJsonPath('data.row_version', $swap->row_version);

            $this->travelTo(now()->setDate(2027, 1, 22));
            $this->getJson($swapPath)->assertOk()->assertJsonPath('data.staffing_issues', []);
        });
    }

    public function test_only_managers_can_reverse_approved_swaps_and_restored_shifts_must_fit(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $manage = true;
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnUsing(static function () use (&$manage): bool {
            return $manage;
        });
        $tenantId = $this->tenant();
        $this->travelTo(now()->setDate(2026, 12, 19));

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, &$manage): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'swap-reversal@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Swap reversal', 'code' => 'SWAP-REVERSE']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $requester = $this->createEmployee($tenantId, $org, 'Requester', 'RESTORE-A');
            $target = $this->createEmployee($tenantId, $org, 'Target', 'RESTORE-B');
            $early = HrShift::query()->create($scope + ['code' => 'RESTORE-E', 'name' => 'Early', 'start_time' => '05:00', 'end_time' => '13:00']);
            $day = HrShift::query()->create($scope + ['code' => 'RESTORE-D', 'name' => 'Day', 'start_time' => '08:00', 'end_time' => '16:00']);
            $night = HrShift::query()->create($scope + ['code' => 'RESTORE-N', 'name' => 'Night', 'start_time' => '22:00', 'end_time' => '06:00']);
            $assignments = '/api/v1/hr/shift-assignments';
            foreach ([[$requester, $early, '2027-01-14'], [$target, $day, '2027-01-21']] as [$employee, $shift, $date]) {
                $this->postJson($assignments, $scope + [
                    'employee_id' => $employee->id, 'shift_id' => $shift->id, 'assignment_type' => 'specific_date', 'start_date' => $date,
                ])->assertCreated();
            }
            $roster = app(ShiftRosterService::class);
            $request = new ShiftSwapData($requester->id, $target->id, '2027-01-14', '2027-01-21', 'Swap fixture', organizationUnitId: $org);
            $swap = $roster->requestSwap($tenantId, $request);
            $swap = $roster->managerActionSwap($roster->peerActionSwap($swap, $target->id, true), $userId, true, 'Original approval');
            $version = $swap->row_version;
            $protected = $swap->only(['status', 'manager_notes', 'manager_actioned_by', 'manager_actioned_at']);
            $hours = $swap->schedule()->firstOrFail()->getAttributes();
            $nightAssignment = $this->postJson($assignments, $scope + [
                'employee_id' => $requester->id, 'shift_id' => $night->id, 'assignment_type' => 'specific_date', 'start_date' => '2027-01-13',
            ])->assertCreated()->json('data.id');
            $approvePath = "/api/v1/hr/shift-swaps/{$swap->id}/reversal";
            $input = $scope + ['expected_version' => $version, 'reason' => 'Staffing arrangement changed'];
            $manage = false;
            $this->postJson($approvePath, $input)->assertForbidden();
            $manage = true;
            $this->postJson($approvePath, array_replace($input, ['expected_version' => $version + 1]))->assertConflict();
            $this->postJson($approvePath, $input)->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->assertFalse($swap->reversal()->exists());
            $this->assertSame($version, $swap->fresh()->row_version);

            $this->deleteJson("{$assignments}/{$nightAssignment}", $scope + ['expected_version' => 1, 'reason' => 'Correct overnight handoff'])->assertOk();
            $this->postJson($approvePath, $input)->assertCreated()->assertJsonPath('data.row_version', $version + 1)
                ->assertJsonPath('data.reversal.requester_restored', true)->assertJsonPath('data.reversal.target_restored', true)
                ->assertJsonPath('data.reversal.reason', 'Staffing arrangement changed');
            $this->postJson($approvePath, $input)->assertConflict();
            $this->postJson($approvePath, array_replace($input, ['expected_version' => $version + 1]))->assertUnprocessable();
            $this->assertEquals($protected, $swap->fresh()->only(array_keys($protected)));
            $this->assertSame($hours, $swap->schedule()->firstOrFail()->getAttributes());
            $this->assertSame($early->id, $roster->resolveShift($tenantId, $requester->id, '2027-01-14')->shift->id);
            $this->assertSame($day->id, $roster->resolveRosterBatch($tenantId, [$target->id], '2027-01-21', '2027-01-21')[$target->id]['2027-01-21']->shift->id);
            $second = $roster->requestSwap($tenantId, $request);
            $this->assertSame(ShiftSwapStatus::PendingPeer, $second->status);
            $second = $roster->managerActionSwap($roster->peerActionSwap($second, $target->id, true), $userId, true);
            $attendance = $requester->attendanceRecords()->create($scope + [
                'attendance_date' => '2027-01-14', 'lock_status' => 'finalized', 'shift_id' => $day->id,
            ]);
            $this->postJson("/api/v1/hr/shift-swaps/{$second->id}/reversal", $scope + [
                'expected_version' => $second->row_version, 'reason' => 'Attendance already finalized for the requester',
            ])->assertCreated()->assertJsonPath('data.reversal.requester_restored', false)->assertJsonPath('data.reversal.target_restored', true);
            $this->assertSame('swap', $roster->resolveShift($tenantId, $requester->id, '2027-01-14')->resolutionSource);
            $this->assertSame($day->id, $attendance->refresh()->shift_id);
        });
    }

    public function test_reallocation_edits_and_removal_reject_conflicting_restored_shifts(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'reallocation-handoffs@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Reallocation handoffs', 'code' => 'REALLOC-HANDOFFS']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $absent = $this->createEmployee($tenantId, $org, 'Absent', 'REALLOC-ABSENT');
            $cover = $this->createEmployee($tenantId, $org, 'Original cover', 'REALLOC-COVER');
            $replacement = $this->createEmployee($tenantId, $org, 'Replacement', 'REALLOC-NEW');
            $night = HrShift::query()->create($scope + ['code' => 'REALLOC-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $early = HrShift::query()->create($scope + ['code' => 'REALLOC-EARLY', 'name' => 'Early', 'start_time' => '05:00', 'end_time' => '13:00']);
            $handoff = HrShift::query()->create($scope + ['code' => 'REALLOC-HANDOFF', 'name' => 'Handoff', 'start_time' => '06:00', 'end_time' => '14:00']);
            $assignments = '/api/v1/hr/shift-assignments';
            $reallocations = '/api/v1/hr/shift-reallocations';

            $this->postJson($assignments, $scope + ['employee_id' => $cover->id, 'shift_id' => $night->id, 'assignment_type' => 'specific_date', 'start_date' => '2027-01-07'])->assertCreated();
            $id = $this->postJson($reallocations, $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id, 'shift_id' => $handoff->id, 'reallocation_date' => '2027-01-08',
            ])->assertCreated()->json('data.id');
            $earlyAssignment = $this->postJson($assignments, $scope + [
                'employee_id' => $cover->id, 'shift_id' => $early->id, 'assignment_type' => 'specific_date', 'start_date' => '2027-01-08',
            ])->assertCreated()->json('data.id');
            $url = "{$reallocations}/{$id}";
            $version = $scope + ['expected_version' => 1];
            $conflict = 'The roster change would overlap a scheduled shift across 2027-01-07 and 2027-01-08.';
            $this->patchJson($url, $version + ['cover_employee_id' => $replacement->id, 'notes' => 'Rejected draft'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $conflict);
            $this->patchJson($url, $version + ['reallocation_date' => '2027-01-09'])->assertUnprocessable()->assertJsonPath('errors.schedule.0', $conflict);
            $this->deleteJson($url, $version)->assertUnprocessable()->assertJsonPath('errors.schedule.0', $conflict);
            $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertJsonPath('data.cover_employee_id', $cover->id)
                ->assertJsonPath('data.row_version', 1)->assertJsonPath('data.notes', null)->assertJsonPath('data.reallocation_date', '2027-01-08');

            $this->patchJson("{$assignments}/{$earlyAssignment}", $version + [
                'is_custom_timing' => true, 'custom_start_time' => '06:00', 'custom_end_time' => '13:00',
            ])->assertOk();
            $this->patchJson($url, $version + ['cover_employee_id' => $replacement->id])->assertOk()->assertJsonPath('data.row_version', 2);
            $this->deleteJson($url, $version)->assertConflict();
            $this->deleteJson($url, $scope + ['expected_version' => 2])->assertNoContent();

            $this->postJson($assignments, $scope + ['employee_id' => $absent->id, 'shift_id' => $night->id, 'assignment_type' => 'specific_date', 'start_date' => '2027-01-14'])->assertCreated();
            $second = $this->postJson($reallocations, $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id, 'shift_id' => $handoff->id, 'reallocation_date' => '2027-01-15',
            ])->assertCreated()->json('data.id');
            $this->postJson($assignments, $scope + [
                'employee_id' => $absent->id, 'shift_id' => $early->id, 'assignment_type' => 'specific_date', 'start_date' => '2027-01-15',
            ])->assertCreated();
            $absentConflict = 'The roster change would overlap a scheduled shift across 2027-01-14 and 2027-01-15.';
            $this->patchJson("{$reallocations}/{$second}", $version + ['absent_employee_id' => $replacement->id])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $absentConflict);
            $this->deleteJson("{$reallocations}/{$second}", $version)->assertUnprocessable()->assertJsonPath('errors.schedule.0', $absentConflict);
        });
    }

    public function test_shift_cover_changes_respect_closed_attendance_and_finalized_records(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 23)->startOfDay());
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'closed-cover@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Closed cover', 'code' => 'CLOSED-COVER']);
            $otherOrg = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Other cover', 'code' => 'OTHER-COVER']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $absent = $this->createEmployee($tenantId, $org, 'Absent', 'CLOSED-ABSENT');
            $cover = $this->createEmployee($tenantId, $org, 'Cover', 'CLOSED-COVER');
            $shift = HrShift::query()->create($scope + ['code' => 'PROTECTED-COVER', 'name' => 'Day shift', 'start_time' => '09:00', 'end_time' => '17:00']);
            $coverPath = '/api/v1/hr/shift-reallocations';
            $payload = $scope + ['absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id, 'shift_id' => $shift->id];
            $closedDate = '2027-01-20';
            $openDate = '2027-01-21';
            $protected = $this->postJson($coverPath, $payload + ['reallocation_date' => $closedDate])->assertCreated()->json('data.id');

            $this->postJson('/api/v1/hr/attendance/lock', $scope + ['start_date' => $closedDate, 'end_date' => $closedDate])->assertOk();
            $this->postJson('/api/v1/hr/attendance/lock', ['tenant_id' => $tenantId, 'organization_unit_id' => $otherOrg,
                'start_date' => $openDate, 'end_date' => $openDate])->assertOk();
            $open = $this->postJson($coverPath, $payload + ['reallocation_date' => $openDate])->assertCreated()->json('data.id');

            $version = $scope + ['expected_version' => 1];
            $this->patchJson("{$coverPath}/{$protected}", $version + ['reallocation_date' => '2027-01-22'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->deleteJson("{$coverPath}/{$protected}", $version)
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', "Attendance for {$closedDate} is finalized. Shift cover can only be changed on dates with open attendance.");
            $this->patchJson("{$coverPath}/{$open}", $version + ['reallocation_date' => $closedDate])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->postJson($coverPath, $payload + ['reallocation_date' => $closedDate])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');

            $this->getJson("{$coverPath}/{$protected}?".http_build_query($scope))
                ->assertOk()->assertJsonPath('data.row_version', 1)->assertJsonPath('data.reallocation_date', $closedDate)->assertJsonPath('data.attendance_finalized', true);
            $this->getJson($coverPath.'?'.http_build_query($scope))->assertOk()
                ->assertJsonPath('data.0.attendance_finalized', false)->assertJsonPath('data.1.attendance_finalized', true);
            $this->assertSame('reallocation', app(ShiftRosterService::class)->resolveShift($tenantId, $cover->id, $closedDate)->resolutionSource);
            $this->deleteJson("{$coverPath}/{$open}", $version)->assertNoContent();

            $cover->attendanceRecords()->create($scope + ['attendance_date' => '2027-01-22', 'shift_id' => $shift->id, 'lock_status' => 'finalized']);
            $this->postJson($coverPath, $payload + ['reallocation_date' => '2027-01-22'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $absent->update(['organization_unit_id' => $otherOrg]);
            $cover->update(['organization_unit_id' => $otherOrg]);
            $this->deleteJson("{$coverPath}/{$protected}", $version)->assertUnprocessable()->assertJsonValidationErrors('schedule');
        });
    }

    public function test_closed_attendance_preserves_assignments_and_blocks_swap_approval(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 28));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'closed-schedule@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Closed schedules', 'code' => 'CLOSED-SCHEDULE']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $version = $scope + ['expected_version' => 1];
            $requester = $this->createEmployee($tenantId, $org, 'Requester', 'CLOSED-REQUEST');
            $peer = $this->createEmployee($tenantId, $org, 'Peer', 'CLOSED-PEER');
            $recurringEmployee = $this->createEmployee($tenantId, $org, 'Recurring', 'CLOSED-RECURRING');
            $early = HrShift::query()->create($scope + ['code' => 'CLOSED-EARLY', 'name' => 'Early', 'start_time' => '07:00', 'end_time' => '15:00']);
            $late = HrShift::query()->create($scope + ['code' => 'CLOSED-LATE', 'name' => 'Late', 'start_time' => '12:00', 'end_time' => '20:00']);
            $assignments = '/api/v1/hr/shift-assignments';
            $closedDate = '2027-01-18';
            $openDate = '2027-01-21';
            $specific = $this->postJson($assignments, $scope + [
                'employee_id' => $requester->id, 'shift_id' => $early->id, 'assignment_type' => 'specific_date', 'start_date' => $closedDate,
            ])->assertCreated()->json('data.id');
            $this->postJson($assignments, $scope + [
                'employee_id' => $peer->id, 'shift_id' => $late->id, 'assignment_type' => 'specific_date', 'start_date' => $openDate,
            ])->assertCreated();
            $recurring = $this->postJson($assignments, $scope + [
                'employee_id' => $recurringEmployee->id, 'shift_id' => $early->id, 'assignment_type' => 'recurring',
                'day_of_week' => 1, 'start_date' => '2027-01-11', 'end_date' => '2027-02-01',
            ])->assertCreated()->json('data.id');
            $roster = app(ShiftRosterService::class);
            $swap = $roster->requestSwap($tenantId, new ShiftSwapData(
                requesterEmployeeId: $requester->id, targetEmployeeId: $peer->id, swapDate: $closedDate, targetSwapDate: $openDate,
                reason: 'Requested before close', organizationUnitId: $org,
            ));
            $swap = $roster->peerActionSwap($swap, $peer->id, true);
            $swapPath = "/api/v1/hr/shift-swaps/{$swap->id}";

            $this->postJson('/api/v1/hr/attendance/lock', $scope + ['start_date' => $closedDate, 'end_date' => $closedDate])->assertOk()
                ->assertJsonPath('data.locked_count', 0);
            $this->getJson($swapPath.'?'.http_build_query($scope))->assertOk()
                ->assertJsonPath('data.actions.approval_blocked', true)->assertJsonPath('data.actions.review', true);
            $decision = $scope + ['expected_version' => $swap->row_version];
            $this->patchJson($swapPath.'/manager-action', $decision + ['approve' => true])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->assertSame(ShiftSwapStatus::PeerAccepted, $swap->refresh()->status);
            $this->patchJson($swapPath.'/manager-action', $decision + ['approve' => false])
                ->assertOk()->assertJsonPath('data.status', 'manager_rejected');

            $this->deleteJson("{$assignments}/{$specific}", $version + ['reason' => 'Cancel closed commitment'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson("{$assignments}/{$specific}", $version + ['start_date' => '2027-01-19'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->postJson($assignments, $scope + [
                'employee_id' => $peer->id, 'shift_id' => $late->id, 'assignment_type' => 'specific_date', 'start_date' => $closedDate,
            ])->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson("{$assignments}/{$recurring}", $version + ['end_date' => $closedDate])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $this->deleteJson("{$assignments}/{$recurring}", $scope + ['expected_version' => 2, 'reason' => 'Cancel recurring shift'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->assertSame($early->id, $roster->resolveShift($tenantId, $requester->id, $closedDate)->shift?->id);
            $this->assertSame($early->id, $roster->resolveShift($tenantId, $recurringEmployee->id, $closedDate)->shift?->id);
            $this->assertSame('rest_day', $roster->resolveShift($tenantId, $recurringEmployee->id, '2027-01-25')->resolutionSource);
        });
    }

    public function test_removing_cover_refreshes_open_attendance_created_by_approved_leave(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 28));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'cover-attendance-refresh@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Cover attendance', 'code' => 'COVER-ATTEND']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $original = $this->createEmployee($tenantId, $org, 'Original', 'REFRESH-ORIGINAL');
            $cover = $this->createEmployee($tenantId, $org, 'Cover', 'REFRESH-COVER');
            $night = HrShift::query()->create($scope + ['code' => 'REFRESH-NIGHT', 'name' => 'Night shift', 'start_time' => '22:00', 'end_time' => '06:00']);
            $type = HrLeaveType::query()->create($scope + ['code' => 'REFRESH-UNPAID', 'name' => 'Unpaid leave', 'is_paid' => false]);
            $date = '2027-01-19';
            $roster = app(ShiftRosterService::class);
            $roster->assignShift($tenantId, new ShiftAssignmentData(
                employeeId: $original->id, shiftId: $night->id, assignmentType: ShiftAssignmentType::SpecificDate,
                startDate: $date, organizationUnitId: $org,
            ));
            $engine = app(AttendanceCalculationEngine::class);
            $originalAttendance = $engine->recalculateDailyRecord($tenantId, $original->id, $date);
            $reallocation = $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $original->id, 'cover_employee_id' => $cover->id, 'shift_id' => $night->id, 'reallocation_date' => $date,
            ])->assertCreated()->json('data.id');
            $this->assertSame(0, $originalAttendance->refresh()->scheduled_minutes);
            $leave = $this->postJson('/api/v1/hr/leave-requests', $scope + [
                'employee_id' => $cover->id, 'leave_type_id' => $type->id, 'start_date' => $date, 'end_date' => $date, 'reason' => 'Booked leave',
            ])->assertCreated()->json('data.id');
            $this->patchJson("/api/v1/hr/leave-requests/{$leave}/action", $scope + ['expected_version' => 1, 'approve' => true])->assertOk();
            $record = $cover->attendanceRecords()->where('attendance_date', $date)->sole();
            $this->assertSame($night->id, $record->shift_id);
            $this->assertSame(480, $record->scheduled_minutes);
            $attendancePath = "/api/v1/hr/attendance/records/{$record->id}";
            $this->postJson($attendancePath.'/direct-adjust', $scope + [
                'expected_version' => $record->row_version, 'new_status' => 'present', 'new_worked_minutes' => 300,
                'new_overtime_minutes' => 0, 'adjustment_reason' => 'Verified work log',
            ])->assertCreated();
            $coverPath = "/api/v1/hr/shift-reallocations/{$reallocation}";
            $this->deleteJson($coverPath, $scope + ['expected_version' => 1])->assertUnprocessable()
                ->assertJsonPath('errors.schedule.0', "Attendance for {$date} has an approved manual correction. Its scheduled shift cannot be changed.");
            $this->assertSame(300, $record->refresh()->total_worked_minutes);
            $this->assertSame('reallocation', $roster->resolveShift($tenantId, $cover->id, $date)->resolutionSource);
            $this->postJson($attendancePath.'/use-recorded-punches', $scope + [
                'expected_version' => $record->row_version, 'reason' => 'Reconcile the recorded schedule',
            ])->assertOk();
            $oldVersion = $record->refresh()->row_version;
            $this->deleteJson($coverPath, $scope + ['expected_version' => 1])->assertNoContent();

            $this->assertNull($record->refresh()->shift_id);
            $this->assertSame(0, $record->scheduled_minutes);
            $this->assertGreaterThan($oldVersion, $record->row_version);
            $this->assertSame($night->id, $originalAttendance->refresh()->shift_id);
            $this->assertSame(480, $originalAttendance->scheduled_minutes);
            $this->assertSame(LeaveRequestStatus::Approved, HrLeaveRequest::query()->findOrFail($leave)->status);
        });
    }

    public function test_swap_approval_and_reversal_refresh_existing_open_attendance(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 5));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'swap-attendance-refresh@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Swap attendance', 'code' => 'SWAP-ATTEND']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $requester = $this->createEmployee($tenantId, $org, 'Requester', 'REFRESH-SWAP-REQUESTER');
            $peer = $this->createEmployee($tenantId, $org, 'Peer', 'REFRESH-SWAP-PEER');
            $early = HrShift::query()->create($scope + ['code' => 'REFRESH-SWAP-EARLY', 'name' => 'Early', 'start_time' => '07:00', 'end_time' => '15:00']);
            $late = HrShift::query()->create($scope + ['code' => 'REFRESH-SWAP-LATE', 'name' => 'Late', 'start_time' => '12:00', 'end_time' => '18:00']);
            $requesterDate = '2027-01-14';
            $peerDate = '2027-01-21';
            $roster = app(ShiftRosterService::class);
            $engine = app(AttendanceCalculationEngine::class);
            $requesterRecord = $engine->recalculateDailyRecord($tenantId, $requester->id, $requesterDate);
            foreach ([[$requester, $early, $requesterDate], [$peer, $late, $peerDate]] as [$employee, $shift, $date]) {
                $roster->assignShift($tenantId, new ShiftAssignmentData(
                    employeeId: $employee->id, shiftId: $shift->id, assignmentType: ShiftAssignmentType::SpecificDate,
                    startDate: $date, organizationUnitId: $org,
                ));
            }
            $this->assertSame($early->id, $requesterRecord->refresh()->shift_id);
            $peerRecord = $engine->recalculateDailyRecord($tenantId, $peer->id, $peerDate);
            $swap = $roster->requestSwap($tenantId, new ShiftSwapData(
                requesterEmployeeId: $requester->id, targetEmployeeId: $peer->id, swapDate: $requesterDate, targetSwapDate: $peerDate,
                reason: 'Valid shift exchange', organizationUnitId: $org,
            ));
            $swap = $roster->peerActionSwap($swap, $peer->id, true);
            $path = "/api/v1/hr/shift-swaps/{$swap->id}";
            $newVersion = $this->patchJson($path.'/manager-action', $scope + ['expected_version' => $swap->row_version, 'approve' => true])
                ->assertOk()->assertJsonPath('data.status', 'manager_approved')->json('data.row_version');
            $this->assertSame($late->id, $requesterRecord->refresh()->shift_id);
            $this->assertSame(360, $requesterRecord->scheduled_minutes);
            $this->assertSame($early->id, $peerRecord->refresh()->shift_id);
            $this->assertSame(480, $peerRecord->scheduled_minutes);

            $this->postJson($path.'/reversal', $scope + ['expected_version' => $newVersion, 'reason' => 'Restore original shifts'])
                ->assertCreated()->assertJsonPath('data.reversal.target_restored', true)->assertJsonPath('data.reversal.requester_restored', true);
            $this->assertSame($early->id, $requesterRecord->refresh()->shift_id);
            $this->assertSame(480, $requesterRecord->scheduled_minutes);
            $this->assertSame($late->id, $peerRecord->refresh()->shift_id);
            $this->assertSame(360, $peerRecord->scheduled_minutes);
        });
    }

    public function test_shift_template_and_branch_break_changes_preserve_finalized_attendance(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 23));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'shift-settings-attendance@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $closedOrg = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Closed branch', 'code' => 'CLOSED-SHIFT']);
            $openOrg = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Open branch', 'code' => 'OPEN-SHIFT']);
            $closedScope = ['tenant_id' => $tenantId, 'organization_unit_id' => $closedOrg];
            $openScope = ['tenant_id' => $tenantId, 'organization_unit_id' => $openOrg];
            $closedEmployee = $this->createEmployee($tenantId, $closedOrg, 'Closed staff', 'CLOSED-SHIFT-STAFF');
            $openEmployee = $this->createEmployee($tenantId, $openOrg, 'Open staff', 'OPEN-SHIFT-STAFF');
            $shift = HrShift::query()->create(['tenant_id' => $tenantId, 'code' => 'SHARED-CLOSED', 'name' => 'Shared 8 hours', 'start_time' => '09:00', 'end_time' => '17:00']);
            $date = '2027-01-18';
            $roster = app(ShiftRosterService::class);
            foreach ([$closedEmployee, $openEmployee] as $employee) {
                $roster->assignShift($tenantId, new ShiftAssignmentData(
                    employeeId: $employee->id, shiftId: $shift->id, assignmentType: ShiftAssignmentType::SpecificDate,
                    startDate: $date, organizationUnitId: $employee->organization_unit_id,
                ));
            }
            $shiftPath = "/api/v1/hr/shifts/{$shift->id}";
            $breakPath = $shiftPath.'/breaks';
            $break = $this->postJson($breakPath, $closedScope + ['name' => 'Existing break', 'duration_minutes' => 15])
                ->assertCreated()->json('data.id');
            $this->postJson('/api/v1/hr/attendance/lock', $closedScope + ['start_date' => $date, 'end_date' => $date])
                ->assertOk()->assertJsonPath('data.locked_count', 0);
            $this->patchJson($shiftPath, $closedScope + ['expected_version' => 1, 'end_time' => '18:00'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson($shiftPath, $closedScope + ['expected_version' => 1, 'grace_in_minutes' => 25])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson($shiftPath, $closedScope + ['expected_version' => 1, 'name' => 'Shared day'])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $this->postJson($breakPath, $closedScope + ['name' => 'Another break', 'duration_minutes' => 20])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson("{$breakPath}/{$break}", $closedScope + ['expected_version' => 1, 'duration_minutes' => 25])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->deleteJson("{$breakPath}/{$break}", $closedScope + ['expected_version' => 1])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson("{$breakPath}/{$break}", $closedScope + ['expected_version' => 1, 'name' => 'Lunch break'])
                ->assertOk()->assertJsonPath('data.row_version', 2)->assertJsonPath('data.duration_minutes', 15);

            $engine = app(AttendanceCalculationEngine::class);
            $engine->recordPunch($tenantId, new PunchData($openEmployee->id, PunchType::In, $date.' 09:00:00'));
            $engine->recordPunch($tenantId, new PunchData($openEmployee->id, PunchType::Out, $date.' 17:00:00'));
            $record = $openEmployee->attendanceRecords()->where('attendance_date', $date)->sole();
            $this->assertSame(480, $record->total_worked_minutes);
            $openBreak = $this->postJson($breakPath, $openScope + ['name' => 'Open branch break', 'duration_minutes' => 30])
                ->assertCreated()->json('data.id');
            $this->assertSame(450, $record->refresh()->total_worked_minutes);
            $this->patchJson("{$breakPath}/{$openBreak}", $openScope + ['expected_version' => 1, 'is_paid' => true])->assertOk();
            $this->assertSame(480, $record->refresh()->total_worked_minutes);
            $this->assertSame(2, $record->punches()->count());
            $this->assertSame('17:00:00', $roster->resolveShift($tenantId, $closedEmployee->id, $date)->hours()?->endTime);

            $openShift = HrShift::query()->create($openScope + ['code' => 'CHANGE-OPEN', 'name' => 'Open shift', 'start_time' => '09:00', 'end_time' => '17:00']);
            $nextDate = '2027-01-19';
            $roster->assignShift($tenantId, new ShiftAssignmentData(
                employeeId: $openEmployee->id, shiftId: $openShift->id, assignmentType: ShiftAssignmentType::SpecificDate,
                startDate: $nextDate, organizationUnitId: $openOrg,
            ));
            $openRecord = $engine->recalculateDailyRecord($tenantId, $openEmployee->id, $nextDate);
            $this->patchJson("/api/v1/hr/shifts/{$openShift->id}", $openScope + ['expected_version' => 1, 'end_time' => '18:00'])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $this->assertSame(540, $openRecord->refresh()->scheduled_minutes);
        });
    }

    public function test_holiday_changes_check_both_dates_and_refresh_open_attendance(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 25));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'holiday-settings-attendance@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Holiday branch', 'code' => 'CLOSED-HOLIDAY']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $employee = $this->createEmployee($tenantId, $org, 'Holiday staff', 'CLOSED-HOLIDAY-STAFF');
            $shift = HrShift::query()->create($scope + ['code' => 'HOL-ATTEND', 'name' => 'Day shift', 'start_time' => '09:00', 'end_time' => '17:00']);
            $roster = app(ShiftRosterService::class);
            $closed = '2027-01-18';
            $open = '2027-01-19';
            $roster->assignShift($tenantId, new ShiftAssignmentData(
                employeeId: $employee->id, shiftId: $shift->id, assignmentType: ShiftAssignmentType::DateRange,
                startDate: $closed, endDate: $open, organizationUnitId: $org,
            ));
            $calendar = $this->postJson('/api/v1/hr/holiday-calendars', $scope + [
                'code' => 'ATTENDANCE-CALENDAR', 'name' => 'Attendance calendar', 'calendar_year' => 2027, 'is_default' => true,
            ])->assertCreated()->json('data.id');
            $path = "/api/v1/hr/holiday-calendars/{$calendar}/holidays";
            $this->postJson('/api/v1/hr/attendance/lock', $scope + ['start_date' => $closed, 'end_date' => $closed])
                ->assertOk()->assertJsonPath('data.locked_count', 0);
            $this->postJson($path, $scope + ['name' => 'Closed insertion', 'holiday_date' => $closed])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $record = app(AttendanceCalculationEngine::class)->recalculateDailyRecord($tenantId, $employee->id, $open);
            $holiday = $this->postJson($path, $scope + ['name' => 'Open insertion', 'holiday_date' => $open])
                ->assertCreated()->json('data.id');
            $this->assertSame('holiday', $record->refresh()->status->value);
            $this->assertSame(0, $record->scheduled_minutes);
            $holidayPath = "/api/v1/hr/holidays/{$holiday}";
            $this->patchJson($holidayPath, $scope + ['expected_version' => 1, 'holiday_date' => $closed])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->assertSame('holiday', $record->refresh()->status->value);
            $this->assertSame($shift->id, $roster->resolveShift($tenantId, $employee->id, $closed)->shift?->id);
            $this->deleteJson($holidayPath, $scope + ['expected_version' => 1])->assertNoContent();
            $this->assertSame($shift->id, $record->refresh()->shift_id);
            $this->assertSame(480, $record->scheduled_minutes);
        });
    }

    public function test_rotation_changes_preserve_finalized_dates_and_refresh_an_open_day_when_shortened(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 23));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'rotation-settings-attendance@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Rotation branch', 'code' => 'CLOSED-ROTATION']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $employee = $this->createEmployee($tenantId, $org, 'Rotation staff', 'CLOSED-ROTATION-STAFF');
            $shift = HrShift::query()->create($scope + ['code' => 'ROT-ATTEND', 'name' => 'Day shift', 'start_time' => '09:00', 'end_time' => '17:00']);
            $roster = app(ShiftRosterService::class);
            $rotation = $roster->createRotation($tenantId, $scope + ['code' => 'ROT-CLOSED', 'name' => 'Daily rotation', 'cycle_days' => 1]);
            $step = $roster->addRotationStep($rotation, 1, $shift->id);
            $closed = '2027-01-18';
            $open = '2027-01-19';
            $assignment = $roster->assignRotation($tenantId, $employee->id, $rotation->id, $closed, $open, $org);
            $record = app(AttendanceCalculationEngine::class)->recalculateDailyRecord($tenantId, $employee->id, $open);
            $this->postJson('/api/v1/hr/attendance/lock', $scope + ['start_date' => $closed, 'end_date' => $closed])
                ->assertOk()->assertJsonPath('data.locked_count', 0);
            $rotationPath = "/api/v1/hr/shift-rotations/{$rotation->id}";
            $assignmentPath = "/api/v1/hr/shift-rotation-assignments/{$assignment->id}";
            $this->patchJson("{$rotationPath}/steps/{$step->id}", $scope + ['expected_version' => $step->row_version, 'shift_id' => null])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson($rotationPath, $scope + ['expected_version' => $rotation->refresh()->row_version, 'status' => 'inactive'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson($assignmentPath, $scope + ['expected_version' => $assignment->row_version, 'anchor_date' => $open])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->deleteJson($assignmentPath, $scope + ['expected_version' => $assignment->row_version])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson($assignmentPath, $scope + ['expected_version' => $assignment->row_version, 'end_date' => $closed])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $this->assertSame($shift->id, $roster->resolveShift($tenantId, $employee->id, $closed)->shift?->id);
            $this->assertNull($record->refresh()->shift_id);
            $this->assertSame(0, $record->scheduled_minutes);
        });
    }

    public function test_employee_transfer_preserves_the_finalized_day_in_its_original_workspace(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 25));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'finalized-roster-transfer@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $from = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Origin office', 'code' => 'ROSTER-ORIGIN']);
            $to = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Destination office', 'code' => 'ROSTER-DESTINATION']);
            $origin = ['tenant_id' => $tenantId, 'organization_unit_id' => $from];
            $destination = ['tenant_id' => $tenantId, 'organization_unit_id' => $to];
            foreach ([[$origin, 'Asia/Colombo'], [$destination, 'America/Los_Angeles']] as [$scope, $timezone]) {
                OrganizationUnitConfigurationValue::query()->create($scope + [
                    'key' => 'localization.timezone', 'definition_version' => 1, 'value' => json_encode($timezone, JSON_THROW_ON_ERROR), 'value_type' => 'string',
                ]);
            }
            $department = HrDepartment::query()->create($origin + ['name' => 'Original department', 'code' => 'ROSTER-DEPT']);
            $employee = $this->createEmployee($tenantId, $from, 'Transferred worker', 'ROSTER-MOVED');
            $employee->update(['department_id' => $department->id]);
            $shift = HrShift::query()->create($origin + ['code' => 'ROSTER-SAVED', 'name' => 'Recorded shift', 'start_time' => '22:00', 'end_time' => '06:00']);
            $closed = '2027-01-18';
            $open = '2027-01-19';
            $roster = app(ShiftRosterService::class);
            $roster->assignShift($tenantId, new ShiftAssignmentData(
                employeeId: $employee->id, shiftId: $shift->id, assignmentType: ShiftAssignmentType::DateRange,
                startDate: $closed, endDate: $open, organizationUnitId: $from,
            ));
            $calendar = HrHolidayCalendar::query()->create($destination + [
                'name' => 'Destination calendar', 'code' => 'ROSTER-TRANSFER-HOLIDAYS', 'calendar_year' => 2027, 'is_default' => true,
            ]);
            foreach ([$closed, $open] as $date) {
                $calendar->holidays()->create($destination + ['name' => 'Destination holiday', 'holiday_date' => $date]);
            }
            $attendance = app(AttendanceCalculationEngine::class);
            $openRecord = $attendance->recalculateDailyRecord($tenantId, $employee->id, $open);
            $this->postJson('/api/v1/hr/attendance/lock', $origin + ['start_date' => $closed, 'end_date' => $closed])->assertOk()
                ->assertJsonPath('data.locked_count', 0);

            $moved = app(EmployeeUpdateService::class)->update($employee, new UpdateEmployeeData(
                rowVersion: $employee->refresh()->row_version, provided: ['organization_unit_id', 'department_id'],
                organizationUnitId: $to,
            ));
            $this->assertSame($to, $moved->organization_unit_id);
            $retainedShift = $roster->resolveShift($tenantId, $employee->id, $closed);
            $this->assertSame('date_range', $retainedShift->resolutionSource);
            $this->assertSame('2027-01-19 00:30:00', $retainedShift->scheduledEnd('America/Los_Angeles')?->utc()->toDateTimeString());
            $this->assertSame('holiday', $roster->resolveShift($tenantId, $employee->id, $open)->resolutionSource);
            $this->assertSame('holiday', $openRecord->refresh()->status->value);
            $this->assertSame(0, $openRecord->scheduled_minutes);
            $frozen = $employee->finalizedRosterDays()->sole();
            $this->assertSame($from, $frozen->organization_unit_id);
            $this->assertSame($department->id, $frozen->department_id);
            $interval = ['start_date' => $closed, 'end_date' => $open, 'employee_ids' => [$employee->id]];
            $this->getJson('/api/v1/hr/roster?'.http_build_query($origin + $interval + ['department_id' => $department->id]))
                ->assertOk()->assertJsonPath("data.0.days.{$closed}.shift.code", 'ROSTER-SAVED')
                ->assertJsonPath("data.0.days.{$closed}.finalized", true)->assertJsonMissingPath("data.0.days.{$open}");
            $this->getJson('/api/v1/hr/roster?'.http_build_query($destination + $interval))
                ->assertOk()->assertJsonMissingPath("data.0.days.{$closed}")->assertJsonPath("data.0.days.{$open}.source", 'holiday');
            $searchDates = ['start_date' => $closed, 'end_date' => $open];
            $this->getJson('/api/v1/hr/roster?'.http_build_query($origin + $searchDates + ['search' => 'Transferred worker']))
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $employee->id)
                ->assertJsonPath("data.0.days.{$closed}.finalized", true)->assertJsonMissingPath("data.0.days.{$open}");
            $this->getJson('/api/v1/hr/roster?'.http_build_query($destination + $searchDates + ['search' => 'ROSTER-MOVED']))
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $employee->id)
                ->assertJsonMissingPath("data.0.days.{$closed}")->assertJsonPath("data.0.days.{$open}.source", 'holiday');
            $this->getJson('/api/v1/hr/roster?'.http_build_query($origin + ['start_date' => $open, 'end_date' => $open, 'search' => 'ROSTER-MOVED']))
                ->assertOk()->assertJsonCount(0, 'data');
            $this->getJson('/api/v1/hr/roster?'.http_build_query($destination + ['start_date' => $closed, 'end_date' => $closed, 'search' => 'ROSTER-MOVED']))
                ->assertOk()->assertJsonCount(0, 'data');
            $this->getJson('/api/v1/hr/roster?'.http_build_query($origin + $searchDates + ['search' => 'Unrelated name']))
                ->assertOk()->assertJsonCount(0, 'data');
            $this->assertTrue(app(AttendancePeriodService::class)->includesAny($employee->refresh(), [$closed]));
            // The origin's night shift already ended at 16:30 the previous day in the destination.
            $punch = $attendance->recordPunch($tenantId, new PunchData(
                employeeId: $employee->id, punchType: PunchType::In, punchTime: $open.'T05:00:00-08:00', organizationUnitId: $to,
            ));
            $this->assertSame($open, $punch->attendance_date->toDateString());
            $this->assertSame($to, $punch->organization_unit_id);
            $this->expectException(\LogicException::class);
            $frozen->delete();
        });
    }

    public function test_shortening_employment_preserves_finalized_roster_and_refreshes_open_attendance(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $this->travelTo(now()->setDate(2027, 1, 25));
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'finalized-roster-employment@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Former staff office', 'code' => 'ROSTER-FORMER']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $employee = $this->createEmployee($tenantId, $org, 'Former worker', 'ROSTER-ENDED');
            $shift = HrShift::query()->create($scope + ['code' => 'ROSTER-FORMER', 'name' => 'Historical working day', 'start_time' => '09:00', 'end_time' => '17:00']);
            $closed = '2027-01-18';
            $open = '2027-01-19';
            $roster = app(ShiftRosterService::class);
            $roster->assignShift($tenantId, new ShiftAssignmentData(
                employeeId: $employee->id, shiftId: $shift->id, assignmentType: ShiftAssignmentType::DateRange,
                startDate: $closed, endDate: $open, organizationUnitId: $org,
            ));
            $engine = app(AttendanceCalculationEngine::class);
            $closedRecord = $engine->recalculateDailyRecord($tenantId, $employee->id, $closed);
            $openRecord = $engine->recalculateDailyRecord($tenantId, $employee->id, $open);
            $this->postJson('/api/v1/hr/attendance/lock', $scope + ['start_date' => $closed, 'end_date' => $closed])
                ->assertOk()->assertJsonPath('data.locked_count', 1);
            $closedVersion = $closedRecord->refresh()->row_version;
            $path = "/api/v1/hr/employees/{$employee->id}";
            $this->patchJson($path, $scope + ['row_version' => $employee->refresh()->row_version, 'resigned_date' => '2027-01-17'])
                ->assertOk()->assertJsonPath('data.resigned_date', '2027-01-17');
            $this->assertSame('date_range', $roster->resolveShift($tenantId, $employee->id, $closed)->resolutionSource);
            $this->assertSame('outside_employment', $roster->resolveShift($tenantId, $employee->id, $open)->resolutionSource);
            $this->assertSame($closedVersion, $closedRecord->refresh()->row_version);
            $this->assertSame(480, $closedRecord->scheduled_minutes);
            $this->assertNull($openRecord->refresh()->shift_id);
            $this->assertSame(0, $openRecord->scheduled_minutes);

            $this->patchJson($path, $scope + ['row_version' => $employee->refresh()->row_version, 'resigned_date' => $open])
                ->assertOk()->assertJsonPath('data.resigned_date', $open);
            $this->assertSame(1, $employee->finalizedRosterDays()->count());
            $this->assertSame($shift->id, $openRecord->refresh()->shift_id);
            $this->getJson('/api/v1/hr/roster?'.http_build_query($scope + [
                'start_date' => $closed, 'end_date' => $open, 'employee_ids' => [$employee->id],
            ]))->assertOk()->assertJsonPath("data.0.days.{$closed}.finalized", true)
                ->assertJsonPath("data.0.days.{$open}.finalized", false);
        });
    }

    public function test_cover_removal_can_shorten_an_existing_overlap_on_the_local_clock(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'reallocation-clock@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Local handoffs', 'code' => 'LOCAL-COVER']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            OrganizationUnitConfigurationValue::query()->create($scope + [
                'key' => 'localization.timezone', 'definition_version' => 1, 'value' => json_encode('Asia/Colombo', JSON_THROW_ON_ERROR), 'value_type' => 'string',
            ]);
            $this->assertSame('Asia/Colombo', app(TimezoneResolverInterface::class)->resolve($tenantId, $org));
            $absent = $this->createEmployee($tenantId, $org, 'Local absent', 'LOCAL-ABSENT');
            $cover = $this->createEmployee($tenantId, $org, 'Local cover', 'LOCAL-COVER');
            $night = HrShift::query()->create($scope + ['code' => 'LOCAL-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $shorter = HrShift::query()->create($scope + ['code' => 'LOCAL-SHORT', 'name' => 'Shorter night', 'start_time' => '22:00', 'end_time' => '05:30']);
            $early = HrShift::query()->create($scope + ['code' => 'LOCAL-EARLY', 'name' => 'Early', 'start_time' => '05:00', 'end_time' => '13:00']);
            $reallocation = $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id, 'shift_id' => $night->id, 'reallocation_date' => '2027-01-07',
            ])->assertCreated()->json('data.id');
            foreach ([['2027-01-07', $shorter->id], ['2027-01-08', $early->id]] as [$date, $shiftId]) {
                $cover->shiftAssignments()->create($scope + ['assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => $date, 'shift_id' => $shiftId]);
            }

            $this->deleteJson("/api/v1/hr/shift-reallocations/{$reallocation}", $scope + ['expected_version' => 1])->assertNoContent();
        });
    }

    public function test_direct_assignment_changes_preserve_existing_overnight_cover(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'assignment-overlap@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Assignment roster', 'code' => 'ASSIGN-HOURS']);
            $absent = $this->createEmployee($tenantId, $org, 'Absent', 'ASSIGN-HOURS-A');
            $cover = $this->createEmployee($tenantId, $org, 'Cover', 'ASSIGN-HOURS-B');
            $peer = $this->createEmployee($tenantId, $org, 'Peer', 'ASSIGN-HOURS-C');
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $night = HrShift::query()->create($scope + ['code' => 'ASSIGN-NIGHT', 'name' => 'Night shift', 'start_time' => '22:00', 'end_time' => '06:00']);
            $early = HrShift::query()->create($scope + ['code' => 'ASSIGN-EARLY', 'name' => 'Early shift', 'start_time' => '05:00', 'end_time' => '13:00']);

            $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id,
                'shift_id' => $night->id, 'reallocation_date' => '2026-12-10',
            ])->assertCreated();
            $endpoint = '/api/v1/hr/shift-assignments';
            $assignment = $scope + ['employee_id' => $cover->id, 'shift_id' => $early->id];
            $specific = ['assignment_type' => 'specific_date', 'start_date' => '2026-12-11'];
            $recurring = ['assignment_type' => 'recurring', 'day_of_week' => 5];
            $message = 'The roster change would overlap a cover shift across 2026-12-10 and 2026-12-11.';
            foreach ([$specific, $recurring, ['assignment_type' => 'date_range', 'start_date' => '2026-12-11', 'end_date' => '2026-12-12']] as $pattern) {
                $this->postJson($endpoint, $assignment + $pattern)->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            }
            $this->assertSame(0, $cover->shiftAssignments()->count());

            $handoff = $this->postJson($endpoint, $assignment + $specific + [
                'is_custom_timing' => true, 'custom_start_time' => '06:00', 'custom_end_time' => '13:00',
            ])->assertCreated()->assertJsonPath('data.row_version', 1)->json('data.id');
            $fallback = $this->postJson($endpoint, $assignment + $recurring)->assertCreated()->json('data.id');

            $this->patchJson("{$endpoint}/{$handoff}", $scope + ['expected_version' => 1, 'custom_start_time' => '05:59:59'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->patchJson("{$endpoint}/{$handoff}", $scope + ['expected_version' => 1, 'employee_id' => $peer->id])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->deleteJson("{$endpoint}/{$handoff}", $scope + ['expected_version' => 1, 'reason' => 'Remove override'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->getJson("{$endpoint}/{$handoff}?".http_build_query($scope))->assertOk()
                ->assertJsonPath('data.row_version', 1)->assertJsonPath('data.employee_id', $cover->id)->assertJsonPath('data.is_cancelled', false);

            $this->deleteJson("{$endpoint}/{$fallback}", $scope + ['expected_version' => 1, 'reason' => 'Remove the earlier fallback'])->assertOk();
            $this->deleteJson("{$endpoint}/{$handoff}", $scope + ['expected_version' => 1, 'reason' => 'Now safe to remove'])
                ->assertOk()->assertJsonPath('data.is_cancelled', true)->assertJsonPath('data.row_version', 2);

            $legacy = $cover->shiftAssignments()->create($assignment + $specific);
            $this->patchJson("{$endpoint}/{$legacy->id}", $scope + [
                'expected_version' => 1, 'is_custom_timing' => true, 'custom_start_time' => '05:30', 'custom_end_time' => '13:00',
            ])->assertOk()->assertJsonPath('data.row_version', 2);
            $this->patchJson("{$endpoint}/{$legacy->id}", $scope + ['expected_version' => 2, 'custom_start_time' => '05:15'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
        });
    }

    public function test_ordinary_shift_assignments_reject_new_overnight_overlaps(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'ordinary-overlap@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Weekly roster', 'code' => 'ORDINARY-ROSTER']);
            $employee = $this->createEmployee($tenantId, $org, 'Staff', 'ORDINARY-STAFF');
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $night = HrShift::query()->create($scope + ['code' => 'ORDINARY-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $early = HrShift::query()->create($scope + ['code' => 'ORDINARY-EARLY', 'name' => 'Early', 'start_time' => '05:00', 'end_time' => '13:00']);
            $handoff = ['is_custom_timing' => true, 'custom_start_time' => '06:00', 'custom_end_time' => '13:00'];
            $endpoint = '/api/v1/hr/shift-assignments';
            $base = $scope + ['employee_id' => $employee->id];

            $this->postJson($endpoint, $base + ['shift_id' => $night->id, 'assignment_type' => 'specific_date', 'start_date' => '2026-12-10'])->assertCreated();
            $morning = $base + ['shift_id' => $early->id, 'assignment_type' => 'specific_date', 'start_date' => '2026-12-11'];
            $message = 'The roster change would overlap a scheduled shift across 2026-12-10 and 2026-12-11.';
            $this->postJson($endpoint, $morning)->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->assertSame(1, $employee->shiftAssignments()->count());
            $this->postJson($endpoint, $morning + $handoff)->assertCreated();
            $this->patchJson('/api/v1/hr/shifts/'.$night->id, $scope + ['expected_version' => 1, 'end_time' => '06:00:01'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);

            $friday = $base + ['shift_id' => $early->id, 'assignment_type' => 'recurring', 'day_of_week' => 5, 'start_date' => '2027-01-01'];
            $this->postJson($endpoint, $friday)->assertCreated();
            $thursday = $base + ['shift_id' => $night->id, 'assignment_type' => 'recurring', 'day_of_week' => 4, 'start_date' => '2027-01-01'];
            $this->postJson($endpoint, $thursday)->assertUnprocessable()->assertJsonPath('errors.schedule.0',
                'The roster change would overlap a scheduled shift across 2027-01-07 and 2027-01-08.');

            $bounded = $base + ['shift_id' => $night->id, 'assignment_type' => 'date_range', 'start_date' => '2027-01-03', 'end_date' => '2027-01-07'];
            $this->postJson($endpoint, $bounded)->assertUnprocessable()->assertJsonPath('errors.schedule.0',
                'The roster change would overlap a scheduled shift across 2027-01-07 and 2027-01-08.');

            $exception = $this->postJson($endpoint, $base + [
                'shift_id' => $early->id, 'assignment_type' => 'specific_date', 'start_date' => '2027-01-08',
            ] + $handoff)->assertCreated()->json('data.id');
            $this->postJson($endpoint, $thursday)->assertUnprocessable()->assertJsonPath('errors.schedule.0',
                'The roster change would overlap a scheduled shift across 2027-01-14 and 2027-01-15.');
            $this->postJson($endpoint, $bounded)->assertCreated();
            $this->deleteJson("{$endpoint}/{$exception}", $scope + ['expected_version' => 1, 'reason' => 'Remove handoff exception'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', 'The roster change would overlap a scheduled shift across 2027-01-07 and 2027-01-08.');

            $rotation = $this->postJson('/api/v1/hr/shift-rotations', $scope + ['code' => 'ORDINARY-CYCLE', 'name' => 'Nine-day cycle', 'cycle_days' => 9])
                ->assertCreated()->json('data.id');
            $step = $this->postJson("/api/v1/hr/shift-rotations/{$rotation}/steps", $scope + ['day_sequence' => 9, 'shift_id' => $night->id])
                ->assertCreated()->json('data.id');
            $rotationAssignment = $scope + ['employee_id' => $employee->id, 'shift_rotation_id' => $rotation, 'anchor_date' => '2027-01-01'];
            $this->postJson('/api/v1/hr/shift-rotation-assignments', $rotationAssignment)
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', 'The roster change would overlap a scheduled shift across 2027-03-04 and 2027-03-05.');
            $this->postJson('/api/v1/hr/shift-rotation-assignments', $rotationAssignment + ['end_date' => '2027-03-03'])->assertCreated();
            $this->patchJson("/api/v1/hr/shift-rotations/{$rotation}/steps/{$step}", $scope + ['expected_version' => 1, 'day_sequence' => 1])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', 'The roster change would overlap a scheduled shift across 2027-01-28 and 2027-01-29.');
            $this->getJson("/api/v1/hr/shift-rotations/{$rotation}?".http_build_query($scope))->assertOk()
                ->assertJsonPath('data.steps.0.day_sequence', 9)->assertJsonPath('data.steps.0.row_version', 1);
        });
    }

    public function test_rotation_cycle_anchor_and_activation_reject_ordinary_overnight_overlaps(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'rotation-handoffs@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Rotation handoffs', 'code' => 'ROTATION-HANDOFFS']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $night = HrShift::query()->create($scope + ['code' => 'HND-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $early = HrShift::query()->create($scope + ['code' => 'HND-EARLY', 'name' => 'Early', 'start_time' => '05:00', 'end_time' => '13:00']);
            $employee = $this->createEmployee($tenantId, $org, 'Rotating staff', 'HND-STAFF');
            $rotations = '/api/v1/hr/shift-rotations';
            $assignments = '/api/v1/hr/shift-rotation-assignments';
            $friday = $scope + ['assignment_type' => 'recurring', 'day_of_week' => 5, 'start_date' => '2027-01-01', 'shift_id' => $early->id];
            $this->postJson('/api/v1/hr/shift-assignments', $friday + ['employee_id' => $employee->id])->assertCreated();
            $rotation = $this->postJson($rotations, $scope + ['code' => 'HND-WEEK', 'name' => 'Weekly cycle', 'cycle_days' => 7])->assertCreated()->json('data.id');
            $rotationUrl = "{$rotations}/{$rotation}";
            $this->postJson("{$rotationUrl}/steps", $scope + ['day_sequence' => 1, 'shift_id' => $night->id])->assertCreated();
            $assignment = $this->postJson($assignments, $scope + ['employee_id' => $employee->id, 'shift_rotation_id' => $rotation, 'anchor_date' => '2027-01-01'])
                ->assertCreated()->json('data.id');
            $assignmentUrl = "{$assignments}/{$assignment}";
            $week = $scope + ['expected_version' => 2];
            $assignmentVersion = $scope + ['expected_version' => 1];

            $this->patchJson($assignmentUrl, $assignmentVersion + ['anchor_date' => '2027-01-07'])->assertUnprocessable()
                ->assertJsonPath('errors.schedule.0', 'The roster change would overlap a scheduled shift across 2027-01-07 and 2027-01-08.');
            $this->patchJson($rotationUrl, $week + ['cycle_days' => 9])->assertUnprocessable()
                ->assertJsonPath('errors.schedule.0', 'The roster change would overlap a scheduled shift across 2027-01-28 and 2027-01-29.');
            $this->patchJson($rotationUrl, $week + ['status' => 'inactive'])->assertOk()->assertJsonPath('data.cycle_days', 7);
            $this->patchJson($assignmentUrl, $assignmentVersion + ['is_active' => false])->assertOk()->assertJsonPath('data.anchor_date', '2027-01-01');
            $this->patchJson($rotationUrl, $scope + ['expected_version' => 3, 'status' => 'active'])->assertOk();
            $this->patchJson($assignmentUrl, $scope + ['expected_version' => 2, 'is_active' => true, 'anchor_date' => '2027-01-07'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson($assignmentUrl, $scope + ['expected_version' => 2, 'is_active' => true, 'anchor_date' => '2027-01-02'])
                ->assertOk()->assertJsonPath('data.row_version', 3);
            $replacement = $this->postJson($rotations, $scope + ['code' => 'HND-SIX', 'name' => 'Six-day cycle', 'cycle_days' => 6])->assertCreated()->json('data.id');
            $this->postJson("{$rotations}/{$replacement}/steps", $scope + ['day_sequence' => 1, 'shift_id' => $night->id])->assertCreated();
            $this->patchJson($assignmentUrl, $scope + ['expected_version' => 3, 'shift_rotation_id' => $replacement])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');

            $open = $this->postJson($rotations, $scope + ['code' => 'HND-ACT', 'name' => 'Inactive cycle', 'cycle_days' => 7])->assertCreated()->json('data.id');
            $other = $this->createEmployee($tenantId, $org, 'Reactivated staff', 'HND-REACTIVATED');
            $this->postJson('/api/v1/hr/shift-assignments', $friday + ['employee_id' => $other->id])->assertCreated();
            $this->postJson($assignments, $scope + ['employee_id' => $other->id, 'shift_rotation_id' => $open, 'anchor_date' => '2027-01-07'])->assertCreated();
            $this->patchJson("{$rotations}/{$open}", $scope + ['expected_version' => 1, 'status' => 'inactive'])->assertOk();
            $this->postJson("{$rotations}/{$open}/steps", $scope + ['day_sequence' => 1, 'shift_id' => $night->id])->assertCreated();
            $this->patchJson("{$rotations}/{$open}", $scope + ['expected_version' => 3, 'status' => 'active'])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->getJson("{$rotations}/{$open}?".http_build_query($scope))->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.row_version', 3);

            $legacy = $this->createEmployee($tenantId, $org, 'Legacy roster staff', 'HND-LEGACY');
            $eight = $this->postJson($rotations, $scope + ['code' => 'HND-EIGHT', 'name' => 'Eight-day cycle', 'cycle_days' => 8])->assertCreated()->json('data.id');
            $this->postJson("{$rotations}/{$eight}/steps", $scope + ['day_sequence' => 1, 'shift_id' => $night->id])->assertCreated();
            $legacyAssignment = $this->postJson($assignments, $scope + ['employee_id' => $legacy->id, 'shift_rotation_id' => $eight, 'anchor_date' => '2027-01-07'])
                ->assertCreated()->json('data.id');
            $legacy->shiftAssignments()->create($friday + ['employee_id' => $legacy->id]);
            $this->patchJson("{$rotations}/{$eight}", $week + ['cycle_days' => 9])->assertUnprocessable()
                ->assertJsonPath('errors.schedule.0', 'The roster change would overlap a scheduled shift across 2027-03-11 and 2027-03-12.');
            $this->patchJson("{$rotations}/{$eight}", $week + ['cycle_days' => 16])->assertOk()->assertJsonPath('data.row_version', 3);
            $this->patchJson("{$assignments}/{$legacyAssignment}", $assignmentVersion + ['end_date' => '2027-03-10'])->assertOk();
            $this->patchJson("{$rotations}/{$eight}", $scope + ['expected_version' => 3, 'cycle_days' => 9])->assertOk()->assertJsonPath('data.row_version', 4);
        });
    }

    public function test_holiday_changes_do_not_expose_overnight_roster_conflicts(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'holiday-handoff@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Holiday roster', 'code' => 'HOLIDAY-ROSTER']);
            $employee = $this->createEmployee($tenantId, $org, 'Holiday staff', 'HOLIDAY-STAFF');
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $night = HrShift::query()->create($scope + ['code' => 'HOLIDAY-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $early = HrShift::query()->create($scope + ['code' => 'HOLIDAY-EARLY', 'name' => 'Early', 'start_time' => '05:00', 'end_time' => '13:00']);
            $calendars = '/api/v1/hr/holiday-calendars';
            $calendar = $this->postJson($calendars, ['tenant_id' => $tenantId, 'code' => 'DEFAULT', 'name' => 'Default', 'calendar_year' => 2026, 'is_default' => true])
                ->assertCreated()->json('data.id');
            $holiday = $this->postJson("{$calendars}/{$calendar}/holidays", ['tenant_id' => $tenantId, 'name' => 'Holiday', 'holiday_date' => '2026-12-11'])
                ->assertCreated()->json('data.id');
            $assignments = '/api/v1/hr/shift-assignments';
            $this->postJson($assignments, $scope + ['employee_id' => $employee->id, 'shift_id' => $night->id, 'assignment_type' => 'specific_date', 'start_date' => '2026-12-10'])->assertCreated();
            $morning = $this->postJson($assignments, $scope + ['employee_id' => $employee->id, 'shift_id' => $early->id, 'assignment_type' => 'date_range', 'start_date' => '2026-12-11', 'end_date' => '2026-12-11'])
                ->assertCreated()->json('data.id');

            $version = ['tenant_id' => $tenantId, 'expected_version' => 1];
            $holidayUrl = '/api/v1/hr/holidays/'.$holiday;
            $this->patchJson($holidayUrl, $version + ['holiday_date' => '2026-12-12'])->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->deleteJson($holidayUrl, $version)->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->patchJson("{$calendars}/{$calendar}", $version + ['is_default' => false])->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->deleteJson("{$calendars}/{$calendar}", $version)->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $this->postJson($calendars, ['tenant_id' => $tenantId, 'code' => 'NEW-DEFAULT', 'name' => 'Replacement', 'calendar_year' => 2026, 'is_default' => true])
                ->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $branchCalendar = $scope + ['code' => 'BRANCH', 'name' => 'Branch calendar', 'calendar_year' => 2026];
            $this->postJson($calendars, $branchCalendar)->assertUnprocessable()->assertJsonValidationErrors('schedule');
            $otherOrg = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Other branch', 'code' => 'HOLIDAY-OTHER']);
            $this->postJson($calendars, array_replace($branchCalendar, ['organization_unit_id' => $otherOrg, 'code' => 'OTHER-BRANCH']))->assertCreated();

            $this->getJson("{$calendars}/{$calendar}?tenant_id={$tenantId}")->assertOk()
                ->assertJsonPath('data.is_default', true)->assertJsonPath('data.row_version', 1)
                ->assertJsonPath('data.holidays.0.row_version', 1)->assertJsonPath('data.holidays.0.holiday_date', '2026-12-11');
            $this->patchJson("{$calendars}/{$calendar}", $version + ['name' => 'Named calendar', 'is_default' => true])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $this->patchJson($holidayUrl, $version + ['name' => 'Named holiday'])->assertOk();
            $this->deleteJson("{$assignments}/{$morning}", $scope + ['expected_version' => 1, 'reason' => 'Remove early shift'])->assertOk();
            $this->postJson($calendars, $branchCalendar)->assertCreated();
            $this->deleteJson($holidayUrl, ['tenant_id' => $tenantId, 'expected_version' => 2])->assertNoContent();
        });
    }

    public function test_rotation_changes_preserve_existing_overnight_cover(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'rotation-overlap@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Rotation roster', 'code' => 'ROTATION-COVER']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $absent = $this->createEmployee($tenantId, $org, 'Absent', 'ROT-COVER-A');
            $cover = $this->createEmployee($tenantId, $org, 'Cover', 'ROT-COVER-B');
            $night = HrShift::query()->create($scope + ['code' => 'ROT-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $early = HrShift::query()->create($scope + ['code' => 'ROT-EARLY', 'name' => 'Early', 'start_time' => '05:00', 'end_time' => '13:00']);
            $handoff = HrShift::query()->create($scope + ['code' => 'ROT-HANDOFF', 'name' => 'Handoff', 'start_time' => '06:00', 'end_time' => '14:00']);
            $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id, 'shift_id' => $night->id, 'reallocation_date' => '2026-12-10',
            ])->assertCreated();

            $rotation = $this->postJson('/api/v1/hr/shift-rotations', $scope + [
                'code' => 'ROT-COVER', 'name' => 'Two-day rotation', 'cycle_days' => 2,
            ])->assertCreated()->json('data.id');
            $patternPath = '/api/v1/hr/shift-rotations/'.$rotation;
            $stepPath = $patternPath.'/steps';
            $this->postJson($stepPath, $scope + ['day_sequence' => 1, 'shift_id' => $early->id])->assertCreated();
            $second = $this->postJson($stepPath, $scope + ['day_sequence' => 2, 'shift_id' => $handoff->id])->assertCreated()->json('data.id');

            $assignPath = '/api/v1/hr/shift-rotation-assignments';
            $assignment = $scope + ['employee_id' => $cover->id, 'shift_rotation_id' => $rotation];
            $message = 'The roster change would overlap a cover shift across 2026-12-10 and 2026-12-11.';
            $this->postJson($assignPath, $assignment + ['anchor_date' => '2026-12-11'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->getJson($assignPath.'?'.http_build_query($scope))->assertOk()->assertJsonCount(0, 'data');
            $saved = $this->postJson($assignPath, $assignment + ['anchor_date' => '2026-12-10'])
                ->assertCreated()->assertJsonPath('data.row_version', 1)->json('data.id');

            $this->patchJson("{$assignPath}/{$saved}", $scope + ['expected_version' => 1, 'anchor_date' => '2026-12-11'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->patchJson("{$stepPath}/{$second}", $scope + ['expected_version' => 1, 'shift_id' => $early->id])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->patchJson($patternPath, $scope + ['expected_version' => 3, 'cycle_days' => 1])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->getJson($patternPath.'?'.http_build_query($scope))->assertOk()
                ->assertJsonPath('data.row_version', 3)->assertJsonPath('data.cycle_days', 2)
                ->assertJsonPath('data.steps.1.row_version', 1)->assertJsonPath('data.steps.1.shift_id', $handoff->id);

            $fallback = $this->postJson('/api/v1/hr/shift-assignments', $scope + [
                'employee_id' => $cover->id, 'shift_id' => $early->id, 'assignment_type' => 'recurring', 'day_of_week' => 5,
            ])->assertCreated()->json('data.id');
            $this->deleteJson("{$stepPath}/{$second}", $scope + ['expected_version' => 1])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->deleteJson("{$assignPath}/{$saved}", $scope + ['expected_version' => 1])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->patchJson($patternPath, $scope + ['expected_version' => 3, 'status' => 'inactive'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->getJson("{$assignPath}/{$saved}?".http_build_query($scope))->assertOk()
                ->assertJsonPath('data.is_active', true)->assertJsonPath('data.row_version', 1);

            $this->deleteJson('/api/v1/hr/shift-assignments/'.$fallback, $scope + ['expected_version' => 1, 'reason' => 'Remove conflicting fallback'])->assertOk();
            $this->patchJson($patternPath, $scope + ['expected_version' => 3, 'status' => 'inactive'])->assertOk();
            $this->patchJson("{$stepPath}/{$second}", $scope + ['expected_version' => 1, 'shift_id' => $early->id])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $this->patchJson($patternPath, $scope + ['expected_version' => 5, 'status' => 'active'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->deleteJson("{$stepPath}/{$second}", $scope + ['expected_version' => 2])->assertNoContent();
            $this->patchJson($patternPath, $scope + ['expected_version' => 6, 'status' => 'active'])->assertOk();
            $this->postJson($stepPath, $scope + ['day_sequence' => 2, 'shift_id' => $early->id])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->getJson($patternPath.'?'.http_build_query($scope))->assertOk()
                ->assertJsonPath('data.row_version', 7)->assertJsonCount(1, 'data.steps');
        });
    }

    public function test_shift_template_timing_changes_preserve_existing_cover_commitments(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->andReturnTrue();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'template-overlap@example.test']);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Template roster', 'code' => 'TEMPLATE-COVER']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $absent = $this->createEmployee($tenantId, $org, 'Absent', 'TEMPLATE-A');
            $cover = $this->createEmployee($tenantId, $org, 'Cover', 'TEMPLATE-B');
            $night = HrShift::query()->create($scope + ['code' => 'TEMPLATE-NIGHT', 'name' => 'Overnight', 'start_time' => '22:00', 'end_time' => '06:00']);
            $handoff = HrShift::query()->create($scope + ['code' => 'TEMPLATE-HANDOFF', 'name' => 'Handoff', 'start_time' => '06:00', 'end_time' => '14:00']);
            $this->postJson('/api/v1/hr/shift-reallocations', $scope + [
                'absent_employee_id' => $absent->id, 'cover_employee_id' => $cover->id, 'shift_id' => $night->id, 'reallocation_date' => '2026-12-10',
            ])->assertCreated();

            $direct = $this->postJson('/api/v1/hr/shift-assignments', $scope + [
                'employee_id' => $cover->id, 'shift_id' => $handoff->id, 'assignment_type' => 'specific_date', 'start_date' => '2026-12-11',
            ])->assertCreated()->json('data.id');
            $message = 'The roster change would overlap a cover shift across 2026-12-10 and 2026-12-11.';
            $handoffPath = '/api/v1/hr/shifts/'.$handoff->id;
            $this->patchJson($handoffPath, $scope + ['expected_version' => 1, 'start_time' => '05:59:59'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->patchJson('/api/v1/hr/shifts/'.$night->id, $scope + ['expected_version' => 1, 'end_time' => '06:00:01'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->getJson($handoffPath.'?'.http_build_query($scope))->assertOk()->assertJsonPath('data.row_version', 1);

            $rotationId = $this->postJson('/api/v1/hr/shift-rotations', $scope + ['code' => 'TEMPLATE-ROT', 'name' => 'Template cycle', 'cycle_days' => 1])
                ->assertCreated()->json('data.id');
            $this->postJson("/api/v1/hr/shift-rotations/{$rotationId}/steps", $scope + ['day_sequence' => 1, 'shift_id' => $handoff->id])->assertCreated();
            $this->postJson('/api/v1/hr/shift-rotation-assignments', $scope + [
                'employee_id' => $cover->id, 'shift_rotation_id' => $rotationId, 'anchor_date' => '2026-12-11',
            ])->assertCreated();
            $this->deleteJson('/api/v1/hr/shift-assignments/'.$direct, $scope + ['expected_version' => 1, 'reason' => 'Use assigned rotation'])->assertOk();
            $this->patchJson($handoffPath, $scope + ['expected_version' => 1, 'start_time' => '05:00'])
                ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $message);
            $this->patchJson($handoffPath, $scope + ['expected_version' => 1, 'start_time' => '06:15', 'name' => 'Later handoff'])
                ->assertOk()->assertJsonPath('data.row_version', 2)->assertJsonPath('data.name', 'Later handoff');
        });
    }

    public function test_holiday_priority_calendar_scoping_double_time_and_absent_reallocation_and_inactive_rotation(): void
    {
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgA = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Org A', 'code' => 'ORG-A']);
            $orgB = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Org B', 'code' => 'ORG-B']);

            $empA = $this->createEmployee($tenantId, $orgA, 'OrgA Emp', 'EMP-ORGA');
            $empB = $this->createEmployee($tenantId, $orgB, 'OrgB Emp', 'EMP-ORGB');
            $empCover = $this->createEmployee($tenantId, $orgA, 'Cover Emp', 'EMP-COV');

            $rosterService = app(ShiftRosterService::class);
            $attendanceEngine = app(AttendanceCalculationEngine::class);
            $payrollIntegration = app(PayrollAttendanceIntegrationService::class);

            $shift = HrShift::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgA,
                'code' => 'HOL-S1',
                'name' => 'Standard Shift',
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'status' => ShiftStatus::Active,
            ]);

            // Assign recurring Monday (day 1) shift to empA & empB
            HrShiftAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgA,
                'employee_id' => $empA->id,
                'shift_id' => $shift->id,
                'assignment_type' => ShiftAssignmentType::Recurring,
                'day_of_week' => 1,
            ]);
            HrShiftAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgB,
                'employee_id' => $empB->id,
                'shift_id' => $shift->id,
                'assignment_type' => ShiftAssignmentType::Recurring,
                'day_of_week' => 1,
            ]);

            // Create Org A calendar (not default) with holiday on Monday 2026-12-07
            $calA = HrHolidayCalendar::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgA,
                'code' => 'CAL-A-2026',
                'name' => 'Org A 2026',
                'calendar_year' => 2026,
                'is_default' => false,
            ]);
            $holiday = HrHoliday::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgA,
                'calendar_id' => $calA->id,
                'name' => 'Org A Founders Day',
                'holiday_date' => '2026-12-07',
                'overtime_multiplier' => '2.50',
            ]);

            // Create Tenant Default calendar with holiday on Monday 2026-12-14
            $calDefault = HrHolidayCalendar::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => null,
                'code' => 'CAL-DEF-2026',
                'name' => 'Default 2026',
                'calendar_year' => 2026,
                'is_default' => true,
            ]);
            HrHoliday::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => null,
                'calendar_id' => $calDefault->id,
                'name' => 'National Day',
                'holiday_date' => '2026-12-14',
            ]);

            // On 2026-12-07: empA gets holiday (overrides recurring!), empB gets recurring shift (Org A calendar does NOT leak to Org B)
            $resA = $rosterService->resolveShift($tenantId, (int) $empA->id, '2026-12-07');
            $resB = $rosterService->resolveShift($tenantId, (int) $empB->id, '2026-12-07');
            $this->assertTrue($resA->isHoliday);
            $this->assertSame('holiday', $resA->resolutionSource);
            $this->assertFalse($resB->isHoliday);
            $this->assertSame('recurring', $resB->resolutionSource);

            // On 2026-12-14: empB has no org-specific calendar, so falls back to is_default calendar -> Holiday!
            $resBDefault = $rosterService->resolveShift($tenantId, (int) $empB->id, '2026-12-14');
            $this->assertTrue($resBDefault->isHoliday);
            $this->assertSame('National Day', $resBDefault->holidayName);

            // Batch resolution matches single resolution
            $batch = $rosterService->resolveRosterBatch($tenantId, [(int) $empA->id, (int) $empB->id], '2026-12-07', '2026-12-14');
            $this->assertTrue($batch[$empA->id]['2026-12-07']->isHoliday);
            $this->assertFalse($batch[$empB->id]['2026-12-07']->isHoliday);
            $this->assertTrue($batch[$empB->id]['2026-12-14']->isHoliday);

            // Emp A works 4 hours on holiday 2026-12-07 -> double_time_minutes = 240 -> payroll double_time_hours = 4.00
            $attendanceEngine->recordPunch($tenantId, new PunchData(employeeId: (int) $empA->id, punchType: PunchType::In, punchTime: '2026-12-07 09:00:00'));
            $attendanceEngine->recordPunch($tenantId, new PunchData(employeeId: (int) $empA->id, punchType: PunchType::Out, punchTime: '2026-12-07 13:00:00'));

            $agg = $payrollIntegration->aggregateAttendance($tenantId, (int) $empA->id, '2026-12-01', '2026-12-31');
            $this->assertSame('4.00', $agg['double_time_hours']);
            $this->assertSame(['2.50' => 240], $agg['holiday_overtime_minutes_by_multiplier']);
            $holiday->update(['overtime_multiplier' => '3.00']);
            $updated = $payrollIntegration->aggregateAttendance($tenantId, (int) $empA->id, '2026-12-01', '2026-12-31');
            $this->assertSame(['2.50' => 240], $updated['holiday_overtime_minutes_by_multiplier']);

            // Absent reallocation: empB is absent on 2026-12-21 (Monday), covered by empCover
            $rosterService->reallocateCover($tenantId, new ShiftReallocationData(
                absentEmployeeId: (int) $empB->id,
                coverEmployeeId: (int) $empCover->id,
                shiftId: (int) $shift->id,
                reallocationDate: '2026-12-21',
                reasonCode: ShiftReallocationReason::SickCover,
            ));

            $absentResolved = $rosterService->resolveShift($tenantId, (int) $empB->id, '2026-12-21');
            $coverResolved = $rosterService->resolveShift($tenantId, (int) $empCover->id, '2026-12-21');
            $this->assertNull($absentResolved->shift);
            $this->assertFalse($absentResolved->isWorkingDay);
            $this->assertSame('reallocation_absent', $absentResolved->resolutionSource);
            $this->assertSame('reallocation', $coverResolved->resolutionSource);
            $this->assertSame((int) $shift->id, (int) $coverResolved->shift?->id);

            $batchRealloc = $rosterService->resolveRosterBatch($tenantId, [(int) $empB->id, (int) $empCover->id], '2026-12-21', '2026-12-21');
            $this->assertSame('reallocation_absent', $batchRealloc[$empB->id]['2026-12-21']->resolutionSource);
            $this->assertSame('reallocation', $batchRealloc[$empCover->id]['2026-12-21']->resolutionSource);

            // Inactive rotation is ignored in both resolveShift and resolveRosterBatch
            $inactiveRot = HrShiftRotation::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgA,
                'code' => 'INACT-ROT',
                'name' => 'Inactive Rotation',
                'cycle_days' => 2,
                'status' => 'active',
            ]);
            HrShiftRotationStep::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgA,
                'shift_rotation_id' => $inactiveRot->id,
                'day_sequence' => 1,
                'shift_id' => $shift->id,
            ]);
            $rosterService->assignRotation($tenantId, (int) $empCover->id, (int) $inactiveRot->id, '2026-12-22');
            $inactiveRot->update(['status' => 'inactive', 'row_version' => 2]);

            $rotResolved = $rosterService->resolveShift($tenantId, (int) $empCover->id, '2026-12-22');
            $this->assertSame('rest_day', $rotResolved->resolutionSource);
            $batchRot = $rosterService->resolveRosterBatch($tenantId, [(int) $empCover->id], '2026-12-22', '2026-12-22');
            $this->assertSame('rest_day', $batchRot[$empCover->id]['2026-12-22']->resolutionSource);
        });
    }

    public function test_assignments_reallocations_and_rotations_new_endpoints_and_occ(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'crud-'.Str::lower(Str::random(6)).'@example.test',
            ]);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-CRUD']);
            $emp1 = $this->createEmployee($tenantId, $orgId, 'Emp 1', 'EMP-C1');
            $emp2 = $this->createEmployee($tenantId, $orgId, 'Emp 2', 'EMP-C2');
            $anotherOrg = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Other Team', 'code' => 'HQ-OTHER']);
            $this->createEmployee($tenantId, $anotherOrg, 'Another employee', 'EMP-OTHER');
            $roster = "/api/v1/hr/roster?tenant_id={$tenantId}&organization_unit_id={$orgId}&start_date=2026-12-01";
            $this->getJson($roster.'&end_date=2026-12-03&per_page=1&page=2')
                ->assertOk()->assertJsonPath('current_page', 2)->assertJsonPath('total', 2)
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $emp2->id)
                ->assertJsonCount(3, 'data.0.days');
            $this->getJson($roster.'&end_date=2027-12-01')->assertUnprocessable()->assertJsonValidationErrors('end_date');

            $shiftRes = $this->postJson('/api/v1/hr/shifts', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'CRUD-S1',
                'name' => 'Crud Shift',
                'start_time' => '09:00',
                'end_time' => '17:00',
            ])->assertStatus(201);
            $shiftId = (int) $shiftRes->json('data.id');

            // Assignment required_if validation
            $this->postJson('/api/v1/hr/shift-assignments', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $emp1->id,
                'shift_id' => $shiftId,
                'assignment_type' => ShiftAssignmentType::Recurring->value,
            ])->assertStatus(422);

            $assignRes = $this->postJson('/api/v1/hr/shift-assignments', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $emp1->id,
                'shift_id' => $shiftId,
                'assignment_type' => ShiftAssignmentType::Recurring->value,
                'day_of_week' => 2,
            ])->assertStatus(201);
            $assignId = (int) $assignRes->json('data.id');

            $this->getJson("/api/v1/hr/shift-assignments/{$assignId}?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertStatus(200)
                ->assertJsonPath('data.day_of_week', 2);

            $this->patchJson("/api/v1/hr/shift-assignments/{$assignId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 99,
                'day_of_week' => 3,
            ])->assertStatus(409);

            $this->patchJson("/api/v1/hr/shift-assignments/{$assignId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'day_of_week' => 3,
            ])->assertStatus(200)
                ->assertJsonPath('data.day_of_week', 3)
                ->assertJsonPath('data.row_version', 2);

            // Cancel and re-cancel guard
            $this->deleteJson("/api/v1/hr/shift-assignments/{$assignId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
                'reason' => 'No longer needed',
            ])->assertStatus(200);

            $this->deleteJson("/api/v1/hr/shift-assignments/{$assignId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 3,
                'reason' => 'Cancel again',
            ])->assertStatus(422);

            // Specific-date assignment update cannot move onto approved leave date
            $leaveType = HrLeaveType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'AL-SH',
                'name' => 'Annual Leave',
                'is_paid' => true,
            ]);
            HrLeaveRequest::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $emp1->id,
                'leave_type_id' => $leaveType->id,
                'start_date' => '2026-12-27',
                'end_date' => '2026-12-27',
                'duration_type' => LeaveDurationType::FullDay,
                'total_days' => '1.00',
                'reason' => 'Vacation',
                'status' => LeaveRequestStatus::Approved,
            ]);
            $specAssignRes = $this->postJson('/api/v1/hr/shift-assignments', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $emp1->id,
                'shift_id' => $shiftId,
                'assignment_type' => ShiftAssignmentType::SpecificDate->value,
                'start_date' => '2026-12-26',
            ])->assertStatus(201);
            $specAssignId = (int) $specAssignRes->json('data.id');

            $this->patchJson("/api/v1/hr/shift-assignments/{$specAssignId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'start_date' => '2026-12-27',
            ])->assertStatus(422);

            // Reallocation show, update OCC, duplicate guard, destroy OCC
            $reallocRes = $this->postJson('/api/v1/hr/shift-reallocations', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'absent_employee_id' => $emp1->id,
                'cover_employee_id' => $emp2->id,
                'shift_id' => $shiftId,
                'reallocation_date' => '2026-12-28',
            ])->assertStatus(201);
            $reallocId = (int) $reallocRes->json('data.id');

            // Duplicate absent on same date -> 422
            $this->postJson('/api/v1/hr/shift-reallocations', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'absent_employee_id' => $emp1->id,
                'cover_employee_id' => $emp2->id,
                'shift_id' => $shiftId,
                'reallocation_date' => '2026-12-28',
            ])->assertStatus(422);

            $this->postJson('/api/v1/hr/shift-reallocations', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'absent_employee_id' => $emp2->id,
                'cover_employee_id' => $emp1->id,
                'shift_id' => $shiftId,
                'reallocation_date' => '2026-12-28',
            ])->assertUnprocessable();

            $this->getJson("/api/v1/hr/shift-reallocations/{$reallocId}?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertStatus(200);

            $this->patchJson("/api/v1/hr/shift-reallocations/{$reallocId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'notes' => 'Updated cover note',
            ])->assertStatus(200)
                ->assertJsonPath('data.notes', 'Updated cover note')
                ->assertJsonPath('data.row_version', 2);

            $this->deleteJson("/api/v1/hr/shift-reallocations/{$reallocId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 99,
            ])->assertStatus(409);

            $this->deleteJson("/api/v1/hr/shift-reallocations/{$reallocId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
            ])->assertStatus(204);

            // Rotation step update, cycle_days shrink cleanup, rotation assignment show & update OCC
            $rotRes = $this->postJson('/api/v1/hr/shift-rotations', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'ROT-SHRINK',
                'name' => 'Shrinkable Rotation',
                'cycle_days' => 5,
            ])->assertStatus(201);
            $rotId = (int) $rotRes->json('data.id');

            $step1Res = $this->postJson("/api/v1/hr/shift-rotations/{$rotId}/steps", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'day_sequence' => 1,
                'shift_id' => $shiftId,
            ])->assertStatus(201);
            $step1Id = (int) $step1Res->json('data.id');

            $this->postJson("/api/v1/hr/shift-rotations/{$rotId}/steps", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'day_sequence' => 5,
                'shift_id' => $shiftId,
            ])->assertStatus(201);

            $this->patchJson("/api/v1/hr/shift-rotations/{$rotId}/steps/{$step1Id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'notes' => 'Day 1 updated',
            ])->assertStatus(200)
                ->assertJsonPath('data.notes', 'Day 1 updated')
                ->assertJsonPath('data.row_version', 2);

            // Reduce cycle_days from 5 to 3 -> step with day_sequence=5 is cleaned up
            $this->patchJson("/api/v1/hr/shift-rotations/{$rotId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 4,
                'cycle_days' => 3,
            ])->assertStatus(200)
                ->assertJsonCount(1, 'data.steps');

            $rotAssignRes = $this->postJson('/api/v1/hr/shift-rotation-assignments', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $emp1->id,
                'shift_rotation_id' => $rotId,
                'anchor_date' => '2026-12-01',
            ])->assertStatus(201);
            $rotAssignId = (int) $rotAssignRes->json('data.id');

            $this->getJson("/api/v1/hr/shift-rotation-assignments/{$rotAssignId}?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertStatus(200);

            $this->patchJson("/api/v1/hr/shift-rotation-assignments/{$rotAssignId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'end_date' => '2026-12-31',
            ])->assertStatus(200)
                ->assertJsonPath('data.row_version', 2);
        });
    }

    private function tenant(): int
    {
        $now = now();
        $code = Str::upper(Str::random(6));

        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => $code,
            'name' => 'Shift Phase1A Corp '.$code,
            'slug' => 'shift-phase1a-'.strtolower($code),
            'status' => 'active',
            'row_version' => 1,
            'status_reason' => 'Shift Phase 1A Test',
            'status_changed_at' => $now,
            'activated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        ActiveTenantSubscriptionFixture::create($tenantId);

        return $tenantId;
    }

    private function createEmployee(int $tenantId, int $orgId, string $name, string $number, ?int $userId = null): HrEmployee
    {
        $dept = HrDepartment::query()->firstOrCreate(
            ['tenant_id' => $tenantId, 'code' => 'OPS-SH'],
            ['organization_unit_id' => $orgId, 'name' => 'Operations']
        );

        return HrEmployee::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgId,
            'user_id' => $userId,
            'department_id' => $dept->id,
            'employee_number' => $number,
            'code' => $number,
            'first_name' => $name,
            'last_name' => 'Staff',
            'display_name' => $name.' Staff',
            'status' => EmployeeStatus::Active,
            'joined_date' => '2026-01-01',
        ]);
    }
}

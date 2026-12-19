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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Audit\Contracts\AuditRecorderInterface;
use Modules\Configuration\Contracts\ConfigurationResolverInterface;
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Hr\Biometric\Jobs\SyncBiometricDeviceJob;
use Modules\Hr\Biometric\Services\BiometricLogIngestionService;
use Modules\Hr\DTOs\EmployeeAvailabilityData;
use Modules\Hr\DTOs\PunchData;
use Modules\Hr\DTOs\RawBiometricPunchData;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\BiometricProtocol;
use Modules\Hr\Enums\CredentialStatus;
use Modules\Hr\Enums\CredentialType;
use Modules\Hr\Enums\EmployeeAvailabilityStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\LeaveAccrualFrequency;
use Modules\Hr\Enums\LeaveDurationType;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Enums\PunchType;
use Modules\Hr\Enums\RawPunchSyncStatus;
use Modules\Hr\Enums\RegularizationStatus;
use Modules\Hr\Enums\RegularizationType;
use Modules\Hr\Enums\ShiftAssignmentType;
use Modules\Hr\Models\HrAttendanceGeofence;
use Modules\Hr\Models\HrAttendanceKiosk;
use Modules\Hr\Models\HrAttendancePeriodClosure;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrAttendanceRegularization;
use Modules\Hr\Models\HrBiometricDevice;
use Modules\Hr\Models\HrBiometricRawPunch;
use Modules\Hr\Models\HrDepartment;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeAttendanceCredential;
use Modules\Hr\Models\HrEmploymentType;
use Modules\Hr\Models\HrHoliday;
use Modules\Hr\Models\HrHolidayCalendar;
use Modules\Hr\Models\HrLeavePolicy;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrLeaveType;
use Modules\Hr\Models\HrShift;
use Modules\Hr\Models\HrShiftAssignment;
use Modules\Hr\Services\AttendanceCalculationEngine;
use Modules\Hr\Services\AttendancePeriodService;
use Modules\Hr\Services\Capture\Adapters\ManualEntryCaptureAdapter;
use Modules\Hr\Services\Capture\DynamicQrSecurityService;
use Modules\Hr\Services\EmployeeAvailabilityService;
use Modules\Hr\Services\ShiftRosterService;
use Modules\Payroll\Enums\CalculationType;
use Modules\Payroll\Enums\PayrollCycleType;
use Modules\Payroll\Enums\SalaryComponentType;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollSalaryComponent;
use Modules\Payroll\Models\PayrollSalaryStructure;
use Modules\Payroll\Models\PayrollSalaryStructureItem;
use Modules\Payroll\Services\PayrollAttendanceIntegrationService;
use Modules\Payroll\Services\PayrollCalculationEngine;
use Modules\User\Models\UserModel;
use Modules\User\Models\UserOrganizationUnitModel;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class AttendancePhase3Test extends TestCase
{
    use RefreshDatabase;

    public function test_service_availability_applies_only_the_requested_local_date_and_time(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('Asia/Colombo');
        $this->travelTo(now()->setDate(2026, 11, 19)->setTime(12, 0));
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenant)));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'ATT-AVAIL']);
            $employee = $this->createEmployee($tenant, $org, 'Worker', 'ATT-AVAIL1');
            $availability = app(EmployeeAvailabilityService::class);
            $availability->create($employee, new EmployeeAvailabilityData(EmployeeAvailabilityStatus::Unavailable, '2026-11-20'));
            $lookup = function (string $at) use ($tenant, $org) {
                return $this->getJson('/api/v1/hr/employees/lookup/service-available?'.http_build_query([
                    'tenant_id' => $tenant, 'organization_unit_id' => $org, 'at' => $at,
                ]))->assertOk();
            };
            $lookup('2026-11-19T12:00:00Z')->assertJsonPath('data.0.id', $employee->id);
            $lookup('2026-11-19T20:00:00Z')->assertJsonCount(0, 'data');
            $lookup('2026-11-21T12:00:00Z')->assertJsonPath('data.0.id', $employee->id);

            $availability->create($employee, new EmployeeAvailabilityData(EmployeeAvailabilityStatus::Available, '2026-11-20'));
            $lookup('2026-11-19T20:00:00Z')->assertJsonPath('data.0.id', $employee->id);
            $availability->create($employee, new EmployeeAvailabilityData(
                EmployeeAvailabilityStatus::Assigned, startsAt: '2026-11-20T08:00:00+05:30', endsAt: '2026-11-20T09:00:00+05:30',
            ));
            $lookup('2026-11-20T03:00:00Z')->assertJsonCount(0, 'data');
            $lookup('2026-11-20T04:00:00Z')->assertJsonPath('data.0.id', $employee->id);
        });
    }

    public function test_unobserved_future_punches_are_rejected_by_capture_and_import(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(now()->setDate(2026, 11, 20)->setTime(12, 0));
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $user = $this->createUser($tenant);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $this->app->instance(PermissionCheckerInterface::class, new class implements PermissionCheckerInterface
            {
                public function allows(int $userId, int $tenantId, string $permission): bool
                {
                    return true;
                }
            });
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'ATT-FUTURE']);
            $employee = $this->createEmployee($tenant, $org, 'Worker', 'ATT-FUTURE1', $user);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];

            $this->postJson('/api/v1/hr/attendance/punch', $scope + [
                'employee_id' => $employee->id, 'punch_type' => 'out', 'punch_time' => '2026-11-21T17:00:00+05:30',
            ])->assertUnprocessable();
            $csv = "employee_code,date,time,punch_type\nATT-FUTURE1,2026-11-19,08:00:00,in\nATT-FUTURE1,2026-11-21,17:00:00,out";
            $this->postJson('/api/v1/hr/attendance/capture/import/preview', $scope + ['csv_content' => $csv])
                ->assertOk()->assertJsonPath('data.valid_rows', 1)->assertJsonPath('data.invalid_rows', 1);
            $this->postJson('/api/v1/hr/attendance/capture/import/commit', $scope + ['csv_content' => $csv, 'file_name' => 'punches.csv'])
                ->assertUnprocessable();
            self::assertSame(0, $employee->attendancePunches()->count());
            self::assertSame(0, $employee->attendanceRecords()->count());
        });
    }

    public function test_correcting_outer_punches_preserves_other_work_sessions(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(now()->setDate(2026, 11, 21)->setTime(12, 0));
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $user = $this->createUser($tenant);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'ATT-SESSIONS']);
            $employee = $this->createEmployee($tenant, $org, 'Worker', 'ATT-SESSIONS1', $user);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $engine = app(AttendanceCalculationEngine::class);
            $punches = [];
            foreach (['08:00' => PunchType::In, '12:00' => PunchType::Out, '13:00' => PunchType::In, '17:00' => PunchType::Out] as $time => $type) {
                $punches[] = $engine->recordPunch($tenant, new PunchData(
                    employeeId: $employee->id, punchType: $type, punchTime: "2026-11-20 $time:00",
                ));
            }

            $record = $employee->attendanceRecords()->firstOrFail();
            self::assertSame(480, $record->total_worked_minutes);
            $request = $scope + [
                'employee_id' => $employee->id, 'attendance_date' => '2026-11-20', 'attendance_record_id' => $record->id,
                'regularization_type' => 'incorrect_time', 'reason_code' => 'incorrect_time', 'employee_notes' => 'Checked against the work log',
            ];
            $invalidId = $this->postJson('/api/v1/hr/attendance/regularize', $request + [
                'proposed_clock_in' => '2026-11-20 13:30:00',
            ])->assertCreated()->json('data.id');
            $this->patchJson("/api/v1/hr/attendance/regularizations/{$invalidId}/action", $scope + ['expected_version' => 1, 'approve' => true])
                ->assertUnprocessable();
            self::assertSame(480, $record->refresh()->total_worked_minutes);
            self::assertSame(4, $record->punches()->where('is_ignored', false)->count());

            $correctionId = $this->postJson('/api/v1/hr/attendance/regularize', $request + [
                'proposed_clock_in' => '2026-11-20 08:30:00', 'proposed_clock_out' => '2026-11-20 17:15:00',
            ])->assertCreated()->json('data.id');
            $this->patchJson("/api/v1/hr/attendance/regularizations/{$correctionId}/action", $scope + ['expected_version' => 1, 'approve' => true])
                ->assertOk()->assertJsonPath('data.status', 'approved');

            self::assertSame(465, $record->refresh()->total_worked_minutes);
            self::assertFalse($record->requires_regularization);
            self::assertSame([true, false, false, true], array_map(static fn ($punch) => $punch->refresh()->is_ignored, $punches));
            self::assertSame(6, $record->punches()->count());
        });
    }

    public function test_regularization_requires_times_that_address_the_reported_error(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->travelTo(now()->setDate(2026, 11, 20)->setTime(12, 0));
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $user = $this->createUser($tenant);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'ATT-CORRECTION']);
            $employee = $this->createEmployee($tenant, $org, 'Worker', 'ATT-CORRECTION1', $user);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $base = $scope + [
                'employee_id' => $employee->id, 'attendance_date' => '2026-11-19',
                'reason_code' => 'missed', 'employee_notes' => 'Correction requested',
            ];
            $url = '/api/v1/hr/attendance/regularize';
            $this->postJson($url, $base + ['regularization_type' => 'forgot_to_punch'])->assertUnprocessable();
            $this->postJson($url, $base + [
                'regularization_type' => 'both_missing', 'proposed_clock_in' => '2026-11-19 08:00:00',
            ])->assertUnprocessable();
            $this->postJson($url, $base + [
                'regularization_type' => 'missing_in', 'proposed_clock_out' => '2026-11-19 17:00:00',
            ])->assertUnprocessable();
            $this->postJson($url, array_replace($base, [
                'attendance_date' => '2026-11-21', 'regularization_type' => 'missing_in',
                'proposed_clock_in' => '2026-11-21 08:00:00',
            ]))->assertUnprocessable();
            self::assertSame(0, HrAttendanceRegularization::query()->count());

            $legacy = HrAttendanceRegularization::query()->create($base + [
                'regularization_type' => RegularizationType::ForgotToPunch,
                'status' => RegularizationStatus::Pending,
            ]);
            $action = "/api/v1/hr/attendance/regularizations/{$legacy->id}/action";
            $this->patchJson($action, $scope + ['expected_version' => 1, 'approve' => true])->assertUnprocessable();
            self::assertSame(RegularizationStatus::Pending, $legacy->refresh()->status);
            self::assertSame(0, $employee->attendanceRecords()->count());
            $this->patchJson($action, $scope + ['expected_version' => 1, 'approve' => false])->assertOk();

            $this->postJson($url, $base + [
                'regularization_type' => 'both_missing',
                'proposed_clock_in' => '2026-11-19 08:00:00',
                'proposed_clock_out' => '2026-11-19 17:00:00',
            ])->assertCreated();
        });
    }

    public function test_a_second_work_session_within_the_duplicate_window_keeps_both_pairs(): void
    {
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Quick sessions', 'code' => 'QUICK-SESSIONS']);
            $employee = $this->createEmployee($tenantId, $org, 'Morning Worker', 'QUICK-001');
            $engine = app(AttendanceCalculationEngine::class);
            $events = [
                ['08:00:00', PunchType::In, false],
                ['08:00:15', PunchType::In, true],
                ['08:01:00', PunchType::Out, false],
                ['08:01:15', PunchType::In, false],
                ['08:02:15', PunchType::Out, false],
                ['08:02:30', PunchType::Out, true],
            ];

            foreach ($events as [$time, $type, $ignored]) {
                $punch = $engine->recordPunch($tenantId, new PunchData(
                    employeeId: $employee->id,
                    punchType: $type,
                    punchTime: "2026-11-19 {$time}",
                ));
                self::assertSame($ignored, $punch->is_ignored);
            }

            $record = $employee->attendanceRecords()->firstOrFail();
            self::assertSame(2, $record->total_worked_minutes);
            self::assertFalse($record->requires_regularization);
        });
    }

    public function test_raw_log_filters_follow_the_workspace_day_across_storage_midnight(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('Asia/Colombo');
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $user = $this->createUser($tenant);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $device = HrBiometricDevice::query()->create([
                'tenant_id' => $tenant,
                'device_code' => 'LOG-ZONE',
                'name' => 'Local time clock',
                'protocol' => BiometricProtocol::UsbImport,
            ]);
            app(BiometricLogIngestionService::class)->ingest($device, [
                new RawBiometricPunchData('previous-day', '2026-11-19T18:29:59Z'),
                new RawBiometricPunchData('first-of-day', '2026-11-19T18:30:00Z'),
                new RawBiometricPunchData('last-of-day', '2026-11-20T18:29:59Z'),
                new RawBiometricPunchData('next-day', '2026-11-20T18:30:00Z'),
            ]);

            $this->getJson("/api/v1/hr/biometric/devices/{$device->id}/raw-logs?tenant_id={$tenant}&date=2026-11-20&per_page=1")
                ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.biometric_user_id', 'last-of-day');
            $this->getJson("/api/v1/hr/biometric/devices/{$device->id}/raw-logs?tenant_id={$tenant}&date=2026-11-20&per_page=1&page=2")
                ->assertOk()->assertJsonPath('data.0.biometric_user_id', 'first-of-day');
        });
    }

    public function test_shared_device_mappings_are_scoped_and_require_fresh_versions(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $this->app->instance(PermissionCheckerInterface::class, new class implements PermissionCheckerInterface
        {
            public function allows(int $userId, int $tenantId, string $permission): bool
            {
                return $permission === 'hr.biometric.sync';
            }
        });
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenant)));
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'BIO-OFFICE']);
            $branch = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Branch', 'code' => 'BIO-BRANCH']);
            $local = $this->createEmployee($tenant, $office, 'Office worker', 'BIO-LOCAL');
            $other = $this->createEmployee($tenant, $branch, 'Branch worker', 'BIO-OTHER');
            $device = HrBiometricDevice::query()->create([
                'tenant_id' => $tenant,
                'device_code' => 'SHARED-CLOCK',
                'name' => 'Shared clock',
                'protocol' => BiometricProtocol::UsbImport,
            ]);
            $url = "/api/v1/hr/biometric/devices/{$device->id}/users";
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $office];
            $branchScope = ['tenant_id' => $tenant, 'organization_unit_id' => $branch];

            $this->postJson($url, $scope + ['biometric_user_id' => 'PIN-OTHER', 'employee_id' => $other->id])->assertNotFound();
            $foreignId = $this->postJson($url, $branchScope + ['biometric_user_id' => 'PIN-OTHER', 'employee_id' => $other->id])
                ->assertCreated()->json('data.id');
            $this->getJson($url.'?'.http_build_query($scope))->assertOk()->assertJsonCount(0, 'data');
            $this->deleteJson("{$url}/{$foreignId}", $scope + ['expected_version' => 1])->assertNotFound();
            $this->postJson($url, $scope + [
                'biometric_user_id' => 'PIN-OTHER', 'employee_id' => $local->id, 'expected_version' => 1,
            ])->assertConflict();

            $mapping = $scope + ['biometric_user_id' => 'PIN-LOCAL', 'employee_id' => $local->id];
            $id = $this->postJson($url, $mapping)->assertCreated()->assertJsonPath('data.row_version', 1)->json('data.id');
            $this->postJson($url, $mapping + ['card_number' => 'CARD-1'])->assertConflict();
            $this->postJson($url, $mapping + ['expected_version' => 1, 'card_number' => 'CARD-1'])
                ->assertCreated()->assertJsonPath('data.row_version', 2)->assertJsonPath('data.card_number', 'CARD-1');

            $this->postJson($url, $scope + ['biometric_user_id' => 'PIN-Z-LOCAL', 'employee_id' => $local->id])->assertCreated();
            $this->getJson($url.'?'.http_build_query($scope + ['search' => 'BIO-LOCAL', 'per_page' => 1, 'page' => 2]))
                ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.biometric_user_id', 'PIN-Z-LOCAL');
            $this->getJson($url.'?'.http_build_query($scope + ['search' => 'PIN-OTHER']))
                ->assertOk()->assertJsonPath('total', 0);

            app(BiometricLogIngestionService::class)->ingest($device, [
                new RawBiometricPunchData('PIN-LOCAL', '2026-11-20T08:00:00Z'),
                new RawBiometricPunchData('PIN-OTHER', '2026-11-20T08:00:00Z'),
            ]);
            $this->getJson("/api/v1/hr/biometric/devices/{$device->id}/raw-logs?".http_build_query($scope))
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.employee.id', $local->id);
            $capture = $scope + ['capture_method' => 'biometric'];
            $stamp = ['biometric_device_id' => $device->id, 'punch_time' => '2026-11-20T10:00:00+02:00'];
            $localPunchId = $local->attendancePunches()->value('id');
            $this->postJson('/api/v1/hr/attendance/capture', $capture + ['payload' => $stamp + ['biometric_user_id' => 'PIN-LOCAL']])
                ->assertCreated()->assertJsonPath('data.id', $localPunchId);
            $this->postJson('/api/v1/hr/attendance/capture', $capture + ['payload' => $stamp + ['biometric_user_id' => 'PIN-OTHER']])
                ->assertUnprocessable();
            $this->postJson('/api/v1/hr/attendance/capture', $capture + ['payload' => [
                'biometric_device_id' => $device->id, 'biometric_user_id' => 'PIN-OTHER', 'punch_time' => '2026-11-20T12:00:00Z',
            ]])->assertUnprocessable();
            self::assertSame(2, $device->rawPunches()->count());
            self::assertSame(1, $other->attendancePunches()->count());

            $this->deleteJson("{$url}/{$id}", $scope + ['expected_version' => 1])->assertConflict();
            $this->deleteJson("{$url}/{$id}", $scope + ['expected_version' => 2])->assertOk();
        });
    }

    public function test_queued_biometric_sync_skips_terminal_configuration_changed_after_dispatch(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();
        Bus::fake([SyncBiometricDeviceJob::class]);
        Http::preventStrayRequests();
        Http::fake([
            'http://192.0.2.50/ISAPI/AccessControl/*' => Http::response(['AcsEvent' => ['responseStatusStrg' => 'NO MATCH']]),
            'http://192.0.2.51/ISAPI/AccessControl/*' => Http::response(['AcsEvent' => ['responseStatusStrg' => 'NO MATCH']]),
        ]);

        $device = $this->withTenantExecutionContext($tenant, function () use ($tenant): HrBiometricDevice {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenant)));
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Sync Office', 'code' => 'BIO-SYNC']);
            $device = HrBiometricDevice::query()->create([
                'tenant_id' => $tenant, 'organization_unit_id' => $office, 'device_code' => 'QUEUED',
                'name' => 'Queued terminal', 'protocol' => BiometricProtocol::HikvisionIsapi, 'ip_address' => '192.0.2.50',
            ]);
            $this->postJson("/api/v1/hr/biometric/devices/{$device->id}/sync", [
                'tenant_id' => $tenant, 'organization_unit_id' => $office, 'async' => true,
            ])->assertOk();

            return $device;
        });

        $job = unserialize(serialize(Bus::dispatched(SyncBiometricDeviceJob::class)->sole()));
        $this->withTenantExecutionContext($tenant, static fn () => $device->update(['ip_address' => '192.0.2.51', 'row_version' => 2]));
        app()->call([$job, 'handle']);
        Http::assertNothingSent();

        $this->withTenantExecutionContext($tenant, function () use ($tenant, $device): void {
            self::assertNull($device->refresh()->last_sync_at);
            $this->postJson("/api/v1/hr/biometric/devices/{$device->id}/sync", [
                'tenant_id' => $tenant, 'organization_unit_id' => $device->organization_unit_id, 'async' => true,
            ])->assertOk();
        });
        app()->call([Bus::dispatched(SyncBiometricDeviceJob::class)->last(), 'handle']);
        Http::assertSentCount(1);
        $this->withTenantExecutionContext($tenant, static fn () => self::assertNotNull($device->refresh()->last_sync_at));
    }

    public function test_biometric_reprocessing_keeps_prior_attribution_and_workspace_scope(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenant)));
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'BIO-RETRY-A']);
            $branch = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Branch', 'code' => 'BIO-RETRY-B']);
            $original = $this->createEmployee($tenant, $office, 'Original employee', 'BIO-ORIGINAL');
            $replacement = $this->createEmployee($tenant, $office, 'Replacement employee', 'BIO-REPLACEMENT');
            $device = HrBiometricDevice::query()->create([
                'tenant_id' => $tenant, 'device_code' => 'RETRY-CLOCK', 'name' => 'Shared clock',
                'protocol' => BiometricProtocol::UsbImport, 'auto_map_users' => false,
            ]);
            $users = "/api/v1/hr/biometric/devices/{$device->id}/users";
            $officeContext = ['tenant_id' => $tenant, 'organization_unit_id' => $office];
            $branchContext = ['tenant_id' => $tenant, 'organization_unit_id' => $branch];
            $this->postJson($users, $officeContext + ['biometric_user_id' => 'REUSED', 'employee_id' => $original->id])->assertCreated();

            $this->travelTo(now()->setDate(2026, 12, 8)->setTime(8, 0));
            $stampTime = now()->addMinute()->toIso8601String();
            $stats = app(BiometricLogIngestionService::class)->ingest($device, [new RawBiometricPunchData('REUSED', $stampTime)]);
            self::assertSame(1, $stats['failed']);
            $raw = $device->rawPunches()->firstOrFail();
            self::assertSame($original->id, $raw->employee_id);
            $this->postJson($users, $officeContext + [
                'biometric_user_id' => 'REUSED', 'employee_id' => $replacement->id, 'expected_version' => 1,
            ])->assertCreated();
            self::assertSame($original->id, $raw->refresh()->employee_id);
            self::assertSame(RawPunchSyncStatus::Failed, $raw->sync_status);

            $this->travel(2)->minutes();
            $retry = "/api/v1/hr/biometric/devices/{$device->id}/reprocess";
            $this->postJson($retry, $branchContext)->assertOk()->assertJsonPath('count', 0);
            self::assertNull($raw->refresh()->attendance_punch_id);
            $this->postJson($retry, $officeContext)->assertOk()->assertJsonPath('count', 1);
            self::assertSame($original->id, $raw->refresh()->attendancePunch()->firstOrFail()->employee_id);
            self::assertSame(0, $replacement->attendancePunches()->count());

            $file = UploadedFile::fake()->createWithContent('terminal.csv', "REUSED,{$stampTime},0,1\n");
            $this->post("/api/v1/hr/biometric/devices/{$device->id}/upload-log", $branchContext + ['file' => $file], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('stats.processed', 0)->assertJsonPath('stats.failed', 1);
            self::assertSame(1, $device->rawPunches()->count());

            $branchEmployee = $this->createEmployee($tenant, $branch, 'Branch employee', 'BIO-BRANCH-ONLY');
            $stats = app(BiometricLogIngestionService::class)->ingest($device, [new RawBiometricPunchData('BIO-BRANCH-ONLY', $stampTime)]);
            self::assertSame(1, $stats['unmapped']);
            $unmatched = $device->rawPunches()->where('biometric_user_id', 'BIO-BRANCH-ONLY')->firstOrFail();

            $device->update(['auto_map_users' => true, 'row_version' => 2]);
            $this->postJson($retry, $officeContext)->assertOk()->assertJsonPath('count', 0);
            self::assertNull($unmatched->refresh()->employee_id);
            self::assertFalse($device->deviceUsers()->where('biometric_user_id', 'BIO-BRANCH-ONLY')->exists());
            $this->postJson($retry, $branchContext)->assertOk()->assertJsonPath('count', 1);
            self::assertSame($branchEmployee->id, $unmatched->refresh()->attendancePunch()->firstOrFail()->employee_id);
        });
    }

    public function test_biometric_import_and_retry_honor_the_former_employees_work_dates(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();
        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenant)));
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Former Employee Office', 'code' => 'BIO-FORMER']);
            $branch = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Other Office', 'code' => 'BIO-OTHER']);
            $employee = $this->createEmployee($tenant, $office, 'Former Employee', 'FORMER-EMP');
            $employee->update(['joined_date' => '2026-11-01', 'resigned_date' => '2026-12-07', 'status' => EmployeeStatus::Terminated]);
            $device = HrBiometricDevice::query()->create([
                'tenant_id' => $tenant, 'device_code' => 'FORMER-IMPORT',
                'name' => 'Shared USB importer', 'protocol' => BiometricProtocol::UsbImport, 'auto_map_users' => true,
            ]);
            $device->deviceUsers()->create([
                'tenant_id' => $tenant, 'biometric_user_id' => '51', 'employee_id' => $employee->id,
            ]);

            $this->travelTo(now()->setDate(2026, 12, 9)->setTime(15, 0));
            $overnight = HrShift::query()->create([
                'tenant_id' => $tenant, 'organization_unit_id' => $office, 'code' => 'FORMER-NIGHT',
                'name' => 'Final night shift', 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'is_overnight' => true,
            ]);
            $employee->shiftAssignments()->create([
                'tenant_id' => $tenant, 'organization_unit_id' => $office, 'shift_id' => $overnight->id,
                'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => '2026-12-07',
            ]);
            app(AttendancePeriodService::class)->close($tenant, '2026-12-04', '2026-12-04', $office, null);
            $route = "/api/v1/hr/biometric/devices/{$device->id}";
            $context = ['tenant_id' => $tenant, 'organization_unit_id' => $office];
            $outside = ['tenant_id' => $tenant, 'organization_unit_id' => $branch];
            $upload = fn (array $scope, string $log) => $this->post("$route/upload-log", $scope + [
                'file' => UploadedFile::fake()->createWithContent('punches.csv', $log),
            ], ['Accept' => 'application/json']);

            $upload($outside, '51,2026-12-03 08:00:00,0,1')->assertOk()->assertJsonPath('stats.failed', 1);
            self::assertSame(0, $device->rawPunches()->count());

            $staged = $device->rawPunches()->create([
                'tenant_id' => $tenant, 'biometric_user_id' => '51', 'punch_time' => '2026-12-02 08:00:00',
                'received_at' => now(), 'punch_state' => 'check_in', 'sync_status' => RawPunchSyncStatus::UnmappedUser,
                'idempotency_hash' => hash('sha256', 'former-employee-staged'),
            ]);
            $this->postJson("$route/reprocess", $outside)->assertOk()->assertJsonPath('count', 0);
            $this->postJson("$route/reprocess", $context)->assertOk()->assertJsonPath('count', 1);
            self::assertSame($employee->id, $staged->refresh()->attendancePunch()->firstOrFail()->employee_id);

            $log = implode("\n", [
                '51,2026-10-30 08:00:00,0,1',
                '51,2026-12-03 08:00:00,0,1',
                '51,2026-12-03 17:00:00,1,1',
                '51,2026-12-04 08:00:00,0,1',
                '51,2026-12-07 22:00:00,0,1',
                '51,2026-12-08 06:00:00,1,1',
                '51,2026-12-08 15:00:00,0,1',
                'FORMER-EMP,2026-12-03 10:00:00,0,1',
            ]);
            $upload($context, $log)->assertOk()->assertJsonPath('stats.processed', 4)
                ->assertJsonPath('stats.failed', 3)->assertJsonPath('stats.unmapped', 1);
            self::assertFalse($device->deviceUsers()->where('biometric_user_id', 'FORMER-EMP')->exists());
            self::assertSame(3, $device->rawPunches()->where('sync_status', RawPunchSyncStatus::Failed)
                ->where('employee_id', $employee->id)->whereNull('attendance_punch_id')->count());
            self::assertSame(540, $employee->attendanceRecords()->where('attendance_date', '2026-12-03')->firstOrFail()->total_worked_minutes);
            self::assertSame(480, $employee->attendanceRecords()->where('attendance_date', '2026-12-07')->firstOrFail()->total_worked_minutes);
            self::assertSame(5, $employee->attendancePunches()->count());
            $totals = app(PayrollAttendanceIntegrationService::class)->aggregateAttendance($tenant, $employee->id, '2026-12-03', '2026-12-03');
            self::assertSame('1.00', $totals['worked_days']);
        });
    }

    public function test_usb_biometric_import_counts_invalid_rows_without_recording_them(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();
        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenant)));
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'USB Office', 'code' => 'BIO-IMPORT']);
            $employee = $this->createEmployee($tenant, $office, 'USB employee', 'USB-EMP');
            $device = HrBiometricDevice::query()->create([
                'tenant_id' => $tenant, 'organization_unit_id' => $office, 'device_code' => 'USB-IMPORT',
                'name' => 'USB importer', 'protocol' => BiometricProtocol::UsbImport,
            ]);
            $device->deviceUsers()->create([
                'tenant_id' => $tenant, 'biometric_user_id' => '51', 'employee_id' => $employee->id,
            ]);
            $this->travelTo(now()->setDate(2026, 12, 8)->setTime(15, 0));
            $punchTime = now()->subHour()->toIso8601String();
            $log = "\xEF\xBB\xBFPIN,Time,State,Verify\n51,{$punchTime},4,1\n51,{$punchTime},typographical error,1\n";
            $context = ['tenant_id' => $tenant, 'organization_unit_id' => $office];
            $route = "/api/v1/hr/biometric/devices/{$device->id}/upload-log";
            $this->post($route, $context + ['file' => UploadedFile::fake()->createWithContent('punches.csv', $log)], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('stats.total', 1)->assertJsonPath('stats.processed', 1)->assertJsonPath('stats.rejected', 1);
            self::assertSame('overtime_in', $device->rawPunches()->sole()->punch_state->value);
            self::assertSame(PunchType::In, $employee->attendancePunches()->sole()->punch_type);

            $this->post($route, $context + ['file' => UploadedFile::fake()->createWithContent('bad.csv', "51,{$punchTime},invalid,1\n")], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonPath('message', 'The file contains no valid punch records. Check the device export format and timestamps.');

            $legacyTime = now()->subHours(2)->toIso8601String();
            $legacyLine = "51,{$legacyTime},4,1";
            $legacy = app(BiometricLogIngestionService::class)->ingest($device->refresh(), [
                new RawBiometricPunchData('51', $legacyTime, rawPayload: $legacyLine),
            ]);
            self::assertSame(1, $legacy['processed']);
            $this->post($route, $context + ['file' => UploadedFile::fake()->createWithContent('legacy.csv', $legacyLine)], ['Accept' => 'application/json'])
                ->assertOk()->assertJsonPath('stats.duplicates', 1)->assertJsonPath('stats.processed', 0);
            self::assertSame(2, $device->rawPunches()->count());
            self::assertSame(2, $employee->attendancePunches()->count());

            $unmatchedTime = now()->subDays(2)->toIso8601String();
            $unmatched = app(BiometricLogIngestionService::class)->ingest($device, [
                new RawBiometricPunchData('72', $unmatchedTime, rawPayload: "72,{$unmatchedTime},5,1"),
            ]);
            self::assertSame(1, $unmatched['unmapped']);
            $users = "/api/v1/hr/biometric/devices/{$device->id}/users";
            $this->postJson($users, $context + ['biometric_user_id' => '72', 'employee_id' => $employee->id])->assertCreated();
            $applied = $device->rawPunches()->where('biometric_user_id', '72')->sole();
            self::assertSame('auto', $applied->punch_state->value);
            self::assertSame(PunchType::Out, $applied->attendancePunch()->firstOrFail()->punch_type);
        });
    }

    public function test_closing_a_workspace_period_blocks_late_evidence_for_previously_empty_days(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $user = $this->createUser($tenant);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Main Office', 'code' => 'CLOSED-ATT']);
            $otherOrg = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Other Office', 'code' => 'OPEN-ATT']);
            $employee = $this->createEmployee($tenant, $org, 'Main worker', 'EMP-CLOSED', $user);
            $other = $this->createEmployee($tenant, $otherOrg, 'Other worker', 'EMP-OPEN', $user);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $engine = app(AttendanceCalculationEngine::class);
            $engine->recordPunch($tenant, new PunchData(employeeId: $employee->id, punchType: PunchType::In, punchTime: '2026-11-01 08:00:00'));

            $future = now()->addDays(2)->toDateString();
            $this->postJson('/api/v1/hr/attendance/lock', $scope + ['start_date' => $future, 'end_date' => $future])->assertUnprocessable();
            self::assertSame(0, HrAttendancePeriodClosure::query()->count());

            $range = $scope + ['start_date' => '2026-11-01', 'end_date' => '2026-11-03'];
            $this->postJson('/api/v1/hr/attendance/lock', $range)->assertOk()->assertJsonPath('data.locked_count', 1);
            $this->postJson('/api/v1/hr/attendance/lock', $range)->assertOk()->assertJsonPath('data.locked_count', 0);
            self::assertSame(1, HrAttendancePeriodClosure::query()->count());
            self::assertSame(AttendanceLockStatus::Finalized, $employee->attendanceRecords()->firstOrFail()->lock_status);
            self::assertNull($engine->recalculateDailyRecord($tenant, $employee->id, '2026-11-02', scanAnomalies: true));

            $this->postJson('/api/v1/hr/attendance/regularize', $scope + [
                'employee_id' => $employee->id, 'attendance_date' => '2026-11-02',
                'regularization_type' => 'missing_in', 'reason_code' => 'forgot_to_punch', 'proposed_clock_in' => '2026-11-02 08:00:00',
            ])->assertUnprocessable();
            $unpaid = HrLeaveType::query()->create($scope + ['code' => 'LOCK-UNPAID', 'name' => 'Unpaid Leave', 'is_paid' => false]);
            $leaveId = $this->postJson('/api/v1/hr/leave-requests', $scope + [
                'employee_id' => $employee->id, 'leave_type_id' => $unpaid->id,
                'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'reason' => 'Late request',
            ])->assertCreated()->json('data.id');
            $this->patchJson("/api/v1/hr/leave-requests/{$leaveId}/action", $scope + ['expected_version' => 1, 'approve' => true])->assertUnprocessable();

            $openPunch = $engine->recordPunch($tenant, new PunchData(employeeId: $other->id, punchType: PunchType::In, punchTime: '2026-11-02 08:00:00'));
            self::assertSame($other->id, $openPunch->employee_id);
            self::assertSame(1, $employee->attendanceRecords()->count());
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('Cannot record a punch for finalized attendance.');
            $engine->recordPunch($tenant, new PunchData(employeeId: $employee->id, punchType: PunchType::In, punchTime: '2026-11-02 08:00:00'));
        });
    }

    public function test_regularization_action_cancel_and_direct_adjust_enforce_occ_and_ownership(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $ownerUserId = $this->createUser($tenantId);
            $otherUserId = $this->createUser($tenantId);
            $managerUserId = $this->createUser($tenantId);
            $this->app->instance(PermissionCheckerInterface::class, new class($managerUserId) implements PermissionCheckerInterface
            {
                public function __construct(private readonly int $managerId) {}

                public function allows(int $userId, int $tenantId, string $permission): bool
                {
                    return $userId === $this->managerId;
                }
            });

            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-P3']);
            $employee = $this->createEmployee($tenantId, $orgId, 'Owned Employee', 'EMP-P3-01', $ownerUserId);
            $employee->update(['email' => 'private-hr-profile@example.com', 'default_hourly_rate' => '20.00']);

            $record = HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-20',
                'status' => AttendanceStatus::Absent,
                'total_worked_minutes' => 0,
                'overtime_minutes' => 0,
            ]);

            // 1. Direct adjust rejects stale expected_version
            $this->actingAs(UserModel::query()->findOrFail($managerUserId));
            $this->getJson("/api/v1/hr/attendance/records?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertOk()
                ->assertJsonPath('data.0.employee.display_name', $employee->display_name)
                ->assertJsonMissingPath('data.0.employee.email')
                ->assertJsonMissingPath('data.0.employee.default_hourly_rate')
                ->assertJsonMissingPath('data.0.employee.user_id');
            $this->postJson("/api/v1/hr/attendance/records/{$record->id}/direct-adjust", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 999,
                'new_status' => 'present',
                'new_worked_minutes' => 480,
                'new_overtime_minutes' => 0,
                'adjustment_reason' => 'Stale check',
            ])->assertStatus(409);

            $this->postJson("/api/v1/hr/attendance/records/{$record->id}/direct-adjust", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'new_status' => 'present',
                'new_worked_minutes' => 480,
                'new_overtime_minutes' => 30,
                'adjustment_reason' => 'Valid adjustment',
            ])->assertStatus(201);

            // 2. Regularization cancel: non-owner without MANAGE_ATTENDANCE gets 403
            $reg = HrAttendanceRegularization::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-21',
                'regularization_type' => RegularizationType::ForgotToPunch,
                'reason_code' => 'forgot_to_punch',
                'employee_notes' => 'Missed clock in',
                'status' => RegularizationStatus::Pending,
            ]);

            $this->actingAs(UserModel::query()->findOrFail($otherUserId));
            $this->postJson("/api/v1/hr/attendance/regularizations/{$reg->id}/cancel", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
            ])->assertStatus(403);

            // Owner with stale version gets 409
            $this->actingAs(UserModel::query()->findOrFail($ownerUserId));
            $this->postJson("/api/v1/hr/attendance/regularizations/{$reg->id}/cancel", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 99,
            ])->assertStatus(409);

            // Owner with valid version cancels cleanly
            $this->postJson("/api/v1/hr/attendance/regularizations/{$reg->id}/cancel", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'notes' => 'Withdrawn by employee',
            ])->assertStatus(200)
                ->assertJsonPath('data.status', 'cancelled')
                ->assertJsonPath('data.row_version', 2);

            // 3. Action regularization OCC check
            $reg2 = HrAttendanceRegularization::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-22',
                'regularization_type' => RegularizationType::ForgotToPunch,
                'proposed_clock_in' => '2026-11-22 08:00:00',
                'proposed_clock_out' => '2026-11-22 17:00:00',
                'reason_code' => 'forgot_to_punch',
                'employee_notes' => 'Client visit',
                'status' => RegularizationStatus::Pending,
            ]);

            $this->actingAs(UserModel::query()->findOrFail($managerUserId));
            $this->patchJson("/api/v1/hr/attendance/regularizations/{$reg2->id}/action", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 42,
                'approve' => false,
            ])->assertStatus(409);

            $this->patchJson("/api/v1/hr/attendance/regularizations/{$reg2->id}/action", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'approve' => false,
                'notes' => 'Rejected',
            ])->assertStatus(200)
                ->assertJsonPath('data.status', 'rejected')
                ->assertJsonPath('data.row_version', 2);
        });
    }

    public function test_late_punches_are_retained_without_overwriting_reviewed_attendance(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $managerUserId = $this->createUser($tenantId);
            $this->actingAs(UserModel::query()->findOrFail($managerUserId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-REVIEW']);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgId];
            $employee = $this->createEmployee($tenantId, $orgId, 'Reviewed Employee', 'EMP-REVIEW', $managerUserId);
            $engine = app(AttendanceCalculationEngine::class);
            $engine->recordPunch($tenantId, new PunchData(employeeId: $employee->id, punchType: PunchType::In, punchTime: '2026-11-20 08:00:00'));
            $record = $employee->attendanceRecords()->firstOrFail();
            $url = "/api/v1/hr/attendance/records/{$record->id}";

            $this->postJson($url.'/direct-adjust', $scope + [
                'expected_version' => $record->row_version,
                'new_status' => 'present',
                'new_worked_minutes' => 420,
                'new_overtime_minutes' => 0,
                'adjustment_reason' => 'Verified work log',
            ])->assertCreated();

            $adjustedVersion = $record->refresh()->row_version;
            $punch = $engine->recordPunch($tenantId, new PunchData(employeeId: $employee->id, punchType: PunchType::Out, punchTime: '2026-11-20 17:00:00'));
            self::assertSame($record->id, $punch->attendance_record_id);
            self::assertSame(420, $record->refresh()->total_worked_minutes);
            self::assertSame(AttendanceStatus::Present, $record->status);
            self::assertGreaterThan($adjustedVersion, $record->row_version);

            $this->getJson("/api/v1/hr/attendance/records?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertOk()->assertJsonPath('data.0.manual_override_exists', true)
                ->assertJsonCount(2, 'data.0.punches');

            $this->postJson($url.'/use-recorded-punches', $scope + [
                'expected_version' => $adjustedVersion,
                'reason' => 'Reviewed the complete punch history',
            ])->assertConflict();
            $this->postJson($url.'/use-recorded-punches', $scope + [
                'expected_version' => $record->row_version,
            ])->assertUnprocessable()->assertJsonValidationErrors('reason');
            $this->postJson($url.'/use-recorded-punches', $scope + [
                'expected_version' => $record->row_version,
                'reason' => 'Reviewed the complete punch history',
            ])->assertOk()
                ->assertJsonPath('data.manual_override_exists', false)
                ->assertJsonPath('data.is_regularized', false)
                ->assertJsonPath('data.total_worked_minutes', 540);
            self::assertSame([420, 540], $record->adjustments()->orderBy('id')->pluck('new_worked_minutes')->all());
            self::assertSame(2, $record->punches()->count());
            $this->getJson($url."/adjustments?tenant_id={$tenantId}&organization_unit_id={$orgId}")
                ->assertOk()->assertJsonPath('data.0.previous_worked_minutes', 420)
                ->assertJsonPath('data.0.new_worked_minutes', 540)
                ->assertJsonPath('data.1.adjustment_reason', 'Verified work log')
                ->assertJsonMissingPath('data.0.adjuster.email');
            $otherOrgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Other workspace', 'code' => 'REVIEW-OTHER']);
            $this->getJson($url."/adjustments?tenant_id={$tenantId}&organization_unit_id={$otherOrgId}")->assertNotFound();

            $adjustment = [
                'new_status' => 'present', 'new_worked_minutes' => 430, 'new_overtime_minutes' => 0,
                'adjustment_reason' => 'Reviewed against the work log',
            ];
            $this->postJson($url.'/direct-adjust', $scope + $adjustment + ['expected_version' => $record->refresh()->row_version])->assertCreated();
            $regularizationId = $this->postJson('/api/v1/hr/attendance/regularize', $scope + [
                'employee_id' => $employee->id, 'attendance_date' => '2026-11-20', 'attendance_record_id' => $record->id,
                'regularization_type' => 'incorrect_time', 'proposed_clock_in' => '2026-11-20 08:30:00',
                'proposed_clock_out' => '2026-11-20 17:00:00', 'reason_code' => 'incorrect_time', 'employee_notes' => 'Clock-in time was incorrect',
            ])->assertCreated()->json('data.id');
            $this->patchJson("/api/v1/hr/attendance/regularizations/{$regularizationId}/action", $scope + ['expected_version' => 1, 'approve' => true])
                ->assertOk()->assertJsonPath('data.status', 'approved');
            self::assertSame(510, $record->refresh()->total_worked_minutes);
            self::assertFalse($record->manualOverride()->exists());
            self::assertSame(4, $record->adjustments()->count());

            $this->postJson($url.'/direct-adjust', $scope + $adjustment + ['expected_version' => $record->row_version])->assertCreated();
            $this->postJson('/api/v1/hr/attendance/lock', $scope + ['start_date' => '2026-11-20', 'end_date' => '2026-11-20'])->assertOk();
            $this->postJson($url.'/use-recorded-punches', $scope + [
                'expected_version' => $record->refresh()->row_version,
                'reason' => 'Review after finalization',
            ])->assertUnprocessable();
            self::assertSame(430, $record->refresh()->total_worked_minutes);
            self::assertTrue($record->manualOverride()->exists());
        });
    }

    public function test_capture_endpoints_enforce_employee_ownership_unless_manage_attendance(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userA = $this->createUser($tenantId);
            $managerId = $this->createUser($tenantId);
            $this->app->instance(PermissionCheckerInterface::class, new class($managerId) implements PermissionCheckerInterface
            {
                public function __construct(private readonly int $managerId) {}

                public function allows(int $userId, int $tenantId, string $permission): bool
                {
                    return $userId === $this->managerId;
                }
            });

            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-CAP']);
            $empA = $this->createEmployee($tenantId, $orgId, 'Emp A', 'EMP-CAP-A', $userA);
            $empB = $this->createEmployee($tenantId, $orgId, 'Emp B', 'EMP-CAP-B');
            HrEmployeeAttendanceCredential::query()->create([
                'tenant_id' => $tenantId,
                'employee_id' => $empB->id,
                'credential_type' => CredentialType::RfidCard,
                'credential_value' => 'EMP-B-BADGE',
                'status' => CredentialStatus::Active,
            ]);

            $shift = HrShift::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'DAY-CAP',
                'name' => 'Day Shift',
                'start_time' => '08:00:00',
                'end_time' => '17:00:00',
            ]);
            HrShiftAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empB->id,
                'shift_id' => $shift->id,
                'assignment_type' => ShiftAssignmentType::Recurring,
                'start_date' => '2026-01-01',
            ]);

            $kiosk = HrAttendanceKiosk::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'kiosk_code' => 'KIOSK-CAP-1',
                'name' => 'Lobby Kiosk',
                'secret_key' => 'kiosk-secret-cap-1',
                'rotation_seconds' => 60,
                'is_active' => true,
            ]);
            $token = app(DynamicQrSecurityService::class)->generateToken($kiosk)['token'];

            // User A cannot punch for Emp B
            $this->actingAs(UserModel::query()->findOrFail($userA));
            $context = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgId];
            $this->postJson('/api/v1/hr/attendance/punch', $context + [
                'employee_id' => $empB->id, 'punch_type' => 'in',
            ])->assertForbidden();
            $this->postJson('/api/v1/hr/attendance/punch', $context + [
                'employee_id' => $empA->id, 'punch_type' => 'in', 'punch_time' => '2026-11-20 08:00:00',
            ])->assertForbidden();
            $this->postJson('/api/v1/hr/attendance/capture/rfid', $context + [
                'card_uid' => 'EMP-B-BADGE', 'punch_type' => 'in',
            ])->assertForbidden();
            $this->postJson('/api/v1/hr/attendance/capture', $context + [
                'capture_method' => 'manual_admin', 'payload' => ['employee_id' => $empA->id, 'punch_type' => 'in'],
            ])->assertForbidden();
            $this->postJson('/api/v1/hr/attendance/capture/web', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empB->id,
                'punch_type' => 'in',
            ])->assertStatus(403);

            $this->postJson('/api/v1/hr/attendance/capture/mobile', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empB->id,
                'punch_type' => 'in',
                'latitude' => 6.9271,
                'longitude' => 79.8612,
            ])->assertStatus(403);

            $this->postJson('/api/v1/hr/attendance/capture/qr-scan', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empB->id,
                'qr_token' => $token,
                'punch_type' => 'in',
            ])->assertStatus(403);

            $this->postJson('/api/v1/hr/attendance/capture', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'capture_method' => 'web_portal',
                'payload' => [
                    'employee_id' => $empB->id,
                    'punch_type' => 'in',
                ],
            ])->assertStatus(403);

            // User A CAN web punch for Emp A
            $this->postJson('/api/v1/hr/attendance/capture/web', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empA->id,
                'punch_type' => 'in',
            ])->assertStatus(201);

            // Manager with MANAGE_ATTENDANCE CAN punch for Emp B
            $this->actingAs(UserModel::query()->findOrFail($managerId));
            $this->postJson('/api/v1/hr/attendance/capture/web', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empB->id,
                'punch_type' => 'in',
            ])->assertStatus(201);
        });
    }

    public function test_attendance_import_requires_an_offset_for_a_repeated_workplace_time(): void
    {
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('America/New_York');
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenantId)));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'DST office', 'code' => 'DST-IMPORT']);
            $employee = $this->createEmployee($tenantId, $org, 'Import Employee', 'DST-EMP');
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $org];
            $route = '/api/v1/hr/attendance/capture/import';
            $header = "employee_code,date,time,punch_type\n";
            $ambiguous = $header."DST-EMP,2026-11-01,01:10:00,in\nDST-EMP,2026-03-08,02:15:00,out\n";
            $this->postJson("$route/preview", $scope + ['csv_content' => $ambiguous])->assertOk()
                ->assertJsonPath('data.invalid_rows', 2);
            $this->postJson("$route/commit", $scope + ['csv_content' => $ambiguous, 'file_name' => 'ambiguous.csv'])->assertUnprocessable();
            self::assertSame(0, $employee->attendancePunches()->count());

            $qualified = $header."DST-EMP,2026-11-01,01:10:00-05:00,in\n"
                ."DST-EMP,2026-11-01,01:20:00-04:00,out\n"
                ."DST-EMP,2026-11-01,01:10:00-04:00,in\n"
                ."DST-EMP,2026-11-01,01:20:00-05:00,out\n";
            $this->postJson("$route/preview", $scope + ['csv_content' => $qualified])->assertOk()
                ->assertJsonPath('data.valid_rows', 4);
            $this->postJson("$route/commit", $scope + ['csv_content' => $qualified, 'file_name' => 'qualified.csv'])
                ->assertCreated()->assertJsonPath('data.processed_rows', 4);
            self::assertSame(20, $employee->attendanceRecords()->sole()->total_worked_minutes);
            self::assertSame(['05:10:00', '05:20:00', '06:10:00', '06:20:00'], $employee->attendancePunches()->orderBy('id')->get()->map(
                static fn ($punch): string => $punch->punch_time->toImmutable()->utc()->format('H:i:s'),
            )->all());
            $this->postJson("$route/commit", $scope + ['csv_content' => $qualified, 'file_name' => 'qualified.csv'])
                ->assertCreated()->assertJsonPath('data.skipped_rows', 4);
            self::assertSame(4, $employee->attendancePunches()->count());
        });
    }

    public function test_biometric_upload_preserves_explicit_offsets_and_counts_unresolved_wall_times(): void
    {
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('America/New_York');
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenantId)));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'DST office', 'code' => 'DST-BIO']);
            $employee = $this->createEmployee($tenantId, $org, 'Biometric Employee', 'DST-BIO-EMP');
            $device = HrBiometricDevice::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'device_code' => 'DST-BIO',
                'name' => 'Wall clock', 'protocol' => BiometricProtocol::UsbImport,
            ]);
            $device->deviceUsers()->create(['tenant_id' => $tenantId, 'employee_id' => $employee->id, 'biometric_user_id' => '61']);
            $file = UploadedFile::fake()->createWithContent('wall-clock.csv', implode("\n", [
                '61,2026-03-08 02:15:00,0,1',
                '61,2026-11-01 01:15:00,0,1',
                '61,2026-11-01T01:15:00-05:00,1,1',
                '61,2026-11-01T01:15:00-04:00,0,1',
            ]));
            $this->post("/api/v1/hr/biometric/devices/{$device->id}/upload-log", [
                'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'file' => $file,
            ], ['Accept' => 'application/json'])->assertOk()
                ->assertJsonPath('stats.processed', 2)->assertJsonPath('stats.failed', 2)->assertJsonPath('stats.invalid_times', 2);
            self::assertSame(2, $device->rawPunches()->count());
            self::assertSame(60, $employee->attendanceRecords()->sole()->total_worked_minutes);
        });
    }

    public function test_generated_capture_keys_distinguish_repeated_clock_times(): void
    {
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('America/New_York');
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'DST office', 'code' => 'DST-KEY']);
            $employee = $this->createEmployee($tenantId, $org, 'Capture Employee', 'DST-KEY-EMP');
            $adapter = app(ManualEntryCaptureAdapter::class);
            $clockIn = fn (string $timestamp) => $adapter->capture($tenantId, [
                'employee_id' => $employee->id, 'punch_type' => 'in', 'punch_time' => $timestamp,
            ]);
            $first = $clockIn('2026-11-01T01:15:00-04:00');
            $second = $clockIn('2026-11-01T01:15:00-05:00');
            self::assertNotSame($first->id, $second->id);
            self::assertSame('2026-11-01T06:15:00+00:00', $second->punch_time->toImmutable()->utc()->toIso8601String());
            self::assertSame($second->id, $clockIn('2026-11-01T01:15:00-05:00')->id);
        });
    }

    public function test_attendance_rejects_instants_that_cannot_round_trip_in_storage_timezone(): void
    {
        $tenantId = $this->tenant();
        $serverTimezone = date_default_timezone_get();
        try {
            date_default_timezone_set('America/New_York');
            $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
                $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'DST office', 'code' => 'DST-STORAGE']);
                $employee = $this->createEmployee($tenantId, $org, 'Storage Employee', 'DST-STORAGE-EMP');
                $engine = app(AttendanceCalculationEngine::class);
                try {
                    $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::In, '2026-11-01T01:15:00-05:00'));
                    self::fail('Expected the repeated storage time to be rejected.');
                } catch (\InvalidArgumentException $exception) {
                    self::assertStringContainsString('storage timezone', $exception->getMessage());
                }
                self::assertSame(0, $employee->attendancePunches()->count());
            });
        } finally {
            date_default_timezone_set($serverTimezone);
        }
    }

    public function test_attendance_and_payroll_measure_overnight_schedules_in_workspace_time(): void
    {
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('America/New_York');
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'DST office', 'code' => 'DST-SHIFT']);
            $employee = $this->createEmployee($tenantId, $org, 'Night shift employee', 'DST-SHIFT-EMP');
            $shift = HrShift::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'code' => 'DST-NIGHT',
                'name' => 'Night shift', 'start_time' => '22:00:00', 'end_time' => '06:00:00',
            ]);
            $roster = app(ShiftRosterService::class);
            $engine = app(AttendanceCalculationEngine::class);

            foreach ([
                ['2026-03-07', '06:00:00', '2026-03-07T22:00:00-05:00', '2026-03-08T06:00:00-04:00', 420, 0],
                ['2026-03-08', '02:30:00', '2026-03-08T22:00:00-04:00', '2026-03-09T02:30:00-04:00', 270, 0],
                ['2026-10-31', '06:00:00', '2026-10-31T22:00:00-04:00', '2026-11-01T06:15:00-05:00', 540, 15],
            ] as [$date, $endTime, $clockIn, $clockOut, $scheduledMinutes, $overtimeMinutes]) {
                $employee->shiftAssignments()->create([
                    'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'shift_id' => $shift->id,
                    'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => $date,
                    'is_custom_timing' => $endTime !== $shift->end_time,
                    'custom_start_time' => '22:00:00', 'custom_end_time' => $endTime,
                ]);

                $singleShift = $roster->resolveShift($tenantId, $employee->id, $date);
                $batchShift = $roster->resolveRosterBatch($tenantId, [$employee->id], $date, $date)[$employee->id][$date];
                self::assertTrue($singleShift->isOvernight);
                self::assertSame($singleShift->isOvernight, $batchShift->isOvernight);
                self::assertSame($endTime, $singleShift->endTime);
                self::assertSame($singleShift->endTime, $batchShift->endTime);

                $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::In, $clockIn));
                $out = $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::Out, $clockOut));
                $day = $out->attendanceRecord()->firstOrFail();
                self::assertSame($date, $day->attendance_date->toDateString());
                self::assertSame($scheduledMinutes + $overtimeMinutes, $day->total_worked_minutes);
                self::assertSame($scheduledMinutes, $day->scheduled_minutes);
                self::assertSame($scheduledMinutes, $day->regular_minutes);
                self::assertSame($overtimeMinutes, $day->overtime_minutes);
                self::assertSame(0, $day->early_departure_minutes);
                self::assertSame(AttendanceStatus::Present, $day->status);
            }

            $payroll = app(PayrollAttendanceIntegrationService::class)->aggregateAttendance($tenantId, $employee->id, '2026-03-07', '2026-11-01');
            self::assertSame('3.00', $payroll['worked_days']);
            self::assertSame('0.00', $payroll['absent_days']);
            self::assertSame(15, $payroll['overtime_minutes']);
            self::assertSame('0.25', $payroll['overtime_hours']);
        });
    }

    public function test_workspace_shift_does_not_inherit_the_server_daylight_saving_transition(): void
    {
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('Asia/Colombo');
        $tenantId = $this->tenant();
        $serverTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('America/New_York');
            $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
                $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Colombo office', 'code' => 'DST-OTHER']);
                $employee = $this->createEmployee($tenantId, $org, 'Short shift employee', 'DST-OTHER-EMP');
                $shift = HrShift::query()->create([
                    'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'code' => 'DST-OTHER-HOURS',
                    'name' => 'Short shift', 'start_time' => '02:30:00', 'end_time' => '03:00:00',
                    'half_day_threshold_minutes' => 15, 'full_day_threshold_minutes' => 30,
                ]);
                $date = '2026-03-08';
                $employee->shiftAssignments()->create([
                    'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'shift_id' => $shift->id,
                    'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => $date,
                ]);

                $roster = app(ShiftRosterService::class);
                self::assertFalse($roster->resolveShift($tenantId, $employee->id, $date)->isOvernight);
                self::assertFalse($roster->resolveRosterBatch($tenantId, [$employee->id], $date, $date)[$employee->id][$date]->isOvernight);

                $engine = app(AttendanceCalculationEngine::class);
                $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::In, '2026-03-08T02:30:00+05:30'));
                $out = $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::Out, '2026-03-08T03:00:00+05:30'));
                $day = $out->attendanceRecord()->firstOrFail();
                self::assertSame($date, $day->attendance_date->toDateString());
                self::assertSame(30, $day->scheduled_minutes);
                self::assertSame(30, $day->regular_minutes);
                self::assertSame(AttendanceStatus::Present, $day->status);
            });
        } finally {
            date_default_timezone_set($serverTimezone);
        }
    }

    public function test_first_shift_clock_in_does_not_attach_to_an_overnight_shift_before_hire(): void
    {
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('Asia/Colombo');
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'HQ', 'code' => 'FIRST-SHIFT']);
            $employee = $this->createEmployee($tenant, $org, 'New employee', 'FIRST-SHIFT-EMP');
            $employee->update(['joined_date' => '2026-12-04']);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            foreach ([
                ['2026-12-03', '22:00:00', '06:00:00'],
                ['2026-12-04', '06:00:00', '14:00:00'],
            ] as [$date, $start, $end]) {
                $shift = HrShift::query()->create($scope + [
                    'code' => 'FIRST-'.$date, 'name' => 'Shift on '.$date, 'start_time' => $start, 'end_time' => $end,
                ]);
                $employee->shiftAssignments()->create($scope + [
                    'shift_id' => $shift->id, 'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => $date,
                ]);
            }

            $engine = app(AttendanceCalculationEngine::class);
            $in = $engine->recordPunch($tenant, new PunchData($employee->id, PunchType::In, '2026-12-04T05:55:00+05:30'));
            self::assertSame('2026-12-04', $in->attendance_date->toDateString());
            $out = $engine->recordPunch($tenant, new PunchData($employee->id, PunchType::Out, '2026-12-04T14:00:00+05:30'));
            self::assertSame($in->attendance_record_id, $out->attendance_record_id);
            $day = $out->attendanceRecord()->firstOrFail();
            self::assertSame(AttendanceStatus::Present, $day->status);
            self::assertSame(485, $day->total_worked_minutes);
            self::assertSame(480, $day->scheduled_minutes);
        });
    }

    public function test_overnight_punches_use_workspace_time_and_finalized_days_reject_new_data(): void
    {
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('Asia/Colombo');
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-NIGHT']);
            $employee = $this->createEmployee($tenantId, $org, 'Night', 'EMP-NIGHT');
            $shift = HrShift::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'code' => 'NIGHT',
                'name' => 'Night shift', 'start_time' => '22:00:00', 'end_time' => '06:00:00',
            ]);
            $employee->shiftAssignments()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'shift_id' => $shift->id,
                'assignment_type' => ShiftAssignmentType::SpecificDate, 'start_date' => '2026-12-03',
            ]);

            $engine = app(AttendanceCalculationEngine::class);
            $clockIn = $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::In, '2026-12-03T16:30:00+00:00', idempotencyHash: hash('sha256', 'in')));
            $clockOut = $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::Out, '2026-12-04T01:00:00+00:00'));
            $day = $clockOut->attendanceRecord()->firstOrFail();
            self::assertSame('2026-12-03', $day->attendance_date->toDateString());
            self::assertSame('2026-12-03T16:30:00+00:00', $day->first_punch_in->toImmutable()->utc()->toIso8601String());
            self::assertSame(510, $day->total_worked_minutes);
            self::assertSame(30, $day->overtime_minutes);

            $day->update(['lock_status' => AttendanceLockStatus::Finalized]);
            self::assertSame($clockIn->getKey(), $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::In, '2026-12-03T16:30:00+00:00', idempotencyHash: hash('sha256', 'in')))->getKey());
            try {
                $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::In, '2026-12-03T16:31:00+00:00'));
                self::fail('Expected a finalized-period validation error.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('finalized attendance', $exception->getMessage());
            }
            self::assertSame(2, $employee->attendancePunches()->count());

            $nextIn = $engine->recordPunch($tenantId, new PunchData($employee->id, PunchType::In, '2026-12-04T02:30:00+00:00'));
            self::assertSame('2026-12-04', $nextIn->attendance_date->toDateString());
            self::assertNotSame($day->getKey(), $nextIn->attendance_record_id);
        });
    }

    public function test_location_capture_enforces_selected_and_implicit_geofences(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $user = $this->createUser($tenantId);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-FENCE']);
            $employee = $this->createEmployee($tenantId, $org, 'Geofence', 'EMP-GEO', $user);
            $fence = HrAttendanceGeofence::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'code' => 'FENCE', 'name' => 'Office',
                'latitude' => 6.9271, 'longitude' => 79.8612, 'radius_meters' => 100, 'is_active' => true,
            ]);
            $kiosk = HrAttendanceKiosk::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $org, 'kiosk_code' => 'FENCE-K', 'name' => 'Office kiosk',
                'geofence_id' => $fence->id, 'secret_key' => 'test-secret', 'rotation_seconds' => 60, 'is_active' => true,
            ]);
            $token = app(DynamicQrSecurityService::class)->generateToken($kiosk)['token'];
            $context = ['tenant_id' => $tenantId, 'organization_unit_id' => $org, 'employee_id' => $employee->id, 'punch_type' => 'in'];
            $otherOrg = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Branch', 'code' => 'BRANCH-KIOSK']);
            $otherKiosk = HrAttendanceKiosk::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $otherOrg, 'kiosk_code' => 'BRANCH-K', 'name' => 'Branch kiosk',
                'secret_key' => 'branch-test-key', 'rotation_seconds' => 60, 'is_active' => true,
            ]);
            $otherToken = app(DynamicQrSecurityService::class)->generateToken($otherKiosk)['token'];
            $this->postJson('/api/v1/hr/attendance/capture/qr-scan', $context + ['qr_token' => $otherToken])
                ->assertUnprocessable();
            $this->postJson('/api/v1/hr/attendance/capture/mobile', $context + ['latitude' => 0, 'longitude' => 0])->assertUnprocessable();
            $this->postJson('/api/v1/hr/attendance/capture/mobile', $context + ['latitude' => 6.9271, 'longitude' => 79.8612, 'geofence_id' => $fence->id + 100])->assertUnprocessable();
            $this->postJson('/api/v1/hr/attendance/capture/qr-scan', $context + ['qr_token' => $token])->assertUnprocessable();
            $this->postJson('/api/v1/hr/attendance/capture/qr-scan', $context + ['qr_token' => $token, 'latitude' => 6.9271, 'longitude' => 79.8612])
                ->assertCreated()->assertJsonPath('data.geofence_id', $fence->id);
            self::assertSame(1, $employee->attendancePunches()->count());
        });
    }

    public function test_employee_account_link_restricts_assignment_and_enables_self_service(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();
        $this->mock(AuditRecorderInterface::class)->shouldReceive('record')->once();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'HQ', 'code' => 'ACCOUNT-HQ']);
            $admin = $this->createUser($tenant);
            $newUser = $this->createUser($tenant);
            $employee = $this->createEmployee($tenant, $org, 'Link', 'EMP-LINK');
            $other = $this->createEmployee($tenant, $org, 'Other', 'EMP-OTHER');
            $context = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $path = "/api/v1/hr/employees/{$employee->id}/account";

            $this->actingAs(UserModel::query()->findOrFail($admin));
            $this->putJson($path, $context + ['row_version' => 1, 'user_id' => $newUser])->assertUnprocessable();

            UserOrganizationUnitModel::query()->create([
                'tenant_id' => $tenant, 'organization_unit_id' => $org, 'user_id' => $newUser,
                'status' => 'active', 'is_default' => false,
            ]);
            $this->putJson($path, $context + ['row_version' => 1, 'user_id' => $newUser])->assertOk()->assertJsonPath('data.row_version', 2);
            $this->putJson($path, $context + ['row_version' => 1, 'user_id' => null])->assertConflict();
            $this->putJson("/api/v1/hr/employees/{$other->id}/account", $context + ['row_version' => 1, 'user_id' => $newUser])->assertUnprocessable();

            $this->actingAs(UserModel::query()->findOrFail($newUser));
            $this->getJson('/api/v1/hr/employees/lookup/self?'.http_build_query($context))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $employee->id);
            $this->postJson('/api/v1/hr/attendance/punch', $context + ['employee_id' => $employee->id, 'punch_type' => 'in'])->assertCreated();
        });
    }

    public function test_zkteco_cdata_rejects_ambiguous_serial_across_tenants_and_disambiguates_via_tenant_or_token(): void
    {
        $tenantA = $this->tenant();
        $tenantB = $this->tenant();

        $this->withTenantExecutionContext($tenantA, function () use ($tenantA): void {
            HrBiometricDevice::create([
                'tenant_id' => $tenantA,
                'device_code' => 'DEV-A',
                'name' => 'Tenant A Clock',
                'protocol' => BiometricProtocol::ZkTecoPush,
                'serial_number' => 'SHARED-SN-100',
                'auth_token' => 'token-tenant-a',
                'is_enabled' => true,
            ]);
        });

        $this->withTenantExecutionContext($tenantB, function () use ($tenantB): void {
            HrBiometricDevice::create([
                'tenant_id' => $tenantB,
                'device_code' => 'DEV-B',
                'name' => 'Tenant B Clock',
                'protocol' => BiometricProtocol::ZkTecoPush,
                'serial_number' => 'SHARED-SN-100',
                'auth_token' => 'token-tenant-b',
                'is_enabled' => true,
            ]);
        });

        // 1. Ambiguous SN without tenant or token -> 409
        $this->get('/api/v1/hr/biometric/push/zkteco/cdata?SN=SHARED-SN-100&options=all')
            ->assertStatus(409);

        // 2. Tenant-scoped routes still require a configured device's token
        $this->get("/api/v1/hr/biometric/push/zkteco/{$tenantA}/cdata?SN=SHARED-SN-100&options=all")
            ->assertUnauthorized();
        $this->get("/api/v1/hr/biometric/push/zkteco/{$tenantA}/cdata?SN=SHARED-SN-100&options=all&token=token-tenant-a")
            ->assertStatus(200)
            ->assertSee('GET OPTION FROM: SHARED-SN-100');

        // 3. Disambiguated via device auth_token
        $this->get('/api/v1/hr/biometric/push/zkteco/cdata?SN=SHARED-SN-100&token=token-tenant-b&options=all')
            ->assertStatus(200);

        // 4. Invalid token for tenant-scoped route -> 401
        $this->get("/api/v1/hr/biometric/push/zkteco/{$tenantA}/cdata?SN=SHARED-SN-100&token=wrong-token")
            ->assertStatus(401);
    }

    public function test_hikvision_push_and_generic_webhook_reject_ambiguous_identifiers_and_disambiguate_per_tenant(): void
    {
        $tenantA = $this->tenant();
        $tenantB = $this->tenant();

        $this->withTenantExecutionContext($tenantA, function () use ($tenantA): void {
            HrBiometricDevice::create([
                'tenant_id' => $tenantA,
                'device_code' => 'SHARED-IOT-01',
                'name' => 'Tenant A Hikvision',
                'protocol' => BiometricProtocol::HikvisionIsapi,
                'serial_number' => 'HIK-SHARED-900',
                'auth_token' => 'hik-token-a',
                'is_enabled' => true,
            ]);
            HrBiometricDevice::create([
                'tenant_id' => $tenantA,
                'device_code' => 'SHARED-WH-01',
                'name' => 'Tenant A Webhook',
                'protocol' => BiometricProtocol::GenericWebhook,
                'serial_number' => 'WH-SHARED-900',
                'auth_token' => 'wh-token-a',
                'is_enabled' => true,
            ]);
        });

        $this->withTenantExecutionContext($tenantB, function () use ($tenantB): void {
            HrBiometricDevice::create([
                'tenant_id' => $tenantB,
                'device_code' => 'SHARED-IOT-02',
                'name' => 'Tenant B Hikvision',
                'protocol' => BiometricProtocol::HikvisionIsapi,
                'serial_number' => 'HIK-SHARED-900',
                'auth_token' => 'hik-token-b',
                'is_enabled' => true,
            ]);
            HrBiometricDevice::create([
                'tenant_id' => $tenantB,
                'device_code' => 'SHARED-WH-01',
                'name' => 'Tenant B Webhook',
                'protocol' => BiometricProtocol::GenericWebhook,
                'serial_number' => 'WH-SHARED-900',
                'auth_token' => 'wh-token-b',
                'is_enabled' => true,
            ]);
        });

        $hikPayload = [
            'serial_number' => 'HIK-SHARED-900',
            'events' => [
                [
                    'employeeNoString' => '101',
                    'time' => '2026-11-25 09:00:00',
                ],
            ],
        ];

        // 1. Hikvision ambiguous serial without tenant or token -> 409
        $this->postJson('/api/v1/hr/biometric/push/hikvision', $hikPayload)
            ->assertStatus(409);

        // 2. Hikvision disambiguated via tenant-scoped route -> 200, ingested only for Tenant A
        $this->postJson("/api/v1/hr/biometric/push/hikvision/{$tenantA}", $hikPayload)
            ->assertUnauthorized();
        $this->postJson("/api/v1/hr/biometric/push/hikvision/{$tenantA}", $hikPayload, ['X-Device-Token' => 'hik-token-a'])
            ->assertStatus(200)
            ->assertJsonPath('status', 'OK')
            ->assertJsonPath('received', 1);

        $this->assertSame(1, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantA)->count());
        $this->assertSame(0, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantB)->count());

        // 3. Hikvision disambiguated via device auth_token -> 200, ingested only for Tenant B
        $this->postJson('/api/v1/hr/biometric/push/hikvision', $hikPayload, ['X-Device-Token' => 'hik-token-b'])
            ->assertStatus(200)
            ->assertJsonPath('received', 1);

        $this->assertSame(1, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantB)->count());

        // 4. Hikvision invalid token on tenant-scoped route -> 401
        $this->postJson("/api/v1/hr/biometric/push/hikvision/{$tenantA}", $hikPayload, ['X-Device-Token' => 'wrong-token'])
            ->assertStatus(401);

        $whPayload = [
            'punches' => [
                [
                    'user_id' => '202',
                    'punch_time' => '2026-11-25 09:15:00',
                    'state' => 'check_in',
                    'verify_method' => 'face',
                ],
            ],
        ];

        // 5. Generic webhook ambiguous device_code without tenant or token -> 409
        $this->postJson('/api/v1/hr/biometric/push/webhook/SHARED-WH-01', $whPayload)
            ->assertStatus(409);

        // 6. Generic webhook disambiguated via Bearer token -> 200, ingested into Tenant B
        $this->postJson('/api/v1/hr/biometric/push/webhook/SHARED-WH-01', $whPayload, ['Authorization' => 'Bearer wh-token-b'])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertSame(2, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantB)->count());
        $this->assertSame(1, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantA)->count());

        // 7. Generic webhook disambiguated via tenant-scoped route + HMAC signature -> 200, ingested into Tenant A
        $rawWhBody = json_encode($whPayload, JSON_THROW_ON_ERROR);
        $hmac = hash_hmac('sha256', $rawWhBody, 'wh-token-a');
        $this->call(
            'POST',
            "/api/v1/hr/biometric/push/webhook/{$tenantA}/SHARED-WH-01",
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_BIOMETRIC_SIGNATURE' => $hmac,
            ],
            $rawWhBody,
        )->assertStatus(200)->assertJsonPath('success', true);

        $this->assertSame(2, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantA)->count());
    }

    public function test_hikvision_push_rejects_ambiguous_ip_across_tenants_and_disambiguates_via_tenant_or_token(): void
    {
        $tenantA = $this->tenant();
        $tenantB = $this->tenant();

        $this->withTenantExecutionContext($tenantA, function () use ($tenantA): void {
            HrBiometricDevice::create([
                'tenant_id' => $tenantA,
                'device_code' => 'HIK-IP-A',
                'name' => 'Tenant A Hikvision IP',
                'protocol' => BiometricProtocol::HikvisionIsapi,
                'ip_address' => '203.0.113.50',
                'auth_token' => 'hik-ip-token-a',
                'is_enabled' => true,
            ]);
        });

        $this->withTenantExecutionContext($tenantB, function () use ($tenantB): void {
            HrBiometricDevice::create([
                'tenant_id' => $tenantB,
                'device_code' => 'HIK-IP-B',
                'name' => 'Tenant B Hikvision IP',
                'protocol' => BiometricProtocol::HikvisionIsapi,
                'ip_address' => '203.0.113.50',
                'auth_token' => 'hik-ip-token-b',
                'is_enabled' => true,
            ]);
        });

        $payloadWithoutSerial = [
            'events' => [
                [
                    'employeeNoString' => '303',
                    'time' => '2026-11-25 10:00:00',
                ],
            ],
        ];

        // 1. Ambiguous IP without tenant or token -> 409
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->postJson('/api/v1/hr/biometric/push/hikvision', $payloadWithoutSerial)
            ->assertStatus(409);

        // 2. Disambiguated via tenant-scoped route -> 200 for Tenant A only
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->postJson("/api/v1/hr/biometric/push/hikvision/{$tenantA}", $payloadWithoutSerial, ['X-Device-Token' => 'hik-ip-token-a'])
            ->assertStatus(200)
            ->assertJsonPath('received', 1);

        $this->assertSame(1, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantA)->count());
        $this->assertSame(0, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantB)->count());

        // 3. Disambiguated via X-Device-Token -> 200 for Tenant B only
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->postJson('/api/v1/hr/biometric/push/hikvision', $payloadWithoutSerial, ['X-Device-Token' => 'hik-ip-token-b'])
            ->assertStatus(200)
            ->assertJsonPath('received', 1);

        $this->assertSame(1, HrBiometricRawPunch::withoutGlobalScopes()->where('tenant_id', $tenantB)->count());
    }

    public function test_credential_destroy_occ_and_hr_master_occ_and_delete_guards(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = $this->createUser($tenantId);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-MST']);
            $emp = $this->createEmployee($tenantId, $orgId, 'Cred Emp', 'EMP-CRED-1');

            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgId];
            $contacts = "/api/v1/hr/employees/{$emp->id}/contacts";
            $contactId = $this->postJson($contacts, $scope + ['contact_name' => 'First contact', 'is_primary' => true])
                ->assertCreated()->assertJsonPath('data.row_version', 1)->json('data.id');
            $this->postJson($contacts, $scope + ['contact_name' => 'Second primary', 'is_primary' => true])
                ->assertUnprocessable();
            $this->putJson("{$contacts}/{$contactId}", $scope + ['contact_name' => 'Updated Contact', 'is_primary' => true, 'expected_version' => 1])
                ->assertOk()->assertJsonPath('data.row_version', 2);
            $this->deleteJson("{$contacts}/{$contactId}", $scope + ['expected_version' => 1])->assertConflict();
            $this->deleteJson("{$contacts}/{$contactId}", $scope)->assertUnprocessable()->assertJsonValidationErrors('expected_version');
            $this->deleteJson("{$contacts}/{$contactId}", $scope + ['expected_version' => 2])->assertNoContent();

            // 1. Credential destroy OCC
            $cred = HrEmployeeAttendanceCredential::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $emp->id,
                'credential_type' => CredentialType::RfidCard,
                'credential_value' => 'RFID-999001',
                'status' => CredentialStatus::Active,
                'row_version' => 1,
            ]);

            $this->deleteJson("/api/v1/hr/employees/{$emp->id}/credentials/{$cred->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 99,
            ])->assertStatus(409);

            $this->deleteJson("/api/v1/hr/employees/{$emp->id}/credentials/{$cred->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
            ])->assertStatus(204);

            // 2. HR Master update OCC
            $parentDept = HrDepartment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'DEPT-PARENT',
                'name' => 'Parent Dept',
                'is_active' => true,
            ]);

            $this->putJson("/api/v1/hr/departments/{$parentDept->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'DEPT-PARENT',
                'name' => 'Stale Update',
                'expected_version' => 5,
            ])->assertStatus(409);

            $this->putJson("/api/v1/hr/departments/{$parentDept->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'DEPT-PARENT',
                'name' => 'Parent Dept Updated',
                'expected_version' => 1,
            ])->assertStatus(200)
                ->assertJsonPath('data.row_version', 2);

            // 3. Delete guard: child department
            $childDept = HrDepartment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'parent_id' => $parentDept->id,
                'code' => 'DEPT-CHILD',
                'name' => 'Child Dept',
                'is_active' => true,
            ]);

            $this->putJson("/api/v1/hr/departments/{$parentDept->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'DEPT-PARENT',
                'name' => 'Cycle test',
                'parent_id' => $childDept->id,
                'expected_version' => 2,
            ])->assertUnprocessable();

            $this->deleteJson("/api/v1/hr/departments/{$parentDept->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
            ])->assertStatus(422);

            $this->deleteJson("/api/v1/hr/departments/{$childDept->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
            ])->assertStatus(204);

            // 4. Delete guard: leave policy referencing department and employment type
            $empType = HrEmploymentType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'PERM-P3',
                'name' => 'Permanent',
                'is_active' => true,
            ]);
            $leaveType = HrLeaveType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'AL-P3',
                'name' => 'Annual',
                'is_paid' => true,
                'status' => 'active',
            ]);
            HrLeavePolicy::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'leave_type_id' => $leaveType->id,
                'department_id' => $parentDept->id,
                'employment_type_id' => $empType->id,
                'name' => 'Dept Policy',
                'annual_allocation_days' => '14.00',
                'accrual_frequency' => LeaveAccrualFrequency::AnnualUpfront,
                'effective_from' => '2026-01-01',
            ]);

            $this->deleteJson("/api/v1/hr/departments/{$parentDept->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
            ])->assertStatus(422);

            $this->deleteJson("/api/v1/hr/employment-types/{$empType->id}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
            ])->assertStatus(422);
        });
    }

    public function test_payroll_integration_excludes_paid_leave_and_holiday_from_worked_days_without_deducting_pay(): void
    {
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-PAY']);
            $employee = $this->createEmployee($tenantId, $orgId, 'Payroll Emp', 'EMP-PAY-1');

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'name' => 'November 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-11-01',
                'period_end' => '2026-11-30',
                'payout_date' => '2026-11-30',
                'total_working_days' => 20,
            ]);

            $basicComp = PayrollSalaryComponent::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'BASIC_EARN',
                'name' => 'Basic',
                'type' => SalaryComponentType::Earning,
                'calculation_type' => CalculationType::Fixed,
                'is_taxable' => true,
                'is_statutory_base' => true,
                'is_active' => true,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'STD-STR',
                'name' => 'Standard',
                'is_active' => true,
            ]);
            PayrollSalaryStructureItem::create([
                'tenant_id' => $tenantId,
                'salary_structure_id' => $structure->id,
                'salary_component_id' => $basicComp->id,
                'calculation_type' => CalculationType::Fixed,
                'amount_or_rate' => '0.0000',
            ]);

            $assignment = PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '2000.0000', // daily rate = 100.0000
                'hourly_rate' => '12.5000',
                'payment_method' => 'bank_transfer',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            // Attendance: 1 Present, 1 OnLeave (paid), 1 Holiday, 1 Absent, 1 HalfDay
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-02',
                'status' => AttendanceStatus::Present,
            ]);
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-03',
                'status' => AttendanceStatus::OnLeave,
            ]);
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-04',
                'status' => AttendanceStatus::Holiday,
            ]);
            $calendar = HrHolidayCalendar::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgId,
                'code' => 'PAYROLL-2026', 'name' => 'Payroll Calendar', 'calendar_year' => 2026,
            ]);
            $holiday = HrHoliday::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgId, 'calendar_id' => $calendar->id,
                'name' => 'Payroll Holiday', 'holiday_date' => '2026-11-04', 'overtime_multiplier' => '2.50',
            ]);
            $engine = app(AttendanceCalculationEngine::class);
            $engine->recordPunch($tenantId, new PunchData(employeeId: $employee->id, punchType: PunchType::In, punchTime: '2026-11-04 08:00:00'));
            $engine->recordPunch($tenantId, new PunchData(employeeId: $employee->id, punchType: PunchType::Out, punchTime: '2026-11-04 09:31:00'));
            $holiday->update(['overtime_multiplier' => '3.00']);
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-05',
                'status' => AttendanceStatus::Absent,
            ]);
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-06',
                'status' => AttendanceStatus::HalfDay,
            ]);

            // 1 day unpaid leave request
            $unpaidType = HrLeaveType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'UL-P3',
                'name' => 'Unpaid Leave',
                'is_paid' => false,
                'status' => 'active',
            ]);
            HrLeaveRequest::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'leave_type_id' => $unpaidType->id,
                'start_date' => '2026-11-10',
                'end_date' => '2026-11-10',
                'duration_type' => LeaveDurationType::FullDay,
                'total_days' => '1.00',
                'reason' => 'Personal',
                'status' => LeaveRequestStatus::Approved,
            ]);

            $agg = app(PayrollAttendanceIntegrationService::class)->aggregateAttendance(
                $tenantId,
                (int) $employee->id,
                '2026-11-01',
                '2026-11-30',
            );

            // Present (1.0) + HalfDay (0.5) = 1.50; OnLeave & Holiday excluded from worked_days
            $this->assertSame('1.50', $agg['worked_days']);
            // Absent (1.0) + HalfDay (0.5) = 1.50; OnLeave & Holiday excluded from absent_days
            $this->assertSame('1.50', $agg['absent_days']);
            $this->assertSame('1.00', $agg['unpaid_leave_days']);
            $this->assertSame(['2.50' => 91], $agg['holiday_overtime_minutes_by_multiplier']);

            $payslip = app(PayrollCalculationEngine::class)->calculateForEmployee($employee, $period, $structure, $assignment);
            $this->assertNotNull($payslip);
            // 91 holiday minutes at 2.50 times the 12.50 hourly rate add 47.3958.
            $this->assertSame('2047.3958', $payslip->grossPay);
            $this->assertSame('250.0000', $payslip->totalDeductions);
            $this->assertSame('1797.3958', $payslip->netPay);
        });
    }

    private function tenant(): int
    {
        $now = now();
        $code = 'P3-'.Str::upper(Str::random(5));

        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'name' => 'Phase3 Tenant '.$code,
            'code' => $code,
            'slug' => 'phase3-'.strtolower($code),
            'status' => 'active',
            'status_changed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        ActiveTenantSubscriptionFixture::create($tenantId);

        return $tenantId;
    }

    private function createUser(int $tenantId): int
    {
        return TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => 'p3-'.Str::random(8).'@example.com',
        ]);
    }

    private function createEmployee(int $tenantId, int $orgId, string $name, string $num, ?int $userId = null): HrEmployee
    {
        return HrEmployee::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgId,
            'user_id' => $userId,
            'employee_number' => $num,
            'first_name' => $name,
            'last_name' => 'Tester',
            'display_name' => $name.' Tester',
            'status' => EmployeeStatus::Active,
            'joined_date' => '2025-01-01',
        ]);
    }
}

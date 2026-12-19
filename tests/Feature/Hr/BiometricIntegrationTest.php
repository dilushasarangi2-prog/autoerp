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

use Carbon\CarbonImmutable;
use HafizAsifAli\ZkTeco\Protocol\DeviceClock;
use HafizAsifAli\ZkTeco\Protocol\Opcode;
use HafizAsifAli\ZkTeco\Protocol\PacketCodec;
use HafizAsifAli\ZkTeco\Transport\Transport;
use HafizAsifAli\ZkTeco\ZkDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;
use Mockery;
use Modules\Configuration\Contracts\ConfigurationResolverInterface;
use Modules\Hr\Biometric\Adapters\HikvisionIsapiAdapter;
use Modules\Hr\Biometric\Adapters\UsbImportAdapter;
use Modules\Hr\Biometric\Adapters\ZkTecoPushAdapter;
use Modules\Hr\Biometric\Services\BiometricDeviceService;
use Modules\Hr\Biometric\Services\BiometricLogIngestionService;
use Modules\Hr\DTOs\BiometricDeviceData;
use Modules\Hr\DTOs\RawBiometricPunchData;
use Modules\Hr\Enums\BiometricDeviceStatus;
use Modules\Hr\Enums\BiometricProtocol;
use Modules\Hr\Enums\BiometricPunchState;
use Modules\Hr\Enums\BiometricVerifyMethod;
use Modules\Hr\Enums\PunchSource;
use Modules\Hr\Enums\PunchType;
use Modules\Hr\Enums\RawPunchSyncStatus;
use Modules\Hr\Models\HrAttendancePunch;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrBiometricDevice;
use Modules\Hr\Models\HrBiometricDeviceUser;
use Modules\Hr\Models\HrBiometricRawPunch;
use Modules\Hr\Models\HrEmployee;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\TestCase;

final class BiometricIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_text_adapters_keep_timestamp_offsets_and_reject_invalid_calendar_values(): void
    {
        $data = "\"101\",\"2026-11-20T00:01:00+05:30\",0,1\n102,2026-02-30 08:00:00,1,1\n103,,1,1\n";
        $request = \Illuminate\Http\Request::create('/', 'POST', content: $data);

        foreach ([new UsbImportAdapter, app(ZkTecoPushAdapter::class)] as $adapter) {
            $result = $adapter->parseIncomingPush(new HrBiometricDevice, $request);
            self::assertTrue($result->isSuccess);
            self::assertSame(1, $result->fetchedCount);
            self::assertSame('101', $result->punches[0]->biometricUserId);
            self::assertSame('2026-11-20T00:01:00+05:30', $result->punches[0]->punchTime);
        }
    }

    public function test_text_adapters_preserve_overtime_states_and_skip_malformed_columns(): void
    {
        $data = "\xEF\xBB\xBFPIN,Time,State,Verify\r\n"
            ."201,2026-12-07 06:00:00,4,1\r\n"
            ."201\t2026-12-07 07:00:00\t5\t4\r\n"
            ."201,2026-12-07 08:00:00,typo,1\r\n"
            ."201,2026-12-07 09:00:00,1,typo\r\n";
        $request = \Illuminate\Http\Request::create('/', 'POST', content: $data);

        foreach ([new UsbImportAdapter, app(ZkTecoPushAdapter::class)] as $adapter) {
            $result = $adapter->parseIncomingPush(new HrBiometricDevice, $request);
            self::assertTrue($result->isSuccess);
            self::assertSame(2, $result->fetchedCount);
            self::assertSame([BiometricPunchState::OvertimeIn, BiometricPunchState::OvertimeOut], array_column($result->punches, 'punchState'));
            self::assertSame([BiometricVerifyMethod::Fingerprint, BiometricVerifyMethod::Card], array_column($result->punches, 'verifyMethod'));
            self::assertSame(2, $result->rejectedCount);
        }
    }

    public function test_adms_diagnostics_use_real_contact_and_do_not_refresh_it(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 8)->setTime(12, 0));
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $device = HrBiometricDevice::query()->create([
                'tenant_id' => $tenantId, 'device_code' => 'ADMS-STATUS', 'name' => 'ADMS terminal',
                'protocol' => BiometricProtocol::ZkTecoPush, 'serial_number' => 'ADMS-STATUS-FIXTURE',
                'auth_token' => 'test-adms-status-token', 'last_sync_at' => now()->subMinutes(20),
            ]);
            $service = app(BiometricDeviceService::class);
            self::assertFalse($service->testConnection($device->refresh())->isReachable);
            self::assertNull($device->refresh()->last_ping_at);
        });

        $this->withHeader('X-Device-Token', 'test-adms-status-token')
            ->get('/iclock/getrequest?SN=ADMS-STATUS-FIXTURE')->assertOk();

        $this->withTenantExecutionContext($tenantId, function (): void {
            $device = HrBiometricDevice::query()->where('device_code', 'ADMS-STATUS')->firstOrFail();
            self::assertTrue(app(BiometricDeviceService::class)->testConnection($device)->isReachable);
            self::assertSame(now()->toIso8601String(), $device->refresh()->last_ping_at?->toIso8601String());
            $this->travel(4)->minutes();
            self::assertFalse(app(BiometricDeviceService::class)->testConnection($device)->isReachable);
            self::assertSame(4.0, now()->diffInMinutes($device->refresh()->last_ping_at, true));
        });
    }

    public function test_zkteco_socket_polling_downloads_a_punch_instead_of_reporting_an_empty_success(): void
    {
        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('America/New_York');
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $device = app(BiometricDeviceService::class)->createDevice($tenantId, new BiometricDeviceData(
                deviceCode: 'ZK-SOCKET',
                name: 'Standalone terminal',
                protocol: BiometricProtocol::ZkTecoSocket,
                ipAddress: '192.0.2.51',
            ));

            $codec = new PacketCodec();
            $stamp = DeviceClock::encode(CarbonImmutable::parse('2026-12-07T09:00:00Z'));
            $repeatedStamp = DeviceClock::encode(CarbonImmutable::parse('2026-11-01T01:15:00Z'));
            $recordFor = static fn (string $clock): string => pack('v', 1).str_pad('ZK-EMP', 24, "\0").chr(1).$clock.chr(0).str_repeat("\0", 8);
            $records = $recordFor($stamp).$recordFor($repeatedStamp);
            $capacity = array_fill(0, 20, 0);
            $capacity[8] = 2;

            $transport = Mockery::mock(Transport::class);
            $transport->expects('open')->once();
            $transport->expects('isOpen')->andReturnTrue();
            $transport->expects('close')->once();
            $commands = [];
            $transport->shouldReceive('write')->times(4)->andReturnUsing(function (string $bytes) use (&$commands, $codec): void {
                $commands[] = $codec->decode($bytes)->code;
            });
            $transport->shouldReceive('read')->times(4)->andReturn(
                $codec->encode(Opcode::AckOk, '', 10, 0),
                $codec->encode(Opcode::AckOk, pack('V*', ...$capacity), 10, 1),
                $codec->encode(Opcode::DataChunk, pack('V', strlen($records)).$records, 10, 2),
                $codec->encode(Opcode::AckOk, '', 10, 3),
            );
            $this->app->bind(ZkDevice::class, static fn ($app, array $parameters): ZkDevice => new ZkDevice($parameters['config'], $transport));

            $result = app(BiometricDeviceService::class)->syncDeviceLogs($device);
            self::assertTrue($result->isSuccess, $result->errorMessage ?? '');
            self::assertSame(2, $result->fetchedCount);
            self::assertSame(1, $result->ingestionStats['invalid_times'] ?? null);
            self::assertSame([Opcode::Connect->value, Opcode::ReadCapacity->value, Opcode::PrepareBuffer->value, Opcode::Disconnect->value], $commands);
            $raw = $device->rawPunches()->sole();
            self::assertSame('ZK-EMP', $raw->biometric_user_id);
            self::assertSame('2026-12-07T14:00:00+00:00', $raw->punch_time->toImmutable()->utc()->toIso8601String());
            self::assertSame(BiometricPunchState::CheckIn, $raw->punch_state);
            self::assertSame(BiometricVerifyMethod::Fingerprint, $raw->verify_method);
        });
    }

    public function test_dahua_log_sync_pages_through_results_and_uses_verification_outcomes(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $device = app(BiometricDeviceService::class)->createDevice($tenantId, new BiometricDeviceData(
                deviceCode: 'DAHUA-PAGED',
                name: 'Dahua terminal',
                protocol: BiometricProtocol::DahuaCgi,
                ipAddress: '192.0.2.52',
            ));
            Http::preventStrayRequests();
            Http::fakeSequence('http://192.0.2.52/cgi-bin/recordFinder.cgi*')
                ->push("totalCount=3\nfound=2\nrecords[0].UserID=42\nrecords[0].CreateTime=1714500000\nrecords[0].Type=Entry\nrecords[0].Status=1\nrecords[0].Method=6\nrecords[0].Password=excluded\nrecords[1].UserID=42\nrecords[1].CreateTime=1714501000\nrecords[1].Status=0\n")
                ->push("totalCount=2\nfound=2\nrecords[0].UserID=42\nrecords[0].CreateTime=1714501000\nrecords[0].Status=0\nrecords[1].UserID=42\nrecords[1].CreateTime=1714502000\nrecords[1].Type=Exit\nrecords[1].Status=1\nrecords[1].Method=15\n");

            $result = app(BiometricDeviceService::class)->syncDeviceLogs($device);
            self::assertTrue($result->isSuccess, $result->errorMessage ?? '');
            self::assertSame(2, $result->fetchedCount);
            self::assertSame([BiometricPunchState::CheckIn, BiometricPunchState::CheckOut], $device->rawPunches()->orderBy('id')->get()->pluck('punch_state')->all());
            self::assertSame([BiometricVerifyMethod::Fingerprint, BiometricVerifyMethod::Face], $device->rawPunches()->orderBy('id')->get()->pluck('verify_method')->all());
            self::assertStringNotContainsString('Password', $device->rawPunches()->firstOrFail()->raw_payload);
            Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'StartTime=1714501000'));
        });
    }

    public function test_hikvision_sync_follows_device_pages_and_preserves_absolute_punch_times(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $device = app(BiometricDeviceService::class)->createDevice($tenantId, new BiometricDeviceData(
                deviceCode: 'HK-PAGED',
                name: 'Polling terminal',
                protocol: BiometricProtocol::HikvisionIsapi,
                ipAddress: '192.0.2.50',
            ));

            Http::preventStrayRequests();
            Http::fakeSequence('http://192.0.2.50/ISAPI/AccessControl/*')
                ->push(['AcsEvent' => ['responseStatusStrg' => 'MORE', 'numOfMatches' => 2, 'totalMatches' => 3, 'InfoList' => [
                    ['employeeNoString' => '100', 'time' => '2026-12-07T17:00:00+05:30'],
                    ['employeeNoString' => '101', 'time' => '2026-12-32T09:00:00+05:30'],
                ]]])
                ->push(['AcsEvent' => ['responseStatusStrg' => 'OK', 'numOfMatches' => 1, 'totalMatches' => 3, 'InfoList' => [
                    ['employeeNoString' => '100', 'time' => '2026-12-07T09:00:00+05:30'],
                ]]]);

            $result = app(BiometricDeviceService::class)->syncDeviceLogs($device);

            self::assertTrue($result->isSuccess, $result->errorMessage ?? '');
            self::assertSame(2, $result->fetchedCount);
            $requests = Http::recorded()->map(fn (array $record): array => $record[0]->data()['AcsEventCond']);
            self::assertSame(['total' => 2, 'processed' => 0, 'duplicates' => 0, 'unmapped' => 2, 'failed' => 0], $result->ingestionStats);
            self::assertSame([0, 2], $requests->pluck('searchResultPosition')->all());
            self::assertCount(1, $requests->pluck('searchID')->unique());
            self::assertSame(
                ['2026-12-07T03:30:00+00:00', '2026-12-07T11:30:00+00:00'],
                $device->rawPunches()->orderBy('id')->get()
                    ->map(fn (HrBiometricRawPunch $raw): string => $raw->punch_time->utc()->toIso8601String())->all(),
            );

            $retry = app(BiometricLogIngestionService::class)->ingest($device, [
                new RawBiometricPunchData('100', '2026-12-07T03:30:00Z'),
            ]);
            self::assertSame(1, $retry['duplicates']);
        });
    }

    public function test_biometric_poll_discards_response_after_terminal_configuration_changes(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $device = app(BiometricDeviceService::class)->createDevice($tenantId, new BiometricDeviceData(
                deviceCode: 'HK-CHANGED',
                name: 'Polling terminal',
                protocol: BiometricProtocol::HikvisionIsapi,
                ipAddress: '192.0.2.50',
            ));

            Http::preventStrayRequests();
            Http::fake(['http://192.0.2.50/ISAPI/AccessControl/*' => function () use ($device) {
                $device->fresh()->update(['ip_address' => '192.0.2.51', 'row_version' => 2, 'status' => BiometricDeviceStatus::Inactive]);

                return Http::response(['AcsEvent' => ['responseStatusStrg' => 'OK', 'numOfMatches' => 1, 'totalMatches' => 1, 'InfoList' => [
                    ['employeeNoString' => '100', 'time' => '2026-12-07T09:00:00+05:30'],
                ]]]);
            }]);

            $result = app(BiometricDeviceService::class)->syncDeviceLogs($device);

            self::assertFalse($result->isSuccess);
            self::assertStringContainsString('configuration changed', $result->errorMessage ?? '');
            self::assertSame(0, $device->rawPunches()->count());
            self::assertNull($device->refresh()->last_sync_at);
            self::assertSame(BiometricDeviceStatus::Inactive, $device->status);
        });
    }

    public function test_hikvision_clock_update_sends_raw_xml_and_uses_target_offset(): void
    {
        Http::preventStrayRequests();
        Http::fake(['http://192.0.2.50/ISAPI/System/time' => Http::response()]);

        $device = new HrBiometricDevice(['ip_address' => '192.0.2.50']);
        $target = CarbonImmutable::parse('2026-12-07T09:00:00-04:00');
        self::assertTrue(app(HikvisionIsapiAdapter::class)->syncTime($device, $target));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->hasHeader('Content-Type', 'application/xml')
            && str_contains($request->body(), '<localTime>2026-12-07T09:00:00</localTime>')
            && str_contains($request->body(), '<timeZone>CST+4:00:00</timeZone>'));
    }

    public function test_retry_batches_keep_punch_time_and_id_order_when_punches_leave_the_retry_set(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $organization = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'code' => 'BIO-BATCH', 'name' => 'Batch Office']);
            $employee = $this->createEmployee($tenantId, $organization, 'Batch Employee', 'BATCH');
            $device = app(BiometricDeviceService::class)->createDevice($tenantId, new BiometricDeviceData(
                deviceCode: 'BATCH-RETRY',
                name: 'Batch terminal',
                protocol: BiometricProtocol::UsbImport,
                organizationUnitId: $organization,
            ));
            $stagePunch = static fn (string $pin, string $time) => $device->rawPunches()->create([
                'tenant_id' => $tenantId,
                'biometric_user_id' => $pin,
                'punch_time' => $time,
                'received_at' => now(),
                'idempotency_hash' => hash('sha256', "$pin/$time"),
                'punch_state' => BiometricPunchState::Auto,
                'sync_status' => RawPunchSyncStatus::UnmappedUser,
            ]);

            $this->travelTo(now()->setDate(2026, 12, 8)->setTime(13, 0));
            $closing = $stagePunch('CLOSING', '2026-12-08 12:00:00');
            for ($index = 1; $index <= 98; $index++) {
                $stagePunch("UNMATCHED-$index", '2026-12-08 08:00:00');
            }
            $firstAtEight = $stagePunch('FIRST', '2026-12-08 08:00:00');
            $secondAtEight = $stagePunch('SECOND', '2026-12-08 08:00:00');
            $opening = $stagePunch('OPENING', '2026-12-08 07:00:00');

            foreach ([$opening, $firstAtEight, $secondAtEight, $closing] as $raw) {
                $device->deviceUsers()->create([
                    'tenant_id' => $tenantId,
                    'biometric_user_id' => $raw->biometric_user_id,
                    'employee_id' => $employee->id,
                    'is_active' => true,
                ]);
            }

            DB::enableQueryLog();
            try {
                self::assertSame(4, app(BiometricLogIngestionService::class)->reprocess($device, workspaceId: $organization));
                $batchReads = collect(DB::getQueryLog())->pluck('query')->filter(
                    static fn (string $query): bool => preg_match('/^select ["`]id["`], ["`]punch_time["`] from ["`]hr_biometric_raw_punches["`]/i', $query) === 1,
                );
                self::assertCount(2, $batchReads);
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            $applied = $device->rawPunches()->whereNotNull('attendance_punch_id')->orderBy('attendance_punch_id')->pluck('id')->all();
            self::assertSame([$opening->id, $firstAtEight->id, $secondAtEight->id, $closing->id], $applied);
            self::assertSame(
                [PunchType::In, PunchType::Out, PunchType::In, PunchType::Out],
                $employee->attendancePunches()->orderBy('id')->get()->pluck('punch_type')->all(),
            );
            self::assertSame(98, $device->rawPunches()->where('sync_status', RawPunchSyncStatus::UnmappedUser)->count());
        });
    }

    public function test_biometric_device_lifecycle_and_optimistic_locking(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $service = app(BiometricDeviceService::class);

            $device = $service->createDevice($tenantId, new BiometricDeviceData(
                deviceCode: 'DEV-ZK-01',
                name: 'Main Gate Terminal',
                protocol: BiometricProtocol::ZkTecoPush,
                serialNumber: 'ZK-SN-12345',
            ));

            self::assertSame('DEV-ZK-01', $device->device_code);
            self::assertSame(1, (int) $device->row_version);

            // Update with correct version
            $updated = $service->updateDevice($device, new BiometricDeviceData(
                deviceCode: 'DEV-ZK-01',
                name: 'Main Gate Terminal Updated',
                protocol: BiometricProtocol::ZkTecoPush,
                serialNumber: 'ZK-SN-12345',
                status: BiometricDeviceStatus::Inactive,
                isEnabled: false,
            ), 1);

            self::assertSame('Main Gate Terminal Updated', $updated->name);
            self::assertSame(2, (int) $updated->row_version);
            self::assertFalse($service->testConnection($updated)->isReachable);
            self::assertSame(BiometricDeviceStatus::Inactive, $updated->refresh()->status);
            self::assertNull($updated->last_ping_at);

            // Stale update throws LogicException
            $this->expectException(LogicException::class);
            $service->updateDevice($updated, new BiometricDeviceData(
                deviceCode: 'DEV-ZK-01',
                name: 'Stale Attempt',
                protocol: BiometricProtocol::ZkTecoPush,
            ), 1);
        });
    }

    public function test_raw_punch_ingestion_with_deduplication(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'HQ Unit',
                'code' => 'HQ-'.Str::upper(Str::random(4)),
            ]);

            $emp = $this->createEmployee($tenantId, $orgId, 'Alice Johnson', 'EMP-0101');

            $device = HrBiometricDevice::create([
                'tenant_id' => $tenantId,
                'device_code' => 'ZK-IN-01',
                'name' => 'HQ Entrance',
                'protocol' => BiometricProtocol::ZkTecoPush,
                'serial_number' => 'ZK-HQ-01',
                'auto_map_users' => true,
            ]);

            $ingestionService = app(BiometricLogIngestionService::class);

            $punchTime = '2026-11-25 08:30:00';
            $punches = [
                new RawBiometricPunchData(
                    biometricUserId: '101',
                    punchTime: $punchTime,
                    punchState: BiometricPunchState::CheckIn,
                    verifyMethod: BiometricVerifyMethod::Fingerprint,
                ),
            ];

            // 1. First Ingestion
            $stats1 = $ingestionService->ingest($device, $punches);
            self::assertSame(1, $stats1['processed']);
            self::assertSame(0, $stats1['duplicates']);

            $raw = HrBiometricRawPunch::query()->where('tenant_id', $tenantId)->first();
            self::assertNotNull($raw);
            self::assertSame(RawPunchSyncStatus::Processed, $raw->sync_status);
            self::assertSame($emp->id, $raw->employee_id);

            // 2. Second Ingestion with identical stamp (Deduplication assert)
            $stats2 = $ingestionService->ingest($device, $punches);
            self::assertSame(0, $stats2['processed']);
            self::assertSame(1, $stats2['duplicates']);

            // Assert no extra raw punches or attendance records created
            self::assertSame(1, HrBiometricRawPunch::query()->where('tenant_id', $tenantId)->count());
            self::assertSame(1, HrAttendancePunch::query()->where('tenant_id', $tenantId)->count());

            $nearby = $ingestionService->ingest($device, [
                new RawBiometricPunchData('101', '2026-11-25 08:30:30', BiometricPunchState::CheckIn),
            ]);
            self::assertSame(0, $nearby['processed']);
            self::assertSame(1, $nearby['duplicates']);
            $duplicate = $device->rawPunches()->where('sync_status', RawPunchSyncStatus::Duplicate)->firstOrFail();
            self::assertTrue($duplicate->attendancePunch->is_ignored);
            self::assertSame(1, (int) $device->refresh()->total_punches_synced);
        });
    }

    public function test_biometric_user_mapping_and_attendance_generation(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'Branch Unit',
                'code' => 'BR-'.Str::upper(Str::random(4)),
            ]);

            $emp = $this->createEmployee($tenantId, $orgId, 'Bob Builder', 'EMP-0202');

            $device = HrBiometricDevice::create([
                'tenant_id' => $tenantId,
                'device_code' => 'BIO-DEV-2',
                'name' => 'Factory Terminal',
                'protocol' => BiometricProtocol::ZkTecoPush,
                'serial_number' => 'FAC-001',
                'auto_map_users' => false, // Require explicit mapping
            ]);

            // Explicitly map device PIN '777' to Bob Builder
            HrBiometricDeviceUser::create([
                'tenant_id' => $tenantId,
                'device_id' => $device->id,
                'biometric_user_id' => '777',
                'employee_id' => $emp->id,
                'is_active' => true,
            ]);

            $ingestionService = app(BiometricLogIngestionService::class);

            // Check-in at 08:00, Check-out at 17:00
            $punches = [
                new RawBiometricPunchData(
                    biometricUserId: '777',
                    punchTime: '2026-11-25 08:00:00',
                    punchState: BiometricPunchState::CheckIn,
                    verifyMethod: BiometricVerifyMethod::Face,
                ),
                new RawBiometricPunchData(
                    biometricUserId: '777',
                    punchTime: '2026-11-25 17:00:00',
                    punchState: BiometricPunchState::CheckOut,
                    verifyMethod: BiometricVerifyMethod::Face,
                ),
            ];

            $stats = $ingestionService->ingest($device, $punches);
            self::assertSame(2, $stats['processed']);

            // Verify attendance punches
            $attPunches = HrAttendancePunch::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $emp->id)
                ->orderBy('punch_time')
                ->get();

            self::assertCount(2, $attPunches);
            self::assertSame(PunchType::In, $attPunches[0]->punch_type);
            self::assertSame(PunchSource::BiometricDevice, $attPunches[0]->punch_source);
            self::assertSame(PunchType::Out, $attPunches[1]->punch_type);

            // Verify daily attendance record
            $record = HrAttendanceRecord::query()
                ->where('tenant_id', $tenantId)
                ->where('employee_id', $emp->id)
                ->whereDate('attendance_date', '2026-11-25')
                ->first();

            self::assertNotNull($record);
            self::assertSame(540, (int) $record->total_worked_minutes); // 9 hours = 540 min
        });
    }

    public function test_unmapped_punches_staging_and_subsequent_reprocessing(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'Site Unit',
                'code' => 'SITE-'.Str::upper(Str::random(4)),
            ]);

            $device = HrBiometricDevice::create([
                'tenant_id' => $tenantId,
                'device_code' => 'SITE-TERM-1',
                'name' => 'Construction Site Clock',
                'protocol' => BiometricProtocol::ZkTecoPush,
                'auto_map_users' => false,
            ]);

            $ingestionService = app(BiometricLogIngestionService::class);
            $deviceService = app(BiometricDeviceService::class);

            // Ingest punch for unknown PIN 'UNKNOWN-999'
            $punch = new RawBiometricPunchData(
                biometricUserId: 'UNKNOWN-999',
                punchTime: '2026-11-25 07:45:00',
                punchState: BiometricPunchState::CheckIn,
                verifyMethod: BiometricVerifyMethod::Fingerprint,
            );

            $stats = $ingestionService->ingest($device, [$punch]);
            self::assertSame(1, $stats['unmapped']);

            $raw = HrBiometricRawPunch::query()->where('tenant_id', $tenantId)->first();
            self::assertNotNull($raw);
            self::assertSame(RawPunchSyncStatus::UnmappedUser, $raw->sync_status);
            self::assertNull($raw->employee_id);

            // Later: Create employee and map PIN 'UNKNOWN-999'
            $worker = $this->createEmployee($tenantId, $orgId, 'Charlie Crane', 'EMP-CHARLIE');
            $deviceService->mapUser($device, 'UNKNOWN-999', (int) $worker->id);

            // Assert reprocess automatically occurred
            $raw->refresh();
            self::assertSame(RawPunchSyncStatus::Processed, $raw->sync_status);
            self::assertSame($worker->id, $raw->employee_id);
            self::assertNotNull($raw->attendance_punch_id);

            $createdPunch = HrAttendancePunch::find($raw->attendance_punch_id);
            self::assertNotNull($createdPunch);
            self::assertSame($worker->id, $createdPunch->employee_id);
        });
    }

    public function test_public_zkteco_push_receiver_cdata_endpoints(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'Push Unit',
                'code' => 'PU-'.Str::upper(Str::random(4)),
            ]);

            $this->createEmployee($tenantId, $orgId, 'Dan Driver', 'EMP-0505');

            HrBiometricDevice::create([
                'tenant_id' => $tenantId,
                'device_code' => 'ZK-CLOUD-01',
                'name' => 'Warehouse Clock',
                'protocol' => BiometricProtocol::ZkTecoPush,
                'serial_number' => 'ZK-SER-9999',
                'ip_address' => '127.0.0.1',
                'auto_map_users' => true,
            ]);
        });

        // 1. Test GET handshake (public webhook called without active tenant context)
        $responseGet = $this->get('/api/v1/hr/biometric/push/zkteco/cdata?SN=ZK-SER-9999&options=all');
        $responseGet->assertStatus(200);
        $responseGet->assertSee('GET OPTION FROM: ZK-SER-9999');

        // 2. Test POST ATTLOG push
        $attlogPayload = "505\t2026-11-25 08:00:00\t0\t1\t0\t0\t0\n";
        $responsePost = $this->call(
            'POST',
            '/api/v1/hr/biometric/push/zkteco/cdata?SN=ZK-SER-9999&table=ATTLOG',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            $attlogPayload,
        );

        $responsePost->assertStatus(200);
        $responsePost->assertSee('OK: 1');

        // Assert punch was ingested
        $raw = $this->withTenantExecutionContext($tenantId, fn () => HrBiometricRawPunch::query()->first());
        self::assertNotNull($raw);
        self::assertSame('505', $raw->biometric_user_id);
        self::assertSame(RawPunchSyncStatus::Processed, $raw->sync_status);

        $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')->andReturn('America/New_York');
        $this->call(
            'POST',
            '/api/v1/hr/biometric/push/zkteco/cdata?SN=ZK-SER-9999&table=ATTLOG',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'text/plain'],
            "505\t2026-11-01 01:15:00\t0\t1\n",
        )->assertUnprocessable()->assertSee('punch times could not be resolved')->assertDontSee('OK:');
        self::assertSame(1, $this->withTenantExecutionContext($tenantId, fn () => HrBiometricRawPunch::query()->count()));
    }

    public function test_public_generic_webhook_endpoint(): void
    {
        $tenantId = $this->tenant();
        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $orgId = OrganizationUnitFixture::create([
                'tenant_id' => $tenantId,
                'name' => 'IoT Unit',
                'code' => 'IOT-'.Str::upper(Str::random(4)),
            ]);

            $this->createEmployee($tenantId, $orgId, 'Eve Engineer', 'EMP-0606');

            HrBiometricDevice::create([
                'tenant_id' => $tenantId,
                'device_code' => 'IOT-GATEWAY-1',
                'name' => 'Smart Facial Turnstile',
                'protocol' => BiometricProtocol::GenericWebhook,
                'auth_token' => 'secure-token-123',
                'auto_map_users' => true,
            ]);
        });

        $payload = [
            'punches' => [
                [
                    'user_id' => '606',
                    'punch_time' => '2026-11-25 08:15:00',
                    'state' => 'check_in',
                    'verify_method' => 'face',
                ],
            ],
        ];

        $response = $this->withHeaders([
            'Authorization' => 'Bearer secure-token-123',
        ])->postJson('/api/v1/hr/biometric/push/webhook/IOT-GATEWAY-1', $payload);

        $response->assertStatus(200);
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('stats.processed', 1);

        $raw = $this->withTenantExecutionContext($tenantId, fn () => HrBiometricRawPunch::query()->first());
        self::assertNotNull($raw);
        self::assertSame('606', $raw->biometric_user_id);
        self::assertSame(RawPunchSyncStatus::Processed, $raw->sync_status);
    }

    private function createEmployee(int $tenantId, int $orgId, string $name, string $code): HrEmployee
    {
        return HrEmployee::query()->create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgId,
            'employee_number' => $code,
            'code' => $code,
            'first_name' => $name,
            'display_name' => $name,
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
            'name' => 'Biometric Test Tenant '.$code,
            'slug' => 'biometric-test-tenant-'.strtolower($code),
            'status' => 'active',
            'row_version' => 1,
            'status_reason' => 'Testing Biometric Integration',
            'status_changed_at' => $now,
            'activated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        ActiveTenantSubscriptionFixture::create($tenantId);

        return $tenantId;
    }
}

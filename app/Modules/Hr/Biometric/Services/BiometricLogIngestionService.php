<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Biometric\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\Biometric\Adapters\ZkTecoTextLogParser;
use Modules\Hr\DTOs\PunchData;
use Modules\Hr\DTOs\RawBiometricPunchData;
use Modules\Hr\Enums\BiometricDeviceStatus;
use Modules\Hr\Enums\BiometricPunchState;
use Modules\Hr\Enums\CaptureMethod;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\PunchSource;
use Modules\Hr\Enums\RawPunchSyncStatus;
use Modules\Hr\Models\HrAttendancePunch;
use Modules\Hr\Models\HrBiometricDevice;
use Modules\Hr\Models\HrBiometricDeviceUser;
use Modules\Hr\Models\HrBiometricRawPunch;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Services\AttendanceCalculationEngine;
use Modules\Hr\Services\AttendancePeriodService;
use Modules\Hr\Services\AttendancePunchTime;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class BiometricLogIngestionService
{
    private const RETRY_BATCH_SIZE = 100;

    public function __construct(
        private readonly AttendanceCalculationEngine $attendanceEngine,
        private readonly AttendancePeriodService $periods,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    /**
     * Ingest a batch of raw punches from a biometric device with deduplication and attendance generation.
     *
     * @param  list<RawBiometricPunchData>  $punches
     * @return array{total: int, processed: int, duplicates: int, unmapped: int, failed: int, invalid_times?: int}
     */
    public function ingest(HrBiometricDevice $device, array $punches, ?int $workspaceId = null): array
    {
        $stats = ['total' => count($punches), 'processed' => 0, 'duplicates' => 0, 'unmapped' => 0, 'failed' => 0];
        $timezone = $this->timezones->resolve((int) $device->tenant_id, $device->organization_unit_id);
        $timedPunches = [];
        foreach ($punches as $data) {
            try {
                $timedPunches[] = [$data, AttendancePunchTime::forStorage(AttendancePunchTime::parse($data->punchTime, $timezone))];
            } catch (InvalidArgumentException) {
                $stats['failed']++;
                $stats['invalid_times'] = ($stats['invalid_times'] ?? 0) + 1;
            }
        }
        usort($timedPunches, static fn (array $left, array $right): int => $left[1] <=> $right[1]);

        foreach ($timedPunches as [$data, $punchTime]) {
            $outcome = DB::transaction(function () use ($device, $data, $punchTime, $workspaceId): string {
                $this->periods->lockForAttendanceWrite((int) $device->tenant_id);
                $currentDevice = $this->lockConfiguredDevice($device, $workspaceId);

                $fingerprint = $data->generateFingerprint((int) $currentDevice->tenant_id, (int) $currentDevice->getKey());
                $existing = $this->matchingRawPunch($currentDevice, $data, $punchTime, $fingerprint);
                if ($existing !== null) {
                    return $existing->employee_id !== null && ! $existing->employee()->withTrashed()
                        ->forTenant((int) $currentDevice->tenant_id, $workspaceId)->exists() ? 'failed' : 'duplicates';
                }

                $candidate = $this->resolveEmployee($currentDevice, $data, $workspaceId);
                $employee = $candidate === null ? null : $this->lockEmployee($currentDevice, (int) $candidate->id, $workspaceId);
                if ($candidate !== null && $employee === null) {
                    return 'failed';
                }

                $raw = $currentDevice->rawPunches()->create([
                    'tenant_id' => $currentDevice->tenant_id,
                    'biometric_user_id' => $data->biometricUserId,
                    'punch_time' => $punchTime,
                    'received_at' => now(),
                    'punch_state' => $data->punchState,
                    'verify_method' => $data->verifyMethod,
                    'idempotency_hash' => $fingerprint,
                    'sync_status' => RawPunchSyncStatus::Pending,
                    'raw_payload' => $data->rawPayload,
                ]);

                return $this->processRawPunch($currentDevice, $raw, $data, $employee, $workspaceId);
            }, attempts: 3);
            $stats[$outcome]++;
        }

        DB::transaction(function () use ($device, $workspaceId): void {
            $this->lockConfiguredDevice($device, $workspaceId)
                ->update(['last_sync_at' => now(), 'status' => BiometricDeviceStatus::Active]);
        }, attempts: 3);

        return $stats;
    }

    private function lockConfiguredDevice(HrBiometricDevice $device, ?int $workspaceId): HrBiometricDevice
    {
        $current = HrBiometricDevice::query()->forTenant((int) $device->tenant_id, $workspaceId)
            ->whereKey($device->getKey())->lockForUpdate()->first();
        if ($current === null || ! $current->is_enabled || $current->row_version !== $device->row_version) {
            throw new ConflictHttpException('The terminal configuration changed during log capture. Refresh and try again.');
        }

        return $current;
    }

    public function attendancePunchForStamp(HrBiometricDevice $device, RawBiometricPunchData $data, ?int $workspaceId = null): HrAttendancePunch
    {
        $tenantId = (int) $device->tenant_id;
        $timezone = $this->timezones->resolve($tenantId, $device->organization_unit_id);
        $punchTime = AttendancePunchTime::forStorage(AttendancePunchTime::parse($data->punchTime, $timezone));
        $raw = $this->matchingRawPunch($device, $data, $punchTime, $data->generateFingerprint($tenantId, (int) $device->id));
        $punch = $raw?->attendancePunch()->forTenant($tenantId, $workspaceId)
            ->whereHas('employee', static fn ($employee) => $employee->withTrashed()->forTenant($tenantId, $workspaceId))
            ->first();

        return $punch ?? throw new InvalidArgumentException('No attendance punch for this stamp is available in the current workspace.');
    }

    private function matchingRawPunch(
        HrBiometricDevice $device,
        RawBiometricPunchData $data,
        CarbonImmutable $punchTime,
        string $fingerprint,
    ): ?HrBiometricRawPunch {
        $stamp = $device->rawPunches()->where('biometric_user_id', $data->biometricUserId)->where('punch_time', $punchTime)->orderBy('id');
        $existing = $device->rawPunches()->where('idempotency_hash', $fingerprint)->first()
            ?? (clone $stamp)->where('punch_state', $data->punchState)->first();
        if ($existing !== null || $data->rawPayload === null
            || ! in_array($data->punchState, [BiometricPunchState::OvertimeIn, BiometricPunchState::OvertimeOut], true)) {
            return $existing;
        }

        // Older USB imports stored overtime states as automatic punches.
        return $stamp->where('punch_state', BiometricPunchState::Auto)
            ->where('raw_payload', trim($data->rawPayload))->first();
    }

    public function reprocess(HrBiometricDevice $device, ?string $biometricUserId = null, ?int $workspaceId = null): int
    {
        $tenantId = (int) $device->tenant_id;
        $eligible = $device->rawPunches()
            ->visibleInWorkspace($tenantId, $workspaceId)
            ->whereIn('sync_status', [RawPunchSyncStatus::UnmappedUser, RawPunchSyncStatus::Failed])
            ->whereNull('attendance_punch_id')
            ->when($biometricUserId !== null, static fn ($query) => $query->where('biometric_user_id', $biometricUserId))
            ->toBase();
        $lastId = (clone $eligible)->max('id');
        if ($lastId === null) {
            return 0;
        }
        $eligible->where('id', '<=', $lastId)->orderBy('punch_time')->orderBy('id');

        $cursor = null;
        $processed = 0;
        do {
            // Applied punches leave the eligible set. Resume after the last stamp, including ties.
            $batch = (clone $eligible)
                ->when($cursor !== null, static fn ($query) => $query->where(static fn ($after) => $after
                    ->where('punch_time', '>', $cursor->punch_time)
                    ->orWhere(static fn ($tie) => $tie->where('punch_time', $cursor->punch_time)->where('id', '>', $cursor->id))))
                ->limit(self::RETRY_BATCH_SIZE)
                ->get(['id', 'punch_time']);

            foreach ($batch as $row) {
                if ($this->reprocessRawPunch($device, (int) $row->id, $workspaceId)) {
                    $processed++;
                }
            }
            $cursor = $batch->last();
        } while ($batch->count() === self::RETRY_BATCH_SIZE);

        return $processed;
    }

    private function reprocessRawPunch(HrBiometricDevice $device, int $rawId, ?int $workspaceId): bool
    {
        $tenantId = (int) $device->tenant_id;

        return DB::transaction(function () use ($device, $rawId, $tenantId, $workspaceId): bool {
            $this->periods->lockForAttendanceWrite($tenantId);
            $currentDevice = HrBiometricDevice::query()->forTenant($tenantId, $workspaceId)
                ->whereKey($device->getKey())->lockForUpdate()->firstOrFail();
            $raw = $currentDevice->rawPunches()->visibleInWorkspace($tenantId, $workspaceId)
                ->whereIn('sync_status', [RawPunchSyncStatus::UnmappedUser, RawPunchSyncStatus::Failed])
                ->whereNull('attendance_punch_id')->find($rawId);
            if ($raw === null) {
                return false;
            }

            $payload = json_decode($raw->raw_payload ?? '', associative: true);
            $cardNumber = $payload['card_number'] ?? $payload['cardNo'] ?? $payload['CardNo'] ?? null;
            $punchState = $raw->punch_state;
            if ($punchState === BiometricPunchState::Auto && $payload === null && $raw->raw_payload !== null) {
                $parsed = ZkTecoTextLogParser::parse($raw->raw_payload)->punches[0] ?? null;
                if ($parsed?->biometricUserId === $raw->biometric_user_id
                    && in_array($parsed->punchState, [BiometricPunchState::OvertimeIn, BiometricPunchState::OvertimeOut], true)) {
                    $punchState = $parsed->punchState;
                }
            }
            $data = new RawBiometricPunchData(
                biometricUserId: $raw->biometric_user_id,
                punchTime: $raw->punch_time->toIso8601String(),
                punchState: $punchState,
                verifyMethod: $raw->verify_method,
                cardNumber: is_scalar($cardNumber) ? (string) $cardNumber : null,
                rawPayload: $raw->raw_payload,
            );

            $employeeId = $raw->employee_id ?? $this->resolveEmployee($currentDevice, $data, $workspaceId)?->id;
            $employee = $employeeId === null ? null : $this->lockEmployee($currentDevice, (int) $employeeId, $workspaceId);

            return $employee !== null && $this->processRawPunch($currentDevice, $raw, $data, $employee, $workspaceId) === 'processed';
        }, attempts: 3);
    }

    private function processRawPunch(
        HrBiometricDevice $device,
        HrBiometricRawPunch $raw,
        RawBiometricPunchData $data,
        ?HrEmployee $employee,
        ?int $workspaceId = null,
    ): string {
        if ($employee === null) {
            $raw->update([
                'sync_status' => RawPunchSyncStatus::UnmappedUser,
                'error_message' => 'The device user has no active employee mapping.',
                'row_version' => $raw->row_version + 1,
            ]);

            return 'unmapped';
        }

        $time = $raw->punch_time->toIso8601String();
        try {
            $punch = $this->attendanceEngine->recordPunch((int) $device->tenant_id, new PunchData(
                employeeId: (int) $employee->getKey(),
                punchType: $data->punchState->toPunchType() ?? $this->attendanceEngine->inferPunchType($employee, $time),
                punchTime: $time,
                punchSource: PunchSource::BiometricDevice,
                captureMethod: CaptureMethod::Biometric,
                deviceId: $device->device_code,
                notes: "Biometric stamp from [{$device->name}] via [{$device->protocol->value}]",
                organizationUnitId: $employee->organization_unit_id ?? $device->organization_unit_id ?? $workspaceId,
                idempotencyHash: $raw->idempotency_hash,
            ));
        } catch (InvalidArgumentException $exception) {
            $raw->update([
                'employee_id' => $employee->getKey(),
                'sync_status' => RawPunchSyncStatus::Failed,
                'error_message' => mb_substr($exception->getMessage(), 0, 250),
                'row_version' => $raw->row_version + 1,
            ]);

            return 'failed';
        }

        $status = $punch->is_ignored ? RawPunchSyncStatus::Duplicate : RawPunchSyncStatus::Processed;
        $raw->update([
            'employee_id' => $employee->getKey(),
            'attendance_punch_id' => $punch->getKey(),
            'sync_status' => $status,
            'error_message' => null,
            'row_version' => $raw->row_version + 1,
        ]);
        if ($status === RawPunchSyncStatus::Duplicate) {
            return 'duplicates';
        }

        $device->increment('total_punches_synced');

        return 'processed';
    }

    /**
     * Resolve employee mapping for a given biometric punch.
     */
    public function resolveEmployee(HrBiometricDevice $device, RawBiometricPunchData $punchData, ?int $workspaceId = null): ?HrEmployee
    {
        $tenantId = (int) $device->tenant_id;
        $deviceId = (int) $device->id;
        $biometricPin = $punchData->biometricUserId;

        // 1. Direct device mapping
        $mapping = $device->deviceUsers()
            ->where('biometric_user_id', $biometricPin)
            ->first();

        if ($mapping !== null) {
            return $mapping->is_active ? $this->employeesForDevice($device)->find($mapping->employee_id) : null;
        }

        // 2. Card Number mapping
        if (! empty($punchData->cardNumber)) {
            $cardEmployees = $device->deviceUsers()
                ->where('card_number', $punchData->cardNumber)
                ->where('is_active', true)
                ->distinct()->limit(2)->pluck('employee_id');

            if ($cardEmployees->isNotEmpty()) {
                return $cardEmployees->count() === 1 ? $this->employeesForDevice($device)->find($cardEmployees->first()) : null;
            }
        }

        // 3. Auto-mapping by employee number if enabled on device
        if ($device->auto_map_users) {
            // Check exact employee_number or numeric match (e.g. 101 or EMP-0101)
            $matches = $this->employeesForDevice($device, forAutoMapping: true)
                ->where(function ($query) use ($biometricPin): void {
                    $query->where('employee_number', $biometricPin)
                        ->orWhere('employee_number', 'EMP-'.str_pad($biometricPin, 4, '0', STR_PAD_LEFT))
                        ->orWhere('employee_number', 'EMP-'.$biometricPin);
                })
                ->limit(2)->get();

            if ($matches->count() === 1) {
                $candidate = $matches->first();
                if ($workspaceId !== null && $candidate->organization_unit_id !== null && $candidate->organization_unit_id !== $workspaceId) {
                    return $candidate;
                }
                $matchedEmp = $this->lockEmployee($device, (int) $candidate->id, $workspaceId, forAutoMapping: true);
                if ($matchedEmp === null) {
                    return null;
                }

                // Auto-create device mapping for future efficiency
                HrBiometricDeviceUser::create([
                    'tenant_id' => $tenantId,
                    'device_id' => $deviceId,
                    'biometric_user_id' => $biometricPin,
                    'card_number' => $punchData->cardNumber,
                    'employee_id' => $matchedEmp->id,
                    'is_active' => true,
                    'sync_status' => 'auto_mapped',
                ]);

                return $matchedEmp;
            }
        }

        return null;
    }

    private function employeesForDevice(HrBiometricDevice $device, bool $forAutoMapping = false): Builder
    {
        // Known identities can supply historical evidence. The attendance engine checks the work date.
        return HrEmployee::query()->forTenant((int) $device->tenant_id, $device->organization_unit_id)
            ->where(fn (Builder $employees) => $employees->whereIn('status', [EmployeeStatus::Active, EmployeeStatus::OnLeave])
                ->when(! $forAutoMapping, fn (Builder $mapped) => $mapped->orWhere(fn (Builder $former) => $former
                    ->where('status', EmployeeStatus::Terminated)->whereNotNull('resigned_date'))));
    }

    private function lockEmployee(HrBiometricDevice $device, int $employeeId, ?int $workspaceId, bool $forAutoMapping = false): ?HrEmployee
    {
        return $this->employeesForDevice($device, $forAutoMapping)->forTenant((int) $device->tenant_id, $workspaceId)
            ->whereKey($employeeId)->lockForUpdate()->first();
    }
}

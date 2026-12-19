<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Biometric\Adapters;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response as LaravelResponse;
use Modules\Hr\Biometric\Contracts\BiometricDeviceAdapterInterface;
use Modules\Hr\DTOs\DeviceHealthResult;
use Modules\Hr\DTOs\DeviceLogSyncResult;
use Modules\Hr\Models\HrBiometricDevice;
use Symfony\Component\HttpFoundation\Response;

final class ZkTecoPushAdapter implements BiometricDeviceAdapterInterface
{
    public function ping(HrBiometricDevice $device): DeviceHealthResult
    {
        $lastContact = $device->last_ping_at;
        if ($device->last_sync_at !== null && ($lastContact === null || $device->last_sync_at->greaterThan($lastContact))) {
            $lastContact = $device->last_sync_at;
        }
        if ($lastContact === null) {
            return DeviceHealthResult::failure('Device has not connected to ADMS push service yet.');
        }

        $secondsAgo = (int) $lastContact->diffInSeconds(CarbonImmutable::now());
        $isOnline = $secondsAgo >= 0 && $secondsAgo <= 180;

        return new DeviceHealthResult(
            isReachable: $isOnline,
            errorMessage: $isOnline ? null : 'No recent ADMS heartbeat.',
            metadata: [
                'connection_type' => 'HTTP_PUSH_ADMS',
                'last_contact_at' => $lastContact->toIso8601String(),
                'seconds_since_last_seen' => $secondsAgo,
            ],
        );
    }

    public function syncTime(HrBiometricDevice $device, CarbonImmutable $targetTime): bool
    {
        // Enqueue command into device settings to be picked up on next /iclock/getrequest
        $settings = $device->settings ?? [];
        $settings['pending_commands'][] = [
            'id' => uniqid('cmd_time_'),
            'command' => 'SET TIME '.$targetTime->format('Y-m-d H:i:s'),
            'queued_at' => CarbonImmutable::now()->toIso8601String(),
        ];
        $device->update(['settings' => $settings]);

        return true;
    }

    public function fetchLogs(HrBiometricDevice $device, ?string $cursor = null): DeviceLogSyncResult
    {
        // In Push protocol, the device pushes logs directly to the server.
        return DeviceLogSyncResult::success([], $cursor);
    }

    public function clearLogs(HrBiometricDevice $device): bool
    {
        $settings = $device->settings ?? [];
        $settings['pending_commands'][] = [
            'id' => uniqid('cmd_clear_'),
            'command' => 'CLEAR LOG',
            'queued_at' => CarbonImmutable::now()->toIso8601String(),
        ];
        $device->update(['settings' => $settings]);

        return true;
    }

    public function parseIncomingPush(HrBiometricDevice $device, Request $request): DeviceLogSyncResult
    {
        return ZkTecoTextLogParser::parse((string) $request->getContent());
    }

    public function generatePushResponse(HrBiometricDevice $device, Request $request, DeviceLogSyncResult $syncResult): Response
    {
        $count = $syncResult->fetchedCount;

        return new LaravelResponse(
            content: "OK: {$count}\n",
            status: 200,
            headers: ['Content-Type' => 'text/plain'],
        );
    }

    /**
     * Generate response for ZKTeco handshake /iclock/cdata GET request.
     */
    public function generateHandshakeResponse(HrBiometricDevice $device): Response
    {
        $sn = $device->serial_number ?? 'UNKNOWN';
        $tzOffsetMinutes = 330; // Default +05:30

        $body = "GET OPTION FROM: {$sn}\n"
            ."Stamp=9999\n"
            ."OpStamp=0\n"
            ."ErrorDelay=30\n"
            ."Delay=10\n"
            ."TransTimes=00:00;14:05\n"
            ."TransInterval=1\n"
            ."TransFlag=1111111111\n"
            ."TimeZone={$tzOffsetMinutes}\n"
            ."Realtime=1\n"
            ."Encrypt=0\n";

        return new LaravelResponse(
            content: $body,
            status: 200,
            headers: ['Content-Type' => 'text/plain'],
        );
    }

    /**
     * Generate response for ZKTeco /iclock/getrequest polling.
     */
    public function generateCommandResponse(HrBiometricDevice $device): Response
    {
        $settings = $device->settings ?? [];
        $commands = $settings['pending_commands'] ?? [];

        if (count($commands) === 0) {
            return new LaravelResponse("OK\n", 200, ['Content-Type' => 'text/plain']);
        }

        $nextCmd = array_shift($commands);
        $settings['pending_commands'] = $commands;
        $device->update(['settings' => $settings]);

        $body = "C:{$nextCmd['id']}:{$nextCmd['command']}\n";

        return new LaravelResponse($body, 200, ['Content-Type' => 'text/plain']);
    }
}

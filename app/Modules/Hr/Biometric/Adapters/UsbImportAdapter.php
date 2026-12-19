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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Hr\Biometric\Contracts\BiometricDeviceAdapterInterface;
use Modules\Hr\DTOs\DeviceHealthResult;
use Modules\Hr\DTOs\DeviceLogSyncResult;
use Modules\Hr\Models\HrBiometricDevice;
use Symfony\Component\HttpFoundation\Response;

final class UsbImportAdapter implements BiometricDeviceAdapterInterface
{
    public function ping(HrBiometricDevice $device): DeviceHealthResult
    {
        return DeviceHealthResult::success(
            responseTimeMs: 0,
            firmwareVersion: 'USB-File-Importer',
            deviceTime: CarbonImmutable::now()->toIso8601String(),
        );
    }

    public function syncTime(HrBiometricDevice $device, CarbonImmutable $targetTime): bool
    {
        return true;
    }

    public function fetchLogs(HrBiometricDevice $device, ?string $cursor = null): DeviceLogSyncResult
    {
        return DeviceLogSyncResult::success([]);
    }

    public function clearLogs(HrBiometricDevice $device): bool
    {
        return true;
    }

    public function parseIncomingPush(HrBiometricDevice $device, Request $request): DeviceLogSyncResult
    {
        $file = $request->file('file');
        $rawText = $file !== null ? $file->get() : $request->getContent();

        if (! is_string($rawText) || trim($rawText) === '') {
            return DeviceLogSyncResult::failure('Uploaded file or content is empty.');
        }

        return ZkTecoTextLogParser::parse($rawText);
    }

    public function generatePushResponse(HrBiometricDevice $device, Request $request, DeviceLogSyncResult $syncResult): Response
    {
        return new JsonResponse([
            'success' => $syncResult->isSuccess,
            'imported' => $syncResult->fetchedCount,
        ]);
    }
}

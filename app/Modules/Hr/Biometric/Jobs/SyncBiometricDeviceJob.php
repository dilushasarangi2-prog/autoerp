<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Biometric\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Contracts\TenantEntitlementReaderInterface;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Hr\Biometric\Services\BiometricDeviceService;
use Modules\Hr\Models\HrBiometricDevice;
use Modules\Tenant\Constants\TenantStatus;
use Modules\Tenant\Models\TenantModel;
use RuntimeException;

final class SyncBiometricDeviceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(
        public readonly int $deviceId,
        public readonly ?int $tenantId = null,
        public readonly ?int $expectedDeviceVersion = null,
    ) {}

    public function handle(
        BiometricDeviceService $deviceService,
        TenantExecutionContextInterface $tenancy,
        TenantEntitlementReaderInterface $entitlements,
    ): void {
        // Jobs serialized before tenant IDs were included can resolve the globally unique device key.
        $tenantId = $this->tenantId ?? $tenancy->runAsControlPlane(fn () => HrBiometricDevice::query()->whereKey($this->deviceId)->value('tenant_id'));
        if ($tenantId === null || ! TenantModel::query()->whereKey($tenantId)->where('status', TenantStatus::ACTIVE)->exists()
            || ! $entitlements->featureEnabled((int) $tenantId, TenantFeature::HR)) {
            return;
        }

        $expectedVersion = $this->expectedDeviceVersion ?? null;
        $tenancy->runForTenant((int) $tenantId, function () use ($deviceService, $expectedVersion): void {
            $device = HrBiometricDevice::query()->where('is_enabled', true)
                ->when($expectedVersion !== null, fn ($query) => $query->where('row_version', $expectedVersion))
                ->find($this->deviceId);
            if ($device === null || ! $device->protocol->supportsPolling()) {
                return;
            }

            $result = $deviceService->syncDeviceLogs($device);
            if (! $result->isSuccess) {
                throw new RuntimeException('Biometric synchronization failed for device '.$this->deviceId.'.');
            }
        });
    }
}

<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;
use Modules\Core\Contracts\TenantEntitlementReaderInterface;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Tenant\Constants\TenantStatus;
use Modules\Tenant\Models\TenantModel;
use Throwable;

final class RunForHrTenants
{
    public function __construct(
        private readonly TenantExecutionContextInterface $tenancy,
        private readonly TenantEntitlementReaderInterface $entitlements,
    ) {}

    /** @param Closure(int): bool $operation */
    public function run(Command $command, ?int $tenantId, Closure $operation): int
    {
        $tenantIds = $this->tenancy->runAsControlPlane(static fn () => TenantModel::query()
            ->where('status', TenantStatus::ACTIVE)
            ->when($tenantId !== null, static fn ($query) => $query->whereKey($tenantId))
            ->orderBy('id')->pluck('id'));

        if ($tenantId !== null && $tenantIds->isEmpty()) {
            $command->error('The requested tenant is unavailable.');

            return Command::FAILURE;
        }

        $failed = false;
        foreach ($tenantIds as $id) {
            $id = (int) $id;
            try {
                if (! $this->entitlements->featureEnabled($id, TenantFeature::HR)) {
                    continue;
                }

                if (! $this->tenancy->runForTenant($id, static fn (): bool => $operation($id))) {
                    $failed = true;
                }
            } catch (Throwable $exception) {
                Context::scope(static fn () => report($exception), ['tenant_id' => $id, 'command' => $command->getName()]);
                $command->error("Tenant {$id} could not finish {$command->getName()}. See the application log.");
                $failed = true;
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}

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

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Hr\Services\LeaveManagementService;

final class RefreshLeaveEntitlementsCommand extends Command
{
    protected $signature = 'hr:refresh-leave-entitlements {--tenant= : Specific tenant ID}';

    protected $description = 'Post elapsed leave accruals, carry unused balances forward, and expire unused carry-forward leave.';

    public function handle(LeaveManagementService $leave, RunForHrTenants $tenants): int
    {
        $tenant = $this->option('tenant');
        if ($tenant !== null && filter_var($tenant, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Enter a valid tenant ID.');

            return self::INVALID;
        }

        return $tenants->run($this, $tenant === null ? null : (int) $tenant, function (int $id) use ($leave): bool {
            $failed = false;
            $count = $leave->refreshEntitlementsForTenant($id, function (int $employee, int $type) use ($id, &$failed): void {
                $this->error("Tenant {$id} employee {$employee} needs carry-forward balance reconciliation. Leave type {$type}.");
                Log::warning('Carry-forward expiry requires balance reconciliation.', [
                    'tenant_id' => $id, 'employee_id' => $employee, 'leave_type_id' => $type,
                ]);
                $failed = true;
            });
            $this->info("Tenant {$id} checked {$count} leave balances.");

            return ! $failed;
        });
    }
}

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
use Modules\Hr\Services\CompOffEntitlementService;

final class ExpireCompOffCommand extends Command
{
    protected $signature = 'hr:expire-comp-off {--tenant= : Specific tenant ID}';

    protected $description = 'Expire unused compensatory off credits after the supporting claims expire.';

    public function handle(CompOffEntitlementService $compOff, RunForHrTenants $tenants): int
    {
        $tenant = $this->option('tenant');
        if ($tenant !== null && filter_var($tenant, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Enter a valid tenant ID.');

            return self::INVALID;
        }

        return $tenants->run($this, $tenant === null ? null : (int) $tenant, function (int $id) use ($compOff): bool {
            $failed = false;
            $count = $compOff->expireForTenant($id, function (int $employee) use ($id, &$failed): void {
                $this->error("Tenant {$id} employee {$employee} needs compensatory off balance reconciliation.");
                Log::warning('Compensatory off expiry requires balance reconciliation.', ['tenant_id' => $id, 'employee_id' => $employee]);
                $failed = true;
            });
            $this->info("Tenant {$id} recorded {$count} compensatory off expirations.");

            return ! $failed;
        });
    }
}

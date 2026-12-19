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
use Illuminate\Support\Facades\Validator;
use Modules\Hr\Services\AttendanceAnomalyService;

final class DetectMissingPunchesCommand extends Command
{
    protected $signature = 'hr:detect-missing-punches {--tenant= : Specific Tenant ID} {--date= : Attendance date to scan (defaults to yesterday)}';

    protected $description = 'Scan attendance records to detect missing in/out punches, unpaired breaks, and duration anomalies.';

    public function handle(AttendanceAnomalyService $anomalyService, RunForHrTenants $tenants): int
    {
        $validator = Validator::make($this->options(), [
            'tenant' => ['nullable', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::INVALID;
        }
        $tenantId = $this->option('tenant');
        $date = $this->option('date');
        $totalDetected = 0;
        $status = $tenants->run($this, $tenantId === null ? null : (int) $tenantId, function (int $id) use ($anomalyService, $date, &$totalDetected): bool {
            $result = $anomalyService->scanAnomalies($id, $date);
            $totalDetected += $result['anomalies_detected'];
            $this->info("Tenant #{$id}: scanned {$result['total_scanned']} records, detected {$result['anomalies_detected']} anomalies.");

            return true;
        });
        if ($status === self::SUCCESS) {
            $this->info("Complete: {$totalDetected} total anomalies detected and flagged for regularization.");
        }

        return $status;
    }
}

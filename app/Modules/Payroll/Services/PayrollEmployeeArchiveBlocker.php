<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Modules\Hr\Contracts\EmployeeArchiveBlockerInterface;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;

final class PayrollEmployeeArchiveBlocker implements EmployeeArchiveBlockerInterface
{
    public function blockingReason(int $tenantId, int $employeeId): ?string
    {
        if (PayrollEmployeeSalaryAssignment::query()->forTenant($tenantId)->where('employee_id', $employeeId)->exists()) {
            return 'Employee cannot be deleted while a payroll salary assignment exists. Use the employee status workflow to retain payroll history.';
        }

        return null;
    }
}

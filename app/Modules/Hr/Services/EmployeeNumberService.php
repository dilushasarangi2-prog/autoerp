<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Services;

use Modules\Hr\Models\HrEmployee;

final class EmployeeNumberService
{
    public function next(int $tenantId): string
    {
        $employees = HrEmployee::query()->withTrashed()->where('tenant_id', $tenantId)->sharedLock();
        $next = ((int) (clone $employees)->orderByDesc('id')->value('id')) + 1;

        do {
            $number = 'EMP-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
            $next++;
        } while ((clone $employees)->where('employee_number', $number)->value('id') !== null);

        return $number;
    }
}

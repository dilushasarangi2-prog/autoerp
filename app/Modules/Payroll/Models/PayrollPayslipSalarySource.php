<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayslipStatus;

final class PayrollPayslipSalarySource extends TenantOwnedModel
{
    public $timestamps = false;

    protected $table = 'payroll_payslip_salary_sources';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (): never {
            throw new LogicException('A calculated salary source cannot be edited.');
        });
        self::deleting(static function (self $source): void {
            $payslip = $source->relationLoaded('payslip') ? $source->payslip : $source->payslip()->first(['id', 'status']);
            if ($payslip?->status !== PayslipStatus::Draft) {
                throw new LogicException('A salary source can only be removed from a draft payslip.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'tenant_id' => 'integer',
            'payslip_id' => 'integer',
            'salary_assignment_id' => 'integer',
            'hourly_rate' => 'decimal:6',
        ]);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payslip_id');
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(PayrollEmployeeSalaryAssignment::class, 'salary_assignment_id');
    }
}

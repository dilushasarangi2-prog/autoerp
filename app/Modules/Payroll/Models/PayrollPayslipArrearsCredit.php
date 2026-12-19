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

final class PayrollPayslipArrearsCredit extends TenantOwnedModel
{
    protected $table = 'payroll_payslip_arrears_credits';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();
        self::updating(static function (): never {
            throw new LogicException('Salary arrears credit evidence cannot be changed.');
        });
        self::deleting(static function (self $evidence): void {
            if ($evidence->payslip?->status !== PayslipStatus::Draft) {
                throw new LogicException('Salary arrears credit evidence can only be removed from draft payslips.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'prior_periods' => 'array',
            'arrears_amount' => 'decimal:6',
            'current_year_tax' => 'decimal:6',
            'prior_year_tax' => 'decimal:6',
            'withholding_before_credit' => 'decimal:6',
            'credit' => 'decimal:6',
        ]);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payslip_id');
    }
}

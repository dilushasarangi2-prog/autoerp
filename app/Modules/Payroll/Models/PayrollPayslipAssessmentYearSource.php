<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayslipStatus;

final class PayrollPayslipAssessmentYearSource extends TenantOwnedModel
{
    protected $table = 'payroll_payslip_assessment_year_sources';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();
        self::updating(static function (): never {
            throw new LogicException('Recorded assessment-year sources cannot be changed.');
        });
        self::deleting(static function (self $evidence): void {
            if ($evidence->payslip?->status !== PayslipStatus::Draft) {
                throw new LogicException('Assessment-year sources can only be removed from draft payslips.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'payslip_id' => 'integer',
            'source_payslip_id' => 'integer',
            'taxable_pay' => 'decimal:6',
            'withheld' => 'decimal:6',
        ]);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payslip_id');
    }

    public function sourcePayslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'source_payslip_id');
    }
}

<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayslipStatus;

final class PayrollPayslipWithholdingFormula extends TenantOwnedModel
{
    protected $table = 'payroll_payslip_withholding_formulas';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (): never {
            throw new LogicException('Recorded withholding formulas cannot be changed.');
        });
        self::deleting(static function (self $formula): void {
            if ($formula->payslip?->status !== PayslipStatus::Draft) {
                throw new LogicException('Withholding formulas can only be removed from draft payslips.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'threshold_from' => 'decimal:6',
            'threshold_to' => 'decimal:6',
            'rate_percentage' => 'decimal:2',
            'fixed_deduction' => 'decimal:6',
        ]);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payslip_id');
    }
}

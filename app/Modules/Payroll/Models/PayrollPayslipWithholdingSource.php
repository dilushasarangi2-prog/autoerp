<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayrollTaxablePayBasis;
use Modules\Payroll\Enums\PayslipStatus;

final class PayrollPayslipWithholdingSource extends TenantOwnedModel
{
    protected $table = 'payroll_payslip_withholding_sources';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (): never {
            throw new LogicException('Recorded withholding sources cannot be changed.');
        });
        self::deleting(static function (self $source): void {
            if ($source->payslip?->status !== PayslipStatus::Draft) {
                throw new LogicException('Withholding sources can only be removed from draft payslips.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'tax_table_id' => 'integer',
            'withholding_assignment_id' => 'integer',
            'taxable_pay_basis' => PayrollTaxablePayBasis::class,
            'taxable_pay' => 'decimal:6',
        ]);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payslip_id');
    }
}

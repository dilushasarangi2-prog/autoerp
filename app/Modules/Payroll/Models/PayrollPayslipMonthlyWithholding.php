<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayrollTaxablePayBasis;
use Modules\Payroll\Enums\PayslipStatus;

final class PayrollPayslipMonthlyWithholding extends TenantOwnedModel
{
    protected $table = 'payroll_payslip_monthly_withholdings';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (): never {
            throw new LogicException('Monthly withholding evidence cannot be changed.');
        });
        self::deleting(static function (self $evidence): void {
            if ($evidence->payslip?->status !== PayslipStatus::Draft) {
                throw new LogicException('Monthly withholding evidence can only be removed from draft payslips.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'payslip_id' => 'integer',
            'tax_table_id' => 'integer',
            'payer_workspace_id' => 'integer',
            'previous_payslip_id' => 'integer',
            'month_start' => 'date:Y-m-d',
            'sequence' => 'integer',
            'taxable_pay_basis' => PayrollTaxablePayBasis::class,
            'cumulative_taxable' => 'decimal:6',
            'cumulative_withholding' => 'decimal:6',
        ]);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payslip_id');
    }
}

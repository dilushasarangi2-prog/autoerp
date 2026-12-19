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
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\PayslipStatus;

final class PayrollPayslipLumpSumWithholding extends TenantOwnedModel
{
    protected $table = 'payroll_payslip_lump_sum_withholdings';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();
        self::updating(static function (): never {
            throw new LogicException('Lump-sum withholding evidence cannot be changed.');
        });
        self::deleting(static function (self $evidence): void {
            if ($evidence->payslip?->status !== PayslipStatus::Draft) {
                throw new LogicException('Lump-sum withholding evidence can only be removed from draft payslips.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'payslip_id' => 'integer',
            'tax_table_id' => 'integer',
            'payer_workspace_id' => 'integer',
            'year_start' => 'immutable_date:Y-m-d',
            'paid_regular_pay' => 'decimal:6',
            'paid_regular_tax' => 'decimal:6',
            'paid_lump_sum_pay' => 'decimal:6',
            'paid_lump_sum_tax' => 'decimal:6',
            'projected_regular_pay' => 'decimal:6',
            'projected_regular_tax' => 'decimal:6',
            'projected_lump_sum_pay' => 'decimal:6',
            'estimated_annual_pay' => 'decimal:6',
            'estimated_annual_tax' => 'decimal:6',
        ]);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payslip_id');
    }

    public function taxTable(): BelongsTo
    {
        return $this->belongsTo(PayrollTaxTable::class, 'tax_table_id');
    }

    public function sourceArrearsCredits(): HasManyThrough
    {
        return $this->hasManyThrough(
            PayrollPayslipArrearsCredit::class, PayrollPayslipAssessmentYearSource::class, 'payslip_id', 'payslip_id', 'payslip_id', 'source_payslip_id',
        );
    }
}

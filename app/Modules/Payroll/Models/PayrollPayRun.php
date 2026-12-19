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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Models\Concerns\ScopesPayrollTenant;
use Modules\User\Models\UserModel;

final class PayrollPayRun extends TenantOwnedModel
{
    use ScopesPayrollTenant;

    protected $table = 'payroll_pay_runs';

    protected $guarded = ['id'];

    public function scopeOwnedByWorkspace(Builder $query, int $tenantId, ?int $workspaceId): Builder
    {
        return $query->where('tenant_id', $tenantId)
            ->when($workspaceId !== null, fn (Builder $runs) => $runs->where('organization_unit_id', $workspaceId));
    }

    protected static function booted(): void
    {
        parent::booted();

        self::updating(function (self $payRun): void {
            $originalStatus = $payRun->getOriginal('status');
            if ($originalStatus === PayRunStatus::Reversed) {
                throw new LogicException('Reversed pay runs cannot be changed.');
            }
            if ($originalStatus === PayRunStatus::Cancelled) {
                throw new LogicException('Cancelled pay runs cannot be changed.');
            }
            $isFinalized = ($originalStatus instanceof PayRunStatus && in_array($originalStatus, [PayRunStatus::Approved, PayRunStatus::Paid], true))
                || in_array($originalStatus, [PayRunStatus::Approved->value, PayRunStatus::Paid->value], true)
                || in_array($payRun->getRawOriginal('status'), [PayRunStatus::Approved->value, PayRunStatus::Paid->value], true);

            if ($isFinalized) {
                $allowedDirty = [
                    'status',
                    'paid_at',
                    'paid_by',
                    'reversed_at',
                    'reversed_by',
                    'reversal_reason',
                    'finance_journal_id',
                    'row_version',
                    'updated_at',
                ];
                $disallowed = array_diff(array_keys($payRun->getDirty()), $allowedDirty);

                if ($disallowed !== []) {
                    throw new LogicException('Approved or Paid pay runs cannot have their operational totals modified in place.');
                }
            }

            if (! $payRun->isDirty('row_version')) {
                $payRun->row_version = ((int) $payRun->getOriginal('row_version', 1)) + 1;
            }
        });

        self::deleting(function (self $payRun): void {
            $status = $payRun->status;
            if ($status === PayRunStatus::Reversed) {
                throw new LogicException('Reversed pay runs cannot be deleted.');
            }
            if ($status === PayRunStatus::Cancelled) {
                throw new LogicException('Cancelled pay runs cannot be deleted.');
            }
            $isFinalized = ($status instanceof PayRunStatus && in_array($status, [PayRunStatus::Approved, PayRunStatus::Paid], true))
                || in_array($status, [PayRunStatus::Approved->value, PayRunStatus::Paid->value], true);

            if ($isFinalized) {
                throw new LogicException('Approved or Paid pay runs cannot be deleted.');
            }
        });
    }

    public function cancellation(): HasOne
    {
        return $this->hasOne(PayrollPayRunCancellation::class, 'pay_run_id');
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'total_employer_paid_apit' => 'decimal:6',
            'row_version' => 'integer',
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'pay_period_id' => 'integer',
            'salary_structure_id' => 'integer',
            'pay_run_type' => PayRunType::class,
            'status' => PayRunStatus::class,
            'total_gross_pay' => 'decimal:6',
            'total_deductions' => 'decimal:6',
            'total_employee_statutory' => 'decimal:6',
            'total_employer_statutory' => 'decimal:6',
            'total_tax' => 'decimal:6',
            'total_net_pay' => 'decimal:6',
            'total_employees' => 'integer',
            'calculated_by' => 'integer',
            'calculated_at' => 'datetime',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'paid_by' => 'integer',
            'paid_at' => 'datetime',
            'reversed_by' => 'integer',
            'reversed_at' => 'datetime',
            'finance_journal_id' => 'integer',
        ]);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPayPeriod::class, 'pay_period_id');
    }

    public function structure(): BelongsTo
    {
        return $this->belongsTo(PayrollSalaryStructure::class, 'salary_structure_id');
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(PayrollPayslip::class, 'pay_run_id');
    }

    public function lumpSumWithholding(): HasOneThrough
    {
        return $this->hasOneThrough(PayrollPayslipLumpSumWithholding::class, PayrollPayslip::class, 'pay_run_id', 'payslip_id');
    }

    public function arrearsCredit(): HasOneThrough
    {
        return $this->hasOneThrough(PayrollPayslipArrearsCredit::class, PayrollPayslip::class, 'pay_run_id', 'payslip_id');
    }

    public function apitRemittances(): HasManyThrough
    {
        return $this->hasManyThrough(PayrollApitRemittance::class, PayrollPayslip::class, 'pay_run_id', 'payslip_id');
    }

    public function employerRevisions(): HasMany
    {
        return $this->hasMany(PayrollPayRunEmployerRevision::class, 'pay_run_id');
    }

    public function employerEvidence(): HasOne
    {
        return $this->hasOne(PayrollPayRunEmployerRevision::class, 'pay_run_id')->latestOfMany('row_version');
    }

    public function employerPaidApitItems(): HasManyThrough
    {
        return $this->hasManyThrough(PayrollPayslipItem::class, PayrollPayslip::class, 'pay_run_id', 'payslip_id')
            ->where('item_code', PayrollPayslipItem::EMPLOYER_PAID_APIT)->where('item_type', PayslipItemType::Tax);
    }

    public function nonCashBenefitItems(): HasManyThrough
    {
        return $this->hasManyThrough(PayrollPayslipItem::class, PayrollPayslip::class, 'pay_run_id', 'payslip_id')
            ->where('item_type', PayslipItemType::NonCashBenefit);
    }

    public function excludedReimbursementItems(): HasManyThrough
    {
        return $this->hasManyThrough(PayrollPayslipItem::class, PayrollPayslip::class, 'pay_run_id', 'payslip_id')
            ->where('item_type', PayslipItemType::ExcludedReimbursement);
    }

    public function replacementSource(): HasOne
    {
        return $this->hasOne(PayrollPayRunReplacement::class, 'replacement_pay_run_id');
    }

    public function replacements(): HasMany
    {
        return $this->hasMany(PayrollPayRunReplacement::class, 'original_pay_run_id');
    }

    public function calculatedByUser(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'calculated_by');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'approved_by');
    }

    public function paidByUser(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'paid_by');
    }

    public function reversedByUser(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'reversed_by');
    }

    public function financeJournal(): BelongsTo
    {
        return $this->belongsTo(FinanceJournalEntry::class, 'finance_journal_id');
    }

    public function hasPostedLkrPayrollJournal(string $payoutDate): bool
    {
        $journal = $this->financeJournal;

        return $this->status === PayRunStatus::Paid
            && $journal?->status === JournalStatus::Posted
            && $journal->organization_unit_id === $this->organization_unit_id
            && $journal->journal_date->toDateString() === $payoutDate
            && $journal->source_module === 'payroll'
            && $journal->source_type === 'payroll_pay_run'
            && $journal->source_id === $this->id
            && $journal->currency?->code === 'LKR'
            && $journal->exchange_rate === '1.000000';
    }
}

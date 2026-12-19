<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\JournalStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipItem;

final class PayrollApitPaidEvidence
{
    public function __construct(
        private readonly PayrollAssessmentYearWithholdingService $withholding,
        private readonly DecimalMath $math,
    ) {}

    public function relations(?string $remittedThrough = null): array
    {
        return [
            'items:id,payslip_id,item_type,item_code,amount,is_taxable',
            'payRun:id,organization_unit_id,pay_period_id,pay_run_type,status,finance_journal_id',
            'payRun.period:id,payout_date',
            'payRun.financeJournal:id,organization_unit_id,journal_date,status,source_module,source_type,source_id,currency_id,exchange_rate',
            'payRun.financeJournal.currency:id,code',
            'withholdingSource:payslip_id,taxable_pay_basis,taxable_pay',
            'arrearsCredit:payslip_id,credit',
            'apitRemittances' => fn ($matches) => $matches->active()->when($remittedThrough, fn ($active) => $active->where('remittance_date', '<=', $remittedThrough))
                ->whereRelation('journal', 'status', JournalStatus::Posted)->select('id', 'payslip_id', 'amount')->orderBy('id'),
        ];
    }

    public function amounts(PayrollPayslip $slip, HrEmployee $employee): ?array
    {
        if ($slip->payRun->organization_unit_id !== $slip->organization_unit_id
            || ! $slip->payRun->hasPostedLkrPayrollJournal($slip->payRun->period->payout_date->toDateString())
            || $slip->items->isEmpty()) {
            return null;
        }

        $cash = $slip->items->filter(fn (PayrollPayslipItem $item) => in_array($item->item_type, [
            PayslipItemType::Earning, PayslipItemType::Allowance, PayslipItemType::Overtime, PayslipItemType::ExcludedReimbursement,
        ], true) || ($item->item_type === PayslipItemType::Adjustment && $item->is_taxable));
        $nonCash = $slip->items->whereStrict('item_type', PayslipItemType::NonCashBenefit);
        $attendance = $slip->items->whereStrict('item_type', PayslipItemType::Deduction)
            ->whereIn('item_code', [PayrollPayslipItem::UNPAID_LEAVE, PayrollPayslipItem::ABSENCE_DEDUCTION]);
        $employerTax = $slip->items->whereStrict('item_type', PayslipItemType::Tax)->where('item_code', PayrollPayslipItem::EMPLOYER_PAID_APIT);
        $employeeWithholding = $this->math->sum($slip->items->whereStrict('item_type', PayslipItemType::Tax)
            ->where('item_code', '!=', PayrollPayslipItem::EMPLOYER_PAID_APIT)->pluck('amount'));
        $taxableCash = $this->math->sub($this->math->sum($cash->where('is_taxable', true)->pluck('amount')), $this->math->sum($attendance->pluck('amount')));
        $taxableNonCash = $this->math->sum($nonCash->where('is_taxable', true)->pluck('amount'));
        $taxOnTax = $employerTax->first()?->amount ?? '0.000000';
        $taxDue = $this->math->add($taxOnTax, $employeeWithholding);
        $remitted = $this->math->sum($slip->apitRemittances->pluck('amount'));
        if ($employerTax->count() > 1 || $this->math->compare($employeeWithholding, $slip->tax_deduction) !== 0
            || $this->math->compare($this->math->sum($cash->pluck('amount')), $slip->gross_pay) !== 0
            || $this->math->compare($remitted, $taxDue) > 0 || $this->math->compare($taxableCash, '0') < 0) {
            return null;
        }

        try {
            $taxablePay = $this->withholding->historicalTaxablePay($slip, $employee);
        } catch (ValidationException) {
            return null;
        }
        if ($this->math->compare($taxablePay, $this->math->add($taxableCash, $taxableNonCash)) !== 0) {
            return null;
        }

        return [
            'taxable_cash' => $taxableCash,
            'taxable_non_cash' => $taxableNonCash,
            'tax_on_tax' => $taxOnTax,
            'excluded_benefits' => $this->math->sum($cash->concat($nonCash)->where('is_taxable', false)->pluck('amount')),
            'gross_taxable_remuneration' => $this->math->sum([$taxableCash, $taxableNonCash, $taxOnTax]),
            'employee_withholding' => $employeeWithholding,
            'arrears_credit' => $slip->arrearsCredit?->credit ?? '0.000000',
            'remitted' => $remitted,
            'unmatched' => $this->math->sub($taxDue, $remitted),
        ];
    }
}

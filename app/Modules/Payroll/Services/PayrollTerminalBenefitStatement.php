<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\JournalStatus;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Enums\TerminalBenefitPayable;
use Modules\Payroll\Models\PayrollTerminalBenefitPayment;

final class PayrollTerminalBenefitStatement
{
    private const MONTH = ['gross' => '0.00', 'tax_deducted' => '0.00', 'recorded_remittance' => '0.00'];

    public function __construct(
        private readonly PayrollTerminalBenefitAnnualReview $annualReview,
        private readonly PayrollTerminalBenefitScheduleWorksheet $schedule,
        private readonly DecimalMath $math,
    ) {}

    /** @param list<int> $workspaces */
    public function draft(ApitEmployerYear $scope, array $workspaces, array $remittances): array
    {
        [$coverage, $awards] = $this->annualReview->statementEvidence($scope, $workspaces);
        $start = CarbonImmutable::parse($scope->start, 'UTC');
        $end = $start->addYear();
        $months = [];
        for ($month = $start; $month < $end; $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            $months[$key] = ['month' => $key] + self::MONTH;
        }

        $employeeCount = $unresolved = $missingPayoutMonth = 0;
        foreach ($awards as [$benefit, $award]) {
            if ($this->schedule->filingIssue($benefit, $award, $start->year) !== null) {
                $unresolved++;

                continue;
            }
            $cashMonth = $this->cashMonth($award);
            if ($this->math->isPositive($award['gross_cash']) && ($cashMonth === null || ! isset($months[$cashMonth]))) {
                $missingPayoutMonth++;

                continue;
            }
            $taxMonth = $this->math->isPositive($award['ird_remitted']) ? substr($award['remittance_dates'][0] ?? '', 0, 7) : null;
            if ($taxMonth !== null && ! isset($months[$taxMonth])) {
                $unresolved++;

                continue;
            }

            $employeeCount++;
            if ($cashMonth !== null) {
                $months[$cashMonth]['gross'] = $this->math->add($months[$cashMonth]['gross'], $award['gross_cash'], 2);
            }
            if ($this->math->isPositive($award['non_cash'])) {
                $month = substr($award['retention_date'], 0, 7);
                $months[$month]['gross'] = $this->math->add($months[$month]['gross'], $award['non_cash'], 2);
            }
            if ($taxMonth !== null) {
                // Schedule 02 records final tax by the documented remittance date.
                $months[$taxMonth]['tax_deducted'] = $this->math->add($months[$taxMonth]['tax_deducted'], $award['ird_remitted'], 2);
            }
        }

        foreach ($remittances['amounts'] as $key => $amount) {
            $months[$key]['recorded_remittance'] = $amount;
        }
        $total = [];
        foreach (array_keys(self::MONTH) as $field) {
            $total[$field] = $this->math->sum(array_column($months, $field), 2);
        }

        return [
            'annual' => ['employee_count' => $employeeCount, 'gross' => $total['gross'], 'tax_deducted' => $total['tax_deducted']],
            'months' => array_values($months),
            'monthly_total' => $total,
            'award_coverage_issue' => $coverage['confirmed_awards_outside_access'] || $coverage['awards_without_employer_review'],
            'remittance_coverage_issue' => $remittances['incomplete'],
            'unresolved_awards' => $unresolved,
            'awards_without_one_cash_month' => $missingPayoutMonth,
        ];
    }

    private function cashMonth(array $award): ?string
    {
        if (! $this->math->isPositive($award['gross_cash'])) {
            return null;
        }

        // Returning retained funds settles the original award without creating a second payment of gross benefits.
        $months = array_unique(array_map(fn (string $date): string => substr($date, 0, 7), $award['award_payment_dates']));

        return count($months) === 1 ? reset($months) : null;
    }

    public function remittances(ApitEmployerYear $scope, array $workspaces, string $through): array
    {
        $amounts = [];
        $incomplete = false;
        $payments = PayrollTerminalBenefitPayment::query()->forTenant($scope->tenant)->where('payable', TerminalBenefitPayable::IrdRemittance)
            ->whereBetween('payment_date', [$scope->start, $through])->whereNull('reversal_of_id')->whereDoesntHave('reversal')
            ->select('id', 'source_event_id', 'finance_journal_id', 'payment_date', 'amount')
            ->with(['sourceEvent:id,terminal_benefit_id', 'sourceEvent.benefit:id,organization_unit_id',
                'sourceEvent.benefit.employerEvidence', 'journal:id,status', 'financeMatch:id,payment_id,journal_id', 'financeMatch.journal:id,status']);
        foreach ($payments->lazyById(200) as $payment) {
            $benefit = $payment->sourceEvent->benefit;
            $payer = $benefit->employerEvidence;
            if ($payer === null) {
                $incomplete = true;

                continue;
            }
            if ($payer->employer_tin !== $scope->tin) {
                continue;
            }
            $journal = $payment->journal ?? $payment->financeMatch?->journal;
            if (! in_array($benefit->organization_unit_id, $workspaces, true) || $journal?->status !== JournalStatus::Posted) {
                $incomplete = true;

                continue;
            }

            $key = $payment->payment_date->format('Y-m');
            $amounts[$key] = $this->math->add($amounts[$key] ?? '0', $payment->amount, 2);
        }

        return ['amounts' => $amounts, 'incomplete' => $incomplete];
    }
}

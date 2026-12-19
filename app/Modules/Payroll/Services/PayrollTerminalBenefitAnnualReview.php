<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Core\Services\DecimalMath;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\Payroll\Enums\TerminalBenefitAction;
use Modules\Payroll\Enums\TerminalBenefitPayable;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitEmployerRevision;
use Modules\Payroll\Models\PayrollTerminalBenefitEvent;
use Modules\Payroll\Models\PayrollTerminalBenefitPayment;

final class PayrollTerminalBenefitAnnualReview
{
    private const RESOLUTIONS = [TerminalBenefitAction::Direction, TerminalBenefitAction::Expiry];

    private const ADJUSTMENTS = [...self::RESOLUTIONS, TerminalBenefitAction::ReverseResolution, TerminalBenefitAction::Reverse];

    public function __construct(
        private readonly DecimalMath $math,
        private readonly PayrollTerminalBenefitPaymentService $payments,
        private readonly PayrollTerminalBenefitScheduleEvidence $scheduleEvidence,
        private readonly PayrollTerminalBenefitScheduleChecks $scheduleChecks,
    ) {}

    /** @param list<int> $workspaceIds */
    public function months(int $tenantId, array $workspaceIds, int $year, ?int $employerAssessment): array
    {
        $start = CarbonImmutable::createMidnightDate($year, 4, 1, 'UTC');
        $end = $start->addYear();
        $months = [];
        for ($month = $start; $month < $end; $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            $months[$key] = [
                'month' => $key, 'employee_cash' => '0.00', 'employee_release' => '0.00', 'non_cash' => '0.00',
                'retained' => '0.00', 'ird_payable' => '0.00', 'ird_remitted' => '0.00',
            ];
        }
        [$from, $through] = $this->period($year);
        $eventPeriod = fn (Builder $events): Builder => $this->monthlyEvents($events, $from, $through);
        $paymentPeriod = fn (Builder $payments): Builder => $this->monthlyPayments($payments, $from, $through);
        $payer = null;
        $coverage = null;
        if ($employerAssessment !== null) {
            $anchors = $this->candidates($tenantId, $from, $through)->whereIn('organization_unit_id', $workspaceIds);
            $payer = $this->reviewedEmployer($anchors, $employerAssessment);
            $activity = PayrollTerminalBenefit::query()->forTenant($tenantId)
                ->where(fn (Builder $benefits) => $benefits->whereHas('events', $eventPeriod)->orWhereHas('payments', $paymentPeriod));
            $coverage = $this->coverage($activity, $workspaceIds, $payer->employer_tin, $payer->employer['legal_name']);
        }

        $scope = fn (Builder $benefits) => $benefits->forTenant($tenantId)->whereIn('organization_unit_id', $workspaceIds)
            ->when($payer, fn (Builder $visible, PayrollTerminalBenefitEmployerRevision $employer) => $visible->whereRelation('employerEvidence', 'employer_tin', $employer->employer_tin));

        $eventPeriod(PayrollTerminalBenefitEvent::query()->forTenant($tenantId)->whereHas('benefit', $scope))
            ->select('id', 'terminal_benefit_id', 'benefit_version', 'action', 'business_date', 'remit_amount')
            ->with([
                'benefit:id,assessment',
                'benefit.events' => fn (HasMany $history) => $history->whereIn('action', self::RESOLUTIONS)
                    ->select('id', 'terminal_benefit_id', 'benefit_version', 'remit_amount')->orderByDesc('benefit_version'),
            ])
            ->chunkById(200, function ($events) use (&$months): void {
                foreach ($events as $event) {
                    $month = &$months[$event->business_date->format('Y-m')];
                    $this->recordEventMovement($month, $event);
                }
            });

        $paymentPeriod(PayrollTerminalBenefitPayment::query()->forTenant($tenantId)->whereHas('sourceEvent.benefit', $scope))
            ->select('id', 'payable', 'payment_date', 'reversal_of_id', 'amount')
            ->chunkById(200, function ($payments) use (&$months): void {
                foreach ($payments as $payment) {
                    $month = &$months[$payment->payment_date->format('Y-m')];
                    $field = $payment->payable === TerminalBenefitPayable::IrdRemittance ? 'ird_remitted' : 'employee_cash';
                    $reversed = $payment->reversal_of_id !== null;
                    $month[$field] = $this->movement($month[$field], $payment->amount, $reversed);
                    if ($payment->payable === TerminalBenefitPayable::EmployeeRelease) {
                        $month['employee_release'] = $this->movement($month['employee_release'], $payment->amount, $reversed);
                    }
                }
            });

        return ['data' => array_values($months), 'coverage' => $coverage];
    }

    private function monthlyEvents(Builder $events, string $start, string $end): Builder
    {
        return $events->whereBetween('business_date', [$start, $end])
            ->where(fn (Builder $movements) => $movements
                ->whereIn('action', [...self::RESOLUTIONS, TerminalBenefitAction::Post, TerminalBenefitAction::ReverseResolution])
                ->orWhere(fn (Builder $reversal) => $reversal->where('action', TerminalBenefitAction::Reverse)
                    ->whereHas('benefit.events', fn (Builder $history) => $history->where('action', TerminalBenefitAction::Post))));
    }

    private function monthlyPayments(Builder $payments, string $start, string $end): Builder
    {
        return $payments->whereBetween($payments->qualifyColumn('payment_date'), [$start, $end])
            ->where(fn (Builder $actual) => $actual->whereNotNull($actual->qualifyColumn('finance_journal_id'))
                ->orWhere(fn (Builder $matched) => $matched->whereHas('financeMatch')->whereDoesntHave('reversal')));
    }

    private function recordEventMovement(array &$month, PayrollTerminalBenefitEvent $event): void
    {
        if (in_array($event->action, [TerminalBenefitAction::Post, TerminalBenefitAction::Reverse], true)) {
            $reversed = $event->action === TerminalBenefitAction::Reverse;
            $assessment = $event->benefit->assessment;
            $month['non_cash'] = $this->movement($month['non_cash'], $assessment['non_cash_value'], $reversed);
            $month['retained'] = $this->movement($month['retained'], $assessment['retention_total'], $reversed);

            return;
        }

        $reversed = $event->action === TerminalBenefitAction::ReverseResolution;
        $source = $reversed ? $event->benefit->events->first(fn (PayrollTerminalBenefitEvent $resolution): bool => $resolution->benefit_version < $event->benefit_version) : $event;
        if ($source === null) {
            throw new LogicException('The original terminal benefit resolution is required to reconcile its reversal.');
        }
        $month['ird_payable'] = $this->movement($month['ird_payable'], $source->remit_amount, $reversed);
    }

    private function movement(string $total, string $amount, bool $reversed): string
    {
        return $reversed ? $this->math->sub($total, $amount, 2) : $this->math->add($total, $amount, 2);
    }

    /** @param list<int> $workspaceIds */
    public function assessments(int $tenantId, array $workspaceIds, int $year, int $perPage, ?int $employerAssessment): array
    {
        [$start, $end] = $this->period($year);
        $candidates = $this->candidates($tenantId, $start, $end);
        $visible = (clone $candidates)->whereIn('organization_unit_id', $workspaceIds);
        $coverage = null;
        $duplicates = [];

        if ($employerAssessment !== null) {
            [$visible, $coverage, $duplicates] = $this->employerScope($this->filingCandidates($tenantId, $start, $end), $visible, $workspaceIds, $employerAssessment);
        }

        $rows = $this->assessmentDetails($visible)->with([
            'scheduleEvidence' => fn (HasOne $review) => $review->select($review->getRelated()->qualifyColumns(['id', 'terminal_benefit_id', 'employer_revision_id', 'identity_revision_id'])),
        ])
            ->orderBy('termination_date')->orderBy('id')->paginate($perPage)
            ->through(fn (PayrollTerminalBenefit $benefit): array => $this->assessment($benefit, $start, $end, $duplicates[$benefit->id] ?? []));

        return $rows->toArray() + ['coverage' => $coverage];
    }

    /** @return Generator<int, array{PayrollTerminalBenefit, array}> */
    public function schedule02Assessments(int $tenantId, array $workspaceIds, int $year, int $employerAssessment): Generator
    {
        [$start, $end] = $this->period($year);
        $candidates = $this->candidates($tenantId, $start, $end);
        $payer = $this->reviewedEmployer($candidates->whereIn('organization_unit_id', $workspaceIds), $employerAssessment);
        [$coverage, $awards] = $this->filingEvidence($tenantId, $workspaceIds, $start, $end, $payer->employer_tin, $payer->employer['legal_name']);
        if ($coverage['confirmed_awards_outside_access'] || $coverage['awards_without_employer_review']) {
            throw ValidationException::withMessages(['employer_assessment' => 'Reconcile awards outside your access and awards without a verified paying employer before downloading the worksheet.']);
        }
        yield from $awards;
    }

    public function statementEvidence(ApitEmployerYear $scope, array $workspaces): array
    {
        return $this->filingEvidence($scope->tenant, $workspaces, $scope->start, PayrollAssessmentYearWithholdingService::endsOn($scope->start), $scope->tin, $scope->legalName);
    }

    private function filingEvidence(int $tenantId, array $workspaceIds, string $start, string $end, string $tin, string $legalName): array
    {
        $candidates = $this->filingCandidates($tenantId, $start, $end);
        $coverage = $this->coverage($candidates, $workspaceIds, $tin, $legalName);
        $visible = $candidates->whereIn('organization_unit_id', $workspaceIds)->whereRelation('employerEvidence', 'employer_tin', $tin);

        return [$coverage, $this->filingRows($visible, $start, $end)];
    }

    private function filingCandidates(int $tenantId, string $start, string $end): Builder
    {
        return PayrollTerminalBenefit::query()->forTenant($tenantId)
            ->whereIn('status', [TerminalBenefitStatus::Posted, TerminalBenefitStatus::Resolved])
            ->where(fn (Builder $benefits) => $benefits->whereBetween('termination_date', [$start, $end])
                ->orWhereBetween('retention_date', [$start, $end])
                ->orWhereHas('payments', fn (Builder $payments) => $payments->where('payable', TerminalBenefitPayable::Award)
                    ->whereBetween('payment_date', [$start, $end])->whereNull('reversal_of_id')->whereDoesntHave('reversal')));
    }

    /** @return Generator<int, array{PayrollTerminalBenefit, array}> */
    private function filingRows(Builder $visible, string $start, string $end): Generator
    {
        $duplicates = $this->scheduleChecks->duplicates(clone $visible);
        $active = $this->assessmentDetails($visible)
            ->with('scheduleEvidence.identityRevision:id,identity');
        foreach ($active->lazyById(200) as $benefit) {
            yield [$benefit, $this->assessment($benefit, $start, $end, $duplicates[$benefit->id] ?? [])];
        }
    }

    private function period(int $year): array
    {
        return [sprintf('%d-04-01', $year), sprintf('%d-03-31', $year + 1)];
    }

    private function candidates(int $tenantId, string $start, string $end): Builder
    {
        return PayrollTerminalBenefit::query()->forTenant($tenantId)
            ->where(fn (Builder $benefits) => $benefits->whereBetween('termination_date', [$start, $end])
                ->orWhereBetween('retention_date', [$start, $end])
                ->orWhereHas('events', fn (Builder $events) => $this->monthlyEvents($events, $start, $end))
                ->orWhereHas('payments', fn (Builder $payments) => $payments->whereBetween('payment_date', [$start, $end])
                    ->whereNull('reversal_of_id')->whereDoesntHave('reversal')));
    }

    private function employerScope(Builder $filing, Builder $visible, array $workspaceIds, int $employerAssessment): array
    {
        $payer = $this->reviewedEmployer(clone $visible, $employerAssessment);
        $visible->whereRelation('employerEvidence', 'employer_tin', $payer->employer_tin);
        $duplicates = $this->scheduleChecks->duplicates((clone $filing)->whereIn('organization_unit_id', $workspaceIds)
            ->whereRelation('employerEvidence', 'employer_tin', $payer->employer_tin));
        $coverage = $this->coverage($filing, $workspaceIds, $payer->employer_tin, $payer->employer['legal_name']);

        return [$visible, $coverage + ['awards_with_duplicate_fields' => count($duplicates)], $duplicates];
    }

    private function reviewedEmployer(Builder $anchors, int $employerAssessment): PayrollTerminalBenefitEmployerRevision
    {
        return $anchors->with('employerEvidence')->findOrFail($employerAssessment)->employerEvidence
            ?? abort(422, 'Review the paying employer for this assessment first.');
    }

    private function coverage(Builder $candidates, array $workspaceIds, string $tin, string $legalName): array
    {
        return [
            'legal_name' => $legalName,
            'tin_ending' => substr($tin, -4),
            'confirmed_awards_outside_access' => (clone $candidates)->whereNotIn('organization_unit_id', $workspaceIds)
                ->whereRelation('employerEvidence', 'employer_tin', $tin)->exists(),
            'awards_without_employer_review' => (clone $candidates)->whereDoesntHave('employerEvidence')->exists(),
        ];
    }

    private function assessmentDetails(Builder $visible): Builder
    {
        return $visible->with([
            'organizationUnit:id,name', 'events.directionEvidence:id,event_id,issued_date', 'payments', 'employerEvidence',
            'employeeForFiling:id',
            'employeeForFiling.currentTaxIdentityReview' => fn (HasOne $identity) => $identity->select($identity->getRelated()->qualifyColumns(['id', 'employee_id'])),
        ]);
    }

    private function assessment(PayrollTerminalBenefit $benefit, string $start, string $end, array $duplicates): array
    {
        $resolution = $benefit->status === TerminalBenefitStatus::Resolved
            ? $benefit->events->whereIn('action', self::RESOLUTIONS)->sortByDesc('benefit_version')->first()
            : null;
        $balances = collect($this->payments->balances($benefit))->keyBy('payable');
        $received = $resolution?->direction_received_date?->toDateString();
        $deadline = $benefit->direction_deadline?->toDateString();
        $payer = $benefit->employerEvidence;
        $payouts = $this->paymentDates($benefit, TerminalBenefitPayable::Award);
        $releases = $this->paymentDates($benefit, TerminalBenefitPayable::EmployeeRelease);
        $remittances = $this->paymentDates($benefit, TerminalBenefitPayable::IrdRemittance);
        $termination = $benefit->termination_date->toDateString();
        $retention = $benefit->retention_date->toDateString();
        $nonCash = $benefit->assessment['non_cash_value'];
        $payoutOutsideYear = collect([...$payouts, ...$releases])->contains(fn (string $date): bool => $date < $start || $date > $end);
        $nonCashOutsideYear = $this->math->isPositive($nonCash) && ($retention < $start || $retention > $end);
        $remittanceOutsideYear = collect($remittances)->contains(fn (string $date): bool => $date < $start || $date > $end);
        $movements = $benefit->events->whereIn('action', self::ADJUSTMENTS)
            ->filter(fn (PayrollTerminalBenefitEvent $event): bool => $event->business_date->toDateString() >= $start && $event->business_date->toDateString() <= $end)
            ->sortBy('benefit_version')->map(fn (PayrollTerminalBenefitEvent $event): array => [
                'action' => $event->action->value, 'date' => $event->business_date->toDateString(),
            ])->values()->all();

        $row = [
            'id' => $benefit->id,
            'employee_name' => $benefit->employee_name,
            'employee_number' => $benefit->employee_number,
            'reference' => $benefit->assessment_reference,
            'workspace' => $benefit->organizationUnit->name,
            'termination_date' => $termination,
            'retention_date' => $retention,
            'employer' => $payer === null ? null : ['legal_name' => $payer->employer['legal_name'], 'tin_ending' => substr($payer->employer_tin, -4)],
            'schedule_employee_evidence' => $this->scheduleEvidence->state($benefit)?->value,
            'award_payment_dates' => $payouts,
            'employee_release_dates' => $releases,
            'remittance_dates' => $remittances,
            'resolution_movements' => $movements,
            'award_spans_assessment_years' => $termination < $start || $termination > $end || $payoutOutsideYear || $nonCashOutsideYear,
            'remittance_outside_assessment_year' => $remittanceOutsideYear,
            'direction_deadline' => $deadline,
            'direction_issued_date' => $resolution?->directionEvidence?->issued_date->toDateString(),
            'direction_received_date' => $received,
            'status' => $benefit->status->value,
            'resolution_action' => $resolution?->action->value,
            'resolution_reference' => $resolution?->reference,
            'direction_late' => $received !== null && $deadline !== null && $received > $deadline,
            'gross_cash' => $benefit->assessment['gross_cash'],
            'non_cash' => $nonCash,
            'assessed_retention' => $benefit->assessment['retention_total'],
            'employee_cash_paid' => $this->math->add($balances->get('award')['paid'] ?? '0', $balances->get('employee_release')['paid'] ?? '0', 2),
            'employee_cash_due' => $this->math->add($balances->get('award')['outstanding'] ?? '0', $balances->get('employee_release')['outstanding'] ?? '0', 2),
            'ird_payable' => $resolution?->remit_amount,
            'ird_remitted' => $balances->get('ird_remittance')['paid'] ?? '0.00',
        ];

        return $row + ['schedule_checks' => [...$this->scheduleChecks->settlementIssues($row), ...$duplicates]];
    }

    private function paymentDates(PayrollTerminalBenefit $benefit, TerminalBenefitPayable $payable): array
    {
        $reversed = $benefit->payments->whereNotNull('reversal_of_id')->pluck('reversal_of_id')->flip();

        return $benefit->payments->where('payable', $payable)->whereNull('reversal_of_id')
            ->reject(fn (PayrollTerminalBenefitPayment $payment): bool => $reversed->has($payment->id))
            ->map(fn (PayrollTerminalBenefitPayment $payment): string => $payment->payment_date->toDateString())->unique()->sort()->values()->all();
    }
}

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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\TerminalBenefitAction;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitEvent;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollTerminalBenefitService
{
    public function __construct(
        private readonly PayrollTerminalBenefitAssessmentService $assessments,
        private readonly PayrollTerminalBenefitJournalService $journals,
        private readonly DecimalMath $math,
        private readonly TimezoneResolverInterface $timezones,
        private readonly PayrollTerminalBenefitFunding $funding,
    ) {}

    public function eligibleEmployees(int $tenantId, int $workspaceId): Builder
    {
        return HrEmployee::query()->forTenant($tenantId, $workspaceId)
            ->where('status', EmployeeStatus::Terminated)->whereNotNull('resigned_date');
    }

    public function create(int $tenantId, int $workspaceId, int $actorId, array $data): PayrollTerminalBenefit
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $actorId, $data): PayrollTerminalBenefit {
            $employee = $this->eligibleEmployees($tenantId, $workspaceId)
                ->whereKey($data['employee_id'])->lockForUpdate()->firstOrFail();
            $termination = $employee->resigned_date->toDateString();
            if ($data['termination_date'] !== $termination) {
                throw ValidationException::withMessages(['termination_date' => 'Use the last employment day on the selected employee’s HR record.']);
            }

            $existing = PayrollTerminalBenefit::query()->forTenant($tenantId)
                ->where('employee_id', $employee->id)->where('termination_date', $termination)
                ->whereNotIn('status', [TerminalBenefitStatus::Cancelled, TerminalBenefitStatus::Reversed])
                ->lockForUpdate()->first(['id']);
            if ($existing !== null) {
                throw new ConflictHttpException('An assessment already exists for this employment termination.');
            }

            $inputs = array_diff_key($data, array_flip(['employee_id', 'assessment_reference', 'non_cash_reference']));
            $assessment = $this->assessments->calculate($inputs);
            $nonCashReference = $data['non_cash_reference'] ?? null;
            if ($this->math->isPositive($assessment['non_cash_value']) && $nonCashReference === null) {
                throw ValidationException::withMessages(['non_cash_reference' => 'Enter the reference for the recorded non-cash benefit or valuation.']);
            }

            return PayrollTerminalBenefit::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $workspaceId,
                'employee_id' => (int) $employee->id,
                'prepared_by' => $actorId,
                'employee_number' => $employee->employee_number,
                'employee_name' => $employee->display_name,
                'assessment_reference' => $data['assessment_reference'],
                'non_cash_reference' => $nonCashReference,
                'termination_date' => $termination,
                'retention_date' => $assessment['retention_date'],
                'direction_deadline' => $assessment['direction_deadline'],
                'inputs' => $inputs,
                'assessment' => $assessment,
                'status' => TerminalBenefitStatus::Draft,
                'row_version' => 1,
            ]);
        }, 3);
    }

    public function transition(
        int $tenantId,
        int $workspaceId,
        int $id,
        int $actorId,
        TerminalBenefitAction $action,
        array $data,
    ): PayrollTerminalBenefit {
        return DB::transaction(function () use ($tenantId, $workspaceId, $id, $actorId, $action, $data): PayrollTerminalBenefit {
            $benefit = PayrollTerminalBenefit::query()->inWorkspace($tenantId, $workspaceId)
                ->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($benefit->row_version !== (int) $data['expected_version'] || ! $action->allows($benefit->status)) {
                throw new ConflictHttpException('The assessment status or version changed. Refresh before trying again.');
            }

            $today = $this->timezones->todayDateString($tenantId, $workspaceId);
            $date = match ($action) {
                TerminalBenefitAction::Post => $benefit->retention_date->toDateString(),
                TerminalBenefitAction::Approve, TerminalBenefitAction::Cancel => $today,
                default => $data['business_date'],
            };
            if ($date > $today) {
                $field = $action === TerminalBenefitAction::Post ? 'retention_date' : 'business_date';
                throw ValidationException::withMessages([$field => 'The date must be on or before today in the paying workspace.']);
            }

            $fundingAllocations = $action === TerminalBenefitAction::Post ? $this->fundingAllocations($benefit, $data) : [];
            $evidence = match ($action) {
                TerminalBenefitAction::Direction, TerminalBenefitAction::Expiry => $this->resolutionEvidence($benefit, $action, $date, $data),
                TerminalBenefitAction::Reverse, TerminalBenefitAction::ReverseResolution => $this->reversalEvidence($benefit, $action, $actorId, $date, $data['reason']),
                TerminalBenefitAction::Post => $this->postingEvidence($benefit, $data['reference'], $fundingAllocations !== []),
                TerminalBenefitAction::Approve, TerminalBenefitAction::Cancel => ['reason' => $data['reason'] ?? null],
            };

            $version = $benefit->row_version + 1;
            $event = $benefit->events()->create($evidence + [
                'tenant_id' => $tenantId,
                'actor_id' => $actorId,
                'action' => $action,
                'business_date' => $date,
                'benefit_version' => $version,
            ]);
            if ($action === TerminalBenefitAction::Direction && isset($data['direction_issued_date'])) {
                $this->recordIssueEvidence($event, $actorId, $data['direction_issued_date']);
            }

            $journalId = match ($action) {
                TerminalBenefitAction::Post => $this->journals->postAward($benefit, $event, $fundingAllocations),
                TerminalBenefitAction::Direction, TerminalBenefitAction::Expiry => $this->journals->postResolution(
                    $benefit,
                    $event,
                    $benefit->events()->where('action', TerminalBenefitAction::Post)->sole(),
                ),
                default => null,
            };
            if ($journalId !== null) {
                $event->forceFill(['finance_journal_id' => $journalId])->save();
            }

            $benefit->forceFill(['status' => $action->resultStatus(), 'row_version' => $version])->save();

            return $benefit;
        }, 3);
    }

    public function completeDirectionEvidence(
        int $tenantId, int $workspaceId, int $id, int $eventId, int $actorId, array $data,
    ): PayrollTerminalBenefit {
        return DB::transaction(function () use ($tenantId, $workspaceId, $id, $eventId, $actorId, $data): PayrollTerminalBenefit {
            $benefit = PayrollTerminalBenefit::query()->inWorkspace($tenantId, $workspaceId)
                ->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($benefit->row_version !== (int) $data['expected_version']) {
                throw new ConflictHttpException('The assessment version changed. Refresh before trying again.');
            }

            $event = $benefit->events()->where('action', TerminalBenefitAction::Direction)->findOrFail($eventId);
            if ($event->directionEvidence()->exists()) {
                throw new ConflictHttpException('The direction issue date has already been recorded.');
            }
            $this->recordIssueEvidence($event, $actorId, $data['direction_issued_date']);
            $benefit->increment('row_version');

            return $benefit;
        }, 3);
    }

    private function recordIssueEvidence(PayrollTerminalBenefitEvent $event, int $actorId, string $issuedDate): void
    {
        if ($event->direction_received_date === null || $issuedDate > $event->direction_received_date->toDateString()) {
            throw ValidationException::withMessages(['direction_issued_date' => 'Enter an issue date on or before the date the direction was received.']);
        }

        $event->directionEvidence()->create([
            'tenant_id' => $event->tenant_id,
            'actor_id' => $actorId,
            'issued_date' => $issuedDate,
        ]);
    }

    private function fundingAllocations(PayrollTerminalBenefit $benefit, array $data): array
    {
        if (isset($data['funding_allocations'])) {
            return $this->funding->lockReceipts($benefit, array_column($data['funding_allocations'], 'amount', 'journal_id'), 'funding_allocations');
        }
        if (isset($data['funding_journal_ids'])) {
            return $this->funding->lockReceipts($benefit, array_fill_keys($data['funding_journal_ids'], null), 'funding_journal_ids');
        }
        if (isset($data['funding_journal_id'])) {
            return $this->funding->lockReceipts($benefit, [(int) $data['funding_journal_id'] => null], 'funding_journal_id');
        }

        return [];
    }

    private function postingEvidence(PayrollTerminalBenefit $benefit, string $reference, bool $hasFunding): array
    {
        $assessment = $benefit->assessment;
        if (! $hasFunding && $this->math->isPositive($assessment['retention_shortfall'])) {
            throw ValidationException::withMessages([
                'finance' => 'Select posted Finance receipts that cover the remaining retention.',
            ]);
        }

        return ['reference' => $reference];
    }

    private function resolutionEvidence(PayrollTerminalBenefit $benefit, TerminalBenefitAction $action, string $date, array $data): array
    {
        $deadline = $benefit->direction_deadline?->toDateString();
        if ($deadline === null) {
            throw ValidationException::withMessages(['business_date' => 'This benefit has no amount held for resolution.']);
        }

        $retentionDate = $benefit->retention_date->toDateString();
        $reversedOn = $benefit->events()->where('action', TerminalBenefitAction::ReverseResolution)
            ->latest('business_date')->first(['business_date'])?->business_date->toDateString();
        if ($date < max($retentionDate, $reversedOn ?? $retentionDate)) {
            throw ValidationException::withMessages(['business_date' => 'Enter a date on or after retention and any prior resolution reversal.']);
        }

        if ($action === TerminalBenefitAction::Expiry) {
            if ($date <= $deadline) {
                throw ValidationException::withMessages(['business_date' => 'The full remittance action is available after the direction window expires.']);
            }
            if ($benefit->events()->where('action', TerminalBenefitAction::Direction)->exists()) {
                throw ValidationException::withMessages(['reference' => 'This assessment has a recorded IRD direction. Record the corrected direction resolution.']);
            }

            return ['reference' => $data['reference'], 'release_amount' => '0', 'remit_amount' => $benefit->assessment['retention_total']];
        }

        $received = $data['direction_received_date'];
        if ($received < $retentionDate || $received > $date) {
            throw ValidationException::withMessages(['direction_received_date' => 'The direction must be received between the retention and resolution dates.']);
        }
        if ($this->math->compare($this->math->add($data['release_amount'], $data['remit_amount']), $benefit->assessment['retention_total']) !== 0) {
            throw ValidationException::withMessages(['release_amount' => 'Release and remittance must add up to the full retained amount.']);
        }

        return [
            'reference' => $data['reference'],
            'direction_received_date' => $received,
            'release_amount' => $data['release_amount'],
            'remit_amount' => $data['remit_amount'],
        ];
    }

    private function reversalEvidence(PayrollTerminalBenefit $benefit, TerminalBenefitAction $action, int $actorId, string $date, string $reason): array
    {
        if ($benefit->status === TerminalBenefitStatus::Approved) {
            return ['reason' => $reason];
        }
        $events = $benefit->events();
        $source = $action === TerminalBenefitAction::ReverseResolution
            ? $events->whereIn('action', [TerminalBenefitAction::Direction, TerminalBenefitAction::Expiry])->latest('benefit_version')->firstOrFail()
            : $events->where('action', TerminalBenefitAction::Post)->sole();
        if ($source->payments()->whereNull('reversal_of_id')->whereDoesntHave('reversal')->exists()) {
            throw new ConflictHttpException('Reverse the recorded payments for this journal before reversing the payable.');
        }
        $lastAccountingDate = $benefit->events()->whereNotNull('finance_journal_id')
            ->latest('business_date')->first(['business_date'])?->business_date->toDateString();
        $lastPaymentDate = $source->payments()->whereNotNull('finance_journal_id')
            ->latest('payment_date')->first(['payment_date'])?->payment_date->toDateString();
        if ($date < max($source->business_date->toDateString(), $lastAccountingDate ?? '', $lastPaymentDate ?? '')) {
            throw ValidationException::withMessages(['business_date' => 'Enter a reversal date on or after the posting and any later accounting event or payment.']);
        }

        $journalId = $source->finance_journal_id === null && ! $this->math->isPositive($benefit->assessment['gross_cash'])
            ? null
            : $this->journals->reverse($benefit, $source, $actorId, $date, $reason);

        return ['reason' => $reason, 'finance_journal_id' => $journalId];
    }
}

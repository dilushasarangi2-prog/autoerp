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

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Models\FinanceAccount;
use Modules\Payroll\Enums\TerminalBenefitAction;
use Modules\Payroll\Enums\TerminalBenefitPayable;
use Modules\Payroll\Enums\TerminalBenefitStatus;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitEvent;
use Modules\Payroll\Models\PayrollTerminalBenefitPayment;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class PayrollTerminalBenefitPaymentService
{
    public function __construct(
        private readonly PayrollTerminalBenefitJournalService $journals,
        private readonly PayrollFinancePaymentMatching $matches,
        private readonly DecimalMath $math,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    public function fundingAccounts(int $tenantId, int $workspaceId): Builder
    {
        return FinanceAccount::query()->forTenant($tenantId)
            ->where(fn (Builder $scope) => $scope->whereNull('organization_unit_id')->orWhere('organization_unit_id', $workspaceId))
            ->where('is_active', true)->where('is_posting_account', true)
            ->where(fn (Builder $type) => $type->where('is_bank_account', true)->orWhere('is_cash_account', true));
    }

    public function record(int $tenantId, int $workspaceId, int $benefitId, int $actorId, array $data): PayrollTerminalBenefit
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $benefitId, $actorId, $data): PayrollTerminalBenefit {
            $benefit = $this->lockBenefit($tenantId, $workspaceId, $benefitId, (int) $data['expected_version']);
            $payable = TerminalBenefitPayable::from($data['payable']);
            [$source, $due] = $this->sourceAndDue($benefit, $payable);
            $payments = $source->payments()->where('payable', $payable);
            $date = $data['payment_date'];
            $this->assertDate($tenantId, $workspaceId, $date, $source->business_date->toDateString(), 'Enter a payment date on or after the payable date.');

            $amount = $data['amount'];
            $this->assertSettlementFitsHistory((clone $payments)->with('financeMatch')->get(), $due, $date, $amount);
            $account = $this->fundingAccounts($tenantId, $workspaceId)
                ->whereKey($data['funding_account_id'])->sharedLock()->first();
            if (! $account instanceof FinanceAccount) {
                throw ValidationException::withMessages(['funding_account_id' => 'Select an active bank or cash account in this workspace.']);
            }
            $reference = $data['reference'];
            if ($payments->where('funding_account_id', $account->id)->where('reference', $reference)
                ->whereNull('reversal_of_id')->whereDoesntHave('reversal')->exists()) {
                throw new ConflictHttpException('This payment reference is already recorded for the payable and funding account.');
            }

            $payment = $source->payments()->create([
                'tenant_id' => $tenantId,
                'actor_id' => $actorId,
                'payable' => $payable,
                'funding_account_id' => $account->id,
                'amount' => $amount,
                'payment_date' => $date,
                'reference' => $reference,
            ]);
            $journalId = $this->journals->postPayment($benefit, $source, $payment, $due);
            $payment->forceFill(['finance_journal_id' => $journalId])->save();
            $this->advanceVersion($benefit);

            return $benefit;
        }, 3);
    }

    public function reverse(int $tenantId, int $workspaceId, int $benefitId, int $paymentId, int $actorId, array $data): PayrollTerminalBenefit
    {
        return $this->undo($tenantId, $workspaceId, $benefitId, $paymentId, $actorId, $data, false);
    }

    public function removeMatch(int $tenantId, int $workspaceId, int $benefitId, int $paymentId, int $actorId, array $data): PayrollTerminalBenefit
    {
        return $this->undo($tenantId, $workspaceId, $benefitId, $paymentId, $actorId, $data, true);
    }

    public function financeCandidates(
        PayrollTerminalBenefit $benefit,
        TerminalBenefitPayable $payable,
        string $search,
        int $perPage,
    ): LengthAwarePaginator {
        [$source, $due] = $this->sourceAndDue($benefit, $payable);
        $origin = $this->journals->payableLine($benefit, $source, $payable, $due);

        return $this->matches->candidates(
            $origin, $this->timezones->todayDateString((int) $benefit->tenant_id, (int) $benefit->organization_unit_id), $search, $perPage,
        );
    }

    public function matchPayment(int $tenantId, int $workspaceId, int $benefitId, int $actorId, array $data): PayrollTerminalBenefit
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $benefitId, $actorId, $data): PayrollTerminalBenefit {
            $benefit = $this->lockBenefit($tenantId, $workspaceId, $benefitId, (int) $data['expected_version']);
            $payable = TerminalBenefitPayable::from($data['payable']);
            [$source, $due] = $this->sourceAndDue($benefit, $payable);
            $origin = $this->journals->payableLine($benefit, $source, $payable, $due, true);
            [$debit, $funding] = $this->matches->lockCandidate(
                $origin, $this->timezones->todayDateString($tenantId, $workspaceId), (int) $data['liability_line_id'],
                isset($data['funding_line_id']) ? (int) $data['funding_line_id'] : null, $data['amount'],
            );
            $date = $debit->journalEntry->journal_date->toDateString();
            $history = $source->payments()->where('payable', $payable)->with('financeMatch')->get();
            $undone = $history->pluck('reversal_of_id')->filter()->all();
            if ($history->whereNull('reversal_of_id')->whereNotIn('id', $undone)->contains(
                fn (PayrollTerminalBenefitPayment $payment) => $payment->financeMatch !== null
                    ? (int) $payment->financeMatch->liability_line_id === (int) $debit->id
                        && (int) $payment->financeMatch->funding_line_id === (int) $funding->id
                    : (int) $payment->funding_account_id === $funding->account_id && $payment->reference === $data['reference'],
            )) {
                throw new ConflictHttpException('This debit and funding credit, or its payment reference, is already recorded for the payable.');
            }

            $this->assertSettlementFitsHistory($history, $due, $date, $data['amount']);
            $payment = $source->payments()->create([
                'tenant_id' => $tenantId,
                'actor_id' => $actorId,
                'payable' => $payable,
                'funding_account_id' => $funding->account_id,
                'amount' => $data['amount'],
                'payment_date' => $date,
                'reference' => $data['reference'],
            ]);
            $payment->financeMatch()->create([
                'tenant_id' => $tenantId,
                'journal_id' => $debit->journal_entry_id,
                'liability_line_id' => $debit->id,
                'funding_line_id' => $funding->id,
            ]);
            $this->advanceVersion($benefit);

            return $benefit;
        }, 3);
    }

    private function undo(int $tenantId, int $workspaceId, int $benefitId, int $paymentId, int $actorId, array $data, bool $unlink): PayrollTerminalBenefit
    {
        return DB::transaction(function () use ($tenantId, $workspaceId, $benefitId, $paymentId, $actorId, $data, $unlink): PayrollTerminalBenefit {
            $benefit = $this->lockBenefit($tenantId, $workspaceId, $benefitId, (int) $data['expected_version']);
            $payment = $benefit->payments()->with(['sourceEvent', 'financeMatch'])->whereKey($paymentId)->whereNull('reversal_of_id')->firstOrFail();
            if ($payment->reversal()->exists()) {
                throw new ConflictHttpException('This payment record was already corrected.');
            }
            if ($unlink !== ($payment->financeMatch !== null)) {
                throw new ConflictHttpException('Use the correction action for this payment record.');
            }

            $source = $payment->sourceEvent;
            if ($unlink) {
                $payment->financeMatch->journal()->lockForUpdate()->firstOrFail();
                $date = $this->timezones->todayDateString($tenantId, $workspaceId);
                $reversalJournalId = null;
            } else {
                $date = $data['payment_date'];
                $this->assertDate($tenantId, $workspaceId, $date, $payment->payment_date->toDateString(), 'Enter a reversal date on or after the original payment date.');
                $reversalJournalId = $this->journals->reversePayment($benefit, $payment, $actorId, $date, $data['reason']);
            }
            $source->payments()->create([
                'tenant_id' => $tenantId,
                'actor_id' => $actorId,
                'payable' => $payment->payable,
                'funding_account_id' => $payment->funding_account_id,
                'finance_journal_id' => $reversalJournalId,
                'reversal_of_id' => $payment->id,
                'amount' => $payment->amount,
                'payment_date' => $date,
                'reference' => $data['reference'],
                'reversal_reason' => $data['reason'],
            ]);
            $this->advanceVersion($benefit);

            return $benefit;
        }, 3);
    }

    private function sourceAndDue(PayrollTerminalBenefit $benefit, TerminalBenefitPayable $payable): array
    {
        $source = $this->source($benefit, $payable);
        $due = $source ? $payable->amount($benefit, $source) : '0';
        if ($source === null || ! $this->math->isPositive($due)) {
            throw ValidationException::withMessages(['payable' => 'This payable has no posted amount to settle.']);
        }

        return [$source, $due];
    }

    private function assertSettlementFitsHistory(Collection $history, string $due, string $date, string $amount): void
    {
        if (! $this->math->isPositive($amount)) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive payment amount.']);
        }
        $removed = $history->pluck('reversal_of_id')->filter()->all();
        $unmatched = $history->whereNotNull('financeMatch')->whereIn('id', $removed)->modelKeys();
        // Removing a match corrects the association. It is not a cash movement on the removal date.
        $days = $history->whereNotIn('id', $unmatched)->whereNotIn('reversal_of_id', $unmatched)
            ->groupBy(fn (PayrollTerminalBenefitPayment $payment) => $payment->payment_date->toDateString())
            ->map(fn ($payments) => $this->netAmount($payments));
        $days[$date] = $this->math->add($days[$date] ?? '0', $amount);
        $running = '0';
        foreach ($days->sortKeys() as $net) {
            $running = $this->math->add($running, $net);
            if ($this->math->compare($running, $due) > 0) {
                throw ValidationException::withMessages(['amount' => 'This payment would exceed the payable on its business date or a later payment date.']);
            }
        }
    }

    /** Calculate from the assessment's loaded events and payment history. */
    public function balances(PayrollTerminalBenefit $benefit): array
    {
        $balances = [];
        foreach (TerminalBenefitPayable::cases() as $payable) {
            $source = $this->source($benefit, $payable);
            if ($source === null) {
                continue;
            }
            $amount = $payable->amount($benefit, $source);
            if (! $this->math->isPositive($amount)) {
                continue;
            }
            $payments = $benefit->payments->where('source_event_id', $source->id)->where('payable', $payable);
            $paid = $this->netAmount($payments);
            $balances[] = [
                'payable' => $payable->value,
                'due_from' => $source->business_date->toDateString(),
                'amount' => $amount,
                'paid' => $paid,
                'outstanding' => $this->math->sub($amount, $paid, 2),
            ];
        }

        return $balances;
    }

    private function lockBenefit(int $tenantId, int $workspaceId, int $id, int $version): PayrollTerminalBenefit
    {
        $benefit = PayrollTerminalBenefit::query()->inWorkspace($tenantId, $workspaceId)
            ->whereKey($id)->lockForUpdate()->firstOrFail();
        if ($benefit->row_version !== $version) {
            throw new ConflictHttpException('The assessment changed. Refresh before trying again.');
        }

        return $benefit;
    }

    private function advanceVersion(PayrollTerminalBenefit $benefit): void
    {
        $benefit->forceFill(['row_version' => $benefit->row_version + 1])->save();
    }

    private function source(PayrollTerminalBenefit $benefit, TerminalBenefitPayable $payable): ?PayrollTerminalBenefitEvent
    {
        $benefit->loadMissing('events');

        if ($payable === TerminalBenefitPayable::Award
            && in_array($benefit->status, [TerminalBenefitStatus::Posted, TerminalBenefitStatus::Resolved], true)) {
            return $benefit->events->sole('action', TerminalBenefitAction::Post);
        }
        if ($payable !== TerminalBenefitPayable::Award && $benefit->status === TerminalBenefitStatus::Resolved) {
            return $benefit->events->whereIn('action', [TerminalBenefitAction::Direction, TerminalBenefitAction::Expiry])
                ->sortByDesc('benefit_version')->first();
        }

        return null;
    }

    /** @param iterable<PayrollTerminalBenefitPayment> $payments */
    private function netAmount(iterable $payments): string
    {
        $net = '0.00';
        foreach ($payments as $payment) {
            $net = $payment->reversal_of_id === null
                ? $this->math->add($net, $payment->amount, 2)
                : $this->math->sub($net, $payment->amount, 2);
        }

        return $net;
    }

    private function assertDate(int $tenantId, int $workspaceId, string $date, string $earliest, string $message): void
    {
        if ($date > $this->timezones->todayDateString($tenantId, $workspaceId)) {
            throw ValidationException::withMessages(['payment_date' => 'Enter a completed transaction date on or before today.']);
        }
        if ($date < $earliest) {
            throw ValidationException::withMessages(['payment_date' => $message]);
        }
    }
}

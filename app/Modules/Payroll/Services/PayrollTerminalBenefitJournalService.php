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

use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Contracts\FinancePostingInterface;
use Modules\Finance\Contracts\FinanceSourceReversalInterface;
use Modules\Finance\DTOs\CreateJournalEntryData;
use Modules\Finance\DTOs\JournalLineData;
use Modules\Finance\DTOs\PostingContext;
use Modules\Finance\DTOs\PostingLine;
use Modules\Finance\DTOs\PostingSourceData;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Enums\JournalType;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Finance\Models\FinanceJournalLine;
use Modules\Finance\Services\JournalEntryCreationService;
use Modules\Payroll\Enums\TerminalBenefitPayable;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Payroll\Models\PayrollTerminalBenefitEvent;
use Modules\Payroll\Models\PayrollTerminalBenefitPayment;
use Modules\Tenant\Models\TenantModel;

final class PayrollTerminalBenefitJournalService
{
    public const SOURCE_TYPE = 'payroll_terminal_benefit_event';

    private const PAYMENT_SOURCE_TYPE = 'payroll_terminal_benefit_payment';

    private const RETENTION_LINE = 'terminal_benefit_retention';

    public function __construct(
        private readonly FinancePostingInterface $postings,
        private readonly FinanceSourceReversalInterface $reversals,
        private readonly JournalEntryCreationService $journalDrafts,
        private readonly DecimalMath $math,
        private readonly PayrollTerminalBenefitFunding $funding,
    ) {}

    /** @param list<array{credit: FinanceJournalLine, amount: string}> $fundingAllocations */
    public function postAward(PayrollTerminalBenefit $benefit, PayrollTerminalBenefitEvent $event, array $fundingAllocations): ?int
    {
        $assessment = $benefit->assessment;
        $hasCash = $this->math->isPositive($assessment['gross_cash']);
        if (! $hasCash && $fundingAllocations === []) {
            return null;
        }

        $lines = $hasCash ? [$this->line(FinanceAccountRoleCode::SalariesExpense, debit: $assessment['gross_cash'])] : [];
        if ($this->math->isPositive($assessment['cash_after_retention'])) {
            $lines[] = $this->line(FinanceAccountRoleCode::SalariesPayable, credit: $assessment['cash_after_retention']);
        }
        if ($this->math->isPositive($assessment['retention_total'])) {
            $lines[] = $this->line(FinanceAccountRoleCode::TerminalBenefitRetention, credit: $assessment['retention_total']);
        }

        foreach ($fundingAllocations as ['credit' => $fundingCredit, 'amount' => $amount]) {
            $lines[] = new PostingLine(
                debit: $amount,
                profileKey: FinanceAccountRoleCode::TerminalBenefitFunding->value,
                dimensionCode: $fundingCredit->dimension?->code,
                sourceLineType: PayrollTerminalBenefitFunding::SOURCE_LINE,
                sourceLineId: $fundingCredit->id,
            );
        }

        $journalId = $this->post($benefit, $event, $lines, 'Employer terminal benefits');
        if ($fundingAllocations !== []) {
            $clearings = FinanceJournalEntry::query()->findOrFail($journalId)->lines()
                ->where('source_line_type', PayrollTerminalBenefitFunding::SOURCE_LINE)->get()->keyBy('source_line_id');
            foreach ($fundingAllocations as ['credit' => $fundingCredit]) {
                $clearing = $clearings->get($fundingCredit->id);
                if ($clearing === null || $clearing->account_id !== $fundingCredit->account_id || $clearing->dimension_id !== $fundingCredit->dimension_id) {
                    throw ValidationException::withMessages(['finance' => 'Use the funding receipt account and dimension in the terminal benefit posting profile.']);
                }
            }
        }

        return $journalId;
    }

    public function postResolution(
        PayrollTerminalBenefit $benefit,
        PayrollTerminalBenefitEvent $event,
        PayrollTerminalBenefitEvent $originalPosting,
    ): int {
        $lines = [$this->line(FinanceAccountRoleCode::TerminalBenefitRetention, debit: $benefit->assessment['retention_total'])];
        if ($this->math->isPositive($event->release_amount)) {
            $lines[] = $this->line(FinanceAccountRoleCode::SalariesPayable, credit: $event->release_amount);
        }
        if ($this->math->isPositive($event->remit_amount)) {
            $lines[] = $this->line(FinanceAccountRoleCode::WithholdingPayable, credit: $event->remit_amount);
        }

        $journalId = $this->post($benefit, $event, $lines, 'Terminal benefit retention resolution');
        if ($this->heldAccount($journalId) !== $this->heldAccount((int) $originalPosting->finance_journal_id)) {
            throw ValidationException::withMessages([
                'finance' => 'Restore the original terminal-benefit held account mapping for this resolution date before posting.',
            ]);
        }

        return $journalId;
    }

    public function reverse(PayrollTerminalBenefit $benefit, PayrollTerminalBenefitEvent $source, int $actorId, string $date, string $reason): int
    {
        $this->funding->lockReceiptsForAwardReversal($source->journal()->firstOrFail());

        return $this->reverseJournal($benefit, self::SOURCE_TYPE, (int) $source->id, $actorId, $date, $reason);
    }

    public function reversePayment(PayrollTerminalBenefit $benefit, PayrollTerminalBenefitPayment $payment, int $actorId, string $date, string $reason): int
    {
        return $this->reverseJournal($benefit, self::PAYMENT_SOURCE_TYPE, (int) $payment->id, $actorId, $date, $reason);
    }

    public function postPayment(
        PayrollTerminalBenefit $benefit,
        PayrollTerminalBenefitEvent $source,
        PayrollTerminalBenefitPayment $payment,
        string $payableAmount,
    ): int {
        $tenantId = (int) $benefit->tenant_id;
        $workspaceId = (int) $benefit->organization_unit_id;
        $currencyId = $this->postingCurrency($tenantId);
        $line = $this->payableLine($benefit, $source, $payment->payable, $payableAmount, true);
        if ((int) $line->journalEntry->currency_id !== $currencyId) {
            throw ValidationException::withMessages(['finance' => 'The payable and payout must use the same currency.']);
        }
        if ((int) $payment->funding_account_id === $line->account_id) {
            throw ValidationException::withMessages(['funding_account_id' => 'Select a funding account distinct from the payable account.']);
        }

        $date = $payment->payment_date->toDateString();
        try {
            $journal = $this->journalDrafts->create(new CreateJournalEntryData(
                tenantId: $tenantId,
                journalDate: $date,
                journalType: JournalType::Payment,
                organizationUnitId: $workspaceId,
                source: new PostingSourceData(self::PAYMENT_SOURCE_TYPE, (int) $payment->id, $tenantId, $workspaceId, 'payroll', $payment->reference, $date),
                description: 'Terminal benefit payment '.$benefit->assessment_reference,
                currencyId: $currencyId,
                createdBy: (int) $payment->actor_id,
                lines: [
                    new JournalLineData($line->account_id, 1, debit: $payment->amount, dimensionId: $line->dimension_id,
                        sourceLineType: 'terminal_benefit_payable', sourceLineId: (int) $line->id),
                    new JournalLineData((int) $payment->funding_account_id, 2, credit: $payment->amount, description: $payment->reference),
                ],
                sourceKey: hash('sha256', self::PAYMENT_SOURCE_TYPE.':'.$payment->id),
            ));

            return $this->postings->postJournal((int) $journal->id, (int) $payment->actor_id)->journalId;
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['finance' => $exception->getMessage()]);
        }
    }

    public function payableLine(
        PayrollTerminalBenefit $benefit,
        PayrollTerminalBenefitEvent $event,
        TerminalBenefitPayable $payable,
        string $amount,
        bool $lock = false,
    ): FinanceJournalLine {
        $original = $event->journal()->where('tenant_id', $benefit->tenant_id)->where('organization_unit_id', $benefit->organization_unit_id)
            ->where('status', JournalStatus::Posted)->where('source_module', 'payroll')->where('source_type', self::SOURCE_TYPE)
            ->where('source_id', $event->id)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        $line = $original?->lines()->where('line_number', $payable->journalLineNumber($event))->first();
        if ($line === null || $this->math->compare($line->credit, $amount) !== 0
            || ($line->source_line_type !== null && $line->source_line_type !== $payable->role()->value)) {
            throw ValidationException::withMessages(['finance' => 'Review the original posted payable journal before recording this payment.']);
        }

        return $line->setRelation('journalEntry', $original);
    }

    private function reverseJournal(PayrollTerminalBenefit $benefit, string $sourceType, int $sourceId, int $actorId, string $date, string $reason): int
    {
        try {
            return $this->reversals->reverseSource(
                tenantId: (int) $benefit->tenant_id,
                organizationUnitId: (int) $benefit->organization_unit_id,
                sourceModule: 'payroll',
                sourceType: $sourceType,
                sourceId: $sourceId,
                reversalDate: $date,
                reversedBy: $actorId,
                reason: $reason,
            )->journalId;
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['finance' => $exception->getMessage()]);
        }
    }

    /** @param list<PostingLine> $lines */
    private function post(PayrollTerminalBenefit $benefit, PayrollTerminalBenefitEvent $event, array $lines, string $description): int
    {
        $currencyId = $this->postingCurrency((int) $benefit->tenant_id);
        try {
            $journalId = $this->postings->post(new PostingContext(
                postingDate: $event->business_date->toDateString(),
                currencyId: $currencyId,
                lines: $lines,
                description: $description,
                postingProfileCode: FinancePostingProfileCode::PayrollTerminalBenefit->value,
                sourceModule: 'payroll',
                sourceType: self::SOURCE_TYPE,
                sourceId: (int) $event->id,
                sourceNumber: $benefit->assessment_reference,
                tenantId: (int) $benefit->tenant_id,
                organizationUnitId: (int) $benefit->organization_unit_id,
            ), (int) $event->actor_id)->journalId;
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['finance' => $exception->getMessage()]);
        }

        $postedLines = FinanceJournalEntry::query()->findOrFail($journalId)->lines()->get(['account_id', 'source_line_type']);
        $fundingAccounts = $postedLines->where('source_line_type', PayrollTerminalBenefitFunding::SOURCE_LINE)->pluck('account_id')->unique();
        $accounts = $postedLines->where('source_line_type', '!=', PayrollTerminalBenefitFunding::SOURCE_LINE)
            ->pluck('account_id')->merge($fundingAccounts);
        if ($accounts->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['finance' => 'Map the terminal-benefit expense, held amount, and payment roles to distinct accounts.']);
        }

        return $journalId;
    }

    private function postingCurrency(int $tenantId): int
    {
        $tenant = TenantModel::query()->with('baseCurrency')->sharedLock()->findOrFail($tenantId);
        $currency = $tenant->baseCurrency;
        if ($currency?->code !== 'LKR' || $currency->decimal_places !== 2 || ! $currency->is_active) {
            throw ValidationException::withMessages(['finance' => 'Posting Table 03 requires LKR with two decimal places as the active tenant base currency.']);
        }

        return (int) $currency->id;
    }

    private function heldAccount(int $journalId): int
    {
        return (int) FinanceJournalEntry::query()->findOrFail($journalId)->lines()
            ->where('source_line_type', self::RETENTION_LINE)->sole()->account_id;
    }

    private function line(FinanceAccountRoleCode $role, string $debit = '0', string $credit = '0'): PostingLine
    {
        return new PostingLine(
            debit: $debit,
            credit: $credit,
            profileKey: $role->value,
            sourceLineType: $role->value,
        );
    }
}

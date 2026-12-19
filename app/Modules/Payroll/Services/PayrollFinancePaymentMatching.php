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
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Enums\JournalType;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Finance\Models\FinanceJournalLine;
use Modules\Payroll\Models\PayrollApitRemittance;
use Modules\Payroll\Models\PayrollTerminalBenefitPaymentMatch;

final class PayrollFinancePaymentMatching
{
    public function __construct(private readonly DecimalMath $math) {}

    public function candidates(FinanceJournalLine $payable, string $through, string $search, int $perPage, int $scale = 2): LengthAwarePaginator
    {
        $page = $this->debits($payable, $through, $search)
            ->with(['journalEntry' => fn ($journal) => $journal->with([
                'lines' => fn ($lines) => $lines->where(fn (Builder $credit) => $this->fundingCredits($credit, $payable->account_id))
                    ->with('account:id,code,name')->orderBy('line_number'),
            ])])
            ->orderByDesc(FinanceJournalEntry::query()->select('journal_date')
                ->whereColumn('finance_journal_entries.id', 'finance_journal_lines.journal_entry_id')
                ->whereColumn('finance_journal_entries.tenant_id', 'finance_journal_lines.tenant_id'))
            ->orderByDesc('journal_entry_id')->orderBy('line_number')->paginate($perPage);

        $journalIds = $page->getCollection()->pluck('journal_entry_id')->unique();
        $allocated = $this->allocatedAmounts($payable->tenant_id, $journalIds->all());

        return $page->through(function (FinanceJournalLine $line) use ($allocated, $scale): array {
            $journal = $line->journalEntry;
            $fundingLines = $journal->lines->map(fn (FinanceJournalLine $credit): array => [
                'id' => $credit->id,
                'line_number' => $credit->line_number,
                'available' => $this->available($credit->credit, $allocated[$credit->id] ?? '0', $scale),
                'account' => $credit->account,
            ])->all();

            return [
                'id' => (int) $line->id,
                'line_number' => $line->line_number,
                'journal_number' => $journal->journal_number,
                'source_number' => $journal->source_number,
                'journal_date' => $journal->journal_date->toDateString(),
                'available' => $this->available($line->debit, $allocated[$line->id] ?? '0', $scale),
                'funding_account' => count($fundingLines) === 1 ? $fundingLines[0]['account'] : null,
                'funding_lines' => $fundingLines,
            ];
        });
    }

    /** @return array{FinanceJournalLine, FinanceJournalLine} The debit and selected funding credit, checked under the Finance reversal lock. */
    public function lockCandidate(
        FinanceJournalLine $payable,
        string $through,
        int $debitId,
        ?int $fundingLineId,
        string $amount,
        int $scale = 2,
    ): array {
        $line = $this->debits($payable, $through)->whereKey($debitId)->firstOrFail();
        $journal = $this->journals(FinanceJournalEntry::query(), $payable, $through, '')
            ->whereKey($line->journal_entry_id)->lockForUpdate()->firstOrFail();

        $fundingLines = $journal->lines()->where(fn (Builder $credit) => $this->fundingCredits($credit, $payable->account_id));
        $selected = $fundingLines->when($fundingLineId !== null, fn (Builder $credits) => $credits->whereKey($fundingLineId))->limit(2)->get();
        if ($selected->count() !== 1) {
            throw ValidationException::withMessages(['funding_line_id' => 'Select the bank or cash credit for this payment from the same Finance journal.']);
        }
        $funding = $selected->sole();

        $allocated = $this->allocatedAmounts($payable->tenant_id, [$journal->id], [$line->id, $funding->id]);
        $available = $this->available($line->debit, $allocated[$line->id] ?? '0', $scale);
        if (! $this->math->isPositive($amount) || $this->math->compare($amount, $available) > 0) {
            throw ValidationException::withMessages(['amount' => 'Enter a positive amount up to the unmatched journal debit.']);
        }
        if ($this->math->compare($amount, $this->available($funding->credit, $allocated[$funding->id] ?? '0', $scale)) > 0) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount up to the unmatched balance of the selected funding credit.']);
        }

        return [$line->setRelation('journalEntry', $journal), $funding];
    }

    /** @return array<int, string> Amounts already allocated to each debit and credit line. */
    private function allocatedAmounts(int $tenantId, array $journalIds, array $lineIds = []): array
    {
        $lines = fn (Builder $scope) => $scope->whereIn('journal_id', $journalIds)
            ->when($lineIds !== [], fn (Builder $matches) => $matches->where(
                fn (Builder $query) => $query->whereIn('liability_line_id', $lineIds)->orWhereIn('funding_line_id', $lineIds),
            ));
        $lock = $lineIds !== [];
        $terminal = $lines(PayrollTerminalBenefitPaymentMatch::query()->forTenant($tenantId));
        $matches = (clone $terminal)->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get(['liability_line_id', 'funding_line_id', 'payment_id']);
        $active = PayrollTerminalBenefitPaymentMatch::activePayments($terminal, $lock)->keyBy('id');
        $allocated = [];
        foreach ($matches as $match) {
            $payment = $active->get($match->payment_id);
            if ($payment !== null) {
                foreach ([$match->liability_line_id, $match->funding_line_id] as $lineId) {
                    $allocated[$lineId] = $this->math->add($allocated[$lineId] ?? '0', $payment->amount);
                }
            }
        }
        $regular = $lines(PayrollApitRemittance::query()->forTenant($tenantId));
        $remittances = $lock ? PayrollApitRemittance::lockActive($regular) : $regular->active()->get(['liability_line_id', 'funding_line_id', 'amount']);
        foreach ($remittances as $remittance) {
            foreach ([$remittance->liability_line_id, $remittance->funding_line_id] as $lineId) {
                $allocated[$lineId] = $this->math->add($allocated[$lineId] ?? '0', $remittance->amount);
            }
        }

        return $allocated;
    }

    private function available(string $posted, string $allocated, int $scale): string
    {
        $balance = $this->math->sub($posted, $allocated, $scale);

        return $this->math->isPositive($balance) ? $balance : $this->math->normalize('0', $scale);
    }

    private function debits(FinanceJournalLine $payable, string $through, string $search = ''): Builder
    {
        return FinanceJournalLine::query()->forTenant($payable->tenant_id)->where('account_id', $payable->account_id)
            ->where('dimension_id', $payable->dimension_id)->where('debit', '>', 0)->where('credit', 0)
            ->whereHas('journalEntry', fn (Builder $journal) => $this->journals($journal, $payable, $through, $search));
    }

    private function journals(Builder $query, FinanceJournalLine $payable, string $through, string $search): Builder
    {
        $origin = $payable->journalEntry;

        return $query->where('tenant_id', $payable->tenant_id)->where('organization_unit_id', $origin->organization_unit_id)
            ->where('currency_id', $origin->currency_id)->where('exchange_rate', '1.000000')
            ->where('status', JournalStatus::Posted)->whereNull('reversal_of_id')
            ->whereIn('journal_type', [JournalType::Payment, JournalType::General])
            ->where(fn (Builder $scope) => $scope->whereNull('source_module')->orWhere('source_module', '!=', 'payroll'))
            ->whereDate('journal_date', '>=', $origin->journal_date->toDateString())
            ->whereDate('journal_date', '<=', $through)
            ->whereHas('lines', fn (Builder $credit) => $this->fundingCredits($credit, $payable->account_id))
            ->when($search !== '', fn (Builder $filter) => $filter->where(
                fn (Builder $reference) => $reference->where('journal_number', 'like', '%'.$search.'%')
                    ->orWhere('source_number', 'like', '%'.$search.'%'),
            ));
    }

    private function fundingCredits(Builder $credit, int $payableAccountId): Builder
    {
        return $credit->where('credit', '>', 0)->where('debit', 0)->where('account_id', '!=', $payableAccountId)
            ->whereHas('account', fn (Builder $account) => $account->where(
                fn (Builder $type) => $type->where('is_cash_account', true)->orWhere('is_bank_account', true),
            ));
    }
}

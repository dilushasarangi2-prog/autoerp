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
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Enums\JournalType;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Finance\Models\FinanceJournalLine;
use Modules\Finance\Services\AccountRoleAssignmentService;
use Modules\Payroll\Models\PayrollTerminalBenefit;
use Modules\Tenant\Models\TenantModel;

final class PayrollTerminalBenefitFunding
{
    public const SOURCE_LINE = 'terminal_benefit_funding_receipt';

    public function __construct(
        private readonly DecimalMath $math,
        private readonly AccountRoleAssignmentService $assignments,
    ) {}

    public function candidates(PayrollTerminalBenefit $benefit, string $search, int $perPage): LengthAwarePaginator
    {
        $page = $this->receipts($benefit)
            ->with(['lines' => fn ($lines) => $lines->where('credit', '>', 0)->select('id', 'journal_entry_id', 'credit')])
            ->when($search !== '', fn (Builder $journal) => $journal->where(
                fn (Builder $identity) => $identity->where('journal_number', 'like', '%'.$search.'%')
                    ->orWhere('source_number', 'like', '%'.$search.'%')->orWhere('description', 'like', '%'.$search.'%'),
            ))
            ->orderByDesc('journal_date')->orderByDesc('id')
            ->paginate($perPage, ['id', 'journal_number', 'source_number', 'journal_date', 'total_credit', 'description']);

        $credits = $page->getCollection()->pluck('lines')->flatten(1);
        $capacity = $this->capacity($benefit, $credits, false);

        return $page->through(function (FinanceJournalEntry $receipt) use ($capacity): array {
            return $receipt->only(['id', 'journal_number', 'source_number', 'journal_date', 'total_credit', 'description'])
                + ['available' => $capacity[$receipt->lines->sole()->id]];
        });
    }

    /**
     * @param  array<int, string|null>  $requested  Amounts by receipt journal ID. Null uses the entire receipt.
     * @return list<array{credit: FinanceJournalLine, amount: string}>
     */
    public function lockReceipts(PayrollTerminalBenefit $benefit, array $requested, string $field): array
    {
        $receipts = $this->receipts($benefit, $field)->whereKey(array_keys($requested))->orderBy('id')->lockForUpdate()->get();
        if ($receipts->count() !== count($requested)) {
            throw ValidationException::withMessages([$field => 'Select eligible posted Finance receipts from this workspace.']);
        }
        $credits = FinanceJournalLine::query()->forTenant($benefit->tenant_id)
            ->whereIn('journal_entry_id', $receipts->modelKeys())->where('credit', '>', 0)
            ->with('dimension:id,code')->orderBy('journal_entry_id')->get();
        $allocations = $credits->map(fn (FinanceJournalLine $credit) => [
            'credit' => $credit,
            'amount' => $requested[$credit->journal_entry_id] ?? $credit->credit,
        ])->all();
        if ($this->math->compare($this->math->sum(array_column($allocations, 'amount')), $benefit->assessment['retention_shortfall']) !== 0) {
            throw ValidationException::withMessages([$field => 'The selected receipts must add up to the exact retention shortfall.']);
        }
        $capacity = $this->capacity($benefit, $credits, true);
        foreach ($allocations as ['credit' => $credit, 'amount' => $amount]) {
            if (! $this->math->isPositive($amount) || $this->math->compare($amount, $capacity[$credit->id]) > 0) {
                throw ValidationException::withMessages([$field => 'A selected amount exceeds the receipt balance available through later awards. Refresh the receipt selection.']);
            }
        }

        return $allocations;
    }

    /** @param iterable<FinanceJournalLine> $credits */
    private function capacity(PayrollTerminalBenefit $benefit, iterable $credits, bool $lock): array
    {
        $credits = collect($credits)->keyBy('id');
        if ($credits->isEmpty()) {
            return [];
        }
        $tenantId = $benefit->tenant_id;
        $usages = $this->usages($tenantId)->whereIn('source_line_id', $credits->keys())
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get(['source_line_id', 'journal_entry_id', 'debit', 'credit']);
        $journals = FinanceJournalEntry::query()->forTenant($tenantId)
            ->whereKey($usages->pluck('journal_entry_id')->unique()->all())
            ->where('source_module', 'payroll')->where('source_type', PayrollTerminalBenefitJournalService::SOURCE_TYPE)
            ->whereIn('status', [JournalStatus::Posted, JournalStatus::Reversed])
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->get(['id', 'journal_date'])->keyBy('id');

        $days = [];
        foreach ($usages as $usage) {
            $journal = $journals->get($usage->journal_entry_id);
            if ($journal !== null) {
                $date = $journal->journal_date->toDateString();
                $id = $usage->source_line_id;
                $days[$id][$date] = $this->math->add($days[$id][$date] ?? '0', $this->math->sub($usage->debit, $usage->credit));
            }
        }

        $date = $benefit->retention_date->toDateString();
        $available = [];
        foreach ($credits as $id => $credit) {
            // A new allocation consumes capacity from its retention date through all later business dates.
            $series = ($days[$id] ?? []) + [$date => '0'];
            ksort($series);
            $running = '0';
            $peak = '0';
            foreach ($series as $businessDate => $change) {
                $running = $this->math->add($running, $change);
                if ($businessDate >= $date && $this->math->compare($running, $peak) > 0) {
                    $peak = $running;
                }
            }
            $balance = $this->math->sub($credit->credit, $peak);
            $available[$id] = $this->math->isPositive($balance) ? $balance : '0.000000';
        }

        return $available;
    }

    public function lockReceiptsForAwardReversal(FinanceJournalEntry $award): void
    {
        $receiptCredits = $award->lines()->where('source_line_type', self::SOURCE_LINE)->pluck('source_line_id');
        if ($receiptCredits->isNotEmpty()) {
            $receipts = FinanceJournalEntry::query()->forTenant($award->tenant_id)
                ->whereHas('lines', fn (Builder $lines) => $lines->whereKey($receiptCredits->all()))
                ->orderBy('id')->lockForUpdate()->get(['id']);
            if ($receipts->count() !== $receiptCredits->count()) {
                throw ValidationException::withMessages(['finance' => 'Review the original funding receipts before reversing this award.']);
            }
        }
    }

    public function assertReceiptCanReverse(FinanceJournalEntry $receipt, string $reversalDate): void
    {
        if ($receipt->journal_type === JournalType::General && $receipt->isFinanceOwned()) {
            $this->assertAvailable($receipt->tenant_id, $receipt->lines->modelKeys(), $reversalDate);
        }
    }

    /** @param list<int> $receiptLines */
    private function assertAvailable(int $tenantId, array $receiptLines, string $date): void
    {
        $journalIds = $this->usages($tenantId)->whereIn('source_line_id', $receiptLines)
            ->lockForUpdate()->pluck('journal_entry_id');
        if ($this->unavailableAt(FinanceJournalEntry::query()->forTenant($tenantId)->whereKey($journalIds->all()), $date)
            ->lockForUpdate()->first(['id']) !== null) {
            throw new InvalidArgumentException('Reverse the award using this receipt before reusing or reversing the receipt. Use a date on or after the award reversal.');
        }
    }

    private function unavailableAt(Builder $journals, string $date): Builder
    {
        return $journals->where('source_module', 'payroll')->where('source_type', PayrollTerminalBenefitJournalService::SOURCE_TYPE)
            ->where('status', JournalStatus::Posted)->where(fn (Builder $state) => $state
            ->whereNull('reversal_of_id')->orWhereDate('journal_date', '>', $date));
    }

    private function usages(int $tenantId): Builder
    {
        return FinanceJournalLine::query()->forTenant($tenantId)->where('source_line_type', self::SOURCE_LINE);
    }

    private function receipts(PayrollTerminalBenefit $benefit, string $field = 'funding_journal_ids'): Builder
    {
        if (! $this->math->isPositive($benefit->assessment['retention_shortfall'])) {
            throw ValidationException::withMessages([$field => 'This assessment has no retention shortfall to fund.']);
        }
        $tenantId = (int) $benefit->tenant_id;
        $workspaceId = (int) $benefit->organization_unit_id;
        $date = $benefit->retention_date->toDateString();
        try {
            $account = $this->assignments->resolveByCode($tenantId, $workspaceId, FinanceAccountRoleCode::TerminalBenefitFunding->value, $date);
            if ($account->accountType()->value('code') !== 'LIABILITY' || $account->is_bank_account || $account->is_cash_account) {
                throw new InvalidArgumentException('Set the terminal benefit funding role to a non-cash liability account.');
            }
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }
        $currency = TenantModel::query()->findOrFail($tenantId)->baseCurrency()
            ->where('code', 'LKR')->where('decimal_places', 2)->where('is_active', true)->first();
        if ($currency === null) {
            throw ValidationException::withMessages([$field => 'The receipts and paying tenant must use LKR with two decimal places.']);
        }

        return FinanceJournalEntry::query()->forTenant($tenantId)
            ->where('organization_unit_id', $workspaceId)->where('exchange_rate', '1.000000')
            ->where(fn (Builder $currencyScope) => $currencyScope->whereNull('currency_id')->orWhere('currency_id', $currency->id))
            ->where('journal_type', JournalType::General)->where('status', JournalStatus::Posted)->whereNull('reversal_of_id')
            ->where(fn (Builder $source) => $source->whereNull('source_module')->orWhereIn('source_module', ['', FinanceJournalEntry::SOURCE_MODULE]))
            ->whereDate('journal_date', '<=', $date)
            ->has('lines', '=', 2)
            ->whereHas('lines', fn (Builder $credit) => $credit->where('account_id', $account->id)->where('credit', '>', 0)->where('debit', 0))
            ->whereHas('lines', fn (Builder $debit) => $debit->where('debit', '>', 0)->where('credit', 0)
                ->whereHas('account', fn (Builder $account) => $account->where(
                    fn (Builder $liquid) => $liquid->where('is_bank_account', true)->orWhere('is_cash_account', true),
                )));
    }
}

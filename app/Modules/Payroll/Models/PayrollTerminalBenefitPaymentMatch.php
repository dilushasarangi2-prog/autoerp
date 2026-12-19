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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Finance\Models\FinanceJournalLine;

final class PayrollTerminalBenefitPaymentMatch extends TenantOwnedModel
{
    protected $table = 'payroll_terminal_benefit_payment_matches';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();
        $retain = static function (): never {
            throw new LogicException('Finance payment match evidence must be retained.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(PayrollTerminalBenefitPayment::class, 'payment_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(FinanceJournalEntry::class, 'journal_id');
    }

    public function fundingLine(): BelongsTo
    {
        return $this->belongsTo(FinanceJournalLine::class, 'funding_line_id');
    }

    /** A locking read is required for mutations, even if the connection has an earlier snapshot. */
    public static function activePayments(Builder $matches, bool $lock = false): Collection
    {
        $ids = $matches->when($lock, fn (Builder $query) => $query->lockForUpdate())->pluck('payment_id');
        if ($ids->isEmpty()) {
            return new Collection;
        }
        $payments = PayrollTerminalBenefitPayment::query()->where(fn (Builder $scope) => $scope->whereIn('id', $ids)
            ->orWhereIn('reversal_of_id', $ids))
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())->get(['id', 'reversal_of_id', 'amount']);
        $removed = $payments->pluck('reversal_of_id')->filter()->all();

        return $payments->whereNull('reversal_of_id')->whereNotIn('id', $removed);
    }
}

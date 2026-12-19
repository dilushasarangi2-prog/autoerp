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

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Finance\Models\FinanceAccount;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Payroll\Enums\TerminalBenefitPayable;

final class PayrollTerminalBenefitPayment extends TenantOwnedModel
{
    protected $table = 'payroll_terminal_benefit_payments';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (self $payment): void {
            if ($payment->getOriginal('finance_journal_id') !== null || $payment->finance_journal_id === null
                || $payment->reversal_of_id !== null || array_keys($payment->getDirty()) !== ['finance_journal_id']) {
                throw new LogicException('Only the initial Finance journal can be linked to a terminal benefit payment.');
            }
        });

        self::deleting(static function (): never {
            throw new LogicException('Terminal benefit payment evidence must be retained.');
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'payable' => TerminalBenefitPayable::class,
            'amount' => 'decimal:2',
            'payment_date' => 'immutable_date:Y-m-d',
            'reversal_of_id' => 'integer',
        ]);
    }

    public function sourceEvent(): BelongsTo
    {
        return $this->belongsTo(PayrollTerminalBenefitEvent::class, 'source_event_id');
    }

    public function fundingAccount(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'funding_account_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(FinanceJournalEntry::class, 'finance_journal_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public function financeMatch(): HasOne
    {
        return $this->hasOne(PayrollTerminalBenefitPaymentMatch::class, 'payment_id');
    }
}

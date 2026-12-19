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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Payroll\Enums\TerminalBenefitAction;
use Modules\User\Models\UserModel;

final class PayrollTerminalBenefitEvent extends TenantOwnedModel
{
    protected $table = 'payroll_terminal_benefit_events';

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();

        $immutable = static function (): never {
            throw new LogicException('Terminal benefit events cannot be modified or deleted.');
        };
        self::updating(static function (self $event): void {
            if ($event->getOriginal('finance_journal_id') !== null || $event->finance_journal_id === null
                || array_keys($event->getDirty()) !== ['finance_journal_id']
                || ! in_array($event->action, [TerminalBenefitAction::Post, TerminalBenefitAction::Direction, TerminalBenefitAction::Expiry], true)) {
                throw new LogicException('Only the initial posting journal can be linked to a terminal benefit event.');
            }
        });
        self::deleting($immutable);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'action' => TerminalBenefitAction::class,
            'business_date' => 'immutable_date:Y-m-d',
            'direction_received_date' => 'immutable_date:Y-m-d',
            'release_amount' => 'decimal:2',
            'remit_amount' => 'decimal:2',
        ]);
    }

    public function benefit(): BelongsTo
    {
        return $this->belongsTo(PayrollTerminalBenefit::class, 'terminal_benefit_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'actor_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(FinanceJournalEntry::class, 'finance_journal_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PayrollTerminalBenefitPayment::class, 'source_event_id');
    }

    public function directionEvidence(): HasOne
    {
        return $this->hasOne(PayrollTerminalBenefitDirectionEvidence::class, 'event_id');
    }
}

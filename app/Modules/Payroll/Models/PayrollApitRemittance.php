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
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\User\Models\UserModel;

final class PayrollApitRemittance extends TenantOwnedModel
{
    protected $table = 'payroll_apit_remittances';

    protected $guarded = ['id', 'created_at'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();
        $retain = static function (): never {
            throw new LogicException('APIT remittance evidence must be retained.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'amount' => 'decimal:6',
            'removal_of_id' => 'integer',
            'remittance_date' => 'immutable_date:Y-m-d',
        ]);
    }

    public function payslip(): BelongsTo
    {
        return $this->belongsTo(PayrollPayslip::class, 'payslip_id');
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(FinanceJournalEntry::class, 'journal_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'actor_id');
    }

    public function removal(): HasOne
    {
        return $this->hasOne(self::class, 'removal_of_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('removal_of_id')->whereDoesntHave('removal');
    }

    /** Use current reads for both the original evidence and its removal during a write. */
    public static function lockActive(Builder $query): Collection
    {
        $history = $query->orderBy('id')->lockForUpdate()->get();

        return $history->whereNull('removal_of_id')->whereNotIn('id', $history->pluck('removal_of_id')->filter());
    }
}

<?php

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\User\Models\UserModel;

final class PayrollApitPaymentReview extends TenantOwnedModel
{
    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['employer_tin', 'evidence', 'withdrawal_reason'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();
        $retain = static function (): never {
            throw new LogicException('APIT payment reviews must be retained.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'payment_month' => 'immutable_date:Y-m-d',
            'row_version' => 'integer',
            'regular_paid' => 'decimal:2',
            'terminal_paid' => 'decimal:2',
            'regular_matched' => 'decimal:2',
            'terminal_matched' => 'decimal:2',
            'evidence' => 'encrypted:array',
            'withdrawal_reason' => 'encrypted',
        ]);
    }

    public function employerRevision(): BelongsTo
    {
        return $this->belongsTo(PayrollApitAnnualEmployerRevision::class, 'employer_revision_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'reviewed_by')->withTrashed();
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_id');
    }
}

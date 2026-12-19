<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\Enums\ApitEmployerEvidenceSource;
use Modules\User\Models\UserModel;

final class PayrollPayRunEmployerRevision extends TenantOwnedModel
{
    protected $table = 'payroll_pay_run_employer_revisions';

    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['employer'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();

        $retain = static function (): never {
            throw new LogicException('Posted payroll employer evidence must be retained.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'payout_date' => 'immutable_date:Y-m-d',
            'observed_on' => 'immutable_date:Y-m-d',
            'source' => ApitEmployerEvidenceSource::class,
            'row_version' => 'integer',
            'employer' => 'encrypted:array',
        ]);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'recorded_by')->withTrashed();
    }

    public function confirmedFor(string $payoutDate): bool
    {
        return $this->payout_date->toDateString() === $payoutDate
            && ($this->source === ApitEmployerEvidenceSource::Reviewed || $this->observed_on->toDateString() === $payoutDate);
    }
}

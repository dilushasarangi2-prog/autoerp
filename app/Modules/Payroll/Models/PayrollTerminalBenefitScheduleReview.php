<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployeeTaxIdentityRevision;
use Modules\User\Models\UserModel;

final class PayrollTerminalBenefitScheduleReview extends TenantOwnedModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['evidence'];

    protected static function booted(): void
    {
        parent::booted();
        $retain = static function (): never {
            throw new LogicException('Terminal benefit Schedule 02 reviews must be retained as recorded.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'service_from' => 'immutable_date:Y-m-d',
            'evidence' => 'encrypted:array',
        ]);
    }

    public function identityRevision(): BelongsTo
    {
        return $this->belongsTo(HrEmployeeTaxIdentityRevision::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'reviewed_by')->withTrashed();
    }
}

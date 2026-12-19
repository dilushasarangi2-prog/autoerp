<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\User\Models\UserModel;

final class PayrollTerminalBenefitEmployerRevision extends TenantOwnedModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['employer', 'employer_tin'];

    protected static function booted(): void
    {
        parent::booted();
        $retain = static function (): never {
            throw new LogicException('Terminal benefit employer evidence must be retained as recorded.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['row_version' => 'integer', 'employer' => 'encrypted:array']);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'recorded_by')->withTrashed();
    }
}

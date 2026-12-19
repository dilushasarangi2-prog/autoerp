<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\User\Models\UserModel;

final class HrEmployeeTaxIdentityRevision extends TenantOwnedModel
{
    protected $table = 'hr_employee_tax_identity_revisions';

    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['identity', 'withdrawal_reason'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();
        $retain = static function (): never {
            throw new LogicException('Employee tax identity revisions must be retained.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'identity' => 'encrypted:array',
            'withdrawal_reason' => 'encrypted',
        ]);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'reviewed_by')->withTrashed();
    }
}

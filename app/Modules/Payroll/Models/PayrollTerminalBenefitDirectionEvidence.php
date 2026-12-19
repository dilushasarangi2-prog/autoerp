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
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\User\Models\UserModel;

final class PayrollTerminalBenefitDirectionEvidence extends TenantOwnedModel
{
    protected $table = 'payroll_terminal_benefit_direction_evidence';

    protected $fillable = ['tenant_id', 'event_id', 'actor_id', 'issued_date'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();

        $immutable = static function (): never {
            throw new LogicException('Recorded direction issue evidence cannot be modified or deleted.');
        };
        self::updating($immutable);
        self::deleting($immutable);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['issued_date' => 'immutable_date:Y-m-d']);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'actor_id');
    }
}

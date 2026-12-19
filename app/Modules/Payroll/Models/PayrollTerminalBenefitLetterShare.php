<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;

final class PayrollTerminalBenefitLetterShare extends TenantOwnedModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'created_at'];

    protected static function booted(): void
    {
        parent::booted();
        $immutable = static fn () => throw new LogicException('Terminal benefit letter sharing records must be retained.');
        self::updating($immutable);
        self::deleting($immutable);
    }

    public function letter(): BelongsTo
    {
        return $this->belongsTo(PayrollTerminalBenefitLetter::class, 'letter_id');
    }
}

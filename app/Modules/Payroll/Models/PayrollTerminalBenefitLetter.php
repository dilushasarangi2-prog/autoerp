<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;

final class PayrollTerminalBenefitLetter extends TenantOwnedModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['evidence', 'file_key', 'file_checksum'];

    protected static function booted(): void
    {
        parent::booted();
        $immutable = static fn () => throw new LogicException('Signed terminal benefit letters must be retained as recorded.');
        self::updating($immutable);
        self::deleting($immutable);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'signed_on' => 'immutable_date:Y-m-d',
            'benefit_version' => 'integer',
            'evidence' => 'encrypted:array',
        ]);
    }

    public function benefit(): BelongsTo
    {
        return $this->belongsTo(PayrollTerminalBenefit::class, 'terminal_benefit_id');
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_id');
    }

    public function shares(): HasMany
    {
        return $this->hasMany(PayrollTerminalBenefitLetterShare::class, 'letter_id');
    }

    public function employerChanged(?PayrollTerminalBenefitEmployerRevision $revision): bool
    {
        if ($revision === null) {
            return false;
        }
        $signed = $this->evidence['employer'];
        $reviewed = $revision->employer;

        return $signed['tin'] !== $revision->employer_tin
            || $signed['name'] !== $reviewed['legal_name']
            || $signed['address'] !== $reviewed['address'];
    }
}

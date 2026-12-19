<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Payroll\DTOs\ApitEmployerYear;
use Modules\User\Models\UserModel;

final class PayrollApitAnnualEmployerRevision extends TenantOwnedModel
{
    protected $table = 'payroll_apit_annual_employer_revisions';

    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['employer_key', 'employer', 'withdrawal_reason'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();
        $retain = static function (): never {
            throw new LogicException('Annual APIT employer reviews must be retained.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'assessment_start' => 'immutable_date:Y-m-d',
            'row_version' => 'integer',
            'employer' => 'encrypted:array',
            'withdrawal_reason' => 'encrypted',
        ]);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'reviewed_by')->withTrashed();
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_id');
    }

    public function employerYear(): ApitEmployerYear
    {
        return new ApitEmployerYear($this->tenant_id, $this->organization_unit_id, $this->assessment_start->toDateString(),
            $this->employer['tin'], $this->employer['legal_name'], $this->id);
    }
}

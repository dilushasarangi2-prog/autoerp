<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployee;
use Modules\User\Models\UserModel;

final class PayrollApitCertificateEvidenceRevision extends TenantOwnedModel
{
    protected $table = 'payroll_apit_certificate_evidence_revisions';

    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['evidence', 'withdrawal_reason'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();

        $retain = static function (): never {
            throw new LogicException('APIT certificate evidence revisions must be retained.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'assessment_start' => 'immutable_date:Y-m-d',
            'row_version' => 'integer',
            'evidence' => 'encrypted:array',
            'withdrawal_reason' => 'encrypted',
        ]);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'reviewed_by')->withTrashed();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class)->withTrashed();
    }

    public function activeEvidence(): ?array
    {
        $details = $this->evidence;

        return isset($details['pay_sheet_serial']) ? $details : null;
    }
}

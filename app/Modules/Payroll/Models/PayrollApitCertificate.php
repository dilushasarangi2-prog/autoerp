<?php

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Models\HrEmployee;
use Modules\Payroll\Enums\ApitCertificateDeliveryMethod;

final class PayrollApitCertificate extends TenantOwnedModel
{
    protected $table = 'payroll_apit_certificates';

    protected $guarded = ['id', 'created_at'];

    protected $hidden = ['evidence', 'file_key', 'file_checksum', 'delivery_reference'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();

        self::updating(function (self $certificate): void {
            if ($certificate->getOriginal('delivered_on') !== null
                || $certificate->delivered_on === null || $certificate->delivered_by === null
                || $certificate->delivery_recorded_at === null || $certificate->delivery_method === null
                || $certificate->delivery_reference === null
                || $certificate->row_version !== $certificate->getOriginal('row_version') + 1
                || array_diff(array_keys($certificate->getDirty()), [
                    'delivered_on', 'delivered_by', 'delivery_recorded_at', 'delivery_method', 'delivery_reference', 'row_version',
                ]) !== []) {
                throw new LogicException('An issued APIT certificate only accepts its first delivery record.');
            }
        });
        self::deleting(static function (): never {
            throw new LogicException('Issued APIT certificates must be retained.');
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'assessment_start' => 'immutable_date:Y-m-d',
            'signed_on' => 'immutable_date:Y-m-d',
            'due_on' => 'immutable_date:Y-m-d',
            'delivered_on' => 'immutable_date:Y-m-d',
            'delivery_recorded_at' => 'immutable_datetime',
            'delivery_method' => ApitCertificateDeliveryMethod::class,
            'delivery_reference' => 'encrypted',
            'row_version' => 'integer',
            'evidence' => 'encrypted:array',
        ]);
    }

    public function replacement(): HasOne
    {
        return $this->hasOne(self::class, 'replaces_id');
    }

    public function publications(): HasMany
    {
        return $this->hasMany(PayrollApitCertificatePublication::class, 'certificate_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class)->withTrashed();
    }
}

<?php

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\Payroll\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;

final class PayrollApitCertificatePublication extends TenantOwnedModel
{
    protected $table = 'payroll_apit_certificate_publications';

    protected $guarded = ['id', 'created_at'];

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();

        self::updating(static function (self $publication): void {
            if ($publication->getOriginal('acknowledged_at') !== null || $publication->acknowledged_at === null
                || $publication->acknowledged_on === null || $publication->row_version !== $publication->getOriginal('row_version') + 1
                || array_diff(array_keys($publication->getDirty()), ['acknowledged_at', 'acknowledged_on', 'row_version']) !== []) {
                throw new LogicException('A certificate publication only accepts its first acknowledgement.');
            }
        });
        self::deleting(static function (): never {
            throw new LogicException('Certificate publications must be retained.');
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'acknowledged_at' => 'immutable_datetime',
            'acknowledged_on' => 'immutable_date:Y-m-d',
            'row_version' => 'integer',
        ]);
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(PayrollApitCertificate::class, 'certificate_id');
    }
}

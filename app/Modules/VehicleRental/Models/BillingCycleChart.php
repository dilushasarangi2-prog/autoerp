<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Modules\Core\Casts\UtcImmutableDateTime;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Enums\BillingCycleStatus;

final class BillingCycleChart extends TenantOwnedModel
{
    protected $table = 'vehicle_rental_billing_cycle_charts';

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'starts_at' => UtcImmutableDateTime::class,
            'ends_at' => UtcImmutableDateTime::class,
            'commercial_km' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'normal_ot_minutes' => 'integer',
            'double_ot_minutes' => 'integer',
            'triple_ot_minutes' => 'integer',
            'night_outs' => 'integer',
            'tolls_amount' => 'decimal:'.AgreementFields::DECIMAL_SCALE,
            'is_replacement' => 'boolean',
        ]);
    }

    public function billingCycle(): BelongsTo
    {
        return $this->belongsTo(BillingCycle::class, 'billing_cycle_id');
    }

    public function runningChart(): BelongsTo
    {
        return $this->belongsTo(RunningChart::class, 'running_chart_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id')->withTrashed();
    }

    protected static function booted(): void
    {
        parent::booted();

        $isFinalized = static function (self $chart): bool {
            $status = $chart->relationLoaded('billingCycle')
                ? $chart->billingCycle?->status
                : BillingCycle::query()->whereKey($chart->billing_cycle_id)->value('status');

            return in_array($status, [BillingCycleStatus::Finalized, BillingCycleStatus::Finalized->value], true);
        };

        self::deleting(static function (self $chart) use ($isFinalized): void {
            if ($isFinalized($chart)) {
                throw new LogicException('Charts attached to finalized billing cycles cannot be deleted.');
            }
        });

        self::updating(static function (self $chart) use ($isFinalized): void {
            if ($isFinalized($chart)) {
                throw new LogicException('Charts attached to finalized billing cycles cannot be modified.');
            }
        });
    }
}

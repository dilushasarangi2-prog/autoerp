<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Enums;

enum AgreementAdjustmentCategory: string
{
    case CommercialRebate = 'commercial_rebate';
    case DowntimeCompensation = 'downtime_compensation';
    case DamageChargeback = 'damage_chargeback';
    case TrafficFine = 'traffic_fine';
    case TollPass = 'toll_pass';
    case Parking = 'parking';
    case FuelSurcharge = 'fuel_surcharge';
    case OvertimeAdjustment = 'overtime_adjustment';
    case MileageAdjustment = 'mileage_adjustment';
    case DriverAllowance = 'driver_allowance';
    case CleaningFee = 'cleaning_fee';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CommercialRebate => 'Commercial Rebate',
            self::DowntimeCompensation => 'Downtime Compensation',
            self::DamageChargeback => 'Damage Chargeback',
            self::TrafficFine => 'Traffic Fine',
            self::TollPass => 'Toll / Highway Pass',
            self::Parking => 'Parking Fee',
            self::FuelSurcharge => 'Fuel Surcharge',
            self::OvertimeAdjustment => 'Overtime Adjustment',
            self::MileageAdjustment => 'Mileage Adjustment',
            self::DriverAllowance => 'Driver Allowance',
            self::CleaningFee => 'Cleaning Fee',
            self::Other => 'Other Adjustment',
        };
    }
}

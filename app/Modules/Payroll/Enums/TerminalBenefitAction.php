<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Enums;

enum TerminalBenefitAction: string
{
    case Approve = 'approve';
    case Cancel = 'cancel';
    case Post = 'post';
    case Direction = 'direction';
    case Expiry = 'expiry';
    case Reverse = 'reverse';
    case ReverseResolution = 'reverse_resolution';

    public function resultStatus(): TerminalBenefitStatus
    {
        return match ($this) {
            self::Approve => TerminalBenefitStatus::Approved,
            self::Cancel => TerminalBenefitStatus::Cancelled,
            self::Post, self::ReverseResolution => TerminalBenefitStatus::Posted,
            self::Direction, self::Expiry => TerminalBenefitStatus::Resolved,
            self::Reverse => TerminalBenefitStatus::Reversed,
        };
    }

    public function allows(TerminalBenefitStatus $current): bool
    {
        return match ($this) {
            self::Approve => $current === TerminalBenefitStatus::Draft,
            self::Cancel => $current === TerminalBenefitStatus::Draft,
            self::Post => $current === TerminalBenefitStatus::Approved,
            self::Direction, self::Expiry => $current === TerminalBenefitStatus::Posted,
            self::Reverse => in_array($current, [TerminalBenefitStatus::Approved, TerminalBenefitStatus::Posted], true),
            self::ReverseResolution => $current === TerminalBenefitStatus::Resolved,
        };
    }
}

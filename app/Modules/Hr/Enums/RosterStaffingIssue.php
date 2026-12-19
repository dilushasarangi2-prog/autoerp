<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Enums;

enum RosterStaffingIssue: string
{
    case CoverOutsideEmployment = 'cover_outside_employment';
    case CoverUnavailable = 'cover_unavailable';
    case AbsentOutsideEmployment = 'absent_outside_employment';
    case RequesterOutsideEmployment = 'requester_outside_employment';
    case RequesterUnavailable = 'requester_unavailable';
    case TargetOutsideEmployment = 'target_outside_employment';
    case TargetUnavailable = 'target_unavailable';
}

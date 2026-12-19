<?php

declare(strict_types=1);

namespace Modules\Payroll\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Hr\Models\HrEmployee;
use Modules\User\Constants\UserStatus;

final class PayrollTaxDocumentRecipient
{
    public function employee(int $tenant, int $recipient, bool $lock = false): ?HrEmployee
    {
        $matches = HrEmployee::query()->forTenant($tenant)->where('user_id', $recipient)
            ->whereRelation('user', 'status', UserStatus::ACTIVE)
            ->orderBy('id')->limit(2)->when($lock, static fn (Builder $employees) => $employees->lockForUpdate())->get(['id']);

        return $matches->count() === 1 ? $matches->first() : null;
    }
}

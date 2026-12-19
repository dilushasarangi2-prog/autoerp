<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Services;

use InvalidArgumentException;
use Modules\Finance\Contracts\FinanceJournalReversalGuardInterface;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Payroll\Models\PayrollApitRemittance;

final class PayrollApitRemittanceReversalGuard implements FinanceJournalReversalGuardInterface
{
    public function assertCanReverse(FinanceJournalEntry $journal, string $reversalDate): void
    {
        $history = PayrollApitRemittance::query()->forTenant($journal->tenant_id)->where('journal_id', $journal->id);
        if (PayrollApitRemittance::lockActive($history)->isNotEmpty()) {
            throw new InvalidArgumentException('Remove the APIT remittance matches in Payroll before reversing this journal.');
        }
    }
}

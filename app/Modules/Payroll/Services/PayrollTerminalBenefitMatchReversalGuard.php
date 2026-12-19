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
use Modules\Payroll\Models\PayrollTerminalBenefitPaymentMatch;

final class PayrollTerminalBenefitMatchReversalGuard implements FinanceJournalReversalGuardInterface
{
    public function __construct(private readonly PayrollTerminalBenefitFunding $funding) {}

    public function assertCanReverse(FinanceJournalEntry $journal, string $reversalDate): void
    {
        $matches = PayrollTerminalBenefitPaymentMatch::query()->forTenant((int) $journal->tenant_id)->where('journal_id', $journal->id);
        if (PayrollTerminalBenefitPaymentMatch::activePayments($matches, true)->isNotEmpty()) {
            throw new InvalidArgumentException('Remove the terminal benefit payment matches in Payroll before reversing this journal.');
        }
        $this->funding->assertReceiptCanReverse($journal, $reversalDate);
    }
}

<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Finance\Contracts;

use Modules\Finance\Models\FinanceJournalEntry;

interface FinanceJournalReversalGuardInterface
{
    public const TAG = 'finance.journal-reversal-guards';

    /** Called inside the Finance reversal transaction while the posted journal is locked. */
    public function assertCanReverse(FinanceJournalEntry $journal, string $reversalDate): void;
}

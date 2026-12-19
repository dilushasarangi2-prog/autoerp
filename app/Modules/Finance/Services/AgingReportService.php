<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Finance\Services;

use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;

final class AgingReportService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly ?TimezoneResolverInterface $timezoneResolver = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function receivables(
        int $tenantId,
        ?int $organizationUnitId,
        ?string $asOfDate = null,
    ): array {
        return $this->calculate($tenantId, $organizationUnitId, 'outbound', $asOfDate);
    }

    /**
     * @return array<string, mixed>
     */
    public function payables(
        int $tenantId,
        ?int $organizationUnitId,
        ?string $asOfDate = null,
    ): array {
        return $this->calculate($tenantId, $organizationUnitId, 'inbound', $asOfDate);
    }

    /**
     * @return array<string, mixed>
     */
    public function calculate(
        int $tenantId,
        ?int $organizationUnitId,
        string $direction,
        ?string $asOfDate = null,
    ): array {
        $resolvedDate = $asOfDate !== null && trim($asOfDate) !== ''
            ? $asOfDate
            : ($this->timezoneResolver?->todayDateString($tenantId, $organizationUnitId) ?? now()->toDateString());
        $asOf = Carbon::parse($resolvedDate)->startOfDay();
        $asOfDateStr = $asOf->toDateString();
        $buckets = [
            'current' => '0.000000',
            '1_30' => '0.000000',
            '31_60' => '0.000000',
            '61_90' => '0.000000',
            '90_plus' => '0.000000',
        ];
        $byCurrency = [];
        $rows = [];

        $paymentReversals = DB::table('finance_journal_entries as original')
            ->join('finance_journal_entries as reversal', function (JoinClause $join): void {
                $join->on('reversal.reversal_of_id', '=', 'original.id')
                    ->on('reversal.tenant_id', '=', 'original.tenant_id');
            })
            ->where('original.tenant_id', $tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('original.organization_unit_id', $organizationUnitId))
            ->where('original.source_module', 'payment')
            ->where('original.source_type', 'payment_allocation')
            ->whereNull('original.reversal_of_id')
            ->select('original.source_id as allocation_id')
            ->selectRaw('MIN(reversal.journal_date) as reversal_date')
            ->groupBy('original.source_id');

        $allocationsByInvoice = DB::table('payment_allocations as allocations')
            ->join('invoices as alloc_invoices', function (JoinClause $join): void {
                $join->on('alloc_invoices.id', '=', 'allocations.invoice_id')
                    ->on('alloc_invoices.tenant_id', '=', 'allocations.tenant_id');
            })
            ->leftJoinSub($paymentReversals, 'payment_reversals', 'payment_reversals.allocation_id', '=', 'allocations.id')
            ->where('allocations.tenant_id', $tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('alloc_invoices.organization_unit_id', $organizationUnitId))
            ->whereNull('alloc_invoices.deleted_at')
            ->whereDate('allocations.allocation_date', '<=', $asOfDateStr)
            ->where(function ($q) use ($asOfDateStr): void {
                $q->where('allocations.status', 'active')
                    ->orWhere(function ($q2) use ($asOfDateStr): void {
                        $q2->where('allocations.status', 'reversed')
                            ->where(function ($q3) use ($asOfDateStr): void {
                                $q3->where('payment_reversals.reversal_date', '>', $asOfDateStr)
                                    ->orWhere(function ($q4) use ($asOfDateStr): void {
                                        $q4->whereNull('payment_reversals.reversal_date')
                                            ->whereDate('allocations.updated_at', '>', $asOfDateStr);
                                    });
                            });
                    });
            })
            ->groupBy('allocations.invoice_id')
            ->select('allocations.invoice_id', DB::raw('SUM(allocations.allocated_amount) as total_paid'))
            ->pluck('total_paid', 'allocations.invoice_id');

        $creditsByInvoice = DB::table('invoice_credit_allocations as credits')
            ->join('invoices as target_invoices', function (JoinClause $join): void {
                $join->on('target_invoices.id', '=', 'credits.invoice_id')
                    ->on('target_invoices.tenant_id', '=', 'credits.tenant_id');
            })
            ->leftJoin('sale_returns as returns', function (JoinClause $join): void {
                $join->on('returns.id', '=', 'credits.credit_source_id')
                    ->on('returns.tenant_id', '=', 'credits.tenant_id')
                    ->where('credits.credit_source_type', '=', 'sale_return');
            })
            ->leftJoin('invoices as credit_invoices', function (JoinClause $join): void {
                $join->on('credit_invoices.id', '=', 'credits.credit_source_id')
                    ->on('credit_invoices.tenant_id', '=', 'credits.tenant_id')
                    ->where('credits.credit_source_type', '=', 'invoice');
            })
            ->where('credits.tenant_id', $tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('target_invoices.organization_unit_id', $organizationUnitId))
            ->whereNull('target_invoices.deleted_at')
            ->where(function ($query) use ($asOfDateStr): void {
                $query->whereDate('returns.return_date', '<=', $asOfDateStr)
                    ->orWhere(function ($q) use ($asOfDateStr): void {
                        $q->whereNull('returns.return_date')
                            ->whereDate('credit_invoices.invoice_date', '<=', $asOfDateStr);
                    })
                    ->orWhere(function ($q) use ($asOfDateStr): void {
                        $q->whereNull('returns.return_date')
                            ->whereNull('credit_invoices.invoice_date')
                            ->whereDate('credits.created_at', '<=', $asOfDateStr);
                    });
            })
            ->groupBy('credits.invoice_id')
            ->select('credits.invoice_id', DB::raw('SUM(credits.allocated_amount) as total_credit'))
            ->pluck('total_credit', 'credits.invoice_id');

        $adjustmentsByInvoice = DB::table('invoice_adjustment_allocations as adjustments')
            ->join('invoices', function (JoinClause $join): void {
                $join->on('invoices.id', '=', 'adjustments.invoice_id')
                    ->on('invoices.tenant_id', '=', 'adjustments.tenant_id');
            })
            ->leftJoin('invoice_adjustments as inv_adj', function (JoinClause $join): void {
                $join->on('inv_adj.id', '=', 'adjustments.invoice_adjustment_id')
                    ->on('inv_adj.tenant_id', '=', 'adjustments.tenant_id');
            })
            ->where('adjustments.tenant_id', $tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('invoices.organization_unit_id', $organizationUnitId))
            ->whereNull('invoices.deleted_at')
            ->where(function ($query) use ($asOfDateStr): void {
                $query->whereDate('inv_adj.created_at', '<=', $asOfDateStr)
                    ->orWhere(function ($q) use ($asOfDateStr): void {
                        $q->whereNull('inv_adj.created_at')
                            ->whereDate('adjustments.created_at', '<=', $asOfDateStr);
                    });
            })
            ->groupBy('adjustments.invoice_id')
            ->select('adjustments.invoice_id', DB::raw('SUM(adjustments.allocated_amount) as total_adj'))
            ->pluck('total_adj', 'adjustments.invoice_id');

        $invoiceReversals = DB::table('finance_journal_entries as original')
            ->join('finance_journal_entries as reversal', function (JoinClause $join): void {
                $join->on('reversal.reversal_of_id', '=', 'original.id')
                    ->on('reversal.tenant_id', '=', 'original.tenant_id');
            })
            ->where('original.tenant_id', $tenantId)
            ->when($organizationUnitId !== null, fn ($q) => $q->where('original.organization_unit_id', $organizationUnitId))
            ->where('original.source_module', 'invoice')
            ->where('original.source_type', 'invoice')
            ->whereNull('original.reversal_of_id')
            ->select('original.source_id as invoice_id', DB::raw('MIN(reversal.journal_date) as reversal_date'))
            ->groupBy('original.source_id')
            ->pluck('reversal_date', 'invoice_id');

        $query = DB::table('invoice_balances')
            ->join('invoices', function (JoinClause $join): void {
                $join->on('invoices.id', '=', 'invoice_balances.invoice_id')
                    ->on('invoices.tenant_id', '=', 'invoice_balances.tenant_id');
            })
            ->leftJoin('currencies', 'currencies.id', '=', 'invoices.currency_id')
            ->where('invoice_balances.tenant_id', $tenantId)
            ->whereNull('invoices.deleted_at')
            ->where('invoices.direction', $direction)
            ->whereNotIn('invoices.status', ['cancelled', 'void'])
            ->whereDate('invoices.invoice_date', '<=', $asOfDateStr)
            ->select([
                'invoice_balances.invoice_id',
                'invoice_balances.invoice_total',
                'invoice_balances.paid_amount',
                'invoice_balances.credit_allocated_amount',
                'invoice_balances.remaining_amount',
                'invoice_balances.status',
                'invoices.invoice_number',
                'invoices.invoice_date',
                'invoices.due_date',
                'invoices.party_type',
                'invoices.party_id',
                'invoices.currency_id',
                'invoices.exchange_rate',
                'currencies.code as currency_code',
                'invoices.status as invoice_status',
                'invoices.updated_at as invoice_updated_at',
            ])
            ->orderBy('invoices.due_date')
            ->orderBy('invoices.invoice_number');

        if ($organizationUnitId !== null) {
            $query->where('invoice_balances.organization_unit_id', $organizationUnitId);
        }

        foreach ($query->get() as $row) {
            if ($row->invoice_status === 'reversed') {
                $reversalDate = $invoiceReversals[$row->invoice_id]
                    ?? Carbon::parse($row->invoice_updated_at)->toDateString();
                if ($reversalDate <= $asOfDateStr) {
                    continue;
                }
            }

            $paidAmount = $this->math->normalize((string) ($allocationsByInvoice[$row->invoice_id] ?? '0.000000'));
            $creditAmount = $this->math->normalize($this->math->add(
                (string) ($creditsByInvoice[$row->invoice_id] ?? '0.000000'),
                (string) ($adjustmentsByInvoice[$row->invoice_id] ?? '0.000000'),
            ));
            $settled = $this->math->add($paidAmount, $creditAmount);
            $invoiceTotal = $this->math->normalize((string) $row->invoice_total);
            $remaining = $this->math->sub($invoiceTotal, $settled);

            if ($this->math->compare($remaining, '0.000000') <= 0) {
                continue;
            }

            $exchangeRate = $this->math->compare((string) ($row->exchange_rate ?? '1.000000'), '0.000000') > 0
                ? $this->math->normalize((string) $row->exchange_rate)
                : '1.000000';
            $baseRemaining = $this->math->mul($remaining, $exchangeRate);

            $dueDate = Carbon::parse($row->due_date ?: $row->invoice_date)->startOfDay();
            $daysOverdue = $dueDate->greaterThanOrEqualTo($asOf)
                ? 0
                : (int) $dueDate->diffInDays($asOf);
            $bucket = $this->bucket($daysOverdue);
            $buckets[$bucket] = $this->math->add($buckets[$bucket], $baseRemaining);

            $currencyKey = (string) ($row->currency_code ?: 'BASE');
            if (! isset($byCurrency[$currencyKey])) {
                $byCurrency[$currencyKey] = [
                    'currency_id' => $row->currency_id !== null ? (int) $row->currency_id : null,
                    'currency_code' => $row->currency_code !== null ? (string) $row->currency_code : null,
                    'buckets' => [
                        'current' => '0.000000',
                        '1_30' => '0.000000',
                        '31_60' => '0.000000',
                        '61_90' => '0.000000',
                        '90_plus' => '0.000000',
                    ],
                    'total' => '0.000000',
                ];
            }
            $byCurrency[$currencyKey]['buckets'][$bucket] = $this->math->add(
                $byCurrency[$currencyKey]['buckets'][$bucket],
                $remaining,
            );
            $byCurrency[$currencyKey]['total'] = $this->math->add($byCurrency[$currencyKey]['total'], $remaining);

            $rows[] = [
                'invoice_id' => (int) $row->invoice_id,
                'invoice_number' => (string) $row->invoice_number,
                'invoice_date' => Carbon::parse($row->invoice_date)->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'party_type' => $row->party_type,
                'party_id' => $row->party_id,
                'currency_id' => $row->currency_id !== null ? (int) $row->currency_id : null,
                'currency_code' => $row->currency_code !== null ? (string) $row->currency_code : null,
                'exchange_rate' => $exchangeRate,
                'invoice_total' => $invoiceTotal,
                'paid_amount' => $paidAmount,
                'credit_allocated_amount' => $creditAmount,
                'remaining_amount' => $remaining,
                'base_remaining_amount' => $baseRemaining,
                'status' => (string) $row->status,
                'days_overdue' => $daysOverdue,
                'bucket' => $bucket,
            ];
        }

        return [
            'as_of_date' => $asOf->toDateString(),
            'direction' => $direction,
            'buckets' => $buckets,
            'total' => $this->math->sum(array_values($buckets)),
            'by_currency' => array_values($byCurrency),
            'rows' => $rows,
        ];
    }

    private function bucket(int $daysOverdue): string
    {
        return match (true) {
            $daysOverdue <= 0 => 'current',
            $daysOverdue <= 30 => '1_30',
            $daysOverdue <= 60 => '31_60',
            $daysOverdue <= 90 => '61_90',
            default => '90_plus',
        };
    }
}

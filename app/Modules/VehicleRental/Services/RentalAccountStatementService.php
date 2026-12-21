<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\CustomerReportType;
use Modules\VehicleRental\Enums\OwnerReportType;
use Modules\VehicleRental\Enums\RentalBalanceStatus;

final class RentalAccountStatementService
{
    public const EXPORT_LIMIT = 5000;

    private const REVIEW_PAGE_SIZE = 50;

    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly RentalReportDocuments $documents,
        private readonly RentalCalendar $calendar,
        private readonly DecimalMath $math,
    ) {}

    public function generate(AgreementContext $context, array $params, OwnerReportType|CustomerReportType $type, bool $export = false): array
    {
        $this->authorization->assertReport($context);
        $start = $params['start_date'];
        $end = $params['end_date'];
        $customer = $type instanceof CustomerReportType;
        $partyKey = $customer ? 'customer_id' : 'supplier_id';
        $agreementKey = $customer ? 'agreement_id' : 'owner_agreement_id';
        $partyId = isset($params[$partyKey]) ? (int) $params[$partyKey] : null;
        $agreementId = isset($params[$agreementKey]) ? (int) $params[$agreementKey] : null;
        $vehicleId = isset($params['vehicle_id']) ? (int) $params['vehicle_id'] : null;
        $copy = $type === OwnerReportType::OwnerCopy || $type === CustomerReportType::Statement;
        $review = $type === OwnerReportType::BalanceReview || $type === CustomerReportType::BalanceReview;
        if ($copy) {
            $this->authorization->assert($context, $customer ? AgreementKind::Customer : AgreementKind::Owner, false);
            if ($partyId === null || $partyId < 1) {
                throw ValidationException::withMessages([$partyKey => $customer
                    ? 'Select one customer to generate a statement.'
                    : 'Select one owner to generate a statement.']);
            }
        }
        $byVehicle = ! $customer && $type !== OwnerReportType::OwnerStatement;
        $query = $this->documents->posted($context, includeReversed: true)
            ->where('direction', $customer ? InvoiceDirection::Outbound : InvoiceDirection::Inbound)
            ->where('invoice_date', '<', CarbonImmutable::parse($end)->addDay()->toDateString())
            ->when($partyId !== null, fn (Builder $bills) => $bills->where('party_id', $partyId));

        $groups = $documents = $payments = $allocations = $lines = $adjustments = $issues = [];
        foreach ($this->documents->rows($context, $query, settlementPeriod: [null, $end], withStatementEvidence: true) as $bill) {
            $vehicle = $bill['vehicle'];
            $agreement = $bill['agreement'];
            if (($agreementId !== null && ($agreement['id'] ?? null) !== $agreementId)
                || ($vehicleId !== null && ($vehicle['id'] ?? null) !== $vehicleId)) {
                continue;
            }

            $date = $bill['posting_date'] ?? $bill['invoice_date'];
            // A customer invoice may cover several vehicles. Keep the whole document on one agreement.
            $accountId = match (true) {
                $customer => $agreement['id'] ?? 'unresolved',
                $byVehicle => $vehicle['id'] ?? 'unresolved',
                default => 'all',
            };
            $key = implode('|', [$bill['party_id'], $bill['currency_code'], $accountId]);
            $code = $bill['party_code'];
            $name = $bill['party_name'];
            $label = $code && $code !== $name ? $code.' - '.$name : $name;
            $identity = [
                'currency_code' => $bill['currency_code'],
                'precision' => $bill['precision'],
            ];
            if ($customer) {
                $identity['customer_label'] = $label;
                $identity['agreement_reference'] = isset($agreement['id']) ? $agreement['reference'] : 'Agreement unresolved';
            } else {
                $identity += ['owner_name' => $name, 'owner_code' => $code, 'owner_label' => $label];
            }
            $billIdentity = $identity + [
                'vehicle_number' => $vehicle['registration_number'] ?? null,
                'agreement_reference' => $agreement['reference'] ?? null,
                'invoice_number' => $bill['invoice_number'],
            ];
            $vehicleNumber = $billIdentity['vehicle_number'] ?? 'Vehicle unresolved';
            $groups[$key] ??= $identity + [
                'vehicle_number' => ($byVehicle || $vehicleId !== null) ? $vehicleNumber : null,
                'opening' => '0',
                'bills' => '0',
                'credits' => '0',
                'reversals' => '0',
                'settlements' => '0',
                'opening_complete' => true,
                'closing_complete' => true,
                'has_activity' => false,
            ];
            $group = &$groups[$key];
            if (! $customer && ($copy || $review) && $agreementId !== null) {
                $group['agreement_filter'] = $agreement['reference'];
            }
            $amount = $bill['document_total'];
            $field = $bill['invoice_type'] === InvoiceType::Credit->value ? 'credits' : 'bills';
            if ($date <= $end) {
                $this->addMovement($group, $field, $amount, $date, $start);
            }
            if (! $review && $date >= $start && $date <= $end) {
                $entry = $billIdentity + [
                    'date' => $date, 'invoice_date' => $bill['invoice_date'],
                    'activity' => $bill['document_title'], 'amount' => $amount,
                    'supply_period' => implode(' to ', array_filter([$bill['period_start'], $bill['period_end']])),
                ];
                if ($copy) {
                    $group['entries'][] = $entry + [
                        'due_date' => $bill['due_date'],
                        'lines' => $bill['statement_lines'],
                        'adjustments' => $bill['statement_adjustments'],
                    ];
                } else {
                    $documents[] = $entry;
                    foreach ($bill['statement_lines'] as $line) {
                        $lines[] = $billIdentity + $line;
                    }
                    foreach ($bill['statement_adjustments'] as $adjustment) {
                        $adjustments[] = $billIdentity + $adjustment;
                    }
                }
            }

            if ($date <= $end && $bill['status'] === InvoiceStatus::Reversed->value && ! $this->math->isZero($amount)) {
                $reversalDate = $bill['reversal_date'];
                if ($reversalDate === null || $reversalDate < $date) {
                    $this->flag($group, $issues, $billIdentity, $date, $start, 'Invoice reversal date is missing or precedes the posting date');
                } elseif ($reversalDate <= $end) {
                    $reversalAmount = $this->math->sub('0', $amount);
                    $this->addMovement($group, 'reversals', $reversalAmount, $reversalDate, $start);
                    if (! $review && $reversalDate >= $start) {
                        $entry = $billIdentity + [
                            'date' => $reversalDate, 'invoice_date' => $bill['invoice_date'],
                            'activity' => 'Document reversal', 'amount' => $reversalAmount,
                        ];
                        if ($copy) {
                            $group['entries'][] = $entry;
                        } else {
                            $documents[] = $entry;
                        }
                    }
                }
            }

            foreach ($bill['settlements'] as $settlement) {
                $settlementDate = $settlement['date'];
                if ($settlementDate === null || $settlementDate < $bill['invoice_date']) {
                    $this->flag($group, $issues, $billIdentity, $settlement['allocation_date'], $start, 'Settlement '.$settlement['reference'].' has an unverified business date');

                    continue;
                }
                $movement = $this->math->sub('0', $settlement['amount']);
                $this->addMovement($group, 'settlements', $movement, $settlementDate, $start);
                if ($review || $settlementDate < $start) {
                    continue;
                }

                if ($copy) {
                    $receipt = $customer ? 'Receipt applied' : 'Settlement';
                    $reversal = $customer ? 'Receipt allocation reversed' : 'Settlement reversal';
                    $group['entries'][] = [
                        'date' => $settlementDate,
                        'invoice_number' => $settlement['reference'],
                        'activity' => ($settlement['activity'] === 'Allocation' ? $receipt : $reversal).' / '.$bill['invoice_number'],
                        'amount' => $movement,
                    ];

                    continue;
                }

                $paymentKey = implode('|', [$key, $settlement['payment_id'], $settlementDate, $settlement['activity']]);
                $payments[$paymentKey] ??= $identity + [
                    'date' => $settlementDate,
                    'payment_date' => $settlement['payment_date'],
                    'reference' => $settlement['reference'],
                    'activity' => $settlement['activity'],
                    'tender' => $settlement['tender'],
                    'vehicle_number' => $group['vehicle_number'],
                    'amount' => '0',
                ];
                $payments[$paymentKey]['amount'] = $this->math->add($payments[$paymentKey]['amount'], $movement);
                $allocations[] = $billIdentity + array_replace($settlement, ['amount' => $movement]);
            }
            unset($group);
        }

        $header = [
            'company_name' => TenantModel::query()->find($context->tenantId)?->name ?? config('app.name', 'AutoERP'),
            'report_title' => match ($type) {
                CustomerReportType::BalanceReview => 'Customer Balance Review',
                CustomerReportType::Statement => 'Customer Statement by Agreement',
                OwnerReportType::BalanceReview => 'Owner Balance Review',
                OwnerReportType::OwnerCopy => 'Statement of Accounts by Vehicle',
                OwnerReportType::VehicleStatement => 'Owner Statement of Accounts by Vehicle',
                default => 'Owner Statement of Accounts',
            },
            'report_type' => $type->value,
            'duration' => $start.' to '.$end,
            'start_date' => $start,
            'end_date' => $end,
            'report_date' => $this->calendar->today($context)->toDateString(),
        ];
        $balances = $this->balances($groups, $customer, $review ? ($params['balance_status'] ?? null) : null);
        if ($review || $copy) {
            return $this->accountPage($header, $balances, $params, $copy, $export);
        }

        return [
            'header' => $header,
            'balances' => $balances->all(),
            'statement_documents' => collect($documents)->sortBy(['owner_name', 'date', 'invoice_number', 'activity'])->values()->all(),
            'statement_payments' => collect($payments)->sortBy(['owner_name', 'date', 'reference', 'activity', 'vehicle_number'])->values()->all(),
            'statement_allocations' => collect($allocations)->sortBy(['owner_name', 'date', 'reference', 'activity', 'invoice_number'])->values()->all(),
            'statement_lines' => collect($lines)->sortBy(['owner_name', 'invoice_number'])->values()->all(),
            'statement_adjustments' => collect($adjustments)->sortBy(['owner_name', 'invoice_number'])->values()->all(),
            'statement_issues' => collect($issues)->sortBy(['owner_name', 'invoice_number', 'issue'])->values()->all(),
        ];
    }

    private function balances(array $groups, bool $customer, ?string $filter): Collection
    {
        $balances = [];
        foreach ($groups as $group) {
            $closing = $this->math->sum([$group['opening'], $group['bills'], $group['credits'], $group['reversals'], $group['settlements']]);
            if ($group['closing_complete'] && ! $group['has_activity'] && $this->math->isZero($closing)) {
                continue;
            }
            $group['opening'] = $group['opening_complete'] ? $group['opening'] : null;
            $status = match (true) {
                ! $group['closing_complete'] => RentalBalanceStatus::Review,
                $this->math->isPositive($closing) => $customer ? RentalBalanceStatus::Receivable : RentalBalanceStatus::Payable,
                $this->math->isNegative($closing) => RentalBalanceStatus::Credit,
                default => RentalBalanceStatus::Settled,
            };
            if ($filter !== null && $status->value !== $filter) {
                continue;
            }
            $balances[] = $group + [
                'closing' => $group['closing_complete'] ? $closing : null,
                'status' => $status->value,
            ];
        }

        $order = $customer
            ? ['customer_label', 'agreement_reference', 'currency_code']
            : ['owner_name', 'vehicle_number', 'currency_code'];

        return collect($balances)->sortBy($order)->values();
    }

    private function accountPage(array $header, Collection $balances, array $params, bool $copy, bool $export): array
    {
        $total = $balances->count();
        if ($export && $total > self::EXPORT_LIMIT) {
            throw ValidationException::withMessages(['start_date' => 'More than 5,000 balances match. Narrow your filters before exporting.']);
        }
        $pageSize = $copy ? 1 : self::REVIEW_PAGE_SIZE;
        $page = min((int) ($params['page'] ?? 1), max(1, (int) ceil($total / $pageSize)));

        return [
            'header' => $header,
            'balances' => $export ? $balances->all() : $balances->forPage($page, $pageSize)->values()->all(),
            'pagination' => $export ? null : ['page' => $page, 'per_page' => $pageSize, 'total' => $total],
            'balance_status' => $params['balance_status'] ?? null,
            'totals' => $copy ? [] : $this->reviewTotals($balances),
        ];
    }

    private function reviewTotals(Collection $balances): array
    {
        return $balances->groupBy('currency_code')->sortKeys()->map(function (Collection $accounts): array {
            $due = $accounts->whereIn('status', [RentalBalanceStatus::Payable->value, RentalBalanceStatus::Receivable->value]);

            return [
                'currency_code' => $accounts->first()['currency_code'],
                'precision' => $accounts->first()['precision'],
                'accounts' => $accounts->count(),
                'pending' => $accounts->whereNull('closing')->count(),
                'due' => $this->math->sum($due->pluck('closing')),
                'credit' => $this->math->sum($accounts->where('status', RentalBalanceStatus::Credit->value)->pluck('closing')),
            ];
        })->values()->all();
    }

    private function addMovement(array &$group, string $field, string $amount, string $date, string $start): void
    {
        $column = $date < $start ? 'opening' : $field;
        $group[$column] = $this->math->add($group[$column], $amount);
        $group['has_activity'] = $group['has_activity'] || $date >= $start;
    }

    private function flag(array &$group, array &$issues, array $identity, string $date, string $start, string $message): void
    {
        $group['closing_complete'] = false;
        $group['opening_complete'] = $group['opening_complete'] && $date >= $start;
        $issues[] = $identity + ['issue' => $message];
    }
}

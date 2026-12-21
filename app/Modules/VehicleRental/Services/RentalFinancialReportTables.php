<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Illuminate\Validation\ValidationException;
use Modules\VehicleRental\Enums\CustomerAccountGrouping;
use Modules\VehicleRental\Enums\CustomerReportType;
use Modules\VehicleRental\Enums\OwnerAccountGrouping;
use Modules\VehicleRental\Enums\OwnerReportType;
use Modules\VehicleRental\Enums\RentalBalanceStatus;

final class RentalFinancialReportTables
{
    private const COMPONENTS = [
        'base_rent' => 'Base hire', 'excess_mileage' => 'Excess km', 'overtime' => 'Overtime',
        'night_out' => 'Night-out', 'toll_pass' => 'Tolls', 'other' => 'Other',
    ];

    private const REVENUE = [
        'deductions' => 'Deductions', 'net_before_withholding' => 'Net revenue',
        'tax_amount' => 'Tax', 'withholding' => 'Withholding', 'document_total' => 'Document total',
    ];

    private const OWNER = [
        'commercial_amount' => 'Hire and charges', 'deductions' => 'Deductions', 'withholding' => 'Withholding',
        'tax_amount' => 'Tax', 'document_total' => 'Net billed', 'outstanding' => 'Current unpaid', 'unapplied_credit' => 'Unapplied credit',
    ];

    private const PROFIT = [
        'customer_revenue' => 'Net revenue', 'owner_lease_cost' => 'Owner cost', 'fuel_cost' => 'Fuel',
        'maintenance_cost' => 'Maintenance', 'toll_cost' => 'Tolls', 'other_cost' => 'Other costs',
        'total_direct_costs' => 'Direct costs', 'gross_margin' => 'Margin',
        'revenue_per_km' => 'Revenue / km', 'cost_per_km' => 'Cost / km',
    ];

    public function __construct(private readonly RentalReportDocuments $money) {}

    public function revenue(array $data): array
    {
        $listing = $data['header']['report_type'] === 'invoice_listing';
        $columns = $listing ? ['invoice_date' => 'Date', 'invoice_number' => 'Document', 'document_title' => 'Type',
            'party_name' => 'Customer', 'agreement_reference' => 'Agreement', 'vehicle_number' => 'Vehicle'] : [
                'customer_name' => 'Customer', 'agreement_reference' => 'Agreement', 'document_count' => 'Documents',
            ];
        $detail = $listing ? ['excess_mileage' => 'Excess km'] + self::REVENUE : self::COMPONENTS + self::REVENUE;

        return $data + [
            'description' => 'Posted customer documents use the invoice date. Credit notes reduce revenue. Totals use document currency.',
            'tables' => [
                $this->table('Totals by currency', $data['summary']['by_currency'], [], self::REVENUE),
                $this->table($listing ? 'Documents' : 'Revenue by agreement', $listing ? $data['invoices'] : $data['rows'], $columns, $detail),
            ],
        ];
    }

    public function customer(array $data): array
    {
        return match (CustomerReportType::from($data['header']['report_type'])) {
            CustomerReportType::Statement => $this->statementCopy($data, customer: true),
            CustomerReportType::BalanceReview => $this->balanceReview($data, customer: true),
        };
    }

    public function owner(array $data): array
    {
        $type = $data['header']['report_type'];
        if ($type === OwnerReportType::OwnerCopy->value) {
            return $this->statementCopy($data);
        }
        if ($type === OwnerReportType::BalanceReview->value) {
            return $this->balanceReview($data);
        }
        if (OwnerReportType::from($type)->isStatement()) {
            return $this->ownerStatement($data);
        }
        $identity = ['invoice_number' => 'Bill', 'owner_name' => 'Owner', 'agreement_reference' => 'Agreement', 'vehicle_number' => 'Vehicle'];
        $tables = match ($type) {
            'wht_ledger' => [$this->table('Withholding on posted bills', $data['wht_ledger'], ['date' => 'Bill date'] + $identity, ['amount' => 'Withholding'])],
            'statement_detail_1' => [
                $this->table('Net allocations by currency', $data['summary']['settlements_by_currency'], [], ['amount' => 'Net allocated']),
                $this->table('Allocated payments and reversals', $data['settlements'], ['date' => 'Business date', 'activity' => 'Activity', 'reference' => 'Payment', 'cheque_number' => 'Cheque'] + $identity, ['amount' => 'Movement']),
            ],
            'statement_detail_2' => [
                $this->table('Bill breakdown', $data['rows'], ['invoice_date' => 'Bill date'] + $identity, self::OWNER),
                $this->table('Charges by bill', $data['rows'], ['invoice_number' => 'Bill'], self::COMPONENTS),
            ],
            default => [
                $this->table('Bill totals by currency', $data['summary']['by_currency'], [], self::OWNER),
                ...($data['summary']['settlement_coverage_complete'] ? [
                    $this->table('Net allocations by currency', $data['summary']['settlements_by_currency'], [], ['amount' => 'Net allocated']),
                ] : []),
                $this->table('Totals by owner and agreement', $data['owner_totals'], ['owner_name' => 'Owner', 'agreement_reference' => 'Agreement', 'vehicle_number' => 'Vehicle'], self::OWNER),
                $this->table('Bills and credits', $data['rows'], ['invoice_date' => 'Bill date'] + $identity, self::OWNER),
            ],
        };

        $description = 'Bills and withholding use the invoice date. Settlement activity includes allocations and reversals by business date, including those on earlier bills. Current unpaid reflects today’s recorded balances for bills in the period.';
        if ($type === OwnerReportType::Summary->value && ! $data['summary']['settlement_coverage_complete']) {
            $description .= ' Net settlements require reconciliation because at least one allocation reversal has an unverified business date.';
        }

        return $data + [
            'description' => $description,
            'tables' => $tables,
        ];
    }

    private function ownerStatement(array $data): array
    {
        $identity = ['owner_label' => 'Owner / Code', 'vehicle_number' => 'Vehicle'];
        $bill = ['invoice_number' => 'Document'] + $identity + ['agreement_reference' => 'Agreement'];
        $payment = ['date' => 'Business date', 'reference' => 'Voucher', 'activity' => 'Activity'];
        $tables = [
            $this->table('Owner account balances', $data['balances'], $identity, [
                'opening' => 'Balance brought forward', 'bills' => 'Bills and debits',
                'credits' => 'Credits and deductions', 'reversals' => 'Document reversals',
                'settlements' => 'Net settlements', 'closing' => 'Closing balance',
            ], ['status' => 'Balance status']),
            $this->table('Rental bills, credits and deductions', $data['statement_documents'], [
                'date' => 'Business date', 'invoice_date' => 'Document date',
            ] + $bill + ['activity' => 'Type', 'supply_period' => 'Supply period'], ['amount' => 'Movement']),
            $this->table('Settlement vouchers', $data['statement_payments'], $payment
                + ['payment_date' => 'Payment date'] + $identity + ['tender' => 'Tender and reference'], ['amount' => 'Applied movement']),
            $this->table('Voucher allocations by bill', $data['statement_allocations'], $payment + $bill, ['amount' => 'Movement']),
        ];
        if ($data['header']['report_type'] === OwnerReportType::VehicleStatement->value) {
            $tables[] = $this->table('Recorded bill lines', $data['statement_lines'], $bill + ['description' => 'Charge'], [
                'quantity' => 'Quantity', 'unit_rate' => 'Unit rate', 'line_total' => 'Line total',
            ]);
        }
        if ($data['statement_adjustments'] !== []) {
            $tables[] = $this->table('Recorded document adjustments', $data['statement_adjustments'], $bill + [
                'type' => 'Type', 'name' => 'Adjustment', 'description' => 'Description',
            ], ['amount' => 'Effect on document total']);
        }
        if ($data['statement_issues'] !== []) {
            $tables[] = $this->table('Evidence needing reconciliation', $data['statement_issues'], $bill, [], ['issue' => 'Reason']);
        }

        return $data + [
            'description' => 'Opening balances include activity before the period. Bills and credits use posting dates where recorded. Settlements use allocation and reversal dates. Voucher amounts show allocations to the selected rental documents in their document currency. Unverified dates leave affected balances blank.',
            'tables' => $tables,
        ];
    }

    private function balanceReview(array $data, bool $customer = false): array
    {
        $combined = $this->isCombined($data['header']);
        $status = $data['balance_status'] ?? 'All balances';
        $due = $customer ? 'Receivables' : 'Payables';
        $description = "{$status}. Totals cover all matching pages. {$due} and credits are shown separately by currency. Balances needing reconciliation are excluded from both amounts.";
        if ($customer) {
            $identity = ['customer_label' => 'Customer / Code'];
            if (! $combined || isset($data['balances'][0]['agreement_reference'])) {
                $identity['agreement_reference'] = 'Agreement';
            }
            $title = $combined ? 'Balances by customer' : 'Balances by customer and agreement';
            $charges = ['bills' => 'Net invoices and debits'];
            if ($combined) {
                $description .= ' Each customer has one balance per currency across the selected agreements.';
            }
            if ($data['header']['carried_only'] ?? false) {
                $description .= ' Only verified balances brought forward with no period activity are included.';
            }
            $description .= ' Only receipts applied to rental invoices reduce the balance. Unapplied advances and deposits are excluded.';
        } else {
            $identity = ['owner_label' => 'Owner / Code'];
            if (! $combined || isset($data['balances'][0]['vehicle_number'])) {
                $identity['vehicle_number'] = 'Vehicle';
            }
            if (isset($data['balances'][0]['agreement_filter'])) {
                $identity['agreement_filter'] = 'Agreement';
            }
            $title = $combined ? 'Balances by owner' : 'Balances by owner and vehicle';
            $charges = $combined
                ? ['charges' => 'Charges', 'deductions' => 'Deductions', 'withholding' => 'Withholding']
                : ['bills' => 'Net bills and debits'];
            if ($combined) {
                $description .= ' Each owner has one balance per currency across the selected vehicles. Charges include ordinary tax before document deductions and withholding.';
            }
        }

        return [
            'header' => $data['header'],
            'description' => $description,
            'tables' => [
                $this->table('Totals by currency', $data['totals'], ['accounts' => 'Accounts', 'pending' => 'Needs reconciliation'],
                    ['due' => $customer ? 'Known receivables' : 'Known payables', 'credit' => 'Net credits']),
                $this->table($title, $data['balances'], $identity, ['opening' => 'Balance brought forward'] + $charges + [
                    'credits' => 'Credit notes', 'reversals' => 'Document reversals',
                    'settlements' => $customer ? 'Applied receipts, net' : 'Net settlements', 'closing' => 'Closing balance',
                ], ['status' => 'Balance status']),
            ],
            'pagination' => $data['pagination'],
        ];
    }

    private function isCombined(array $header): bool
    {
        return in_array($header['group_by'] ?? null, [CustomerAccountGrouping::Customer->value, OwnerAccountGrouping::Owner->value], true);
    }

    private function statementCopy(array $data, bool $customer = false): array
    {
        $header = $data['header'];
        $combined = $this->isCombined($header);
        $tables = [];
        $rowCount = 0;
        foreach ($data['balances'] as $account) {
            $amount = fn (?string $value): string => $this->money->display($value, $account['precision'], grouped: true) ?? 'Pending';
            $rows = $combined
                ? $this->combinedRows($account, $header, $amount, $customer)
                : $this->itemizedRows($account, $header, $amount, $customer);
            $rowCount += count($rows);
            if ($rowCount > RentalAccountStatementService::EXPORT_LIMIT) {
                throw ValidationException::withMessages(['start_date' => 'The statement exceeds 5,000 rows. Narrow the filters or select a shorter period.']);
            }
            $tables[] = [
                'title' => $customer
                    ? implode(' / ', array_filter([$account['customer_label'], $account['agreement_reference'] ?? null, $account['currency_code']]))
                    : implode(' / ', array_filter([$account['owner_label'], $account['vehicle_number'], $account['agreement_filter'] ?? null, $account['currency_code']])),
                'columns' => $combined
                    ? ['Date', 'Reference', $customer ? 'Agreement' : 'Vehicle', 'Description', 'Detail', 'Amount']
                    : ['Date', 'Reference', 'Description', 'Units', 'Rate', 'Detail', 'Amount'],
                'numeric' => $combined ? [false, false, false, false, true, true] : [false, false, false, true, true, true, true],
                'rows' => $rows,
            ];
        }

        $description = match (true) {
            $combined && $customer => 'Amount shows section totals. Invoices include recorded discounts and tax. Receipts show only amounts applied to the selected invoices. Unapplied advances and deposits are excluded.',
            $combined => 'Amount shows section totals. Charges include ordinary tax. Bills and deductions use the posting date when available. Settlements include only amounts applied to selected bills. Credit notes and reversals are shown net.',
            default => 'Only the Amount column changes the balance. Detail shows the recorded charges and deductions included in each document. '
                .($customer ? 'Receipts show only the amount applied to each invoice. Unapplied advances and deposits are excluded.'
                    : 'Settlements show the amount applied to each bill.'),
        };

        return [
            'header' => $header,
            'description' => $description,
            'combined' => $combined,
            'tables' => $tables ?: [['title' => 'No matching activity or balance', 'columns' => [], 'numeric' => [], 'rows' => []]],
            'pagination' => $data['pagination'],
        ];
    }

    private function combinedRows(array $account, array $header, callable $amount, bool $customer): array
    {
        $rows = [[$header['start_date'], '', '', 'Balance brought forward', '', $amount($account['opening'])]];
        $sections = $customer ? [
            'bills' => 'Net invoices and debits',
            'credits' => 'Credit notes',
            'settlements' => 'Applied receipts, net',
            'reversals' => 'Document reversals',
        ] : [
            'charges' => 'Rental and other charges',
            'settlements' => 'Net settlements',
            'reductions' => 'Deductions, withholding and credits',
            'reversals' => 'Document reversals',
        ];
        foreach ($sections as $key => $title) {
            if (empty($account['sections'][$key])) {
                continue;
            }
            foreach (collect($account['sections'][$key])->sortBy(['date', 'invoice_number']) as $entry) {
                $reference = $customer ? ($entry['agreement_reference'] ?? null) : ($entry['vehicle_number'] ?? null);
                $targets = $entry['targets'] ?? [];
                if ($targets !== [] && ! array_key_exists('unresolved', $targets)) {
                    $reference = count($targets) === 1 ? reset($targets) : count($targets).($customer ? ' agreements' : ' vehicles');
                }
                $reference ??= $customer ? 'Agreement unresolved' : 'Vehicle unresolved';
                $description = $customer ? $this->customerActivity($entry) : $entry['activity'];
                $rows[] = [$entry['date'], $entry['invoice_number'], $reference, $description, $amount($entry['amount']), ''];
            }
            $rows[] = ['', '', '', $title, '', $amount($account[$key])];
        }
        $rows[] = [$header['end_date'], '', '', $this->closingLabel($account), '', $amount($account['closing'])];

        return $rows;
    }

    private function customerActivity(array $entry): string
    {
        return implode(' / ', array_filter([
            $entry['activity'], $entry['vehicle_number'] ?? null, $entry['supply_period'] ?? null,
            isset($entry['due_date']) ? 'Due '.$entry['due_date'] : null,
        ]));
    }

    private function closingLabel(array $account): string
    {
        $status = $account['status'] === RentalBalanceStatus::Receivable->value ? 'Amount outstanding' : $account['status'];

        return 'Closing balance / '.$status;
    }

    private function itemizedRows(array $account, array $header, callable $amount, bool $customer): array
    {
        $rows = [[$header['start_date'], '', 'Balance brought forward', '', '', '', $amount($account['opening'])]];
        foreach (collect($account['entries'] ?? [])->sortBy(['date', 'invoice_number']) as $entry) {
            $description = $customer ? $this->customerActivity($entry) : implode(' / ', array_filter([
                $entry['activity'], $entry['agreement_reference'] ?? null, $entry['supply_period'] ?? null,
            ]));
            $rows[] = [$entry['date'], $entry['invoice_number'], $description, '', '', '', $amount($entry['amount'])];
            foreach ($entry['lines'] ?? [] as $line) {
                $quantity = trim($this->money->display($line['quantity'], 0).' '.$line['unit']);
                $rows[] = ['', '', $line['description'], $quantity, $amount($line['unit_rate']), $amount($line['line_total']), ''];
            }
            foreach ($entry['adjustments'] ?? [] as $adjustment) {
                $rows[] = ['', '', $adjustment['name'] ?: $adjustment['type'], '', '', $amount($adjustment['amount']), ''];
            }
        }
        $rows[] = [$header['end_date'], '', $this->closingLabel($account), '', '', '', $amount($account['closing'])];

        return $rows;
    }

    public function profitability(array $data): array
    {
        $rows = [];
        foreach ($data['rows'] as $vehicle) {
            $identity = [
                'vehicle_number' => $vehicle['vehicle_number'],
                'ownership_type' => $vehicle['ownership_type'],
                'distance_km' => $vehicle['distance_km'],
            ];
            foreach ($vehicle['by_currency'] ?: [['currency_code' => '', 'precision' => 2]] as $bucket) {
                $rows[] = $identity + $bucket;
            }
        }

        return $data + [
            'description' => 'Revenue and owner cost come from posted documents before withholding and excluding invoice tax. Direct expenses use approved gross amounts. Distance uses finalized commercial kilometres or odometer movement when commercial distance is missing. Customer and combined charts take precedence over overlapping owner charts. Amounts without a unique vehicle in this workspace appear under unattributed amounts.',
            'tables' => [
                $this->table('Fleet totals by currency', $data['summary']['by_currency'], [], self::PROFIT, ['margin_percentage' => 'Margin %']),
                $this->table('Unattributed amounts', $data['summary']['unattributed_by_currency'], [], ['customer_revenue' => 'Net revenue', 'owner_lease_cost' => 'Owner cost']),
                $this->table('Vehicle results', $rows, ['vehicle_number' => 'Vehicle', 'ownership_type' => 'Ownership', 'distance_km' => 'Distance (km)'], self::PROFIT, ['margin_percentage' => 'Margin %']),
            ],
        ];
    }

    public function reconciliation(array $data): array
    {
        $side = match ($data['filters']['direction']) {
            'outbound' => 'customer receivables',
            'inbound' => 'owner payables',
            default => 'customer receivables and owner payables',
        };
        $scope = $data['filters']['exceptions_only'] ? 'Exceptions only' : 'All posted documents';
        $summary = $data['summary'];
        $rows = [];
        foreach ($data['rows'] as $row) {
            $row['agreement_reference'] = $row['agreement']['reference'] ?? null;
            $row['party_side'] = $row['direction'] === 'outbound' ? 'Customer' : 'Owner';
            $row['source_references'] = implode(', ', array_map(fn ($source) => $source['reference'] ?: str_replace('_', ' ', $source['type']), $row['sources']));
            $row['journal_references'] = implode(', ', array_column($row['journals'], 'reference'));
            $row['payment_references'] = implode(', ', array_unique(array_column($row['settlements'], 'reference')));
            $row['result'] = $row['issues'] === [] ? 'Matched' : implode('. ', $row['issues']);
            $rows[] = $row;
        }

        return $data + [
            'description' => "{$scope} for {$side} by invoice date. Reviewed {$summary['outbound']} customer and {$summary['inbound']} owner documents and found {$summary['exceptions']} with discrepancies.",
            'tables' => [
                $this->table('Reconciliation results', $rows, [
                    'invoice_date' => 'Date', 'invoice_number' => 'Document', 'party_side' => 'Side',
                    'agreement_reference' => 'Agreement', 'source_references' => 'Sources',
                    'payment_references' => 'Payments', 'journal_references' => 'Journals',
                ], [
                    'document_total' => 'Document total', 'paid_amount' => 'Paid',
                    'credit_amount' => 'Credits applied', 'outstanding' => 'Remaining', 'gl_control_amount' => 'GL control',
                ], ['result' => 'Result']),
            ],
        ];
    }

    private function table(string $title, array $rows, array $columns, array $amounts, array $trailing = []): array
    {
        $allColumns = $columns + ['currency_code' => 'Currency'] + $amounts + $trailing;

        return [
            'title' => $title,
            'columns' => array_values($allColumns),
            'numeric' => array_map(fn (string $key): bool => isset($amounts[$key]), array_keys($allColumns)),
            'rows' => array_map(fn (array $row): array => array_map(function (string $key) use ($amounts, $row): string {
                $value = $row[$key] ?? null;
                if ($value === null || $value === '') {
                    return "\u{2014}";
                }

                return isset($amounts[$key]) ? $this->money->display($value, $row['precision']) : (string) $value;
            }, array_keys($allColumns)), $rows),
        ];
    }
}

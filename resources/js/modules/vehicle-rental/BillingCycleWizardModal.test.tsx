/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { BillingCycleWizardModal } from './BillingCycleWizardModal';
import { AgreementKind, AgreementStatus, DriverMode, RentalBasis, TERM_LABELS, type Agreement, type TermKey } from './agreements';
import * as agreementApi from './agreementApi';

vi.mock('./agreementApi', () => ({
    createBillingCycle: vi.fn(),
    getBillingCycle: vi.fn(),
    getEligibleCycleCharts: vi.fn(),
    attachCycleCharts: vi.fn(),
    cancelBillingCycle: vi.fn(),
    getAgreement: vi.fn(),
    searchCustomerAgreements: vi.fn(),
    addCycleItem: vi.fn(),
    removeCycleItem: vi.fn(),
    previewCycleFinal: vi.fn(),
    finalizeBillingCycle: vi.fn(),
    getBillingCycleExportUrl: vi.fn((id: number, format: string) => `/api/v1/vehicle-rental/billing-cycles/${id}/export/${format}`),
    listAgreementAdjustments: vi.fn().mockResolvedValue({ data: [] }),
    createAgreementAdjustment: vi.fn(),
    voidAgreementAdjustment: vi.fn(),
}));

const mockAgreement: Agreement = {
    id: 10,
    reference: 'AG-CUST-2026-001',
    row_version: 1,
    status: AgreementStatus.Active,
    basis: RentalBasis.Monthly,
    driver_mode: DriverMode.WithDriver,
    party: { id: 1, name: 'Apex Commercial' },
    currency: { id: 1, name: 'US Dollar', code: 'USD' },
    agreed_on: '2026-09-01',
    executing_on: null,
    starts_on: '2026-09-01',
    ends_on: '2026-09-30',
    notes: null,
    terms: Object.fromEntries(Object.keys(TERM_LABELS).map(key => [key, null])) as Record<TermKey, string | null>,
};

const mockExistingCycle: agreementApi.BillingCycle = {
    id: 25,
    cycle_number: 'BC-202609-0001',
    customer_agreement_id: 10,
    period_from: '2026-09-01',
    period_until: '2026-09-30',
    status: 'stage1_generated',
    billing_mode: 'monthly',
    finalization_mode: 'supplementary',
    base_rent_amount: '45000.000000',
    excess_km_amount: '0.000000',
    overtime_amount: '0.000000',
    night_out_amount: '0.000000',
    tolls_amount: '0.000000',
    additions_amount: '0.000000',
    deductions_amount: '0.000000',
    net_subtotal: '45000.000000',
    tax_amount: '0.000000',
    total_billed_amount: '45000.000000',
    total_paid_amount: '0.000000',
    row_version: 1,
    initial_invoice: {
        id: 77,
        invoice_number: 'INV-2026-0077',
        grand_total: '45000.000000',
        status: 'issued',
    },
    final_invoice: null,
    supplementary_invoice: null,
    charts: [],
    items: [],
};

describe('BillingCycleWizardModal', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('renders the initial cycle creation form and calls createBillingCycle on submit', async () => {
        const viCreate = vi.mocked(agreementApi.createBillingCycle).mockResolvedValue({
            ...mockExistingCycle,
        });

        render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={null}
            />,
        );

        expect(screen.getByText(/New Billing Cycle for AG-CUST-2026-001/i)).toBeInTheDocument();
        expect(screen.getByText(/Issue Initial Base Rent Invoice \(Stage 1\) Immediately/i)).toBeInTheDocument();

        const submitBtn = screen.getByRole('button', { name: /Initialize Billing Cycle/i });
        fireEvent.click(submitBtn);

        await waitFor(() => {
            expect(viCreate).toHaveBeenCalledWith(
                AgreementKind.Customer,
                10,
                expect.objectContaining({
                    billing_mode: 'without_running_chart',
                    finalization_mode: 'supplementary_invoice',
                    issue_initial_invoice: true,
                }),
            );
        });
    });

    it('starts a complete customer invoice with finalized chart selection and no advance draft', async () => {
        const cycle = {
            ...mockExistingCycle,
            status: 'draft',
            billing_mode: 'with_running_chart',
            finalization_mode: 'consolidated_revision',
            initial_invoice: null,
        };
        const chart: agreementApi.EligibleRunningChart = {
            id: 31, reference: 'RC-031', starts_at: '2026-09-10T08:00:00Z', ends_at: '2026-09-10T12:00:00Z',
            commercial_km: '150', normal_ot_minutes: 20, double_ot_minutes: 0, night_outs: 0,
            driver_name: 'Rental driver', driver_reference: 'DRV-01', vehicle_number: 'RV-001', vehicle_label: 'RV-001',
            is_replacement: false, is_attached: false, is_already_finalized: false, billing_blocker: null,
        };
        vi.mocked(agreementApi.createBillingCycle).mockResolvedValue(cycle);
        vi.mocked(agreementApi.getEligibleCycleCharts).mockResolvedValue([
            chart,
            { ...chart, id: 32, reference: 'RC-032', is_already_finalized: true, billing_blocker: 'Billed in another cycle' },
            { ...chart, id: 33, reference: 'RC-033', billing_blocker: 'Usage billed separately' },
        ]);

        render(
            <BillingCycleWizardModal open onClose={vi.fn()} kind={AgreementKind.Customer} agreement={mockAgreement} startWithCompleteInvoice />,
        );
        fireEvent.click(screen.getByRole('button', { name: /Initialize Billing Cycle/i }));

        expect(await screen.findByRole('button', { name: 'Save Chart Selection (1)' })).toBeInTheDocument();
        expect(screen.getByRole('checkbox', { name: 'Select chart RC-031' })).toBeChecked();
        expect(screen.getByRole('checkbox', { name: 'Select chart RC-032' })).toBeDisabled();
        expect(screen.getByRole('checkbox', { name: 'Select chart RC-033' })).toBeDisabled();
        expect(screen.getByText('Usage billed separately')).toBeVisible();
        expect(agreementApi.createBillingCycle).toHaveBeenCalledWith(AgreementKind.Customer, mockAgreement.id, expect.objectContaining({
            billing_mode: 'without_running_chart',
            finalization_mode: 'consolidated_revision',
            issue_initial_invoice: false,
        }));
        expect(agreementApi.getEligibleCycleCharts).toHaveBeenCalledWith(cycle.id);
        expect(agreementApi.attachCycleCharts).not.toHaveBeenCalled();
    });

    it('recalculates excluded charges before finalizing the reviewed cycle', async () => {
        const review = {
            cycle_id: 25,
            cycle_number: 'BC-202609-0001',
            status: 'stage1_generated',
            period_from: '2026-09-01',
            period_until: '2026-09-30',
            billing_mode: 'monthly',
            finalization_mode: 'supplementary',
            base_rent_amount: '45000.000000',
            excess_km_amount: '5000.000000',
            overtime_amount: '2000.000000',
            night_out_amount: '1000.000000',
            tolls_amount: '500.000000',
            additions_amount: '8500.000000',
            deductions_amount: '0.000000',
            net_subtotal: '53500.000000',
            tax_amount: '0.000000',
            total_billed_amount: '53500.000000',
            initial_invoice: {
                id: 77,
                invoice_number: 'INV-2026-0077',
                grand_total: '45000.000000',
                paid_total: '0.000000',
                balance_due: '45000.000000',
            },
            gross_delta_amount: '8500.000000',
            charts_count: 1,
            items_count: 0,
            preview_token: 'a'.repeat(64),
            review_lines: [{
                key: 'b'.repeat(64), label: 'Excess mileage', formula: '100 km × 50/km',
                generated_amount: '5000', amount: '5000', reason: null, can_exclude: true, can_override: true, deduction: false,
            }],
        };
        vi.mocked(agreementApi.previewCycleFinal).mockResolvedValueOnce(review).mockResolvedValueOnce({
            ...review,
            preview_token: 'c'.repeat(64),
            document_preview_token: 'd'.repeat(64),
            document_preview: {
                kind: 'sales', invoice_date: '2026-09-30', due_date: null, charges: '3500',
                line_allowances: '0', included_tax: '0', subtotal_before_tax: '3500', ordinary_tax: '350',
                withholding: '0', grand_total: '3850', lines: [],
            },
            net_subtotal: '48500.000000',
            review_lines: [{ ...review.review_lines[0], amount: null, reason: 'Allowance confirmed' }],
        });
        vi.mocked(agreementApi.finalizeBillingCycle).mockResolvedValue({ ...mockExistingCycle, status: 'finalized' });

        render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={mockExistingCycle}
            />,
        );

        expect(screen.getByText(/Billing Cycle BC-202609-0001/i)).toBeInTheDocument();
        expect(screen.getByText(/INV-2026-0077/i)).toBeInTheDocument();

        // Switch to items tab
        const itemsTab = screen.getByRole('tab', { name: /Additions & Deductions/i });
        fireEvent.click(itemsTab);
        expect(screen.getByText(/Add Line Item Adjustment/i)).toBeInTheDocument();

        // Switch to finalize tab
        const finalizeTab = screen.getByRole('tab', { name: /Finalize/i });
        fireEvent.click(finalizeTab);

        await waitFor(() => {
            expect(screen.getByText(/Final Financial Breakdown Preview/i)).toBeInTheDocument();
            expect(screen.getByText(/Delta to Settle/i)).toBeInTheDocument();
        });
        fireEvent.click(screen.getByRole('checkbox', { name: 'Include Excess mileage' }));
        fireEvent.change(screen.getByLabelText('Reason for excluding Excess mileage'), { target: { value: 'Allowance confirmed' } });
        fireEvent.click(screen.getByRole('button', { name: 'Review selected items' }));
        const choices = [{ key: 'b'.repeat(64), amount: null, reason: 'Allowance confirmed' }];
        expect(agreementApi.previewCycleFinal).toHaveBeenLastCalledWith(25, choices, expect.objectContaining({
            finalization_mode: 'supplementary', invoice_date: expect.any(String),
        }));
        expect(agreementApi.finalizeBillingCycle).not.toHaveBeenCalled();
        expect(await screen.findByRole('region', { name: 'Customer Rental Invoice preview' })).toBeInTheDocument();
        fireEvent.click(await screen.findByRole('button', { name: /Finalize Cycle & Issue Document/ }));
        await waitFor(() => {
            expect(agreementApi.finalizeBillingCycle).toHaveBeenCalledWith(25, expect.objectContaining({
                preview_token: 'c'.repeat(64), document_preview_token: 'd'.repeat(64), line_choices: choices,
            }), 1);
        });
        expect(await screen.findByText('Billing Cycle Finalized')).toBeInTheDocument();
    });

    it('loads authorized queued adjustments for the agreement and displays them in the consolidated wizard', async () => {
        vi.mocked(agreementApi.listAgreementAdjustments).mockResolvedValueOnce({
            data: [{
                id: 71,
                row_version: 1,
                reference: 'ADJ-00071',
                customer_agreement_id: 10,
                adjustment_type: 'credit_note',
                adjustment_type_label: 'Credit Note',
                category: 'downtime_compensation',
                category_label: 'Downtime Compensation',
                status: 'authorized',
                amount: '2500.000000',
                original_amount: '2500.000000',
                tax_amount: '0.000000',
                reason: 'Workshop downtime credit',
            }],
            meta: { current_page: 1, last_page: 1, per_page: 50, total: 1, from: 1, to: 1 },
        });

        render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                startWithCompleteInvoice
            />,
        );

        await waitFor(() => {
            expect(agreementApi.listAgreementAdjustments).toHaveBeenCalledWith({
                agreement_id: 10,
                kind: 'customer',
                status: 'authorized',
                per_page: 50,
            });
        });

        expect(await screen.findByText(/1 pending queued adjustment will be included automatically/i)).toBeInTheDocument();
    });

    it('cancels a draft cycle from Step 2 and resets cleanly across close and reopen', async () => {
        const draftCycle: agreementApi.BillingCycle = {
            ...mockExistingCycle,
            status: 'draft',
            billing_mode: 'with_running_chart',
            initial_invoice: null,
        };
        vi.mocked(agreementApi.getEligibleCycleCharts).mockResolvedValue([]);
        vi.mocked(agreementApi.cancelBillingCycle).mockResolvedValue({ ...draftCycle, status: 'cancelled' });

        const { rerender } = render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={draftCycle}
            />,
        );

        expect(screen.getByText('With Running Charts')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('tab', { name: /Running Charts/i }));
        await waitFor(() => expect(agreementApi.getEligibleCycleCharts).toHaveBeenCalledWith(25));

        fireEvent.click(screen.getAllByRole('button', { name: 'Cancel Draft Cycle' })[0]);
        fireEvent.change(screen.getByLabelText(/Reason for Cancelling Draft Cycle/i), {
            target: { value: 'No running charts for period' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Confirm Cancel Draft Cycle' }));

        await waitFor(() => {
            expect(agreementApi.cancelBillingCycle).toHaveBeenCalledWith(25, 1, 'No running charts for period');
        });
        expect(await screen.findByRole('button', { name: /Initialize Billing Cycle/i })).toBeInTheDocument();

        // Reopen with cycle={null}: must reset cleanly without leaking previous cycle
        rerender(
            <BillingCycleWizardModal
                open={false}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={null}
            />,
        );
        rerender(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={null}
            />,
        );
        expect(screen.getByText(/New Billing Cycle for AG-CUST-2026-001/i)).toBeInTheDocument();
        await waitFor(() => {
            expect(agreementApi.listAgreementAdjustments).toHaveBeenCalled();
        });
    });

    it('auto-syncs selected running charts when advancing from Step 2 to Step 3', async () => {
        const draftCycle: agreementApi.BillingCycle = {
            ...mockExistingCycle,
            status: 'draft',
            billing_mode: 'with_running_chart',
            initial_invoice: null,
        };
        const chart: agreementApi.EligibleRunningChart = {
            id: 41, reference: 'RC-041', starts_at: '2026-09-10T08:00:00Z', ends_at: '2026-09-10T12:00:00Z',
            commercial_km: '100', normal_ot_minutes: 0, double_ot_minutes: 0, night_outs: 0,
            driver_name: 'Driver A', driver_reference: 'D1', vehicle_number: 'CAB-1', vehicle_label: 'CAB-1',
            is_replacement: false, is_attached: false, is_already_finalized: false, billing_blocker: null,
        };
        vi.mocked(agreementApi.getEligibleCycleCharts).mockResolvedValue([chart]);
        vi.mocked(agreementApi.attachCycleCharts).mockResolvedValue({ ...draftCycle, row_version: 2 });

        render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={draftCycle}
            />,
        );

        fireEvent.click(screen.getByRole('tab', { name: /Running Charts/i }));
        const checkbox = await screen.findByRole('checkbox', { name: 'Select chart RC-041' });
        fireEvent.click(checkbox);
        // Navigate Step 2 -> Step 1 -> Step 3 to verify dirty charts still sync when advancing past Step 2
        fireEvent.click(screen.getByRole('tab', { name: /Setup & Period/i }));
        fireEvent.click(screen.getByRole('tab', { name: /Additions & Deductions/i }));

        await waitFor(() => {
            expect(agreementApi.attachCycleCharts).toHaveBeenCalledWith(25, [41], 1);
            expect(screen.getByText(/Add Line Item Adjustment/i)).toBeInTheDocument();
        });
    });

    it('renders inline Agreement LookupSelect and mode toggle when opened without preselected agreement', async () => {
        render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                allowModeToggle
                startWithCompleteInvoice
            />,
        );

        expect(await screen.findByText('Generate Consolidated Billing Cycle Invoice')).toBeInTheDocument();
        expect(screen.getByRole('combobox', { name: /Customer Agreement/i })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Consolidated Billing Cycle' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Advance Base Rent' })).toBeInTheDocument();
    });

    it('enables Both Customer & Owner adjustment creation in Step 3 for attached combined charts', async () => {
        const cycleWithCombinedChart: agreementApi.BillingCycle = {
            ...mockExistingCycle,
            status: 'stage2_attached',
            billing_mode: 'with_running_chart',
            charts: [
                {
                    id: 101,
                    billing_cycle_id: 25,
                    running_chart_id: 501,
                    vehicle_id: 7,
                    starts_at: '2026-09-05T08:00:00Z',
                    ends_at: '2026-09-05T18:00:00Z',
                    commercial_km: '50.000000',
                    normal_ot_minutes: 0,
                    double_ot_minutes: 0,
                    night_outs: 0,
                    tolls_amount: '0.000000',
                    is_replacement: false,
                    running_chart: {
                        id: 501,
                        reference: 'RC-COMB-501',
                        status: 'finalized',
                        entry_type: 'combined',
                        vehicle_use: { customer_agreement_id: 10, owner_agreement_id: 88 },
                    },
                },
            ],
        };
        vi.mocked(agreementApi.createAgreementAdjustment).mockResolvedValue({
            id: 901,
            row_version: 1,
            reference: 'ADJ-901',
            adjustment_type: 'debit_note',
            adjustment_type_label: 'Debit Note',
            category: 'toll_pass',
            category_label: 'Toll / Highway Pass',
            status: 'authorized',
            amount: '1500.000000',
            original_amount: '1500.000000',
            tax_amount: '0.000000',
            reason: 'Toll charge',
            party_scope: 'both',
        });

        render(
            <BillingCycleWizardModal
                open={true}
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={cycleWithCombinedChart}
            />,
        );

        fireEvent.click(screen.getByRole('tab', { name: /Additions & Deductions/i }));
        fireEvent.click(await screen.findByRole('button', { name: /\+ Queue Addition \/ Deduction/i }));

        const appliesTo = screen.getByLabelText('Applies To');
        expect(appliesTo).toBeInTheDocument();
        fireEvent.change(appliesTo, { target: { value: 'both' } });

        fireEvent.change(screen.getByLabelText(/^Amount \(USD\)/i), { target: { value: '1500' } });
        fireEvent.change(screen.getByLabelText(/Justification \/ Description/i), { target: { value: 'Toll fee' } });
        fireEvent.change(screen.getByLabelText(/^Paired Amount \(USD\)/i), { target: { value: '1200' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save Queued Adjustment' }));

        await waitFor(() => {
            expect(agreementApi.createAgreementAdjustment).toHaveBeenCalledWith(expect.objectContaining({
                party_scope: 'both',
                customer_agreement_id: 10,
                owner_agreement_id: 88,
            }));
        });
    });

    it('treats 0-chart and all-blocked-chart cycles as optional on Step 2 and auto-detects eligible charts when jumping Step 1 -> Step 3', async () => {
        const draftCycle: agreementApi.BillingCycle = {
            ...mockExistingCycle,
            status: 'draft',
            billing_mode: 'without_running_chart',
            finalization_mode: 'consolidated_revision',
            initial_invoice: null,
            notes: 'Hydrated September cycle note',
        };
        vi.mocked(agreementApi.getBillingCycle).mockResolvedValueOnce({
            ...draftCycle,
            charts: [],
            items: [],
        });
        vi.mocked(agreementApi.getEligibleCycleCharts).mockResolvedValueOnce([
            {
                id: 91, reference: 'RC-BLK-091', starts_at: '2026-09-10T08:00:00Z', ends_at: '2026-09-10T12:00:00Z',
                commercial_km: '50', normal_ot_minutes: 0, double_ot_minutes: 0, night_outs: 0,
                driver_name: 'Driver', driver_reference: 'D1', vehicle_number: 'RV-1', vehicle_label: 'RV-1',
                is_replacement: false, is_attached: false, is_already_finalized: true, billing_blocker: 'Billed in another cycle',
            },
        ]);
        vi.mocked(agreementApi.previewCycleFinal).mockResolvedValue({
            cycle_id: 25,
            cycle_number: 'BC-202609-0001',
            status: 'draft',
            period_from: '2026-09-01',
            period_until: '2026-09-30',
            billing_mode: 'without_running_chart',
            finalization_mode: 'consolidated_revision',
            base_rent_amount: '45000.000000',
            excess_km_amount: '0.000000',
            overtime_amount: '0.000000',
            night_out_amount: '0.000000',
            tolls_amount: '0.000000',
            additions_amount: '0.000000',
            deductions_amount: '0.000000',
            net_subtotal: '45000.000000',
            tax_amount: '0.000000',
            total_billed_amount: '0.000000',
            initial_invoice: null,
            gross_delta_amount: '45000.000000',
            charts_count: 0,
            items_count: 0,
            preview_token: 'e'.repeat(64),
            document_preview_token: 'f'.repeat(64),
            review_lines: [],
            expense_allocations: [{
                id: 801,
                allocation_type: 'customer_recovery',
                allocation_type_label: 'Customer Recovery',
                expense_number: 'EXP-202609-001',
                expense_type: 'Toll Fee',
                expense_date: '2026-09-10',
                net_amount: '500.000000',
                markup_amount: '100.000000',
                tax_amount: '50.000000',
                recoverable_amount: '600.000000',
                total_amount: '650.000000',
            }],
            paired_agreements: [{
                id: 88,
                reference: 'AG-OWN-088',
                party_name: 'Lessor 88',
                vehicle_numbers: ['RV-1'],
            }],
            document_preview: {
                kind: 'sales',
                invoice_date: '2026-09-30',
                due_date: null,
                charges: '45600.000000',
                line_allowances: '0.000000',
                included_tax: '0.000000',
                subtotal_before_tax: '45600.000000',
                ordinary_tax: '0.000000',
                withholding: '0.000000',
                grand_total: '45600.000000',
                lines: [],
            },
        });

        render(
            <BillingCycleWizardModal
                open
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={draftCycle}
            />,
        );

        await waitFor(() => expect(agreementApi.getBillingCycle).toHaveBeenCalledWith(25));

        fireEvent.click(screen.getByRole('tab', { name: /Running Charts/i }));
        expect(await screen.findByText(/All running charts in this period are already billed or blocked/i)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Continue to Additions & Deductions/i })).toBeEnabled();

        fireEvent.click(screen.getByRole('tab', { name: /Additions & Deductions/i }));
        expect(await screen.findByText('EXP-202609-001')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /\+ Queue Addition \/ Deduction/i })).toBeEnabled();
        fireEvent.click(screen.getByRole('button', { name: /\+ Queue Addition \/ Deduction/i }));
        expect(screen.getByRole('option', { name: 'Both Customer & Owner' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('tab', { name: /Review & Finalize/i }));
        expect(screen.getByLabelText(/Invoice Notes/i)).toHaveValue('Hydrated September cycle note');
        expect(agreementApi.previewCycleFinal).toHaveBeenCalledWith(25, [], expect.objectContaining({
            notes: 'Hydrated September cycle note',
        }));
    });

    it('auto-detects eligible unblocked charts on direct Step 1 -> Step 3 jump and auto-cancels newly created empty draft on close', async () => {
        const createdDraft: agreementApi.BillingCycle = {
            ...mockExistingCycle,
            id: 77,
            cycle_number: 'BC-202609-0077',
            status: 'draft',
            billing_mode: 'without_running_chart',
            finalization_mode: 'consolidated_revision',
            initial_invoice: null,
        };
        const unblockedChart: agreementApi.EligibleRunningChart = {
            id: 61, reference: 'RC-061', starts_at: '2026-09-12T08:00:00Z', ends_at: '2026-09-12T12:00:00Z',
            commercial_km: '110', normal_ot_minutes: 0, double_ot_minutes: 0, night_outs: 0,
            driver_name: 'Driver', driver_reference: 'D1', vehicle_number: 'RV-1', vehicle_label: 'RV-1',
            is_replacement: false, is_attached: false, is_already_finalized: false, billing_blocker: null,
        };
        vi.mocked(agreementApi.createBillingCycle).mockResolvedValueOnce(createdDraft);
        vi.mocked(agreementApi.getEligibleCycleCharts).mockResolvedValueOnce([unblockedChart]);
        vi.mocked(agreementApi.attachCycleCharts).mockResolvedValueOnce({
            ...createdDraft,
            status: 'stage2_attached',
            billing_mode: 'with_running_chart',
            row_version: 2,
        });
        vi.mocked(agreementApi.cancelBillingCycle).mockResolvedValueOnce({ ...createdDraft, status: 'cancelled' });

        const onClose = vi.fn();
        render(
            <BillingCycleWizardModal
                open
                onClose={onClose}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Initialize Billing Cycle/i }));
        expect(await screen.findByRole('heading', { name: /Billing Cycle BC-202609-0077/i })).toBeInTheDocument();

        // Jump directly from Step 1 to Step 3 without visiting Step 2
        fireEvent.click(screen.getByRole('tab', { name: /Additions & Deductions/i }));
        await waitFor(() => {
            expect(agreementApi.attachCycleCharts).toHaveBeenCalledWith(77, [61], 1);
        });

        // Close unfinalized newly created draft -> auto-cancels it
        fireEvent.click(screen.getByRole('button', { name: /Close modal/i }));
        await waitFor(() => {
            expect(agreementApi.cancelBillingCycle).toHaveBeenCalledWith(77, 2, expect.stringContaining('closing wizard'));
            expect(onClose).toHaveBeenCalled();
        });
    });

    it('auto-detects charts on stage1_generated cycle jump Step 1 -> Step 3 and keeps Step 3 recoveries refreshed after adding an item', async () => {
        const stage1Cycle: agreementApi.BillingCycle = {
            ...mockExistingCycle,
            id: 88,
            cycle_number: 'BC-202609-0088',
            status: 'stage1_generated',
            billing_mode: 'with_running_chart',
            finalization_mode: 'consolidated_revision',
            initial_invoice: {
                id: 177,
                invoice_number: 'INV-2026-0177',
                grand_total: '45000.000000',
                status: 'issued',
            },
            charts: [],
            items: [],
        };
        const previewWithRecovery: agreementApi.BillingCyclePreview = {
            cycle_id: 88,
            cycle_number: 'BC-202609-0088',
            status: 'draft',
            period_from: '2026-09-01',
            period_until: '2026-09-30',
            billing_mode: 'without_running_chart',
            finalization_mode: 'consolidated_revision',
            base_rent_amount: '45000.000000',
            excess_km_amount: '0.000000',
            overtime_amount: '0.000000',
            night_out_amount: '0.000000',
            tolls_amount: '0.000000',
            additions_amount: '0.000000',
            deductions_amount: '0.000000',
            net_subtotal: '45000.000000',
            tax_amount: '0.000000',
            total_billed_amount: '45000.000000',
            initial_invoice: {
                id: 177,
                invoice_number: 'INV-2026-0177',
                grand_total: '45000.000000',
                paid_total: '0.000000',
                balance_due: '45000.000000',
            },
            gross_delta_amount: '0.000000',
            charts_count: 0,
            items_count: 0,
            preview_token: 'e'.repeat(64),
            review_lines: [],
            expense_allocations: [{
                id: 901,
                allocation_type: 'customer_recovery',
                allocation_type_label: 'Customer Recovery',
                expense_number: 'EXP-202609-901',
                expense_type: 'Parking',
                expense_date: '2026-09-12',
                net_amount: '300.000000',
                markup_amount: '0.000000',
                tax_amount: '0.000000',
                recoverable_amount: '300.000000',
                total_amount: '300.000000',
            }],
        };

        vi.mocked(agreementApi.getBillingCycle).mockResolvedValue({ ...stage1Cycle, row_version: 2 });
        vi.mocked(agreementApi.getEligibleCycleCharts).mockResolvedValueOnce([]);
        vi.mocked(agreementApi.attachCycleCharts).mockResolvedValueOnce({
            ...stage1Cycle,
            billing_mode: 'without_running_chart',
            row_version: 2,
        });
        vi.mocked(agreementApi.previewCycleFinal).mockResolvedValue(previewWithRecovery);
        vi.mocked(agreementApi.addCycleItem).mockResolvedValueOnce({
            id: 501,
            billing_cycle_id: 88,
            item_type: 'addition',
            category: 'other',
            description: 'Airport fee',
            quantity: '1.000000',
            unit_rate: '500.000000',
            amount: '500.000000',
        });

        render(
            <BillingCycleWizardModal
                open
                onClose={vi.fn()}
                kind={AgreementKind.Customer}
                agreement={mockAgreement}
                cycle={stage1Cycle}
            />,
        );

        await waitFor(() => expect(agreementApi.getBillingCycle).toHaveBeenCalledWith(88));
        fireEvent.click(screen.getByRole('tab', { name: /Additions & Deductions/i }));

        await waitFor(() => {
            expect(agreementApi.attachCycleCharts).toHaveBeenCalledWith(88, [], 2);
            expect(screen.getByText('EXP-202609-901')).toBeInTheDocument();
        });

        fireEvent.change(screen.getByLabelText('Description'), { target: { value: 'Airport fee' } });
        fireEvent.change(screen.getByLabelText(/Unit Rate/i), { target: { value: '500' } });
        fireEvent.click(screen.getByRole('button', { name: 'Add Item' }));

        await waitFor(() => {
            expect(agreementApi.addCycleItem).toHaveBeenCalled();
            expect(agreementApi.previewCycleFinal).toHaveBeenCalledTimes(2);
            expect(screen.getByText('EXP-202609-901')).toBeInTheDocument();
        });
    });
});

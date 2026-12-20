/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { TripAdjustmentsAndExpensesPanel } from './TripAdjustmentsAndExpensesPanel';
import * as agreementApi from './agreementApi';
import * as rentalExpenseApi from './rentalExpenseApi';
import * as incidentEvidenceApi from './incidentEvidenceApi';
import { RunningChartEntryType, RunningChartStatus } from './runningCharts';

vi.mock('./agreementApi', async (importOriginal) => {
    const actual = await importOriginal<typeof agreementApi>();
    return {
        ...actual,
        listAgreementAdjustments: vi.fn(),
        createAgreementAdjustment: vi.fn(),
        createAgreementAdjustmentPair: vi.fn(),
        voidAgreementAdjustment: vi.fn(),
    };
});

vi.mock('./rentalExpenseApi', async (importOriginal) => {
    const actual = await importOriginal<typeof rentalExpenseApi>();
    return {
        ...actual,
        listRentalExpenses: vi.fn(),
        createRentalExpense: vi.fn(),
        transitionRentalExpense: vi.fn(),
    };
});

vi.mock('./incidentEvidenceApi', async (importOriginal) => {
    const actual = await importOriginal<typeof incidentEvidenceApi>();
    return {
        ...actual,
        listRentalIncidents: vi.fn(),
    };
});

describe('TripAdjustmentsAndExpensesPanel', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.mocked(agreementApi.listAgreementAdjustments).mockResolvedValue({
            data: [],
            meta: { current_page: 1, last_page: 1, per_page: 50, total: 0, from: 1, to: 0 },
        });
        vi.mocked(rentalExpenseApi.listRentalExpenses).mockResolvedValue({
            data: [],
            meta: { current_page: 1, last_page: 1, per_page: 15, total: 0, from: 1, to: 0 },
        });
        vi.mocked(incidentEvidenceApi.listRentalIncidents).mockResolvedValue({
            data: [],
            meta: { current_page: 1, last_page: 1, per_page: 15, total: 0, from: 1, to: 0 },
        });
    });

    it('loads linked adjustments, expenses, and incidents when expanded and supports recording Both on Combined charts', async () => {
        vi.mocked(agreementApi.createAgreementAdjustmentPair).mockResolvedValue({
            data: {
                id: 1,
                row_version: 1,
                reference: 'ADJ-00001',
                adjustment_type: 'debit_note',
                adjustment_type_label: 'Debit Note',
                category: 'toll_pass',
                category_label: 'Toll / Highway Pass',
                status: 'authorized',
                amount: '1500.000000',
                original_amount: '1500.000000',
                tax_amount: '0.000000',
                reason: 'Toll pass',
                party_scope: 'both',
            },
        });

        render(
            <TripAdjustmentsAndExpensesPanel
                chartId={55}
                chartReference="RC-0055"
                chartStatus={RunningChartStatus.Finalized}
                entryType={RunningChartEntryType.Combined}
                vehicleUseId={10}
                vehicleId={20}
                customerAgreementId={30}
                customerAgreementReference="CA-030"
                ownerAgreementId={40}
                ownerAgreementReference="OA-040"
                startsAt="2026-09-15T08:00:00Z"
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Trip Adjustments & Expenses' }));

        await waitFor(() => {
            expect(agreementApi.listAgreementAdjustments).toHaveBeenCalledWith({ running_chart_id: 55, per_page: 50 });
        });

        fireEvent.click(screen.getByRole('button', { name: 'Record Trip Adjustment / Expense' }));
        expect(screen.getByText('Record Trip Adjustment / Expense · RC-0055')).toBeInTheDocument();

        const bothBtn = screen.getByRole('button', { name: /Both Customer & Owner/i });
        expect(bothBtn).toBeEnabled();
        fireEvent.click(bothBtn);

        fireEvent.change(screen.getByLabelText('Customer Amount'), { target: { value: '1500.00' } });
        fireEvent.change(screen.getByLabelText('Customer Reason'), { target: { value: 'Toll chargeback' } });
        fireEvent.change(screen.getByLabelText('Owner Amount'), { target: { value: '1000.00' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save Adjustment' }));

        await waitFor(() => {
            expect(agreementApi.createAgreementAdjustmentPair).toHaveBeenCalledWith(expect.objectContaining({
                party_scope: 'both',
                running_chart_id: 55,
                customer_agreement_id: 30,
                owner_agreement_id: 40,
            }));
        });
    });

    it('disables Owner Only and Both on Customer-only charts', async () => {
        render(
            <TripAdjustmentsAndExpensesPanel
                chartId={56}
                chartReference="RC-0056"
                chartStatus={RunningChartStatus.Draft}
                entryType={RunningChartEntryType.Customer}
                vehicleUseId={10}
                vehicleId={20}
                customerAgreementId={30}
                ownerAgreementId={40}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Record Trip Adjustment / Expense' }));
        await waitFor(() => {
            expect(agreementApi.listAgreementAdjustments).toHaveBeenCalledWith({ running_chart_id: 56, per_page: 50 });
        });
        expect(screen.getByRole('button', { name: /Customer Only/i })).toBeEnabled();
        expect(screen.getByRole('button', { name: /Owner Only/i })).toBeDisabled();
        expect(screen.getByRole('button', { name: /Both Customer & Owner/i })).toBeDisabled();
    });

    it('voids an authorized adjustment via accessible inline form without window.prompt', async () => {
        const promptSpy = vi.spyOn(window, 'prompt').mockImplementation(() => null);
        vi.mocked(agreementApi.listAgreementAdjustments).mockResolvedValueOnce({
            data: [{
                id: 12,
                row_version: 3,
                reference: 'ADJ-00012',
                customer_agreement_id: 30,
                adjustment_type: 'debit_note',
                adjustment_type_label: 'Debit Note',
                category: 'toll_pass',
                category_label: 'Toll / Highway Pass',
                status: 'authorized',
                amount: '500.000000',
                original_amount: '500.000000',
                tax_amount: '0.000000',
                reason: 'Highway toll',
            }],
            meta: { current_page: 1, last_page: 1, per_page: 50, total: 1, from: 1, to: 1 },
        });
        vi.mocked(agreementApi.voidAgreementAdjustment).mockResolvedValueOnce({
            id: 12,
            row_version: 4,
            reference: 'ADJ-00012',
            adjustment_type: 'debit_note',
            adjustment_type_label: 'Debit Note',
            category: 'toll_pass',
            category_label: 'Toll / Highway Pass',
            status: 'void',
            amount: '500.000000',
            original_amount: '500.000000',
            tax_amount: '0.000000',
            reason: 'Highway toll',
        });

        render(
            <TripAdjustmentsAndExpensesPanel
                chartId={57}
                chartReference="RC-0057"
                chartStatus={RunningChartStatus.Finalized}
                entryType={RunningChartEntryType.Customer}
                vehicleUseId={10}
                vehicleId={20}
                customerAgreementId={30}
                defaultExpanded
            />,
        );

        fireEvent.click(await screen.findByRole('button', { name: 'Void' }));
        fireEvent.change(screen.getByLabelText(/Reason to void adjustment ADJ-00012/i), {
            target: { value: 'Duplicate toll entry' },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Confirm Void' }));

        await waitFor(() => {
            expect(agreementApi.voidAgreementAdjustment).toHaveBeenCalledWith(12, 3, 'Duplicate toll entry');
        });
        expect(promptSpy).not.toHaveBeenCalled();
        promptSpy.mockRestore();
    });
});

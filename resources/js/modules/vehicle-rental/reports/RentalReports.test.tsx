/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import FleetUtilizationReportPage from './FleetUtilizationReportPage';
import CustomerAccountReportPage from './CustomerAccountReportPage';
import OwnerDisbursementReportPage from './OwnerDisbursementReportPage';
import LesseeOutstandingReportPage from './LesseeOutstandingReportPage';
import RentalIncidentReportPage from './RentalIncidentReportPage';
import RentalWorkReportPage from './RentalWorkReportPage';
import VehicleRevenueLicenseReportPage from './VehicleRevenueLicenseReportPage';
import * as rentalReportsApi from '../rentalReportsApi';

vi.mock('../agreementApi', async importOriginal => ({
    ...await importOriginal<typeof import('../agreementApi')>(),
    searchCustomerAgreements: async () => ({
        data: [{ id: 72, name: 'CA-72 - Example Customer', party: { id: 12, name: 'Example Customer' } }],
        meta: { current_page: 1, last_page: 1, total: 1 },
    }),
    searchOwnerAgreements: async () => ({
        data: [{ id: 32, name: 'AG-32 - Sample Lessor', party: { id: 4, name: 'Sample Lessor' } }],
        meta: { current_page: 1, last_page: 1, total: 1 },
    }),
}));

vi.mock('../rentalReportsApi', async importOriginal => ({
    ...await importOriginal<typeof rentalReportsApi>(),
    fetchFleetUtilizationReport: vi.fn(),
    fetchCustomerAccountReport: vi.fn(),
    fetchOwnerDisbursementReport: vi.fn(),
    fetchLesseeOutstandingReport: vi.fn(),
    fetchRentalIncidentReport: vi.fn(),
    fetchVehicleRevenueLicenseReport: vi.fn(),
    fetchVehicleInsuranceExpiryReport: vi.fn(),
    fetchRentalWorkReport: vi.fn(),
    exportRentalReport: vi.fn(),
    getFleetUtilizationReportExportUrl: vi.fn(),
    getOwnerDisbursementReportExportUrl: vi.fn(),
    getLesseeOutstandingReportExportUrl: vi.fn(),
    getVehicleRevenueLicenseReportExportUrl: vi.fn(),
}));

vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({ roles: [], permissions: ['vehicle-rental.vehicle-use.view', 'vehicle-rental.owner-agreements.view', 'vehicle-rental.customer-agreements.view'], permissionsLoaded: true }),
}));

const mockFleetData: rentalReportsApi.FleetUtilizationReportData = {
    header: {
        company_name: 'AutoERP Rentals',
        report_title: 'Fleet Utilization Report',
        duration: '2026-09-01 to 2026-09-30',
        start_date: '2026-09-01',
        end_date: '2026-09-30',
        status_at: '2026-09-30T23:59:59+05:30',
        status_at_label: '30/09/2026 23:59 +0530',
        report_date: '2026-09-30',
    },
    filters: { ownership_type: 'all', custody_status: 'all' },
    summary: {
        total_vehicles: 12,
        company_owned_count: 8,
        unverified_supply_count: 0,
        owner_leased_count: 4,
        in_custody_count: 9,
        planned_count: 0,
        available_count: 3,
        average_utilization_rate: 75.0,
        supply_days: 360,
        covered_custody_days: 270,
        uncovered_custody_days: 0,
        total_distance_km: 15420,
    },
    rows: [
        {
            vehicle_id: 1,
            registration_number: 'WP-CAS-1234',
            vehicle_make_model: 'Toyota Prius',
            ownership_type: 'Company Owned',
            owner_name: 'AutoERP Fleet',
            owner_agreement_number: 'N/A',
            custody_status: 'In Custody',
            status_key: 'in_custody',
            current_customer: 'Apex Logistics',
            current_agreement: 'AGR-CUST-001',
            current_driver: 'Kamal Perera',
            current_odometer: '45,200 km',
            period_distance_km: 1850,
            days_in_custody: 28,
            supply_days: 30,
            covered_custody_days: 28,
            utilization_rate: 93.3,
        },
    ],
    footer: { software_provider: 'AutoERP SaaS' },
};

const mockDisbursementData: rentalReportsApi.OwnerDisbursementReportData = {
    header: mockFleetData.header,
    description: 'Posted owner bills and allocated payments.',
    tables: [],
};

const mockAgingData: rentalReportsApi.LesseeOutstandingReportData = {
    header: {
        company_name: 'AutoERP Rentals',
        system_title: 'AutoERP',
        report_title: "Lessee's Outstanding Aging",
        as_of_date: '2026-09-30',
        report_today: '2026-10-01',
        generated_at: '2026-09-30 10:00:00',
    },
    summary: {
        total_lessees_count: 3,
        total_invoices_count: 8,
        grand_total_original_amount: '125000.00',
        by_currency: [],
        grand_total_balance_amount: '95000.00',
    },
    groups: [],
};

const mockLicenseData: rentalReportsApi.VehicleRevenueLicenseReportData = {
    header: {
        company_name: 'AutoERP Rentals',
        system_title: 'AutoERP',
        report_title: 'Vehicle Revenue Licence Expiry Report',
        period_description: 'All Records',
        filter_summary: ['Any expiry date'],
        start_date: null,
        end_date: null,
        as_of_date: '2026-09-30',
        warning_days: 30,
        generated_at: '2026-09-30 10:00:00',
    },
    summary: {
        total_vehicles: 10,
        expired_count: 1,
        expiring_soon_count: 2,
        missing_count: 0,
        active_count: 7,
    },
    data: [
        {
            vehicle_id: 1,
            vehicle_no: 'WP-CAS-1234',
            fleet_number: 'FLEET-01',
            vehicle_status: 'Rented',
            owner_name: 'AutoERP Fleet',
            owner_agreement: null,
            ownership_records: ['Recorded supplier'],
            ownership_type: 'Company Owned',
            issued_date: '2026-01-01',
            expire_date: '2026-12-31',
            raw_expire_date: '2026-12-31',
            recorded_expire_date: '2026-12-31',
            days_remaining: 92,
            days_remaining_label: '92 days',
            document_number: 'LIC-2026-001',
            status: 'active',
            status_label: 'Valid',
            document_status: 'Active',
            evidence: 'document',
            evidence_label: 'Vehicle document',
        },
    ],
    pagination: { page: 1, per_page: 50, total: 10 },
};

describe('Rental Reports Suite UI/UX Standards', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.mocked(rentalReportsApi.fetchFleetUtilizationReport).mockResolvedValue(mockFleetData);
        vi.mocked(rentalReportsApi.fetchOwnerDisbursementReport).mockResolvedValue(mockDisbursementData);
        vi.mocked(rentalReportsApi.fetchCustomerAccountReport).mockResolvedValue({
            header: mockFleetData.header, description: 'Applied receipts', tables: [],
            pagination: { page: 1, per_page: 1, total: 2 },
        });
        vi.mocked(rentalReportsApi.fetchLesseeOutstandingReport).mockResolvedValue(mockAgingData);
        vi.mocked(rentalReportsApi.fetchVehicleRevenueLicenseReport).mockResolvedValue(mockLicenseData);
    });

    it('renders FleetUtilizationReportPage with standardized design system controls', async () => {
        render(
            <MemoryRouter>
                <FleetUtilizationReportPage />
            </MemoryRouter>
        );

        expect(screen.getByText('Fleet Utilization & Vehicle Status Report')).toBeInTheDocument();
        expect(screen.getByLabelText('Start Date')).toBeInTheDocument();
        expect(screen.getByLabelText('End Date')).toBeInTheDocument();
        expect(screen.getByLabelText('Ownership Type')).toBeInTheDocument();
        expect(screen.getByLabelText('Custody Status')).toBeInTheDocument();

        await waitFor(() => {
            expect(screen.getByText('Total Fleet')).toBeInTheDocument();
            expect(screen.getByText('WP-CAS-1234')).toBeInTheDocument();
            expect(screen.getByText('Apex Logistics')).toBeInTheDocument();
        });
    });

    it('runs and exports an authorized work report with the applied filters', async () => {
        vi.mocked(rentalReportsApi.fetchRentalWorkReport).mockResolvedValue({
            header: mockFleetData.header,
            description: 'Open assignments with a planned return or no recorded return date.',
            tables: [{ title: 'Matching records (1)', columns: ['Vehicle', 'Timing'], numeric: [false, false], rows: [['WP-CAS-1234', 'No return date']] }],
        });
        render(<MemoryRouter initialEntries={['/vehicle-rental/reports/work/return-schedule']}>
            <Routes><Route path="/vehicle-rental/reports/work/:report" element={<RentalWorkReportPage />} /></Routes>
        </MemoryRouter>);

        expect(await screen.findByText('No return date')).toBeInTheDocument();
        expect(rentalReportsApi.fetchRentalWorkReport).toHaveBeenLastCalledWith(
            'return-schedule', expect.objectContaining({ include_earlier: 1 }), expect.any(AbortSignal),
        );
        fireEvent.change(screen.getByLabelText('Earlier records'), { target: { value: '0' } });
        expect(screen.getByRole('button', { name: 'Download PDF' })).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Generate Report' }));
        await screen.findByText('No return date');
        fireEvent.click(screen.getByRole('button', { name: 'Download PDF' }));
        await waitFor(() => expect(rentalReportsApi.exportRentalReport).toHaveBeenCalledWith(
            'work/return-schedule', expect.objectContaining({ include_earlier: 0 }), 'pdf', null, expect.stringMatching(/^return-schedule-.*\.pdf$/),
        ));
    });

    it('uses the selected agreement customer, exports all matching pages and blocks stale copies', async () => {
        render(<CustomerAccountReportPage mode="customer_copy" />, { wrapper: MemoryRouter });
        const generate = screen.getByRole('button', { name: 'Generate Report' });
        expect(generate).toBeDisabled();
        expect(rentalReportsApi.fetchCustomerAccountReport).not.toHaveBeenCalled();
        expect(screen.queryByLabelText('Closing status')).not.toBeInTheDocument();
        const agreement = screen.getByRole('combobox', { name: /Customer agreement/ });
        fireEvent.focus(agreement);
        fireEvent.change(agreement, { target: { value: 'CA-72' } });
        const option = await screen.findByRole('option', { name: /CA-72/ });
        await act(async () => { fireEvent.click(option); });
        fireEvent.click(generate);
        fireEvent.click(await screen.findByRole('button', { name: 'Next' }));
        const download = await screen.findByRole('button', { name: 'Download PDF' });
        const params = { report_type: 'customer_copy', customer_id: 12, agreement_id: 72, group_by: 'agreement' };
        expect(rentalReportsApi.fetchCustomerAccountReport).toHaveBeenLastCalledWith(
            expect.objectContaining({ ...params, page: 2 }), expect.any(AbortSignal),
        );
        fireEvent.click(download);
        await waitFor(() => expect(download).toBeEnabled());
        expect(rentalReportsApi.exportRentalReport).toHaveBeenCalledWith(
            'customer-accounts', expect.objectContaining(params), 'pdf', null, expect.stringMatching(/^customer-statement-/),
        );
        expect(vi.mocked(rentalReportsApi.exportRentalReport).mock.calls[0][1]).not.toHaveProperty('page');
        expect(screen.queryByLabelText(/Only carried balances/)).not.toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Group by'), { target: { value: 'customer' } });
        expect(download).toBeDisabled();
        fireEvent.click(screen.getByLabelText('Include all agreements for Example Customer'));
        fireEvent.click(generate);
        const combined = await screen.findByRole('button', { name: 'Download PDF' });
        const scope = expect.objectContaining({ group_by: 'customer', customer_id: 12, agreement_id: undefined });
        expect(rentalReportsApi.fetchCustomerAccountReport).toHaveBeenLastCalledWith(scope, expect.any(AbortSignal));
        fireEvent.click(combined);
        await waitFor(() => expect(combined).toBeEnabled());
        expect(rentalReportsApi.exportRentalReport).toHaveBeenLastCalledWith('customer-accounts', scope, 'pdf', null, expect.any(String));
        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Clear Customer agreement' })); });
        expect(combined).toBeDisabled();
        expect(generate).toBeDisabled();
    });

    it('filters the customer review by receivable status and period', async () => {
        render(<CustomerAccountReportPage mode="balance_review" />, { wrapper: MemoryRouter });
        const download = await screen.findByRole('button', { name: 'Download PDF' });
        expect(screen.queryByRole('option', { name: 'Payable' })).not.toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Group by'), { target: { value: 'customer' } });
        fireEvent.click(screen.getByLabelText(/Only carried balances/));
        fireEvent.change(screen.getByLabelText('Closing status'), { target: { value: 'Receivable' } });
        fireEvent.change(screen.getByLabelText(/Period from/), { target: { value: '2026-01-01' } });
        expect(download).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Generate Report' }));
        await screen.findByRole('button', { name: 'Download PDF' });
        expect(rentalReportsApi.fetchCustomerAccountReport).toHaveBeenLastCalledWith(expect.objectContaining({
            start_date: '2026-01-01', report_type: 'balance_review', balance_status: 'Receivable', group_by: 'customer', carried_only: 1,
        }), expect.any(AbortSignal));
    });

    it('requires a selected owner and exports only the applied agreement', async () => {
        render(<OwnerDisbursementReportPage mode="owner_copy" />, { wrapper: MemoryRouter });
        const generate = screen.getByRole('button', { name: 'Generate Report' });
        expect(generate).toBeDisabled();
        expect(rentalReportsApi.fetchOwnerDisbursementReport).not.toHaveBeenCalled();
        const agreement = screen.getByRole('combobox', { name: /Owner agreement/ });
        fireEvent.focus(agreement);
        fireEvent.change(agreement, { target: { value: 'AG-32' } });
        const option = await screen.findByRole('option', { name: /AG-32/ });
        await act(async () => { fireEvent.click(option); });
        fireEvent.click(generate);
        const params = expect.objectContaining({ report_type: 'owner_copy', supplier_id: 4, owner_agreement_id: 32, group_by: 'vehicle' });
        const download = await screen.findByRole('button', { name: 'Download PDF' });
        expect(rentalReportsApi.fetchOwnerDisbursementReport).toHaveBeenCalledWith(params, expect.any(AbortSignal));
        fireEvent.click(download);
        await waitFor(() => expect(download).toBeEnabled());
        expect(rentalReportsApi.exportRentalReport).toHaveBeenCalledWith(
            'owner-disbursements', params, 'pdf', null, expect.stringMatching(/^owner-copy-/),
        );
        fireEvent.change(screen.getByLabelText('Group by'), { target: { value: 'owner' } });
        expect(download).toBeDisabled();
        fireEvent.click(screen.getByLabelText('Include all agreements for Sample Lessor'));
        fireEvent.click(generate);
        const combined = await screen.findByRole('button', { name: 'Download PDF' });
        fireEvent.click(combined);
        await waitFor(() => expect(combined).toBeEnabled());
        expect(rentalReportsApi.exportRentalReport).toHaveBeenLastCalledWith('owner-disbursements',
            expect.objectContaining({ report_type: 'owner_copy', supplier_id: 4, owner_agreement_id: undefined, group_by: 'owner' }),
            'pdf', null, expect.any(String));
        await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Clear Owner agreement' })); });
        expect(combined).toBeDisabled();
        expect(generate).toBeDisabled();
    });

    it('applies closing status to the staff review and its download', async () => {
        render(<OwnerDisbursementReportPage mode="balance_review" />, { wrapper: MemoryRouter });
        const download = await screen.findByRole('button', { name: 'Download PDF' });
        fireEvent.change(screen.getByLabelText('Group by'), { target: { value: 'owner' } });
        fireEvent.change(screen.getByLabelText('Closing status'), { target: { value: 'Needs reconciliation' } });
        expect(download).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Generate Report' }));
        const pdf = await screen.findByRole('button', { name: 'Download PDF' });
        fireEvent.click(pdf);
        await waitFor(() => expect(pdf).toBeEnabled());
        expect(rentalReportsApi.exportRentalReport).toHaveBeenCalledWith('owner-disbursements',
            expect.objectContaining({ report_type: 'balance_review', balance_status: 'Needs reconciliation', group_by: 'owner' }),
            'pdf', null, expect.stringMatching(/^balance-review-/));
    });

    it('renders OwnerDisbursementReportPage and navigates accessible Tabs', async () => {
        render(
            <MemoryRouter>
                <OwnerDisbursementReportPage />
            </MemoryRouter>
        );

        expect(screen.getByText('Vehicle Owner Disbursement & Payables Ledger')).toBeInTheDocument();
        expect(screen.getByLabelText('Period from')).toBeInTheDocument();
        expect(screen.getByLabelText('Period through')).toBeInTheDocument();

        // Verify accessible tabs are rendered
        const summaryTab = screen.getByRole('tab', { name: 'Owner Settlements Summary' });
        const detail1Tab = screen.getByRole('tab', { name: 'Payment Allocations' });
        const whtTab = screen.getByRole('tab', { name: 'Recorded Withholding' });

        expect(summaryTab).toHaveAttribute('aria-selected', 'true');
        expect(detail1Tab).toHaveAttribute('aria-selected', 'false');

        // Switch tab
        fireEvent.click(detail1Tab);
        await waitFor(() => {
            expect(rentalReportsApi.fetchOwnerDisbursementReport).toHaveBeenCalledWith(
                expect.objectContaining({ report_type: 'statement_detail_1' }),
                expect.any(AbortSignal),
            );
        });

        fireEvent.click(whtTab);
        await waitFor(() => {
            expect(rentalReportsApi.fetchOwnerDisbursementReport).toHaveBeenCalledWith(
                expect.objectContaining({ report_type: 'wht_ledger' }),
                expect.any(AbortSignal),
            );
        });
    });

    it('exports the generated filters only after applying an edited period', async () => {
        render(<FleetUtilizationReportPage />, { wrapper: MemoryRouter });
        const download = await screen.findByRole('button', { name: 'Download PDF' });
        fireEvent.change(screen.getByLabelText('Start Date'), { target: { value: '2026-09-01' } });
        expect(download).toBeDisabled();
        expect(screen.getByText(/apply the edited filters/)).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Generate Report' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Download PDF' }));
        await waitFor(() => {
            expect(rentalReportsApi.exportRentalReport).toHaveBeenCalledWith(
                'fleet-utilization',
                expect.objectContaining({ start_date: '2026-09-01' }),
                'pdf',
                null,
                expect.stringMatching(/^fleet-utilization-2026-09-01-to-/),
            );
        });
    });

    it('keeps edited filters pending when switching financial report tabs', async () => {
        render(<OwnerDisbursementReportPage />, { wrapper: MemoryRouter });
        await screen.findByRole('button', { name: 'Download PDF' });
        const from = screen.getByLabelText('Period from');
        const original = (from as HTMLInputElement).value;
        fireEvent.change(from, { target: { value: '' } });
        fireEvent.click(screen.getByRole('tab', { name: 'Payment Allocations' }));

        await waitFor(() => expect(rentalReportsApi.fetchOwnerDisbursementReport).toHaveBeenLastCalledWith(
            expect.objectContaining({ start_date: original, report_type: 'statement_detail_1' }), expect.any(AbortSignal),
        ));
        expect(await screen.findByRole('button', { name: 'Download PDF' })).toBeDisabled();
        expect(from).toHaveValue('');
    });

    it('sends the registered incident type and review status to the report API', async () => {
        vi.mocked(rentalReportsApi.fetchRentalIncidentReport).mockResolvedValue({
            header: mockFleetData.header,
            filters: { incident_type: null, status: null, vehicle_id: null },
            summary: { total_incidents: 0, recorded_count: 0, confirmed_count: 0, rejected_count: 0, type_breakdown: {} },
            rows: [],
            footer: mockFleetData.footer,
        });
        render(<RentalIncidentReportPage />, { wrapper: MemoryRouter });
        await screen.findByRole('button', { name: 'Download PDF' });
        expect(screen.getByText('Confirmed Incidents')).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Incident Type'), { target: { value: 'accident_damage' } });
        fireEvent.change(screen.getByLabelText('Review Status'), { target: { value: 'confirmed' } });
        fireEvent.click(screen.getByRole('button', { name: 'Filter Incidents' }));

        await waitFor(() => expect(rentalReportsApi.fetchRentalIncidentReport).toHaveBeenLastCalledWith(
            expect.objectContaining({ incident_type: 'accident_damage', status: 'confirmed' }), expect.any(AbortSignal),
        ));
    });

    it('renders LesseeOutstandingReportPage with date picker and bucket filter', async () => {
        render(
            <MemoryRouter>
                <LesseeOutstandingReportPage />
            </MemoryRouter>
        );

        expect(screen.getByText("Lessee's Outstanding Age Analysis")).toBeInTheDocument();
        expect(screen.getByLabelText('As-Of Date')).toBeInTheDocument();
        expect(screen.getByLabelText('Aging Category')).toBeInTheDocument();

        await waitFor(() => {
            expect(screen.getByText('Lessees with Open Balances')).toBeInTheDocument();
            expect(screen.getByText('Total Outstanding')).toBeInTheDocument();
            expect(screen.getByText('No outstanding lessee balances found for the selected as-of date.')).toBeInTheDocument();
        });
        expect(rentalReportsApi.fetchLesseeOutstandingReport).toHaveBeenCalledWith({ aging_bucket: 'all' }, expect.any(AbortSignal));
        expect(screen.getByLabelText('As-Of Date')).toHaveValue('2026-09-30');
        expect(screen.getByLabelText('As-Of Date')).toHaveAttribute('max', '2026-10-01');

        fireEvent.click(screen.getByRole('button', { name: 'Download PDF' }));
        await waitFor(() => expect(rentalReportsApi.exportRentalReport).toHaveBeenCalledWith('lessee-outstanding',
            { aging_bucket: 'all', as_of_date: '2026-09-30' }, 'pdf', null, 'lessee-outstanding-2026-09-30.pdf'));
    });

    it('renders VehicleRevenueLicenseReportPage with license status and expiration count', async () => {
        render(
            <MemoryRouter>
                <VehicleRevenueLicenseReportPage />
            </MemoryRouter>
        );

        expect(screen.getByText('Vehicle Revenue Licence Expiry Report')).toBeInTheDocument();
        expect(screen.getByLabelText('Licence status')).toBeInTheDocument();

        await waitFor(() => {
            expect(screen.getByText('Expired licences')).toBeInTheDocument();
            expect(screen.getByText('WP-CAS-1234')).toBeInTheDocument();
            expect(screen.getByText('AutoERP Fleet')).toBeInTheDocument();
            expect(screen.getByText('Ownership record Recorded supplier')).toBeInTheDocument();
            expect(screen.getByText('LIC-2026-001')).toBeInTheDocument();
            expect(screen.getByText('2026-01-01')).toBeInTheDocument();
            expect(screen.getByText('Record marked active')).toBeInTheDocument();
        });
    });

    it('applies licence filters together and exports the full filtered result', async () => {
        const match = { status: 'expiring_soon', warning_days: '0', search: 'FLEET', ownership_type: 'company', evidence: 'document', vehicle_status: 'rented' };
        vi.mocked(rentalReportsApi.fetchVehicleRevenueLicenseReport)
            .mockResolvedValueOnce(mockLicenseData)
            .mockResolvedValueOnce({ ...mockLicenseData, pagination: { page: 1, per_page: 50, total: 51 } })
            .mockResolvedValueOnce({ ...mockLicenseData, pagination: { page: 2, per_page: 50, total: 51 } });
        render(<MemoryRouter><VehicleRevenueLicenseReportPage /></MemoryRouter>);
        await screen.findByText('LIC-2026-001');
        fireEvent.change(screen.getByLabelText('Licence status'), { target: { value: match.status } });
        fireEvent.change(screen.getByLabelText('Warning window (days)'), { target: { value: match.warning_days } });
        fireEvent.change(screen.getByLabelText('Search'), { target: { value: ' FLEET ' } });
        fireEvent.change(screen.getByLabelText('Ownership'), { target: { value: match.ownership_type } });
        fireEvent.change(screen.getByLabelText('Evidence'), { target: { value: match.evidence } });
        fireEvent.change(screen.getByLabelText('Vehicle status'), { target: { value: match.vehicle_status } });
        expect(screen.getByRole('button', { name: 'Download PDF' })).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Apply Filters' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Next' }));
        await screen.findByText('Page 2 of 2');

        expect(rentalReportsApi.fetchVehicleRevenueLicenseReport).toHaveBeenLastCalledWith({ ...match, page: 2 }, expect.any(AbortSignal));
        fireEvent.click(screen.getByRole('button', { name: 'Download PDF' }));
        await waitFor(() => expect(rentalReportsApi.exportRentalReport).toHaveBeenCalledWith(
            'revenue-licenses', match, 'pdf', null, 'revenue-licences-2026-09-30.pdf',
        ));
    });
});

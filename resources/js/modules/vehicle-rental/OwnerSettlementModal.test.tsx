/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/apiError';
import { OwnerSettlementModal } from './OwnerSettlementModal';
import * as agreementApi from './agreementApi';
import { previewRentalOwnerBill, type RentalOwnerBillPreview } from './rentalBillingApi';
import { approveInvoice, getInvoice, getInvoiceSignedPrintLink } from '@/modules/invoice/invoiceApi';
import { exportDocument } from '@/shared/utils/reportExport';
import { openSameOriginPreview } from '@/shared/utils/safeNavigation';

const authMock = vi.hoisted(() => ({
    roles: [] as string[],
    permissions: ['invoices.view', 'invoices.approve'] as string[],
    permissionsLoaded: true,
}));

vi.mock('@/modules/auth/AuthProvider', () => ({
    useOptionalAuth: () => authMock,
}));

vi.mock('@/modules/invoice/invoiceApi', () => ({
    approveInvoice: vi.fn(),
    getInvoice: vi.fn(),
    getInvoiceSignedPrintLink: vi.fn(),
}));

vi.mock('@/shared/utils/reportExport', async (importOriginal) => ({
    ...await importOriginal<typeof import('@/shared/utils/reportExport')>(),
    exportDocument: vi.fn(),
}));

vi.mock('@/shared/utils/safeNavigation', async (importOriginal) => ({
    ...await importOriginal<typeof import('@/shared/utils/safeNavigation')>(),
    openSameOriginPreview: vi.fn(async (getUrl: () => Promise<string>) => {
        await getUrl();
        return true;
    }),
}));

vi.mock('./RentalBillingDocumentDetailModal', () => ({
    RentalBillingDocumentDetailModal: ({
        open,
        documentId,
        onDocumentUpdated,
        onClose,
    }: {
        open: boolean;
        documentId: number | null;
        onDocumentUpdated?: (updated?: { status: string }) => void;
        onClose: () => void;
    }) => (open ? (
        <div role="dialog" aria-label={`Detail modal ${documentId}`}>
            <button type="button" onClick={() => onDocumentUpdated?.({ status: 'approved' })}>Simulate detail approve</button>
            <button type="button" onClick={onClose}>Close detail</button>
        </div>
    ) : null),
}));

vi.mock('./agreementApi', () => ({
    generateOwnerSettlementBill: vi.fn(),
    searchOwnerAgreements: vi.fn(),
    getAgreement: vi.fn(),
    listAgreementAdjustments: vi.fn().mockResolvedValue({ data: [] }),
    createAgreementAdjustment: vi.fn(),
    voidAgreementAdjustment: vi.fn(),
}));
vi.mock('./rentalBillingApi', () => ({ previewRentalOwnerBill: vi.fn() }));

function billReview(unappliedDeductions = '0.000000'): RentalOwnerBillPreview {
    return {
        bill_number: 'PROFORMA-AG-OWN',
        preview_token: 'a'.repeat(64),
        direction: 'inbound',
        document_date: '2026-09-30',
        supplier: null,
        agreement: { id: 4, reference: 'AG-OWN-004', version: 2 },
        period: { from: '2026-09-01', until: '2026-09-30' },
        wht_rate: '0.000000',
        lines: [{ line_number: 1, description: 'Owner lease rent', quantity: '1', unit_price: '5000', discount_amount: '0', line_total: '5000' }],
        review_lines: [{
            key: 'b'.repeat(64), label: 'Owner lease rent', formula: null,
            generated_amount: '5000', amount: '5000', reason: null, can_exclude: true, can_override: true, deduction: false,
        }],
        adjustments: [],
        financial_breakdown: {
            gross_payable: '5000', base_payable: '5000', usage_payable: '0', adjustment_additions: '0', wht_amount: '0',
            maintenance_deductions: '0', adjustment_deductions: '0', unapplied_deductions: unappliedDeductions, total_deductions: '0', net_payable: '5000',
        },
        notes: '',
    };
}

describe('OwnerSettlementModal', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.mocked(previewRentalOwnerBill).mockResolvedValue(billReview());
    });

    it('reviews itemized charges and uses the review token when creating a draft', async () => {
        const viGenerate = vi.mocked(agreementApi.generateOwnerSettlementBill).mockResolvedValue({
            id: 88,
            invoice_number: 'BILL-2026-0088',
        });

        const onClose = vi.fn();
        const onBillGenerated = vi.fn();

        render(
            <OwnerSettlementModal
                open={true}
                onClose={onClose}
                ownerAgreementId={4}
                ownerAgreementReference="AG-OWN-004"
                defaultStartDate="2026-09-01"
                defaultEndDate="2026-09-30"
                defaultWhtRate="10"
                onBillGenerated={onBillGenerated}
            />,
        );

        expect(screen.getByText(/Generate Vehicle Owner Bill · AG-OWN-004/i)).toBeInTheDocument();
        expect(screen.getByDisplayValue('10')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        expect(await screen.findByText('Owner lease rent')).toBeInTheDocument();
        expect(viGenerate).not.toHaveBeenCalled();
        fireEvent.click(screen.getByRole('button', { name: /Create owner bill draft/i }));

        await waitFor(() => {
            expect(viGenerate).toHaveBeenCalledWith(
                expect.objectContaining({
                    owner_agreement_id: 4,
                    start_date: '2026-09-01',
                    end_date: '2026-09-30',
                    wht_rate: '10',
                    expected_version: 2,
                    preview_token: 'a'.repeat(64),
                }),
            );
            expect(onBillGenerated).toHaveBeenCalledWith({
                id: 88,
                invoice_number: 'BILL-2026-0088',
            });
            expect(screen.getByText(/Vehicle Owner Bill Created/i)).toBeInTheDocument();
            expect(screen.getByText(/BILL-2026-0088/i)).toBeInTheDocument();
        });
    });

    it('requires a fresh review after a withholding rate edit', async () => {
        const viGenerate = vi.mocked(agreementApi.generateOwnerSettlementBill).mockResolvedValue({
            id: 89,
            invoice_number: 'BILL-2026-0089',
        });

        render(
            <OwnerSettlementModal
                open={true}
                onClose={vi.fn()}
                ownerAgreementId={5}
                ownerAgreementReference="AG-OWN-005"
                defaultStartDate="2026-09-01"
                defaultEndDate="2026-09-30"
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        await screen.findByRole('button', { name: /Create owner bill draft/i });
        fireEvent.change(screen.getByLabelText(/WHT Rate/i), { target: { value: '5.25' } });
        expect(screen.getByText('Net payable from last review')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        fireEvent.click(await screen.findByRole('button', { name: /Create owner bill draft/i }));

        await waitFor(() => {
            expect(viGenerate).toHaveBeenCalledWith(
                expect.objectContaining({
                    owner_agreement_id: 5,
                    wht_rate: '5.25',
                }),
            );
        });
    });

    it('prevents draft creation when a confirmed deduction would be partly applied', async () => {
        vi.mocked(previewRentalOwnerBill).mockResolvedValue(billReview('250.00'));
        render(<OwnerSettlementModal open onClose={vi.fn()} ownerAgreementId={4} />);
        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        expect(await screen.findByRole('alert')).toHaveTextContent('Confirmed deductions exceed');
        expect(screen.getByRole('button', { name: /Create owner bill draft/i })).toBeDisabled();
        expect(agreementApi.generateOwnerSettlementBill).not.toHaveBeenCalled();
    });

    it('reviews a replacement charge and keeps its reason when the withholding rate changes', async () => {
        const original = billReview();
        const updated = {
            ...original,
            preview_token: 'c'.repeat(64),
            review_lines: [{ ...original.review_lines[0], amount: '4500.000000', reason: 'Agreed rent correction' }],
        };
        vi.mocked(previewRentalOwnerBill).mockResolvedValueOnce(original).mockResolvedValueOnce(updated);
        vi.mocked(agreementApi.generateOwnerSettlementBill).mockResolvedValue({ id: 90, invoice_number: 'BILL-2026-0090' });
        render(<OwnerSettlementModal open onClose={vi.fn()} ownerAgreementId={4} />);

        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        fireEvent.change(await screen.findByLabelText('Amount for Owner lease rent'), { target: { value: '4500' } });
        fireEvent.change(screen.getByLabelText('Reason for changing Owner lease rent'), { target: { value: 'Agreed rent correction' } });
        fireEvent.change(screen.getByLabelText(/WHT Rate/i), { target: { value: '5' } });
        expect(screen.getByLabelText('Reason for changing Owner lease rent')).toHaveValue('Agreed rent correction');
        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        fireEvent.click(await screen.findByRole('button', { name: /Create owner bill draft/i }));

        expect(await screen.findByText('BILL-2026-0090')).toBeInTheDocument();
        expect(agreementApi.generateOwnerSettlementBill).toHaveBeenCalledWith(expect.objectContaining({
            preview_token: 'c'.repeat(64),
            wht_rate: '5',
            line_choices: [{ key: 'b'.repeat(64), amount: '4500', reason: 'Agreed rent correction' }],
        }));
    });

    it('defers excess deductions to a future bill on click and unlocks draft creation', async () => {
        const excessPreview: RentalOwnerBillPreview = {
            ...billReview('500.000000'),
            review_lines: [
                {
                    key: 'b'.repeat(64), label: 'Owner lease rent', formula: null,
                    generated_amount: '5000', amount: '5000', reason: null, can_exclude: true, can_override: true, deduction: false,
                },
                {
                    key: 'd'.repeat(64), label: 'Large maintenance deduction', formula: null,
                    generated_amount: '5500', amount: '5500', reason: null, can_exclude: true, can_override: true, deduction: true,
                },
            ],
        };
        const deferredPreview: RentalOwnerBillPreview = {
            ...billReview('0.000000'),
            preview_token: 'e'.repeat(64),
            review_lines: [
                excessPreview.review_lines[0],
                { ...excessPreview.review_lines[1], amount: null, reason: 'Deferred to future owner bill due to insufficient earnings' },
            ],
        };
        vi.mocked(previewRentalOwnerBill).mockResolvedValueOnce(excessPreview).mockResolvedValueOnce(deferredPreview);

        render(<OwnerSettlementModal open onClose={vi.fn()} ownerAgreementId={4} />);
        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        const deferBtn = await screen.findByRole('button', { name: 'Defer Excess Deductions to Future Bill' });
        fireEvent.click(deferBtn);

        await waitFor(() => {
            expect(previewRentalOwnerBill).toHaveBeenLastCalledWith(expect.objectContaining({
                owner_agreement_id: 4,
                line_choices: [{
                    key: 'd'.repeat(64),
                    amount: null,
                    reason: 'Deferred to future owner bill due to insufficient earnings',
                }],
            }));
        });
        expect(await screen.findByRole('button', { name: /Create owner bill draft/i })).toBeEnabled();
    });

    it('navigates all 4 steps, displays charts, allocations, currency-formatted excess deductions, RentalCycleDocumentPreview, and submits notes', async () => {
        const fullReview: RentalOwnerBillPreview = {
            ...billReview('500.000000'),
            currency_code: 'USD',
            telematics: {
                trips_count: 1,
                commercial_km: '240.000000',
                normal_ot_hours: '2.000000',
                double_ot_hours: '0.000000',
                triple_ot_hours: '0.000000',
                night_outs: 1,
                assigned_vehicles: ['WP-CAR-7777'],
                assigned_drivers: ['Saman'],
            },
            charts: [{
                id: 7,
                reference: 'RC-OWN-007',
                starts_at: '2026-09-05 08:00',
                ends_at: '2026-09-05 17:00',
                commercial_km: '240.000000',
                normal_ot_minutes: 120,
                double_ot_minutes: 0,
                triple_ot_minutes: 0,
                night_outs: 1,
                driver_name: 'Saman',
                vehicle_number: 'WP-CAR-7777',
            }],
            expense_allocations: [{
                id: 19,
                expense_number: 'EXP-101',
                expense_type: 'Maintenance',
                expense_date: '2026-09-12',
                total_amount: '5500.000000',
            }],
            document_preview: {
                kind: 'purchase',
                invoice_date: '2026-09-30',
                due_date: null,
                period_from: '2026-09-01',
                period_until: '2026-09-30',
                charges: '5000.000000',
                line_allowances: '0.000000',
                included_tax: '0.000000',
                subtotal_before_tax: '5000.000000',
                ordinary_tax: '0.000000',
                withholding: '0.000000',
                other_deductions: '0.000000',
                grand_total: '5000.000000',
                lines: [],
            },
        };
        vi.mocked(previewRentalOwnerBill).mockResolvedValue(fullReview);
        vi.mocked(agreementApi.generateOwnerSettlementBill).mockResolvedValue({ id: 95, invoice_number: 'BILL-2026-0095' });

        render(
            <OwnerSettlementModal
                open={true}
                onClose={vi.fn()}
                ownerAgreementId={4}
                ownerAgreementReference="AG-OWN-004"
                defaultStartDate="2026-09-01"
                defaultEndDate="2026-09-30"
            />,
        );

        fireEvent.change(screen.getByLabelText(/Bill Notes \/ Instructions/i), {
            target: { value: 'Verified September odometer' },
        });
        fireEvent.click(screen.getByRole('button', { name: /Continue to Running Charts/i }));
        expect(await screen.findByText('RC-OWN-007')).toBeInTheDocument();
        expect(screen.getAllByText(/240 km/)).toHaveLength(2);

        fireEvent.click(screen.getByRole('button', { name: /Continue to Additions & Deductions/i }));
        expect(await screen.findByText('EXP-101')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Continue to Review & Finalize/i }));
        expect(await screen.findByRole('alert')).toHaveTextContent('$500.00');
        expect(screen.getByRole('region', { name: 'Vehicle Owner Bill preview' })).toBeInTheDocument();

        // Update review without excess deductions and submit with notes
        vi.mocked(previewRentalOwnerBill).mockResolvedValueOnce({
            ...fullReview,
            financial_breakdown: { ...fullReview.financial_breakdown, unapplied_deductions: '0.000000' },
        });
        fireEvent.change(screen.getByLabelText(/WHT Rate/i), { target: { value: '5' } });
        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        fireEvent.click(await screen.findByRole('button', { name: /Create owner bill draft/i }));

        await waitFor(() => {
            expect(agreementApi.generateOwnerSettlementBill).toHaveBeenCalledWith(expect.objectContaining({
                notes: 'Verified September odometer',
            }));
        });
    });

    it('queues an adjustment inside Step 3 without nested form submission conflicts', async () => {
        vi.mocked(agreementApi.createAgreementAdjustment).mockResolvedValue({
            id: 301,
            row_version: 1,
            reference: 'ADJ-00301',
            owner_agreement_id: 4,
            adjustment_type: 'credit_note',
            adjustment_type_label: 'Credit Note',
            category: 'downtime_compensation',
            category_label: 'Downtime Compensation',
            status: 'authorized',
            amount: '750.000000',
            original_amount: '750.000000',
            tax_amount: '0.000000',
            reason: 'Late arrival penalty',
        });

        render(
            <OwnerSettlementModal
                open={true}
                onClose={vi.fn()}
                ownerAgreementId={4}
                ownerAgreementReference="AG-OWN-004"
                defaultStartDate="2026-09-01"
                defaultEndDate="2026-09-30"
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Continue to Running Charts/i }));
        fireEvent.click(await screen.findByRole('button', { name: /Continue to Additions & Deductions/i }));
        fireEvent.click(await screen.findByRole('button', { name: /\+ Queue Addition \/ Deduction/i }));

        fireEvent.change(screen.getByLabelText(/Amount \(LKR\)/i), { target: { value: '750' } });
        fireEvent.change(screen.getByLabelText(/Justification \/ Description/i), { target: { value: 'Late arrival penalty' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save Queued Adjustment' }));

        await waitFor(() => {
            expect(agreementApi.createAgreementAdjustment).toHaveBeenCalledWith({
                owner_agreement_id: 4,
                adjustment_type: 'credit_note',
                category: 'downtime_compensation',
                amount: '750',
                reason: 'Late arrival penalty',
            });
        });
        expect(agreementApi.generateOwnerSettlementBill).not.toHaveBeenCalled();
    });

    it('recovers from supplier tax-profile 422 WHT conflict and exercises issued document actions', async () => {
        vi.mocked(previewRentalOwnerBill)
            .mockRejectedValueOnce(new ApiError(
                'The supplier tax profile already calculates withholding. Leave the manual rate blank or zero to use the configured amount.',
                422,
                'VALIDATION_FAILED',
                'validation',
                { wht_rate: ['The supplier tax profile already calculates withholding.'] },
            ))
            .mockResolvedValueOnce({ ...billReview(), uses_configured_withholding: true, wht_rate: '0.000000' });

        vi.mocked(agreementApi.generateOwnerSettlementBill).mockResolvedValue({
            id: 99,
            invoice_number: 'BILL-2026-0099',
            status: 'draft',
            row_version: 1,
        });
        vi.mocked(getInvoiceSignedPrintLink).mockResolvedValue({
            print_url: '/api/v1/invoices/99/print?signature=ok',
            pdf_url: '/api/v1/invoices/99/pdf?signature=ok',
        });
        vi.mocked(getInvoice).mockResolvedValue({ id: 99, row_version: 3 } as never);
        vi.mocked(approveInvoice).mockResolvedValue({ id: 99, status: 'approved', row_version: 4 } as never);

        render(
            <OwnerSettlementModal
                open={true}
                onClose={vi.fn()}
                ownerAgreementId={4}
                ownerAgreementReference="AG-OWN-004"
                defaultStartDate="2026-09-01"
                defaultEndDate="2026-09-30"
                defaultWhtRate="10"
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Review owner bill/i }));
        const fixBtn = await screen.findByRole('button', { name: /Use Supplier Tax Profile \(Set WHT 0%\)/i });
        fireEvent.click(fixBtn);

        await waitFor(() => {
            expect(previewRentalOwnerBill).toHaveBeenLastCalledWith(expect.objectContaining({ wht_rate: '0' }));
        });

        fireEvent.click(screen.getByRole('tab', { name: /Review & Finalize/i }));
        fireEvent.click(await screen.findByRole('button', { name: /Create owner bill draft/i }));

        expect(await screen.findByText('BILL-2026-0099')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Print / PDF' }));
        await waitFor(() => {
            expect(openSameOriginPreview).toHaveBeenCalled();
            expect(getInvoiceSignedPrintLink).toHaveBeenCalledWith(99);
        });

        fireEvent.click(screen.getByRole('button', { name: 'Statement (PDF)' }));
        expect(exportDocument).toHaveBeenCalledWith('/api/v1/vehicle-rental/billing/documents/99/statement?format=pdf', 'pdf');

        fireEvent.click(screen.getByRole('button', { name: 'Approve Draft' }));
        await waitFor(() => {
            expect(approveInvoice).toHaveBeenCalledWith(99, 1);
            expect(screen.queryByRole('button', { name: 'Approve Draft' })).not.toBeInTheDocument();
        });

        fireEvent.click(screen.getByRole('button', { name: 'View Document' }));
        expect(screen.getByRole('dialog', { name: 'Detail modal 99' })).toBeInTheDocument();
    });

    it('shows pending adjustment/expense badges on Step 2 charts and enables Both creation in Step 3', async () => {
        vi.mocked(previewRentalOwnerBill).mockResolvedValue({
            ...billReview(),
            charts: [
                {
                    id: 71,
                    reference: 'RC-OWN-071',
                    entry_type: 'combined',
                    customer_agreement_id: 55,
                    starts_at: '2026-09-12 08:00',
                    ends_at: '2026-09-12 18:00',
                    commercial_km: '80.000000',
                    normal_ot_minutes: 0,
                    double_ot_minutes: 0,
                    triple_ot_minutes: 0,
                    night_outs: 0,
                    driver_name: 'Driver X',
                    vehicle_number: 'CAB-71',
                    pending_adjustments_count: 2,
                    pending_expenses_count: 1,
                },
            ],
        });

        render(
            <OwnerSettlementModal
                open={true}
                onClose={vi.fn()}
                ownerAgreementId={4}
                ownerAgreementReference="AG-OWN-004"
                defaultStartDate="2026-09-01"
                defaultEndDate="2026-09-30"
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: /Continue to Running Charts/i }));
        expect(await screen.findByText('RC-OWN-071')).toBeInTheDocument();
        expect(screen.getByText('2 adj')).toBeInTheDocument();
        expect(screen.getByText('1 exp')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Continue to Additions & Deductions/i }));
        fireEvent.click(await screen.findByRole('button', { name: /\+ Queue Addition \/ Deduction/i }));

        expect(screen.getByLabelText('Applies To')).toBeInTheDocument();
        expect(screen.getByRole('option', { name: 'Both Customer & Owner' })).toBeInTheDocument();
    });
});

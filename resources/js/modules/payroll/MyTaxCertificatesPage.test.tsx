/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { exportReportBlob } from '@/shared/utils/reportExport';
import MyTaxCertificatesPage from './MyTaxCertificatesPage';
import { acknowledgeMyTaxCertificate, getMyTaxCertificates, getMyTerminalBenefitLetters } from './payrollApi';
import type { MyTaxCertificate } from './payrollTypes';

vi.mock('@/modules/auth/AuthProvider', () => ({ useAuth: () => ({ tenant: { id: 1 }, user: { id: 2 } }) }));
vi.mock('@/shared/utils/reportExport', () => ({ exportReportBlob: vi.fn() }));
vi.mock('./payrollApi', () => ({
    acknowledgeMyTaxCertificate: vi.fn(),
    getMyTaxCertificates: vi.fn(),
    getMyTerminalBenefitLetters: vi.fn(),
    myTerminalBenefitLetterFilePath: (id: number) => `/api/v1/payroll/my-tax-certificates/terminal-benefit-letters/${id}/file`,
    myTaxCertificateFilePath: (id: number) => `/api/v1/payroll/my-tax-certificates/${id}/file`,
}));

const certificate: MyTaxCertificate = {
    id: 11, row_version: 1, certificate_number: 'T10-CURRENT', employer_name: 'Current employer', assessment_start: '2025-04-01',
    assessment_end: '2026-03-31', signed_on: '2026-04-15', acknowledged_on: null, superseded: false,
};
const oldCertificate = { ...certificate, id: 10, certificate_number: 'T10-EARLIER', employer_name: 'Previous employer', superseded: true };
const rows = (...data: MyTaxCertificate[]) => ({
    data, current_page: 1, last_page: 1, per_page: 25, total: data.length, from: data.length ? 1 : null, to: data.length || null,
});

describe('MyTaxCertificatesPage', () => {
    beforeEach(() => { vi.resetAllMocks(); });

    it('downloads the private file and confirms receipt only for the current certificate', async () => {
        vi.mocked(getMyTaxCertificates).mockResolvedValueOnce(rows(certificate, oldCertificate)).mockResolvedValueOnce(rows({
            ...certificate, acknowledged_on: '2026-04-15', row_version: 2,
        }, oldCertificate));
        render(<MyTaxCertificatesPage />);
        expect(screen.getByRole('heading', { name: 'My tax certificates' })).toHaveFocus();
        const [current, previous] = await screen.findAllByRole('listitem');
        expect(within(previous).getByText('Superseded by a later certificate')).toBeInTheDocument();
        expect(within(previous).queryByRole('button', { name: /confirm receipt/i })).not.toBeInTheDocument();

        fireEvent.click(within(current).getByRole('button', { name: 'Download PDF for T10-CURRENT' }));
        expect(exportReportBlob).toHaveBeenCalledWith({ url: '/api/v1/payroll/my-tax-certificates/11/file', format: 'pdf', filename: 'T10-CURRENT.pdf' });
        await waitFor(() => expect(within(current).getByRole('button', { name: /confirm receipt/i })).toBeEnabled());
        fireEvent.click(within(current).getByRole('button', { name: /confirm receipt/i }));
        expect(acknowledgeMyTaxCertificate).toHaveBeenCalledWith(11, 1);
        expect(await within(current).findByText(/receipt confirmed /i)).toBeInTheDocument();
        expect(within(current).getByRole('heading')).toHaveFocus();
    });

    it('explains an empty register', async () => {
        vi.mocked(getMyTaxCertificates).mockResolvedValueOnce(rows());
        render(<MyTaxCertificatesPage />);
        expect(await screen.findByText('Payroll has yet to share any certificates with your account.')).toBeInTheDocument();
    });

    it('loads and downloads employer letters from the employee account view', async () => {
        vi.mocked(getMyTaxCertificates).mockResolvedValue(rows());
        vi.mocked(getMyTerminalBenefitLetters).mockResolvedValue({ ...rows(), total: 1, from: 1, to: 1, data: [{
            id: 7, number: 'TBL-RECORDED', employer_name: 'Terminal benefit employer', signed_on: '2026-04-15', assessment_updated: true,
        }] });
        render(<MyTaxCertificatesPage />);
        expect(getMyTerminalBenefitLetters).not.toHaveBeenCalled();
        fireEvent.click(screen.getByRole('button', { name: 'Terminal benefit letters' }));
        const region = screen.getByRole('region', { name: 'Terminal benefit letters' });
        expect(await within(region).findByText('Payroll updated the assessment after this letter was signed.')).toBeInTheDocument();
        fireEvent.click(within(region).getByRole('button', { name: 'Download PDF for TBL-RECORDED' }));
        expect(exportReportBlob).toHaveBeenCalledWith({ url: '/api/v1/payroll/my-tax-certificates/terminal-benefit-letters/7/file', format: 'pdf', filename: 'TBL-RECORDED.pdf' });
        await waitFor(() => expect(within(region).getByRole('button', { name: 'Download PDF for TBL-RECORDED' })).toBeEnabled());
        expect(acknowledgeMyTaxCertificate).not.toHaveBeenCalled();
    });
});

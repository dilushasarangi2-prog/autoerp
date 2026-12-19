/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/apiError';
import { endpoints } from '@/shared/api/endpoints';
import { formatMoney } from '@/shared/utils/formatMoney';
import { exportReportBlob } from '@/shared/utils/reportExport';
import { TerminalBenefitAnnualReview } from './components/TerminalBenefitAnnualReview';
import { TerminalBenefitAssessmentForm } from './components/TerminalBenefitAssessmentForm';
import { TerminalBenefitDetail } from './components/TerminalBenefitDetail';
import { TerminalBenefitScheduleEvidence } from './components/TerminalBenefitScheduleEvidence';
import { TerminalBenefitScheduleWorksheet } from './components/TerminalBenefitScheduleWorksheet';
import type { TerminalBenefitAssessment } from './payrollTypes';

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock('@/shared/api/apiClient', () => ({ apiClient: api }));
vi.mock('@/shared/utils/reportExport', () => ({ exportReportBlob: vi.fn() }));
vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({ roles: [], permissionsLoaded: true, permissions: ['payroll.pay-runs.approve', 'payroll.pay-runs.pay'] }),
}));

const assessment: TerminalBenefitAssessment = {
        source_url: 'https://www.ird.gov.lk/', currency: 'LKR', assessment_year_start: '2026-04-01',
        termination_date: '2026-11-30', retention_date: '2026-12-15', direction_deadline: '2027-03-15',
        concessionary_benefits: '5500000.00', concessionary_excess: '500000.00', concessionary_retention: '60000.00',
        standard_benefits: '0.00', standard_threshold_base: '1700000.00', standard_retention: '0.00',
        exempt_cash: '0.00', gross_cash: '5500000.00', non_cash_value: '0.00', retention_total: '60000.00',
        cash_after_retention: '5440000.00', retention_shortfall: '0.00',
};

it('collects the approval reference, shows the calculated liability and clears stale results on edit', async () => {
    api.post.mockResolvedValueOnce({ data: { data: assessment } });
    render(<TerminalBenefitAssessmentForm />);

    fireEvent.change(screen.getByLabelText('Last day of employment'), { target: { value: '2026-11-30' } });
    fireEvent.change(screen.getByLabelText('Benefit or retention date'), { target: { value: '2026-12-15' } });
    fireEvent.change(screen.getByLabelText('Taxable remuneration through termination'), { target: { value: '1700000' } });
    fireEvent.change(screen.getByLabelText('Retiring gratuity'), { target: { value: '5000000' } });
    fireEvent.change(screen.getByLabelText('Approved loss-of-employment compensation', { exact: true }), { target: { value: '500000' } });
    const reference = screen.getByLabelText('IRD scheme approval reference');
    expect(reference).toBeRequired();
    fireEvent.change(reference, { target: { value: 'CGIR-REFERENCE' } });
    fireEvent.click(screen.getByRole('button', { name: 'Calculate retention' }));

    await screen.findByText('Estimated amount to retain');
    expect(screen.getAllByText(formatMoney('60000.00', 'LKR'))).toHaveLength(2);
    expect(screen.getByText('IRD direction window ends', { exact: false })).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Retention preview' })).toHaveFocus());
    expect(api.post).toHaveBeenCalledWith(endpoints.payrollTerminalBenefitAssessment, {
        termination_date: '2026-11-30', retention_date: '2026-12-15', taxable_remuneration: '1700000',
        retiring_gratuity: '5000000', approved_compensation: '500000', scheme_approval_reference: 'CGIR-REFERENCE',
    });

    fireEvent.change(screen.getByLabelText('Retiring gratuity'), { target: { value: '4900000' } });
    await waitFor(() => expect(screen.queryByText('Estimated amount to retain')).toBeNull());
});

it('shows the recorded dates and warns when an employer review covers only part of its awards', async () => {
    const candidate = {
        id: 78, employee_name: 'Former Employee', employee_number: 'EMP-78', reference: 'YEAR-78', workspace: 'Paying workspace',
        termination_date: '2026-03-31', retention_date: '2026-04-01', status: 'resolved', resolution_action: 'direction',
        resolution_reference: 'Direction 78', direction_issued_date: '2026-04-05', direction_received_date: '2026-04-06', direction_deadline: '2026-06-30',
        employer: { legal_name: 'Reviewed Employer', tin_ending: '5678' }, schedule_employee_evidence: 'stale',
        gross_cash: '1000.00', non_cash: '0.00', assessed_retention: '120.00', employee_cash_paid: '880.00', employee_cash_due: '0.00',
        ird_payable: '120.00', ird_remitted: '120.00', direction_late: false, award_payment_dates: ['2026-04-01'], employee_release_dates: [],
        award_spans_assessment_years: true, remittance_dates: ['2026-04-06', '2026-04-08'], remittance_outside_assessment_year: false,
        resolution_movements: [{ action: 'direction', date: '2026-04-06' }],
        schedule_checks: ['award_outside_year', 'split_remittance'],
    };
    const results = { data: [candidate], current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 };
    api.get.mockResolvedValueOnce({ data: { data: [] } })
        .mockResolvedValueOnce({ data: { ...results, coverage: null } })
        .mockResolvedValueOnce({ data: { ...results,
            data: [{ ...candidate, schedule_checks: [...candidate.schedule_checks, 'duplicate_pay_sheet'] }],
            coverage: { legal_name: 'Reviewed Employer', tin_ending: '5678', confirmed_awards_outside_access: true,
                awards_without_employer_review: true, awards_with_duplicate_fields: 2 },
        } });

    render(<TerminalBenefitAnnualReview onClose={vi.fn()} canDownload />);
    await screen.findByRole('table');
    fireEvent.click(screen.getByRole('button', { name: 'Assessment evidence' }));
    expect(await screen.findByText(/Confirm the filing year/)).toBeInTheDocument();
    expect(screen.getByText(/single payment date in Schedule 02/)).toBeInTheDocument();
    expect(screen.getByText('Schedule 02 employee evidence needs a fresh review')).toBeInTheDocument();
    expect(screen.getByText(/Direction posted/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Review this employer for YEAR-78' }));
    expect(await screen.findByText(/verified awards in workspaces outside your access/)).toBeInTheDocument();
    expect(screen.getByText(/awards in the tenant still need employer review/)).toBeInTheDocument();
    expect(screen.getByText('2 accessible awards contain duplicate Schedule 02 fields.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Download Schedule 02 worksheet' })).not.toBeInTheDocument();
    expect(screen.getByText('Another reviewed award for this employer uses the same pay-sheet serial.')).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: /Reviewed Employer/ })).toHaveFocus();
    expect(api.get).toHaveBeenLastCalledWith(`${endpoints.payrollTerminalBenefits}/annual-review`, {
        params: { year: expect.any(Number), view: 'assessments', page: 1, employer_assessment: 78 }, signal: expect.any(AbortSignal),
    });

    const months = [
        { month: '2026-04', employee_cash: '100.00', employee_release: '20.00', non_cash: '0.00', retained: '90.00', ird_payable: '70.00', ird_remitted: '30.00' },
        { month: '2026-05', employee_cash: '0.00', employee_release: '0.00', non_cash: '0.00', retained: '0.00', ird_payable: '0.00', ird_remitted: '40.00' },
    ];
    api.get.mockResolvedValueOnce({ data: { data: months, coverage: { legal_name: 'Reviewed Employer', tin_ending: '5678',
        confirmed_awards_outside_access: true, awards_without_employer_review: false } } });
    fireEvent.click(screen.getByRole('button', { name: 'Monthly totals' }));
    expect(await screen.findByRole('columnheader', { name: 'Tax made payable to IRD' })).toBeInTheDocument();
    expect(screen.getByRole('heading', { name: /Reviewed Employer/ })).toBeInTheDocument();
    const april = screen.getByRole('row', { name: /April 2026/ });
    expect(within(april).getByText(`Retention returned ${formatMoney('20.00', 'LKR')}`)).toBeInTheDocument();
    expect(within(april).getByText(formatMoney('70.00', 'LKR'))).toBeInTheDocument();
    expect(within(april).getByText(formatMoney('30.00', 'LKR'))).toBeInTheDocument();
    const mobile = within(screen.getByRole('region', { name: 'Review one month' }));
    const monthSelect = mobile.getByLabelText('Month to review');
    expect(monthSelect).toHaveDisplayValue('Year total');
    expect(mobile.getAllByText(formatMoney('70.00', 'LKR'))).toHaveLength(2);
    fireEvent.change(monthSelect, { target: { value: '2026-05' } });
    expect(mobile.getByText(formatMoney('40.00', 'LKR'))).toBeInTheDocument();
    expect(mobile.queryByText(/Retention returned/)).not.toBeInTheDocument();
    expect(api.get).toHaveBeenLastCalledWith(`${endpoints.payrollTerminalBenefits}/annual-review`, {
        params: { year: expect.any(Number), view: 'months', employer_assessment: 78 }, signal: expect.any(AbortSignal),
    });
    api.get.mockResolvedValueOnce({ data: { data: months, coverage: null } });
    fireEvent.click(screen.getByRole('button', { name: 'Clear employer filter' }));
    await screen.findByRole('table');
    expect(screen.queryByRole('heading', { name: /Reviewed Employer/ })).not.toBeInTheDocument();
});

it('requires employer branch reconciliation and reports a worksheet validation failure', async () => {
    vi.mocked(exportReportBlob).mockRejectedValueOnce(new ApiError('Resolve the Schedule 02 checks in annual review.', 422));
    render(<TerminalBenefitScheduleWorksheet year={2025} employerAssessment={19} />);
    const download = screen.getByRole('button', { name: 'Download Schedule 02 worksheet' });
    expect(download).toBeDisabled();
    fireEvent.click(screen.getByRole('checkbox', { name: /I reconciled the awards/ }));
    expect(download).toBeEnabled();
    fireEvent.click(download);
    expect(await screen.findByRole('alert')).toHaveTextContent('Resolve the Schedule 02 checks in annual review.');
    expect(exportReportBlob).toHaveBeenCalledWith({
        url: `${endpoints.payrollTerminalBenefits}/annual-review/schedule02`,
        params: { year: 2025, employer_assessment: 19, branches_confirmed: 1 }, format: 'csv',
    });
});

it('requires a fresh human review after the Schedule 02 source records change', async () => {
    const previous = { employer: { legal_name: 'Reviewed Employer', tin_ending: '7766' },
        employee_identity: { legal_name: 'Verified Employee', identity_type: 'nic', identity_ending: '567V', tin_ending: '5678' },
        status: 'missing', token: 'previous-token' };
    const after = { ...previous, token: null, employee_identity: null };
    const history = { data: [], current_page: 1, last_page: 1, per_page: 4, from: null, to: null, total: 0 };
    api.get.mockResolvedValueOnce({ data: { ...history, sources: previous } })
        .mockResolvedValueOnce({ data: { ...history, sources: after } });
    api.post.mockRejectedValueOnce(new ApiError('The employee tax identity changed.', 409));
    render(<TerminalBenefitScheduleEvidence onBusy={vi.fn()} record={{
        id: 42, row_version: 4, status: 'posted', employee_number: 'TER-42', employee_name: 'Example Employee',
        assessment_reference: 'TER-REVIEW', non_cash_reference: null, termination_date: assessment.termination_date,
        retention_date: assessment.retention_date, direction_deadline: assessment.direction_deadline, assessment,
        inputs: { termination_date: assessment.termination_date, retention_date: assessment.retention_date, taxable_remuneration: '1750000' },
    }} />);

    fireEvent.click(screen.getByRole('button', { name: 'Schedule 02 employee evidence' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Record employee evidence' }));
    const form = screen.getByRole('form', { name: 'Record Schedule 02 employee evidence' });
    expect(within(form).getByLabelText('Name with initials')).toHaveFocus();
    fireEvent.change(within(form).getByLabelText('Name with initials'), { target: { value: 'E. Verified' } });
    fireEvent.change(within(form).getByLabelText('Pay-sheet serial'), { target: { value: '0007' } });
    fireEvent.change(within(form).getByLabelText('Start of employment'), { target: { value: '2019-04-01' } });
    fireEvent.change(within(form).getByLabelText('Employee evidence reference'), { target: { value: 'Contract 7' } });
    fireEvent.click(within(form).getByRole('checkbox'));
    fireEvent.click(within(form).getByRole('button', { name: 'Save employee evidence' }));
    await within(form).findByRole('alert');
    expect(api.post).toHaveBeenLastCalledWith(`${endpoints.payrollTerminalBenefits}/42/schedule02-evidence`, {
        name_with_initials: 'E. Verified', pay_sheet_serial: '0007', service_from: '2019-04-01', evidence_reference: 'Contract 7',
        expected_version: 0, source_token: 'previous-token', reviewed: true,
    });
    expect(within(form).getByRole('button', { name: 'Save employee evidence' })).toBeDisabled();
    fireEvent.click(within(form).getByRole('button', { name: 'Refresh sources' }));
    expect(await screen.findByText('Review the employee’s tax identity in HR first.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Record employee evidence' })).not.toBeInTheDocument();
});

it('requires refreshing a stale version before the user can try approving again', async () => {
    const refresh = vi.fn();
    api.post.mockRejectedValueOnce(new ApiError('The assessment changed. Refresh before trying again.', 409));
    render(<TerminalBenefitDetail onBusy={vi.fn()} onChanged={vi.fn()} onRefresh={refresh} record={{
        id: 42, row_version: 2, status: 'draft', employee_number: 'TER-42', employee_name: 'Example Employee',
        assessment_reference: 'TER-REVIEW', non_cash_reference: null, termination_date: assessment.termination_date,
        retention_date: assessment.retention_date, direction_deadline: assessment.direction_deadline, assessment,
        inputs: { termination_date: assessment.termination_date, retention_date: assessment.retention_date, taxable_remuneration: '1750000' },
    }} />);

    fireEvent.click(screen.getByRole('button', { name: 'Approve assessment' }));
    const form = screen.getByRole('form', { name: 'Approve assessment' });
    fireEvent.click(within(form).getByRole('button', { name: 'Approve assessment' }));
    await within(form).findByRole('alert');
    expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollTerminalBenefits}/42/approve`, { expected_version: 2 });
    expect(within(form).getByRole('button', { name: 'Approve assessment' })).toBeDisabled();
    fireEvent.click(within(form).getByRole('button', { name: 'Refresh assessment' }));
    expect(refresh).toHaveBeenCalledOnce();
});

it('finalizes a non-cash award with delivery evidence when no retention is due', async () => {
    const onChanged = vi.fn();
    const result = {
        ...assessment, retention_date: '2025-12-15', termination_date: '2025-11-30', direction_deadline: null,
        concessionary_benefits: '0.00', concessionary_excess: '0.00', concessionary_retention: '0.00',
        standard_benefits: '200000.00', standard_threshold_base: '1800000.00',
        gross_cash: '0.00', non_cash_value: '200000.00', retention_total: '0.00', cash_after_retention: '0.00',
    };
    const record = {
        id: 43, row_version: 2, status: 'approved' as const, employee_number: 'TER-43', employee_name: 'Example Employee',
        assessment_reference: 'TER-NONCASH', non_cash_reference: 'VALUATION', termination_date: result.termination_date,
        retention_date: result.retention_date, direction_deadline: null, assessment: result,
        inputs: { termination_date: result.termination_date, retention_date: result.retention_date, taxable_remuneration: '1600000' },
    };
    const finalized = { ...record, status: 'posted', row_version: 3 };
    api.post.mockResolvedValueOnce({ data: { data: finalized } });
    render(<TerminalBenefitDetail onBusy={vi.fn()} onChanged={onChanged} onRefresh={vi.fn()} record={record} />);

    fireEvent.click(screen.getByRole('button', { name: 'Finalize non-cash benefit' }));
    const form = screen.getByRole('form', { name: 'Finalize non-cash benefit' });
    const reference = within(form).getByLabelText('Benefit delivery reference');
    expect(reference).toBeRequired();
    fireEvent.change(reference, { target: { value: 'DELIVERY-2025' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Finalize non-cash benefit' }));
    await waitFor(() => expect(onChanged).toHaveBeenCalledWith(finalized));
    expect(api.post).toHaveBeenLastCalledWith(`${endpoints.payrollTerminalBenefits}/43/post`, {
        expected_version: 2, reference: 'DELIVERY-2025',
    });
});

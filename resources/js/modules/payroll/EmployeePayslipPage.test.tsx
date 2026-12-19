/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { expect, it, vi } from 'vitest';
import { endpoints } from '@/shared/api/endpoints';
import EmployeePayslipPage from './EmployeePayslipPage';

const api = vi.hoisted(() => ({ get: vi.fn() }));
const auth = vi.hoisted(() => ({ useOptionalAuth: vi.fn((): unknown => null) }));
const exportReportBlob = vi.hoisted(() => vi.fn());
vi.mock('@/shared/api/apiClient', () => ({ apiClient: api }));
vi.mock('@/modules/auth/AuthProvider', () => auth);
vi.mock('@/shared/utils/reportExport', () => ({ exportReportBlob }));

it('searches and paginates on the server, then loads the selected statement by keyboard', async () => {
    const original = { id: 1, employee: { display_name: 'Sample employee' }, payslip_number: 'PS-NEW', net_pay: '1210.50', status: 'draft' };
    const historical = {
        id: 2, employee: { display_name: 'Historical employee', employee_number: 'EMP-HIST' },
        pay_run: { pay_run_number: 'PR-ARCHIVE', pay_run_type: 'supplementary' }, payslip_number: 'PS-ARCHIVE',
        period_start: '2024-10-01T00:00:00.000000Z', period_end: '2024-10-31T00:00:00.000000Z',
        standard_days: '0.00', worked_days: '0.00', unpaid_leave_days: '0.00', absent_days: '0.00', overtime_hours: '0.00', double_time_hours: '0.00',
        net_pay: '12345.67', payment_method: 'bank_transfer', status: 'reversed',
        items: [{ id: 1, item_name: 'Employer expense reimbursement', item_type: 'excluded_reimbursement', amount: '12345.67' }],
    };
    api.get.mockImplementation(async (endpoint: string, { params }) => {
        if (endpoint.endsWith('/2')) return { data: { data: historical } };
        const data = params.page === 2 ? [historical] : [original];
        const last = params.search ? 2 : 1;
        return { data: { data, current_page: params.page, last_page: last, total: last, from: params.page, to: params.page } };
    });

    render(<EmployeePayslipPage />);
    expect(await screen.findByRole('button', { name: /PS-NEW/ })).toBeVisible();
    expect(screen.queryByRole('article')).not.toBeInTheDocument();
    fireEvent.change(screen.getByRole('textbox', { name: 'Search payslips' }), { target: { value: 'PR-ARCHIVE' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Next, go to page 2' }));
    const result = await screen.findByRole('button', { name: /PS-ARCHIVE/ });
    result.focus();
    await userEvent.setup().keyboard('{Enter}');

    const statement = await screen.findByRole('article', { name: 'Payslip' });
    await waitFor(() => expect(statement).toHaveFocus());
    expect(within(statement).getByText('reversed')).toBeVisible();
    expect(within(statement).getByText('Employer expense reimbursement')).toBeVisible();
    expect(within(statement).getByText('Excluded from APIT')).toBeVisible();
    expect(within(statement).queryByText('Standard days')).not.toBeInTheDocument();
    expect(within(statement).getByText('PR-ARCHIVE')).toBeVisible();
    expect(api.get).toHaveBeenCalledWith(endpoints.payrollPayslips,
        expect.objectContaining({ params: { search: 'PR-ARCHIVE', page: 2 } }));
});

it.each([
    { canPay: false, coverageGap: false },
    { canPay: true, coverageGap: true },
    { canPay: true, coverageGap: false },
])('opens the annual APIT review with payment permission $canPay and coverage gap $coverageGap', async ({ canPay, coverageGap }) => {
    const permissions = ['payroll.apit-certificates.review'];
    if (canPay) permissions.push('payroll.pay-runs.pay');
    auth.useOptionalAuth.mockReturnValue({ roles: [], permissionsLoaded: true, permissions });
    const paid = {
        id: 42, organization_unit_id: 5, employee: { display_name: 'Sample employee', employee_number: 'EMP-42' },
        payslip_number: 'PS-PAID', net_pay: '1000.00', status: 'paid', items: [],
        period_start: '2026-12-01', period_end: '2026-12-31', payment_method: 'bank_transfer',
    };
    const employer = {
        employer_name: 'Annual Example', employer_tin_ending: '4321', assessment_start: '2026-04-01', assessment_end: '2027-03-31',
        worksheets_supported: true,
        coverage: { confirmed_payroll_outside_access: coverageGap, unverified_payroll_outside_access: false, unverified_visible_payments: 0 },
        totals: { gross_taxable_remuneration: '1000.00', primary: '25.00', secondary: '2.00', unclassified: '0.00' },
        schedule_counts: { schedule_01: 1, schedule_03_candidate: 0, review: 0 },
        unreconciled_employees: 0,
        employees: { current_page: 1, last_page: 1, total: 1, data: [{
            employee_number: 'EMP-42', employee_name: 'Sample employee', payment_count: 1, workspaces: ['Main branch'],
            schedule: 'schedule_01', checks: ['employee_tin'], amounts: {
                taxable_cash: '1000.00', taxable_non_cash: '0.00', excluded_benefits: '0.00', gross_taxable_remuneration: '1000.00', tax_on_tax: '0.000000',
            }, tax: { primary: '25.00', secondary: '2.00', unclassified: '0.00' },
        }] },
    };
    api.get.mockImplementation(async (endpoint: string) => {
        if (endpoint.endsWith('/apit-annual-review')) return { data: { data: employer } };
        if (endpoint.endsWith('/42')) return { data: { data: paid } };
        return { data: { data: [paid], current_page: 1, last_page: 1, total: 1 } };
    });
    render(<EmployeePayslipPage />);
    fireEvent.click(await screen.findByRole('button', { name: /PS-PAID/ }));
    const open = await screen.findByRole('button', { name: 'Annual APIT review' });
    open.focus();
    const user = userEvent.setup();
    await user.keyboard('{Enter}');
    const review = screen.getByRole('dialog', { name: 'Annual APIT review' });
    expect(await within(review).findByRole('heading', { name: /Annual Example/ })).toBeVisible();
    if (coverageGap) expect(within(review).getByText(/workspace outside your access/)).toBeVisible();
    expect(within(review).getByText(/Verify the employee TIN/)).toBeVisible();
    expect(within(review).getAllByText('Secondary employment APIT')).toHaveLength(2);
    if (canPay && !coverageGap) {
        const schedule01 = within(review).getByRole('button', { name: 'Download Schedule 01' });
        const schedule03 = within(review).getByRole('button', { name: 'Download Schedule 03' });
        expect(schedule01).toBeDisabled();
        await user.click(within(review).getByRole('checkbox', { name: /I reconciled the worksheet population/ }));
        expect(schedule01).toBeEnabled();
        expect(schedule03).toBeDisabled();
        await user.click(schedule01);
        expect(exportReportBlob).toHaveBeenCalledWith({
            url: endpoints.payrollPayslips + '/42/apit-annual-review/worksheet',
            params: { schedule: '01', reconciled: 1 },
            format: 'csv',
        });
    } else {
        expect(within(review).queryByRole('button', { name: 'Download Schedule 01' })).not.toBeInTheDocument();
    }
    await user.keyboard('{Escape}');
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(open).toHaveFocus();
});

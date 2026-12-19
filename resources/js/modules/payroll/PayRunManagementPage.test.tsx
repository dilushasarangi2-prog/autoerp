/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { ApiError } from '@/shared/api/apiError';
import { endpoints } from '@/shared/api/endpoints';
import PayRunManagementPage from './PayRunManagementPage';

const api = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));
vi.mock('@/shared/api/apiClient', () => ({ apiClient: api }));
vi.mock('@/modules/auth/AuthProvider', () => ({ useAuth: () => ({ roles: ['super admin'], permissionsLoaded: true, permissions: [] }) }));
vi.mock('./components/PayrollEmployeeSelect', () => ({
    PayrollEmployeeSelect: ({ onChange }: { onChange: (employee: EmployeeIdentity) => void }) =>
        <button type="button" onClick={() => onChange({ id: 15, employee_number: 'EMP-15', display_name: 'Sample employee' })}>Choose employee</button>,
}));

const period = { id: 1, row_version: 3, organization_unit_id: 9, is_closed: false, name: 'December payroll', cycle_type: 'monthly', period_start: '2026-12-01', period_end: '2026-12-31', payout_date: '2026-12-31' };
const olderPeriod = { id: 2, name: 'October payroll', cycle_type: 'monthly', period_start: '2025-10-01', period_end: '2025-10-31' };
const run = {
    id: 23, row_version: 7, pay_run_number: 'PR-DEC', pay_period_id: period.id, period,
    status: 'calculated', pay_run_type: 'standard', total_employees: 4, total_gross_pay: '20000.00', total_net_pay: '18000.00',
};

function loadRun(payRun = run) {
    api.get.mockImplementation(async (endpoint: string) => ({
        data: { data: endpoint === endpoints.payrollPeriods ? [period] : [payRun], last_page: 1 },
    }));
}

describe('Pay run actions', () => {
    beforeEach(() => {
        vi.resetAllMocks();
    });

    it('confirms approval and sends the displayed run version', async () => {
        loadRun();
        api.post.mockResolvedValue({ data: { data: run } });
        render(<PayRunManagementPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Approve' }));
        const dialog = screen.getByRole('dialog', { name: 'Approve pay run' });
        expect(within(dialog).getByText(/PR-DEC/)).toBeVisible();
        expect(api.post).not.toHaveBeenCalled();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Approve' }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/23/approve`, { expected_version: 7 }));
    });

    it('shows a payment conflict and makes the list refresh actionable', async () => {
        loadRun({ ...run, status: 'approved', row_version: 8 });
        api.post.mockRejectedValue(new Error('An adjustment on this pay run changed.'));
        render(<PayRunManagementPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Post payroll' }));
        const dialog = screen.getByRole('dialog', { name: 'Post payroll payment' });
        expect(within(dialog).getByText(/journal date of Dec 31, 2026/i)).toBeVisible();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Post payroll' }));
        expect(await screen.findByRole('alert')).toHaveTextContent('An adjustment on this pay run changed.');
        expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/23/pay`, { expected_version: 8 });
        fireEvent.click(screen.getByRole('button', { name: 'Refresh list' }));
        await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    });

    it('shows original and reversal journal numbers on the pay run', async () => {
        const reversed = {
            ...run, status: 'reversed', finance_journal: {
                journal_number: 'JRN-DEC-12', reversals: [{ id: 82, journal_number: 'REV-JAN-01' }],
            },
        };
        loadRun(reversed);
        render(<PayRunManagementPage />);
        expect(await screen.findByText('Journal JRN-DEC-12')).toBeVisible();
        expect(screen.getByText('Reversal REV-JAN-01')).toBeVisible();
    });

    it('shows how to recover an empty calculation and leaves approval unavailable', async () => {
        const message = 'No employee payslips were calculated. Review employment dates and salary assignments, then recalculate or cancel the run.';
        const empty = { ...run, total_employees: 0, payslips_exists: false, posting_blocker: message };
        loadRun(empty);
        render(<PayRunManagementPage />);

        expect(await screen.findByText(message)).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Recalculate' })).toBeVisible();
        expect(screen.getByRole('button', { name: 'Cancel run' })).toBeVisible();
    });

    it('offers reversal for an old empty approval and posting for zero net pay with accounting activity', async () => {
        const previouslyApproved = {
            ...run, status: 'approved', pay_run_number: 'PR-EMPTY-APPROVAL', total_employees: 0,
            payslips_exists: false, posting_blocker: 'No employee payslips were calculated. Reverse the approval before continuing.',
        };
        const previouslyReversed = { ...previouslyApproved, id: 24, status: 'reversed', pay_run_number: 'PR-EMPTY-REVERSED' };
        const withDeductions = { ...run, id: 25, status: 'approved', pay_run_number: 'PR-FULL-DEDUCTION', total_net_pay: '0', posting_blocker: null };
        api.get.mockResolvedValue({ data: { data: [previouslyApproved, previouslyReversed, withDeductions] } });
        render(<PayRunManagementPage />);

        const emptyRow = within(await screen.findByRole('row', { name: /PR-EMPTY-APPROVAL/ }));
        expect(emptyRow.getByText(/Reverse the approval before continuing/)).toBeVisible();
        expect(emptyRow.getByRole('button', { name: 'Reverse' })).toBeVisible();
        expect(emptyRow.queryByRole('button', { name: 'Post payroll' })).not.toBeInTheDocument();
        const reversedRow = within(screen.getByRole('row', { name: /PR-EMPTY-REVERSED/ }));
        expect(reversedRow.queryByRole('button', { name: 'Start replacement' })).not.toBeInTheDocument();
        const deductionRow = within(screen.getByRole('row', { name: /PR-FULL-DEDUCTION/ }));
        expect(deductionRow.getByRole('button', { name: 'Post payroll' })).toBeVisible();
    });

    it('shows payroll recovery instructions from employment date validation', async () => {
        const instruction = 'Record the last employment day for employee EMP-15 in HR before continuing payroll.';
        loadRun({ ...run, status: 'draft' });
        api.post.mockRejectedValue(new ApiError('Validation failed.', 422, null, null, { employment_dates: [instruction] }));
        render(<PayRunManagementPage />);

        fireEvent.click(await screen.findByRole('button', { name: /^Calculate$/ }));

        expect(await screen.findByRole('alert')).toHaveTextContent(instruction);
    });

    it('explains how to replace an approval after payroll attendance changes', async () => {
        const instruction = 'Attendance or approved leave changed the payroll calculation for employee EMP-15. Review the records and reverse this approval and calculate a replacement.';
        loadRun({ ...run, status: 'approved' });
        api.post.mockRejectedValue(new ApiError('Validation failed.', 422, null, null, { attendance: [instruction] }));
        render(<PayRunManagementPage />);

        fireEvent.click(await screen.findByRole('button', { name: 'Post payroll' }));
        const dialog = screen.getByRole('dialog', { name: 'Post payroll payment' });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Post payroll' }));

        expect(await screen.findByRole('alert')).toHaveTextContent(instruction);
        expect(screen.getByRole('button', { name: 'Reverse' })).toBeVisible();
    });

    it('explains when a changed employee list requires a new standard run', async () => {
        const instruction = 'Employee EMP-15 now needs to be included in this pay run. Review the employee and salary assignment, then reverse this approval and start a new standard pay run.';
        loadRun({ ...run, status: 'approved' });
        api.post.mockRejectedValue(new ApiError('Validation failed.', 422, null, null, { payroll_coverage: [instruction] }));
        render(<PayRunManagementPage />);

        fireEvent.click(await screen.findByRole('button', { name: 'Post payroll' }));
        const dialog = screen.getByRole('dialog', { name: 'Post payroll payment' });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Post payroll' }));

        expect(await screen.findByRole('alert')).toHaveTextContent(instruction);
        expect(screen.getByRole('button', { name: 'Reverse' })).toBeVisible();
    });

    it('explains that calculation must be repeated after a payroll setup change', async () => {
        const instruction = 'Changes to withholding affect payroll for employee EMP-15. Review the setup and recalculate the pay run.';
        loadRun();
        api.post.mockRejectedValue(new ApiError('Validation failed.', 422, null, null, { payroll_setup: [instruction] }));
        render(<PayRunManagementPage />);

        fireEvent.click(await screen.findByRole('button', { name: 'Approve' }));
        const dialog = screen.getByRole('dialog', { name: 'Approve pay run' });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Approve' }));

        expect(await screen.findByRole('alert')).toHaveTextContent(instruction);
        expect(screen.getByRole('button', { name: 'Recalculate' })).toBeVisible();
    });

    it('shows the currency issue and reversal action when posting payroll', async () => {
        const instruction = 'Employee EMP-15 has a salary structure in a different currency. Review the salary assignment in the tenant’s base currency and reverse this approval and calculate a replacement.';
        loadRun({ ...run, status: 'approved' });
        api.post.mockRejectedValue(new ApiError('Validation failed.', 422, null, null, { payroll_currency: [instruction] }));
        render(<PayRunManagementPage />);

        fireEvent.click(await screen.findByRole('button', { name: 'Post payroll' }));
        const dialog = screen.getByRole('dialog', { name: 'Post payroll payment' });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Post payroll' }));

        expect(await screen.findByRole('alert')).toHaveTextContent(instruction);
        expect(screen.getByRole('button', { name: 'Reverse' })).toBeVisible();
    });

    it('searches historical periods and requests each page using the chosen period', async () => {
        api.get.mockImplementation(async (endpoint: string, { params }) => {
            if (endpoint === endpoints.payrollPeriods) return { data: { data: [olderPeriod], last_page: 1 } };
            const periodRun = { ...run, pay_run_number: `PR-OCT-${params.page}`, period: olderPeriod, pay_period_id: olderPeriod.id };
            const data = params.pay_period_id === olderPeriod.id ? [periodRun] : [run];
            const meta = { current_page: params.page, last_page: 2, from: params.page, to: params.page, total: 2 };
            return { data: { data, ...meta } };
        });
        render(<PayRunManagementPage />);
        expect(await screen.findByText('PR-DEC')).toBeVisible();

        const picker = screen.getByRole('combobox', { name: 'Pay period' });
        fireEvent.focus(picker);
        fireEvent.change(picker, { target: { value: 'October' } });
        await waitFor(() => expect(api.get).toHaveBeenCalledWith(endpoints.payrollPeriods,
            expect.objectContaining({ params: { search: 'October', page: 1, per_page: 20 } })));
        fireEvent.click(await screen.findByRole('option', { name: /October payroll/ }));
        expect(await screen.findByText('PR-OCT-1')).toBeVisible();
        expect(screen.queryByText('PR-DEC')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Next, go to page 2' }));
        expect(await screen.findByText('PR-OCT-2')).toBeVisible();
        expect(api.get).toHaveBeenCalledWith(endpoints.payrollPayRuns,
            expect.objectContaining({ params: { page: 2, pay_period_id: olderPeriod.id } }));
    });

    it('labels the new period form and restores focus after Escape', async () => {
        loadRun();
        render(<PayRunManagementPage />);
        await screen.findByText('PR-DEC');
        const open = screen.getByRole('button', { name: 'New pay period' });
        open.focus();
        fireEvent.click(open);
        const dialog = screen.getByRole('dialog', { name: 'New pay period' });
        expect(within(dialog).getByLabelText('Period name')).toBeRequired();
        expect(within(dialog).getByLabelText('Payout date')).toBeRequired();
        fireEvent.keyDown(dialog, { key: 'Escape' });
        await waitFor(() => expect(open).toHaveFocus());
        expect(dialog).not.toBeInTheDocument();
    });

    it('creates a weekly period with its own working days and shows its cycle', async () => {
        const weekly = {
            ...period, id: 3, name: 'December first week', cycle_type: 'weekly', total_working_days: 5,
            period_start: '2026-12-01', period_end: '2026-12-07', payout_date: '2026-12-09',
        };
        loadRun({ ...run, pay_period_id: weekly.id, period: weekly });
        api.post.mockResolvedValue({ data: { data: weekly } });
        render(<PayRunManagementPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'New pay period' }));
        const dialog = within(screen.getByRole('dialog', { name: 'New pay period' }));
        fireEvent.change(dialog.getByLabelText('Period name'), { target: { value: weekly.name } });
        fireEvent.change(dialog.getByLabelText('Pay cycle'), { target: { value: 'weekly' } });
        const workingDays = dialog.getByLabelText('Working days');
        expect(workingDays).toHaveValue(null);
        fireEvent.change(workingDays, { target: { value: '5' } });
        fireEvent.change(dialog.getByLabelText('Start date'), { target: { value: weekly.period_start } });
        fireEvent.change(dialog.getByLabelText('End date'), { target: { value: weekly.period_end } });
        fireEvent.change(dialog.getByLabelText('Payout date'), { target: { value: weekly.payout_date } });
        fireEvent.click(dialog.getByRole('button', { name: 'Save period' }));

        await waitFor(() => expect(api.post).toHaveBeenCalledWith(endpoints.payrollPeriods, {
            name: weekly.name, cycle_type: 'weekly', period_start: weekly.period_start, period_end: weekly.period_end,
            payout_date: weekly.payout_date, total_working_days: 5,
        }));
        expect(await screen.findByText(/Weekly · Dec 1, 2026 to Dec 7, 2026/)).toBeVisible();
        expect(within(await screen.findByRole('row', { name: /PR-DEC/ })).getByText('Weekly')).toBeVisible();
    });

    it('starts a linked draft from the reversed run version', async () => {
        loadRun({ ...run, status: 'reversed', pay_run_type: 'standard', row_version: 11 });
        api.post.mockResolvedValue({ data: { data: { ...run, id: 31, pay_run_number: 'PR-REPLACEMENT' } } });
        render(<PayRunManagementPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Start replacement' }));
        expect(await screen.findByText(/Replacement PR-REPLACEMENT is available/)).toBeVisible();
        expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/23/replacement`, { expected_version: 11 });
    });

    it('closes a workspace pay period with a version and keeps its audit history available', async () => {
        api.get.mockImplementation(async (endpoint: string) => {
            const data = endpoint === endpoints.payrollPeriods ? [period]
                : endpoint.endsWith('/events') ? [{ id: 1, is_closed: true, reason: 'Payroll reconciled', occurred_at: '2026-12-31T12:00:00Z' }]
                    : [run];
            return { data: { data, last_page: 1 } };
        });
        api.post.mockResolvedValue({ data: { data: { ...period, row_version: 4, workspace_is_closed: true } } });
        render(<PayRunManagementPage />);
        fireEvent.click(screen.getByRole('button', { name: 'Manage pay period' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Manage pay period' }));
        fireEvent.focus(dialog.getByRole('combobox', { name: 'Pay period' }));
        fireEvent.click(await dialog.findByRole('option', { name: /December payroll/ }));
        expect(dialog.getByRole('button', { name: 'Close period' })).toBeDisabled();
        fireEvent.change(dialog.getByLabelText('Reason for the change'), { target: { value: 'Payroll reconciled' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Close period' }));
        expect(await dialog.findByRole('status')).toHaveTextContent('Pay period closed.');
        expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPeriods}/1/close`, { expected_version: 3, reason: 'Payroll reconciled' });
        expect(dialog.getByRole('button', { name: 'Reopen period' })).toBeVisible();
        fireEvent.click(dialog.getByRole('button', { name: 'Show history' }));
        expect(await dialog.findByText('Payroll reconciled')).toBeVisible();
    });

    it('cancels an unapproved run with a version and a reason', async () => {
        loadRun({ ...run, status: 'draft' });
        api.post.mockResolvedValue({ data: { data: { ...run, status: 'cancelled' } } });
        render(<PayRunManagementPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Cancel run' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Cancel pay run PR-DEC' }));
        fireEvent.change(dialog.getByLabelText('Cancellation reason'), { target: { value: 'Duplicate draft' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Confirm cancellation' }));
        expect(await screen.findByRole('status')).toHaveTextContent('Pay run PR-DEC was cancelled.');
        expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/23/cancel`, { expected_version: 7, reason: 'Duplicate draft' });
    });

    it('shows payable adjustments without an employee filter and keeps selection to one employee', async () => {
        const formerEmployee = { id: 15, employee_number: 'EMP-15', display_name: 'Former employee' };
        const otherEmployee = { id: 16, employee_number: 'EMP-16', display_name: 'Another employee' };
        api.get.mockImplementation(async (endpoint: string) => {
            const data = endpoint === endpoints.payrollPeriods ? [period] : endpoint === endpoints.payrollAdjustments ? [
                { id: 27, row_version: 4, reason: 'Quarterly bonus', amount: '125.50', adjustment_type: 'bonus', employee_id: 15, employee: formerEmployee },
                { id: 28, row_version: 1, reason: 'Service bonus', amount: '40.00', adjustment_type: 'bonus', employee_id: 16, employee: otherEmployee },
            ] : [run];
            return { data: { data, last_page: 1 } };
        });
        api.post.mockResolvedValue({ data: { data: { ...run, id: 31, pay_run_number: 'PR-OFF-CYCLE' } } });
        render(<PayRunManagementPage />);
        fireEvent.click(screen.getByRole('button', { name: 'Start off-cycle run' }));
        const form = within(screen.getByRole('dialog', { name: 'Start off-cycle run' }));
        fireEvent.change(form.getByRole('combobox', { name: 'Run type' }), { target: { value: 'bonus' } });
        fireEvent.focus(form.getByRole('combobox', { name: 'Pay period' }));
        fireEvent.click(await form.findByRole('option', { name: /December payroll/ }));
        expect(await form.findByText('Former employee · EMP-15')).toBeVisible();
        fireEvent.click(await form.findByRole('checkbox', { name: /Quarterly bonus/ }));
        expect(form.getByRole('checkbox', { name: /Service bonus/ })).toBeDisabled();
        expect(form.getByRole('button', { name: 'Create draft for approval' })).toBeDisabled();
        fireEvent.change(form.getByRole('spinbutton', { name: 'Withholding tax' }), { target: { value: '25' } });
        fireEvent.change(form.getByRole('spinbutton', { name: 'Employee contributions' }), { target: { value: '10' } });
        fireEvent.change(form.getByRole('spinbutton', { name: 'Employer contributions' }), { target: { value: '12' } });
        fireEvent.change(form.getByRole('textbox', { name: 'Assessment reference' }), { target: { value: 'Reviewed assessment record' } });
        fireEvent.click(form.getByRole('button', { name: 'Create draft for approval' }));
        await waitFor(() => expect(api.post).toHaveBeenCalledWith(`${endpoints.payrollPayRuns}/off-cycle`, {
            pay_period_id: 1, pay_run_type: 'bonus', adjustments: [{ id: 27, expected_version: 4 }],
            withholding_tax: '25', employee_contribution: '10', employer_contribution: '12', assessment_reference: 'Reviewed assessment record',
        }));
    });
});

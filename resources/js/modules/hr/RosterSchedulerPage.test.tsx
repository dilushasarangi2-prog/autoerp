/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { ReactNode } from 'react';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/apiError';
import { configureBusinessTimeZone, shiftBusinessDate } from '@/shared/utils/businessDate';
import RosterSchedulerPage from './RosterSchedulerPage';

const authState = vi.hoisted(() => ({
    canView: true,
    canManage: true,
}));

const hrApiMocks = vi.hoisted(() => ({
    assignRotation: vi.fn(),
    assignShift: vi.fn(),
    cancelRotationAssignment: vi.fn(),
    cancelShiftAssignment: vi.fn(),
    cancelShiftReallocation: vi.fn(),
    cancelShiftSwap: vi.fn(),
    createHoliday: vi.fn(),
    createHolidayCalendar: vi.fn(),
    createRotationStep: vi.fn(),
    createShift: vi.fn(),
    createShiftBreak: vi.fn(),
    createShiftRotation: vi.fn(),
    deleteHoliday: vi.fn(),
    deleteHolidayCalendar: vi.fn(),
    deleteRotationStep: vi.fn(),
    deleteShift: vi.fn(),
    deleteShiftBreak: vi.fn(),
    deleteShiftRotation: vi.fn(),
    getRoster: vi.fn(),
    getShiftRotation: vi.fn(),
    listHolidayCalendars: vi.fn(),
    listHolidays: vi.fn(),
    listRotationAssignments: vi.fn(),
    listShiftAssignments: vi.fn(),
    listShiftBreaks: vi.fn(),
    listShiftReallocations: vi.fn(),
    listShiftRotations: vi.fn(),
    listShifts: vi.fn(),
    listShiftSwaps: vi.fn(),
    managerActionShiftSwap: vi.fn(),
    peerActionShiftSwap: vi.fn(),
    reallocateShiftCover: vi.fn(),
    requestShiftSwap: vi.fn(),
    reverseApprovedShiftSwap: vi.fn(),
    searchShiftSwapPeers: vi.fn(),
    searchShiftSwapRequesters: vi.fn(),
    updateHoliday: vi.fn(),
    updateHolidayCalendar: vi.fn(),
    updateRotationAssignment: vi.fn(),
    updateRotationStep: vi.fn(),
    updateShift: vi.fn(),
    updateShiftAssignment: vi.fn(),
    updateShiftBreak: vi.fn(),
    updateShiftReallocation: vi.fn(),
    updateShiftRotation: vi.fn(),
}));

vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({ user: { id: 1 } }),
}));

vi.mock('@/modules/auth/accessControl', () => ({
    hasPermission: (_auth: unknown, permission: string) => {
        if (permission === 'hr.shifts.view') return authState.canView;
        if (permission === 'hr.shifts.manage') return authState.canManage;
        return false;
    },
}));

vi.mock('@/app/errors/AccessDeniedPage', () => ({
    AccessDeniedPage: () => <div>Access Denied</div>,
}));

vi.mock('@/shared/components/ContentHeader', () => ({
    ContentHeader: ({ title, description }: { title: ReactNode; description?: ReactNode }) => (
        <div>
            <h1>{title}</h1>
            <p>{description}</p>
        </div>
    ),
}));

vi.mock('./components/EmployeeLookupSelect', () => ({
    EmployeeLookupSelect: ({ label }: { label?: string }) => <div>{label || 'EmployeeLookupSelect'}</div>,
}));

vi.mock('./components/HrShiftSelect', () => ({
    HrShiftSelect: ({ label }: { label?: string }) => <div>{label || 'HrShiftSelect'}</div>,
}));

vi.mock('./components/HrShiftRotationSelect', () => ({
    HrShiftRotationSelect: ({ label }: { label?: string }) => <div>{label || 'HrShiftRotationSelect'}</div>,
}));

vi.mock('./hrApi', () => hrApiMocks);

describe('RosterSchedulerPage (Phase 1B Shift Management)', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        authState.canView = true;
        authState.canManage = true;
        configureBusinessTimeZone('Asia/Colombo');

        hrApiMocks.getRoster.mockResolvedValue({ data: [] });
        hrApiMocks.listShifts.mockResolvedValue({
            data: [
                {
                    id: 10,
                    row_version: 3,
                    tenant_id: 1,
                    code: 'MORNING',
                    name: 'Morning Shift',
                    color: '#3B82F6',
                    start_time: '08:00:25',
                    end_time: '17:00:35',
                    is_overnight: false,
                    grace_in_minutes: 15,
                    grace_out_minutes: 15,
                    half_day_threshold_minutes: 240,
                    full_day_threshold_minutes: 480,
                    is_break_paid: false,
                    auto_deduct_break: false,
                    auto_deduct_break_minutes: 0,
                    auto_deduct_threshold_minutes: 300,
                    is_flexible: false,
                    status: 'active',
                    breaks: [],
                },
            ],
            meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
        });
        hrApiMocks.updateShift.mockResolvedValue({});
        hrApiMocks.listShiftAssignments.mockResolvedValue({ data: [] });
        hrApiMocks.listShiftBreaks.mockResolvedValue([]);
        hrApiMocks.listShiftSwaps.mockResolvedValue({ data: [], canRequestSwap: true });
        hrApiMocks.listShiftReallocations.mockResolvedValue({ data: [] });
        hrApiMocks.listShiftRotations.mockResolvedValue({ data: [] });
        hrApiMocks.listRotationAssignments.mockResolvedValue({ data: [] });
        hrApiMocks.listHolidayCalendars.mockResolvedValue({
            data: [
                {
                    id: 5,
                    row_version: 1,
                    code: 'LK-2026',
                    name: 'Sri Lanka 2026',
                    calendar_year: 2026,
                    is_default: true,
                    holidays_count: 1,
                },
            ],
        });
        hrApiMocks.listHolidays.mockResolvedValue({
            data: [
                {
                    id: 21,
                    row_version: 1,
                    calendar_id: 5,
                    name: 'New Year',
                    holiday_date: '2026-01-01',
                    is_mandatory: true,
                    is_comp_off_eligible: true,
                    overtime_multiplier: '2.00',
                },
            ],
        });
    });

    it('renders AccessDeniedPage when user lacks hr.shifts.view permission', () => {
        authState.canView = false;
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        expect(screen.getByText('Access Denied')).toBeInTheDocument();
    });

    it('shows clock-out times and next-day ends in the roster and shift list', async () => {
        const shift = {
            id: 21, code: 'NIGHT', name: 'Night shift', color: '#3B82F6', start_time: '22:00:00', end_time: '06:00:00',
            is_overnight: false, ends_next_day: true, breaks: [],
        };
        hrApiMocks.getRoster.mockImplementation(async ({ start_date }: { start_date: string }) => ({
            data: [{
                employee: { id: 9, employee_number: 'EMP-009', display_name: 'Nila Perera' },
                days: {
                    [start_date]: { shift, is_working: true, is_rest_day: false, is_holiday: false, holiday_name: null, source: 'specific_date' },
                    [shiftBusinessDate(start_date, 1)]: { shift: null, is_working: false, is_rest_day: false, is_holiday: false, holiday_name: null, source: 'outside_employment' },
                },
            }],
        }));
        hrApiMocks.listShifts.mockResolvedValue({ data: [shift] });

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        const roster = within(await screen.findByRole('region', { name: 'Shift schedule' }));
        expect(await roster.findByRole('cell', { name: 'NIGHT 22:00–06:00 Ends next day' })).toBeInTheDocument();
        expect(roster.getByRole('cell', { name: 'Outside employment' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('tab', { name: 'Shifts & Breaks' }));
        expect(await screen.findByRole('cell', { name: '22:00 to 06:00 Ends next day' })).toBeInTheDocument();
    });

    it('shows the offered hours in the swap list and manager confirmation', async () => {
        const swap = {
            id: 18, status: 'peer_accepted', row_version: 2,
            swap_date: '2026-12-10', target_swap_date: '2026-12-11', reason: 'Exchange coverage',
            requester_employee: { display_name: 'Requester' }, target_employee: { display_name: 'Peer' },
            requester_shift: { code: 'BASE', start_time: '08:00', end_time: '16:00' },
            target_shift: { code: 'BASE', start_time: '08:00', end_time: '16:00' },
            actions: { respond: false, review: true, withdraw: true },
            schedule: {
                requester_start_time: '11:15:00', requester_end_time: '17:15:00', requester_ends_next_day: false,
                target_start_time: '22:30:25', target_end_time: '06:00:30', target_ends_next_day: true,
            },
        };
        hrApiMocks.listShiftSwaps.mockResolvedValue({ data: [swap], canRequestSwap: true });
        hrApiMocks.managerActionShiftSwap.mockImplementation(async () => {
            hrApiMocks.listShiftSwaps.mockResolvedValue({
                data: [{ ...swap, status: 'manager_approved', manager_notes: 'Hours confirmed', actions: { respond: false, review: false, withdraw: false } }],
                canRequestSwap: true,
            });
        });

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shift Swaps' }));
        const region = await screen.findByRole('region', { name: 'Shift swap requests' });
        expect(await within(region).findByText('22:30:25–06:00:30')).toBeInTheDocument();
        expect(within(region).getByText('Ends next day')).toBeInTheDocument();
        fireEvent.click(within(region).getByRole('button', { name: 'Approve' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Approve Shift Swap' }));
        expect(dialog.getByText('11:15–17:15')).toBeInTheDocument();
        expect(dialog.getByText('22:30:25–06:00:30')).toBeInTheDocument();
        fireEvent.change(dialog.getByLabelText('Manager notes'), { target: { value: 'Hours confirmed' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Approve Swap' }));
        await waitFor(() => expect(hrApiMocks.managerActionShiftSwap).toHaveBeenCalledWith(18, true, 'Hours confirmed', 2));
        expect(await screen.findByText('Manager note Hours confirmed')).toBeInTheDocument();
    });

    it('shows only the actions the server permits on each swap', async () => {
        authState.canManage = false;
        const pending = {
            status: 'pending_peer', row_version: 1,
            swap_date: '2026-12-10', target_swap_date: '2026-12-11',
        };
        hrApiMocks.listShiftSwaps.mockResolvedValue({
            canRequestSwap: false,
            data: [
                { ...pending, id: 1, reason: 'Own request', actions: { respond: false, review: false, withdraw: true } },
                { ...pending, id: 2, reason: 'Respond as peer', actions: { respond: true, review: false, withdraw: false } },
                { ...pending, id: 3, reason: 'Read-only request', actions: { respond: false, review: false, withdraw: false } },
            ],
        });

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shift Swaps' }));
        const own = within(await screen.findByRole('row', { name: /Own request/ }));
        const peer = within(screen.getByRole('row', { name: /Respond as peer/ }));
        const other = within(screen.getByRole('row', { name: /Read-only request/ }));
        expect(own.getByRole('button', { name: 'Withdraw' })).toBeEnabled();
        expect(own.queryByRole('button', { name: 'Peer Accept' })).toBeNull();
        expect(peer.getByRole('button', { name: 'Peer Accept' })).toBeEnabled();
        expect(peer.queryByRole('button', { name: 'Withdraw' })).toBeNull();
        expect(other.queryByRole('button')).toBeNull();
        expect(screen.queryByRole('button', { name: '+ Request Swap' })).toBeNull();
    });

    it('preserves a recurring assignment’s effective dates and custom timing when it is edited', async () => {
        hrApiMocks.listShiftAssignments.mockResolvedValue({
            data: [{
                id: 33, row_version: 5, assignment_type: 'recurring', day_of_week: 1,
                start_date: '2026-12-07', end_date: '2026-12-28', is_cancelled: false,
                is_custom_timing: true, custom_start_time: '09:00:25', custom_end_time: '17:00:35',
                employee: { id: 9, display_name: 'Nila Perera', employee_number: 'EMP-009' },
                shift: { id: 10, code: 'MORNING', name: 'Morning Shift' },
            }],
        });
        hrApiMocks.updateShiftAssignment.mockResolvedValue({});

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        expect(await screen.findByRole('region', { name: 'Shift schedule' })).toHaveAttribute('tabindex', '0');
        fireEvent.click(screen.getByRole('tab', { name: 'Shift Assignments' }));
        expect(screen.getByRole('combobox', { name: 'Status' })).toHaveValue('active');
        const assignmentRow = within(await screen.findByRole('row', { name: /Nila Perera/ }));
        fireEvent.click(assignmentRow.getByRole('button', { name: 'Edit' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Edit Shift Assignment' }));
        expect(dialog.getByLabelText('Effective from')).toHaveValue('2026-12-07');
        expect(dialog.getByLabelText('Effective through')).toHaveValue('2026-12-28');
        expect(dialog.getByLabelText('Custom start time')).toHaveValue('09:00:25');
        expect(dialog.getByLabelText('Custom end time')).toHaveValue('17:00:35');
        fireEvent.click(dialog.getByRole('button', { name: 'Update Assignment' }));

        await waitFor(() => expect(hrApiMocks.updateShiftAssignment).toHaveBeenCalledWith(33, expect.objectContaining({
            start_date: '2026-12-07', end_date: '2026-12-28', expected_version: 5,
            custom_start_time: '09:00:25', custom_end_time: '17:00:35',
        })));
    });

    it('keeps the rotation steps closed when their request finishes after dismissal', async () => {
        const rotation = { id: 12, row_version: 1, name: 'Night cycle', code: 'NIGHTS', cycle_days: 2, status: 'active', steps: [] };
        hrApiMocks.listShiftRotations.mockResolvedValue({ data: [rotation] });
        let finishRequest: (value: typeof rotation) => void = () => undefined;
        hrApiMocks.getShiftRotation.mockImplementation(() => new Promise<typeof rotation>((resolve) => { finishRequest = resolve; }));

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Rotations & Assignments' }));
        const row = within(await screen.findByRole('row', { name: /Night cycle/ }));
        fireEvent.click(row.getByRole('button', { name: 'Steps' }));
        const dialog = await screen.findByRole('dialog', { name: 'Night cycle rotation steps' });
        await waitFor(() => expect(hrApiMocks.getShiftRotation).toHaveBeenCalled());
        fireEvent.click(within(dialog).getByRole('button', { name: 'Close modal' }));
        await act(async () => finishRequest(rotation));
        expect(screen.queryByRole('dialog', { name: 'Night cycle rotation steps' })).toBeNull();
    });

    it('keeps rejection available when finalized attendance prevents swap approval', async () => {
        hrApiMocks.listShiftSwaps.mockResolvedValue({ data: [{
            id: 71, row_version: 2, requester_employee: { id: 2, display_name: 'Finalized swap requester' },
            swap_date: '2027-01-07', target_swap_date: '2027-01-08', status: 'peer_accepted',
            reason: 'Requested before close', actions: { review: true, approval_blocked: true },
        }, {
            id: 72, row_version: 2, requester_employee: { id: 3, display_name: 'Open swap requester' },
            swap_date: '2027-01-07', target_swap_date: '2027-01-08', status: 'peer_accepted',
            reason: 'Open dates', actions: { review: true },
        }] });
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        fireEvent.click(screen.getByRole('tab', { name: 'Shift Swaps' }));
        const finalized = within(await screen.findByRole('row', { name: /Finalized swap requester/ }));
        expect(finalized.getByText('Attendance finalized')).toBeVisible();
        expect(finalized.queryByRole('button', { name: 'Approve' })).toBeNull();
        expect(finalized.getByRole('button', { name: 'Reject' })).toBeVisible();
        const open = within(screen.getByRole('row', { name: /Open swap requester/ }));
        expect(open.getByRole('button', { name: 'Approve' })).toBeVisible();
    });

    it('preserves the reversal reason on a roster conflict and shows the retained approval after retry', async () => {
        const swap = {
            id: 7, row_version: 2, requester_employee: { id: 2, display_name: 'Swap requester' },
            swap_date: '2027-01-07', target_swap_date: '2027-01-08', status: 'manager_approved',
            reason: 'Original request', manager_notes: 'Original approval', actions: { reverse_approval: true },
        };
        const message = 'The roster change would overlap a scheduled shift across 2027-01-07 and 2027-01-08.';
        hrApiMocks.listShiftSwaps.mockResolvedValue({ data: [swap] });
        hrApiMocks.reverseApprovedShiftSwap
            .mockRejectedValueOnce(new ApiError('Validation failed.', 422, null, null, { schedule: [message] }))
            .mockImplementationOnce(async () => {
                hrApiMocks.listShiftSwaps.mockResolvedValue({ data: [{ ...swap, actions: { reverse_approval: false },
                    reversal: { requester_restored: false, target_restored: true, reason: 'Employment ended' } }] });
            });
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shift Swaps' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Reverse approved swap' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Reverse approved swap' }));
        const reason = dialog.getByLabelText('Reversal reason');
        fireEvent.change(reason, { target: { value: 'Employment ended' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Restore shifts' }));
        const alert = await dialog.findByRole('alert');
        expect(alert).toHaveFocus();
        expect(alert).toHaveTextContent(message);
        expect(reason).toHaveValue('Employment ended');
        fireEvent.click(dialog.getByRole('button', { name: 'Restore shifts' }));
        expect(await screen.findByText('Peer’s shift restored')).toBeVisible();
        const row = within(screen.getByRole('row', { name: /Swap requester/ }));
        expect(row.getByText('Manager Approved')).toBeVisible();
        expect(row.getByText(/Original approval/)).toBeVisible();
        expect(hrApiMocks.reverseApprovedShiftSwap).toHaveBeenCalledWith(7, 2, 'Employment ended');
    });

    it('shows staffing review warnings on the roster, cover and swap lists', async () => {
        const date = '2027-01-07';
        const employee = { id: 2, display_name: 'Affected employee', employee_number: 'EMP-02' };
        hrApiMocks.getRoster.mockImplementation(async ({ start_date }: { start_date: string }) => ({ data: [{
            employee, days: { [start_date || date]: {
                source: 'reallocation_absent', shift: null, is_working: false, is_rest_day: false, is_holiday: false,
                holiday_name: null, staffing_issues: ['cover_outside_employment'],
            } },
        }] }));
        hrApiMocks.listShiftReallocations.mockResolvedValue({ data: [{
            id: 5, row_version: 1, reallocation_date: date, reason_code: 'sick_cover',
            staffing_issues: ['cover_outside_employment', 'cover_unavailable'],
            absent_employee: employee, cover_employee: { id: 3, display_name: 'Cover employee', employee_number: 'EMP-03' },
        }] });
        hrApiMocks.listShiftSwaps.mockResolvedValue({ data: [{
            id: 7, row_version: 2, requester_employee: employee, swap_date: date, target_swap_date: date,
            status: 'manager_approved', reason: 'Requested handoff',
            staffing_issues: ['target_outside_employment', 'requester_unavailable'],
        }] });
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        const warning = await screen.findByRole('cell', { name: /Cover needed.*Cover shift outside employment/ });
        expect(warning).toBeVisible();
        fireEvent.click(screen.getByRole('tab', { name: 'Shift Reallocations' }));
        const coverRow = within(await screen.findByRole('row', { name: /Affected employee/ }));
        expect(coverRow.getByText('Cover shift outside employment')).toBeVisible();
        expect(coverRow.getByText('Cover employee unavailable for the shift')).toBeVisible();
        fireEvent.click(screen.getByRole('tab', { name: 'Shift Swaps' }));
        const swapRow = within(await screen.findByRole('row', { name: /Affected employee/ }));
        expect(swapRow.getByText('Peer’s incoming shift outside employment')).toBeVisible();
        expect(swapRow.getByText('Swap requester unavailable for the incoming shift')).toBeVisible();
        expect(swapRow.getByText(/Manager Approved/)).toBeVisible();
    });

    it('keeps all selected dates when the first employee has only a retained finalized day', async () => {
        hrApiMocks.getRoster.mockImplementation(async ({ start_date, end_date }: { start_date: string; end_date: string }) => ({ data: [{
            employee: { id: 20, display_name: 'Transferred employee', employee_number: 'HIST-20' },
            days: { [start_date]: {
                shift: { id: 5, name: 'Recorded shift', code: 'HIST-SHIFT', start_time: '09:00', end_time: '17:00', ends_next_day: false },
                source: 'date_range', is_working: true, is_rest_day: false, is_holiday: false, holiday_name: null, finalized: true,
            } },
        }, {
            employee: { id: 21, display_name: 'Current employee', employee_number: 'OPEN-21' },
            days: { [end_date]: {
                shift: { id: 6, name: 'Open shift', code: 'OPEN-SHIFT', start_time: '08:00', end_time: '16:00', ends_next_day: false },
                source: 'date_range', is_working: true, is_rest_day: false, is_holiday: false, holiday_name: null,
            } },
        }] }));
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        const row = within(await screen.findByRole('row', { name: /Transferred employee/ }));
        expect(row.getByText('Finalized')).toBeVisible();
        expect(row.getByText('HIST-SHIFT')).toBeVisible();
        expect(row.getAllByRole('cell', { name: '–' })).toHaveLength(6);
        expect(within(screen.getByRole('row', { name: /Current employee/ })).getByText('OPEN-SHIFT')).toBeVisible();
    });

    it('applies the employee search to the selected dates', async () => {
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        await screen.findByText('No employees found for this period.');

        fireEvent.change(screen.getByRole('searchbox', { name: 'Employee name or number' }), { target: { value: '  HIST-20  ' } });
        fireEvent.click(screen.getByRole('button', { name: 'Apply filters' }));

        expect(await screen.findByText('No employees match this search for the selected dates.')).toBeVisible();
        expect(hrApiMocks.getRoster).toHaveBeenLastCalledWith({
            start_date: screen.getByLabelText('From').getAttribute('value'),
            end_date: screen.getByLabelText('To').getAttribute('value'),
            search: 'HIST-20', page: 1,
        }, expect.any(AbortSignal));
    });

    it('shows finalized cover as read-only and keeps actions on open cover', async () => {
        hrApiMocks.listShiftReallocations.mockResolvedValue({ data: [{
            id: 19, row_version: 1, reallocation_date: '2027-01-08', reason_code: 'sick_cover', attendance_finalized: true,
            absent_employee: { id: 2, display_name: 'Closed cover staff', employee_number: 'CLOSED-02' },
        }, {
            id: 20, row_version: 1, reallocation_date: '2027-01-09', reason_code: 'sick_cover', attendance_finalized: false,
            absent_employee: { id: 3, display_name: 'Open cover staff', employee_number: 'OPEN-03' },
        }] });
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        fireEvent.click(screen.getByRole('tab', { name: 'Shift Reallocations' }));
        const finalized = within(await screen.findByRole('row', { name: /Closed cover staff/ }));
        expect(finalized.getByText('Attendance finalized')).toBeVisible();
        expect(finalized.queryByRole('button', { name: 'Edit' })).toBeNull();
        expect(finalized.queryByRole('button', { name: 'Remove' })).toBeNull();
        const open = within(screen.getByRole('row', { name: /Open cover staff/ }));
        expect(open.getByRole('button', { name: 'Edit' })).toBeVisible();
        expect(open.getByRole('button', { name: 'Remove' })).toBeVisible();
    });

    it('focuses reallocation conflicts and retains the draft and saved cover', async () => {
        const conflict = 'The roster change would overlap a scheduled shift across 2027-01-07 and 2027-01-08.';
        const rejection = new ApiError('Validation failed.', 422, null, null, { schedule: [conflict] });
        hrApiMocks.listShiftReallocations.mockResolvedValue({ data: [{
            id: 18, row_version: 4, reallocation_date: '2027-01-08', reason_code: 'sick_cover', notes: null,
            absent_employee: { id: 2, display_name: 'Absent staff', employee_number: 'ABS-02' },
            cover_employee: { id: 3, display_name: 'Original cover', employee_number: 'COVER-03' },
            shift: { id: 9, code: 'MORNING', name: 'Morning shift' },
        }] });
        hrApiMocks.updateShiftReallocation.mockRejectedValueOnce(rejection);
        hrApiMocks.cancelShiftReallocation.mockRejectedValueOnce(rejection);
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        fireEvent.click(screen.getByRole('tab', { name: 'Shift Reallocations' }));
        const row = await screen.findByRole('row', { name: /Original cover/ });
        fireEvent.click(within(row).getByRole('button', { name: 'Edit' }));
        const edit = within(screen.getByRole('dialog', { name: 'Edit shift cover' }));
        const date = edit.getByLabelText('Reallocation date');
        fireEvent.change(date, { target: { value: '2027-01-09' } });
        fireEvent.click(edit.getByRole('button', { name: 'Save changes' }));
        const editError = await edit.findByRole('alert');
        expect(editError).toHaveTextContent(conflict);
        expect(editError.parentElement).toHaveFocus();
        expect(date).toHaveValue('2027-01-09');
        expect(hrApiMocks.updateShiftReallocation).toHaveBeenCalledWith(18, expect.objectContaining({ expected_version: 4, reallocation_date: '2027-01-09' }));
        fireEvent.click(edit.getByRole('button', { name: 'Cancel' }));

        fireEvent.click(within(row).getByRole('button', { name: 'Remove' }));
        const confirm = within(screen.getByRole('dialog', { name: 'Remove shift cover' }));
        fireEvent.click(confirm.getByRole('button', { name: 'Remove cover' }));
        const removeError = await screen.findByRole('alert');
        expect(removeError).toHaveTextContent(conflict);
        expect(removeError.parentElement).toHaveFocus();
        expect(hrApiMocks.cancelShiftReallocation).toHaveBeenCalledWith(18, 4);
        expect(await screen.findByRole('row', { name: /Original cover/ })).toBeInTheDocument();
    });

    it('focuses a rejected rotation edit and explains what shortening a cycle removes', async () => {
        const rotation = { id: 12, row_version: 3, name: 'Night cycle', code: 'NIGHTS', cycle_days: 9, status: 'active', steps: [] };
        hrApiMocks.listShiftRotations.mockResolvedValue({ data: [rotation] });
        const conflict = 'The roster change would overlap a scheduled shift across 2027-03-11 and 2027-03-12.';
        hrApiMocks.updateShiftRotation.mockRejectedValueOnce(new ApiError('The given data was invalid.', 422, null, null, { schedule: [conflict] }));
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        fireEvent.click(screen.getByRole('tab', { name: 'Rotations & Assignments' }));
        fireEvent.click(within(await screen.findByRole('row', { name: /Night cycle/ })).getByRole('button', { name: 'Edit' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Edit rotation NIGHTS' }));
        const length = dialog.getByRole('spinbutton', { name: 'Cycle length (days)' });
        fireEvent.change(length, { target: { value: '8' } });
        expect(length).toHaveAccessibleDescription('Saving removes any steps after day 8.');
        fireEvent.click(dialog.getByRole('button', { name: 'Update Rotation' }));

        const alert = await dialog.findByRole('alert');
        expect(alert).toHaveTextContent(conflict);
        expect(alert).toHaveFocus();
        expect(length).toHaveValue(8);
        expect(hrApiMocks.updateShiftRotation).toHaveBeenCalledWith(12, expect.objectContaining({ cycle_days: 8, expected_version: 3 }));
    });

    it('renders all 7 shift management tabs and preserves precise clocks on shift update', async () => {
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        expect(screen.getByRole('tab', { name: 'Roster Grid' })).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Shifts & Breaks' })).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Shift Assignments' })).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Shift Swaps' })).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Shift Reallocations' })).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Rotations & Assignments' })).toBeInTheDocument();
        expect(screen.getByRole('tab', { name: 'Holiday Calendars' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('tab', { name: 'Shifts & Breaks' }));

        await waitFor(() => {
            expect(hrApiMocks.listShifts).toHaveBeenCalledWith({ page: 1, per_page: 25 }, expect.any(AbortSignal));
        });

        fireEvent.click(within(await screen.findByRole('row', { name: /Morning Shift/ })).getByRole('button', { name: 'Edit' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Edit Shift: MORNING' }));
        expect(dialog.getByLabelText('Start time')).toHaveValue('08:00:25');
        expect(dialog.getByLabelText('End time')).toHaveValue('17:00:35');
        fireEvent.change(dialog.getByLabelText('Name'), { target: { value: 'Renamed shift' } });
        fireEvent.click(screen.getByRole('button', { name: 'Update Shift' }));

        await waitFor(() => {
            expect(hrApiMocks.updateShift).toHaveBeenCalledWith(
                10,
                expect.objectContaining({
                    code: 'MORNING',
                    name: 'Renamed shift',
                    start_time: '08:00:25',
                    end_time: '17:00:35',
                    expected_version: 3,
                }),
            );
        });
    });

    it('hides manage actions when user lacks hr.shifts.manage permission and loads holiday calendars', async () => {
        authState.canManage = false;
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        expect(screen.queryByRole('button', { name: '+ Assign Shift' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Request Swap' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('tab', { name: 'Holiday Calendars' }));

        await waitFor(() => {
            expect(hrApiMocks.listHolidayCalendars).toHaveBeenCalledWith({
                calendar_year: undefined,
                page: 1,
                per_page: 25,
            }, expect.any(AbortSignal));
            expect(screen.getAllByText('Sri Lanka 2026').length).toBeGreaterThan(0);
        });

        await waitFor(() => {
            expect(hrApiMocks.listHolidays).toHaveBeenCalledWith(5, { page: 1, per_page: 50 }, expect.any(AbortSignal));
            expect(screen.getAllByText('New Year').length).toBeGreaterThan(0);
        });

        expect(screen.queryByRole('button', { name: '+ New Holiday Calendar' })).not.toBeInTheDocument();
    });

    it('ignores holidays from a previous calendar and defaults new dates to the selected year', async () => {
        hrApiMocks.listHolidayCalendars.mockResolvedValue({ data: [
            { id: 5, code: 'FIRST', name: 'First calendar', calendar_year: 2026, is_default: true, holidays_count: 1 },
            { id: 6, code: 'FUTURE', name: 'Future calendar', calendar_year: 2100, is_default: true, holidays_count: 0 },
        ] });
        let completeFirst: ((value: { data: { id: number; name: string; holiday_date: string }[] }) => void) | undefined;
        const first = new Promise<{ data: { id: number; name: string; holiday_date: string }[] }>((resolve) => { completeFirst = resolve; });
        hrApiMocks.listHolidays.mockImplementation((id: number) => id === 5 ? first : Promise.resolve({ data: [] }));
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        fireEvent.click(screen.getByRole('tab', { name: 'Holiday Calendars' }));
        const future = await screen.findByRole('row', { name: /Future calendar/ });
        await waitFor(() => expect(hrApiMocks.listHolidays).toHaveBeenCalledWith(5, expect.anything(), expect.any(AbortSignal)));
        const firstSignal = hrApiMocks.listHolidays.mock.calls[0][2] as AbortSignal;
        fireEvent.click(within(future).getByRole('button', { name: 'View holidays' }));
        expect(screen.getByRole('heading', { name: /Holidays.*Future calendar/ })).toHaveFocus();
        await screen.findByText('No holidays added to this calendar yet.');
        expect(firstSignal.aborted).toBe(true);
        await act(async () => completeFirst?.({ data: [{ id: 99, name: 'Outdated holiday', holiday_date: '2026-01-01' }] }));
        expect(screen.queryByText('Outdated holiday')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: '+ Add Holiday' }));
        const date = within(screen.getByRole('dialog')).getByLabelText('Date');
        expect(date).toHaveValue('2100-01-01');
        expect(date).toHaveAttribute('max', '2100-12-31');
    });

    it('focuses a rejected holiday change and retains the edited date', async () => {
        const message = 'The roster change would overlap a scheduled shift across 2025-12-31 and 2026-01-01.';
        hrApiMocks.updateHoliday.mockRejectedValueOnce(new ApiError('The given data was invalid.', 422, null, null, { schedule: [message] }));
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });

        fireEvent.click(screen.getByRole('tab', { name: 'Holiday Calendars' }));
        const row = await screen.findByRole('row', { name: /New Year/ });
        fireEvent.click(within(row).getByRole('button', { name: 'Edit New Year' }));
        const dialog = within(screen.getByRole('dialog'));
        const date = dialog.getByLabelText('Date');
        fireEvent.change(date, { target: { value: '2026-01-02' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Update Holiday' }));

        const error = await dialog.findByRole('alert');
        expect(error).toHaveTextContent(message);
        await waitFor(() => expect(error).toHaveFocus());
        expect(date).toHaveValue('2026-01-02');
        expect(hrApiMocks.updateHoliday).toHaveBeenCalledWith(21, expect.objectContaining({ holiday_date: '2026-01-02', expected_version: 1 }));
    });

    it('keeps proposed shift hours visible when the roster rejects an overlap', async () => {
        hrApiMocks.updateShift.mockRejectedValueOnce(
            new ApiError('The given data was invalid.', 422, null, null, {
                schedule: ['The roster change would overlap a cover shift across 2026-12-10 and 2026-12-11.'],
            }),
        );

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shifts & Breaks' }));

        fireEvent.click(within(await screen.findByRole('row', { name: /Morning Shift/ })).getByRole('button', { name: 'Edit' }));
        const dialog = screen.getByRole('dialog');
        const start = within(dialog).getByLabelText('Start time');
        fireEvent.change(start, { target: { value: '05:59:59' } });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Update Shift' }));

        await waitFor(() => {
            expect(within(dialog).getByRole('alert')).toHaveTextContent(
                'The roster change would overlap a cover shift across 2026-12-10 and 2026-12-11.',
            );
        });
        expect(start).toHaveValue('05:59:59');
        expect(within(dialog).getByRole('alert')).toHaveFocus();
    });

    it('focuses a rejected break update, keeps the draft, and can save a later change', async () => {
        hrApiMocks.listShiftBreaks.mockResolvedValue([
            {
                id: 31,
                row_version: 1,
                shift_id: 10,
                name: 'Lunch',
                break_type: 'meal',
                start_time: '12:00:15',
                end_time: '12:30:45',
                duration_minutes: 30,
                is_paid: false,
                is_mandatory: true,
            },
        ]);
        const message = 'Attendance for 2027-01-18 is finalized. Its scheduled shift cannot be changed.';
        hrApiMocks.updateShiftBreak
            .mockRejectedValueOnce(new ApiError('Validation failed.', 422, null, null, { schedule: [message] }))
            .mockResolvedValueOnce({});
        hrApiMocks.createShiftBreak.mockResolvedValueOnce({});

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shifts & Breaks' }));

        fireEvent.click(within(await screen.findByRole('row', { name: /Morning Shift/ })).getByRole('button', { name: 'Breaks' }));

        const dialog = await screen.findByRole('dialog');
        await waitFor(() => {
            expect(hrApiMocks.listShiftBreaks).toHaveBeenCalledWith(10, expect.any(AbortSignal));
            expect(within(dialog).getByText('Lunch')).toBeInTheDocument();
        });
        expect(within(dialog).getByRole('button', { name: 'Edit Lunch' })).toBeEnabled();
        expect(within(dialog).getByRole('button', { name: 'Delete Lunch' })).toBeEnabled();
        fireEvent.click(within(dialog).getByRole('button', { name: 'Edit Lunch' }));
        expect(within(dialog).getByLabelText('Start time (optional)')).toHaveValue('12:00:15');
        expect(within(dialog).getByLabelText('End time (optional)')).toHaveValue('12:30:45');
        const duration = within(dialog).getByLabelText('Duration (minutes)');
        fireEvent.change(duration, { target: { value: 35 } });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Update Break' }));
        const alert = await within(dialog).findByRole('alert');
        expect(alert).toHaveTextContent(message);
        expect(alert).toHaveFocus();
        expect(duration).toHaveValue(35);
        fireEvent.change(duration, { target: { value: 30 } });
        fireEvent.change(within(dialog).getByLabelText('Break name'), { target: { value: 'Working lunch' } });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Update Break' }));
        await waitFor(() => expect(hrApiMocks.updateShiftBreak).toHaveBeenCalledWith(10, 31, expect.objectContaining({
            name: 'Working lunch', start_time: '12:00:15', end_time: '12:30:45', expected_version: 1,
        })));
        await within(dialog).findByRole('button', { name: 'Add Break' });
        fireEvent.change(within(dialog).getByLabelText('Break name'), { target: { value: 'Tea break' } });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Add Break' }));
        await waitFor(() => expect(hrApiMocks.createShiftBreak).toHaveBeenCalledWith(10, expect.objectContaining({ name: 'Tea break' })));
    });

    it('discards a late break response after another shift is opened', async () => {
        hrApiMocks.listShifts.mockResolvedValueOnce({
            data: [
                { id: 10, code: 'AM', name: 'Morning Shift', start_time: '08:00', end_time: '16:00', status: 'active', breaks: [] },
                { id: 11, code: 'PM', name: 'Evening Shift', start_time: '16:00', end_time: '23:00', status: 'active', breaks: [] },
            ],
        });
        let resolveMorning!: (breaks: unknown[]) => void;
        hrApiMocks.listShiftBreaks.mockImplementationOnce(() => new Promise((resolve) => { resolveMorning = resolve; }));
        hrApiMocks.listShiftBreaks.mockResolvedValueOnce([
            { id: 44, name: 'Evening meal', duration_minutes: 30, break_type: 'meal' },
        ]);
        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shifts & Breaks' }));
        const morning = await screen.findByRole('row', { name: /Morning Shift/ });
        fireEvent.click(within(morning).getByRole('button', { name: /^Breaks$/ }));
        await waitFor(() => expect(hrApiMocks.listShiftBreaks).toHaveBeenCalledTimes(1));
        const morningSignal: AbortSignal = hrApiMocks.listShiftBreaks.mock.calls[0][1];
        fireEvent.click(screen.getByRole('button', { name: 'Close modal' }));

        const evening = screen.getByRole('row', { name: /Evening Shift/ });
        fireEvent.click(within(evening).getByRole('button', { name: /^Breaks$/ }));
        const dialog = screen.getByRole('dialog', { name: /Evening Shift/ });
        expect(await within(dialog).findByText('Evening meal')).toBeInTheDocument();
        expect(morningSignal.aborted).toBe(true);
        await act(async () => resolveMorning([{ id: 31, name: 'Morning meal', duration_minutes: 30, break_type: 'meal' }]));
        expect(within(dialog).getByText('Evening meal')).toBeInTheDocument();
        expect(within(dialog).queryByText('Morning meal')).not.toBeInTheDocument();
    });

    it('renders shift swaps queue and supports manager approval with expected_version', async () => {
        hrApiMocks.listShiftSwaps.mockResolvedValueOnce({
            data: [
                {
                    id: 77,
                    row_version: 4,
                    requester_employee_id: 1,
                    target_employee_id: 2,
                    swap_date: '2026-11-27',
                    target_swap_date: '2026-11-28',
                    reason: 'Family appointment',
                    status: 'peer_accepted',
                    actions: { respond: false, review: true, withdraw: true },
                    requester_employee: { id: 1, employee_number: 'EMP-001', display_name: 'Alice' },
                    target_employee: { id: 2, employee_number: 'EMP-002', display_name: 'Bob' },
                },
            ],
            meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
        });
        hrApiMocks.managerActionShiftSwap.mockResolvedValueOnce({});

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shift Swaps' }));

        await waitFor(() => {
            expect(screen.getByText('Alice')).toBeInTheDocument();
            expect(screen.getByText('Bob')).toBeInTheDocument();
        });

        fireEvent.click(screen.getByRole('button', { name: 'Approve' }));
        const dialog = screen.getByRole('dialog');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Approve Swap' }));

        await waitFor(() => {
            expect(hrApiMocks.managerActionShiftSwap).toHaveBeenCalledWith(77, true, undefined, 4);
        });
    });
});

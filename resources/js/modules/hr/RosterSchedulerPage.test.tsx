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
        expect(await screen.findByRole('cell', { name: '22:00 - 06:00 Ends next day' })).toBeInTheDocument();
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
            expect(hrApiMocks.listShifts).toHaveBeenCalledWith({ page: 1, per_page: 25 });
            expect(screen.getByText('Morning Shift')).toBeInTheDocument();
        });

        fireEvent.click(screen.getByRole('button', { name: 'Edit' }));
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
            });
            expect(screen.getByText('Sri Lanka 2026')).toBeInTheDocument();
        });

        await waitFor(() => {
            expect(hrApiMocks.listHolidays).toHaveBeenCalledWith(5, { page: 1, per_page: 50 });
            expect(screen.getByText('New Year')).toBeInTheDocument();
        });

        expect(screen.queryByRole('button', { name: '+ New Holiday Calendar' })).not.toBeInTheDocument();
    });

    it('displays 409/422 ApiError field messages inside the open modal', async () => {
        hrApiMocks.updateShift.mockRejectedValueOnce(
            new ApiError('The given data was invalid.', 422, null, null, {
                half_day_threshold_minutes: ['Half day threshold minutes must be less than or equal to full day threshold minutes.'],
            }),
        );

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shifts & Breaks' }));

        await waitFor(() => {
            expect(screen.getByText('Morning Shift')).toBeInTheDocument();
        });

        fireEvent.click(screen.getByRole('button', { name: 'Edit' }));
        const dialog = screen.getByRole('dialog');
        fireEvent.click(within(dialog).getByRole('button', { name: 'Update Shift' }));

        await waitFor(() => {
            expect(within(dialog).getByRole('alert')).toHaveTextContent(
                'Half day threshold minutes must be less than or equal to full day threshold minutes.',
            );
        });
    });

    it('updates a break without losing seconds and can also create a break', async () => {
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
        hrApiMocks.updateShiftBreak.mockResolvedValueOnce({});
        hrApiMocks.createShiftBreak.mockResolvedValueOnce({});

        render(<RosterSchedulerPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Shifts & Breaks' }));

        await waitFor(() => {
            expect(screen.getByText('Morning Shift')).toBeInTheDocument();
        });

        fireEvent.click(screen.getByRole('button', { name: 'Breaks' }));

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

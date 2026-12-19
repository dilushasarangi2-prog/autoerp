/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { ReactNode } from 'react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/apiError';
import { configureBusinessTimeZone, formatBusinessDate } from '@/shared/utils/businessDate';
import AttendanceManagementPage from './AttendanceManagementPage';
import { EmployeeCredentialTab } from './components/EmployeeCredentialTab';
import AttendanceKioskPunchPage from './components/KioskPunchForm';

const authState = vi.hoisted(() => ({
    canView: true,
    canManage: true,
    canPunch: true,
    canRegularize: true,
}));

const hrApiMocks = vi.hoisted(() => ({
    actionAttendanceRegularization: vi.fn(),
    cancelAttendanceRegularization: vi.fn(),
    commitAttendanceImport: vi.fn(),
    createAttendanceGeofence: vi.fn(),
    createAttendanceKiosk: vi.fn(),
    deleteAttendanceGeofence: vi.fn(),
    deleteAttendanceKiosk: vi.fn(),
    deleteEmployeeCredential: vi.fn(),
    directAdjustAttendanceRecord: vi.fn(),
    getKioskQrToken: vi.fn(),
    listAttendanceAdjustments: vi.fn(),
    listAttendanceAnomalies: vi.fn(),
    listAttendanceGeofences: vi.fn(),
    listAttendanceKiosks: vi.fn(),
    listAttendanceRecords: vi.fn(),
    listAttendanceRegularizations: vi.fn(),
    listEmployeeCredentials: vi.fn(),
    lockAttendancePeriod: vi.fn(),
    previewAttendanceImport: vi.fn(),
    punchAttendance: vi.fn(),
    quickResolveAttendanceAnomaly: vi.fn(),
    requestAttendanceRegularization: vi.fn(),
    scanAttendanceAnomalies: vi.fn(),
    scanKioskQr: vi.fn(),
    storeEmployeeCredential: vi.fn(),
    updateAttendanceGeofence: vi.fn(),
    updateAttendanceKiosk: vi.fn(),
    updateEmployeeCredentialStatus: vi.fn(),
    recalculateAttendanceFromPunches: vi.fn(),
}));

vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({ user: { id: 1 } }),
}));

vi.mock('@/modules/auth/accessControl', () => ({
    hasPermission: (_auth: unknown, permission: string) => {
        if (permission === 'hr.attendance.view') return authState.canView;
        if (permission === 'hr.attendance.manage') return authState.canManage;
        if (permission === 'hr.attendance.punch') return authState.canPunch;
        if (permission === 'hr.attendance.regularize') return authState.canRegularize;
        return false;
    },
}));

vi.mock('@/app/errors/AccessDeniedPage', () => ({
    AccessDeniedPage: () => <div>Access Denied</div>,
}));

vi.mock('@/shared/components/ContentHeader', () => ({
    ContentHeader: ({ title, description, actions }: { title: ReactNode; description?: ReactNode; actions?: ReactNode }) => (
        <div>
            <h1>{title}</h1>
            <p>{description}</p>
            <div>{actions}</div>
        </div>
    ),
}));

vi.mock('./components/EmployeeLookupSelect', () => ({
    EmployeeLookupSelect: ({ label, onChange }: { label?: string; onChange?: (employee: { id: number; employee_number: string; display_name: string }) => void }) => (
        <div>{label || 'EmployeeLookupSelect'}<button type="button" onClick={() => onChange?.({ id: 9, employee_number: 'EMP-009', display_name: 'Kasun Perera' })}>Choose employee</button></div>
    ),
}));

vi.mock('./hrApi', () => hrApiMocks);

const emptyCollection = {
    data: [],
    meta: { current_page: 1, last_page: 1, per_page: 25, total: 0, from: null, to: null },
};

describe('AttendanceManagementPage & EmployeeCredentialTab (Phase 3)', () => {
    beforeEach(() => {
        configureBusinessTimeZone('UTC');
        authState.canView = true;
        authState.canManage = true;
        authState.canPunch = true;
        authState.canRegularize = true;

        vi.clearAllMocks();
        hrApiMocks.listAttendanceRecords.mockResolvedValue(emptyCollection);
        hrApiMocks.listAttendanceRegularizations.mockResolvedValue(emptyCollection);
        hrApiMocks.listAttendanceAnomalies.mockResolvedValue(emptyCollection);
        hrApiMocks.listAttendanceKiosks.mockResolvedValue(emptyCollection);
        hrApiMocks.listAttendanceGeofences.mockResolvedValue(emptyCollection);
        hrApiMocks.listEmployeeCredentials.mockResolvedValue(emptyCollection);
    });

    it('denies access when user lacks attendance.view permission', () => {
        authState.canView = false;
        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        expect(screen.getByText('Access Denied')).toBeInTheDocument();
    });

    it('ignores a link to a section outside the user’s permissions', async () => {
        authState.canManage = false;
        authState.canPunch = false;
        authState.canRegularize = false;
        render(<MemoryRouter initialEntries={['/hr/attendance?tab=kiosk']}><AttendanceManagementPage /></MemoryRouter>);

        expect(screen.getByRole('tab', { name: 'Daily Records', selected: true })).toBeInTheDocument();
        expect(screen.queryByRole('option', { name: 'QR Kiosk' })).not.toBeInTheDocument();
        await waitFor(() => expect(hrApiMocks.listAttendanceRecords).toHaveBeenCalled());
        expect(hrApiMocks.listAttendanceKiosks).not.toHaveBeenCalled();
    });

    it('gates regularization, lock period, and geofence/kiosk management by hrPermissions', async () => {
        authState.canManage = false;
        authState.canRegularize = false;
        authState.canPunch = false;

        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });

        await waitFor(() => {
            expect(hrApiMocks.listAttendanceRecords).toHaveBeenCalled();
        });

        expect(screen.queryByRole('button', { name: 'Request Regularization' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Lock Period' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Scan Missing Punches' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('tab', { name: 'Geofences & Kiosks' }));

        await waitFor(() => {
            expect(hrApiMocks.listAttendanceGeofences).toHaveBeenCalled();
        });
        expect(screen.queryByRole('button', { name: 'New Geofence' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'New Kiosk' })).not.toBeInTheDocument();
    });

    it('distinguishes pending punches, genuine anomalies, and approved leave in the records list', async () => {
        const open = {
            attendance_date: '2026-12-07', lock_status: 'open', total_worked_minutes: 0, overtime_minutes: 0,
            first_punch_in: '2026-12-07T22:00:00Z', last_punch_out: null, manual_override_exists: false,
        };
        hrApiMocks.listAttendanceRecords.mockResolvedValue({
            ...emptyCollection,
            data: [
                { ...open, id: 1, status: 'unresolved', requires_regularization: false, employee: { display_name: 'Night worker' } },
                { ...open, id: 2, status: 'missing_punch', requires_regularization: true, anomaly_type: 'missing_out', employee: { display_name: 'Worker needing review' } },
                { ...open, id: 3, status: 'on_leave', first_punch_in: null, employee: { display_name: 'Worker on leave' } },
                { ...open, id: 4, status: 'unresolved', first_punch_in: null, employee: { display_name: 'Worker with no punches yet' } },
            ],
        });

        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });

        const overnight = within(await screen.findByRole('row', { name: /Night worker/ }));
        expect(overnight.getByText('Awaiting clock-out')).toBeVisible();
        expect(overnight.queryByText('Clock-out missing')).not.toBeInTheDocument();
        expect(overnight.queryByRole('button', { name: 'Correct punches' })).not.toBeInTheDocument();

        const missing = within(screen.getByRole('row', { name: /Worker needing review/ }));
        expect(missing.getByText('Clock-out missing')).toBeVisible();
        expect(missing.getByRole('button', { name: 'Correct punches' })).toBeVisible();

        const onLeave = within(screen.getByRole('row', { name: /Worker on leave/ }));
        expect(onLeave.getByText('On Leave')).toBeVisible();
        expect(onLeave.queryByText(/clock-(in|out) missing/i)).not.toBeInTheDocument();

        const waiting = within(screen.getByRole('row', { name: /Worker with no punches yet/ }));
        expect(waiting.getByText('Awaiting punches')).toBeVisible();
    });

    it('reviews preserved punches and requires a fresh version before recalculating', async () => {
        const record = {
            id: 44, row_version: 7, attendance_date: '2026-11-20T00:00:00.000000Z', status: 'present', lock_status: 'open',
            total_worked_minutes: 420, overtime_minutes: 0, manual_override_exists: true,
            employee: { display_name: 'Review Employee' },
            punches: [{ id: 22, punch_type: 'out', punch_time: '2026-11-20T17:00:00Z', punch_source: 'biometric', is_ignored: false }],
        };
        hrApiMocks.listAttendanceRecords.mockResolvedValue({ ...emptyCollection, data: [record] });
        hrApiMocks.recalculateAttendanceFromPunches.mockRejectedValueOnce(new ApiError('Reload and review the punches before retrying.', 409));

        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });

        fireEvent.click(await screen.findByRole('button', { name: 'Review punches' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Review recorded punches' }));
        expect(dialog.getByText(formatBusinessDate('2026-11-20'), { exact: true })).toBeInTheDocument();
        expect(dialog.getByText('Reviewed total of 420 minutes')).toBeInTheDocument();
        expect(dialog.getByRole('list', { name: 'Recorded punches' })).toHaveTextContent('Biometric');
        expect(dialog.getByRole('button', { name: 'Use recorded punches' })).toBeDisabled();
        fireEvent.change(dialog.getByLabelText('Reason for recalculating'), { target: { value: 'Reviewed late punch' } });
        hrApiMocks.listAttendanceRecords.mockResolvedValue({ ...emptyCollection, data: [{ ...record, row_version: 8 }] });
        fireEvent.click(dialog.getByRole('button', { name: 'Use recorded punches' }));
        expect(await dialog.findByText('Reload and review the punches before retrying.')).toBeInTheDocument();
        expect(dialog.getByRole('button', { name: 'Use recorded punches' })).toBeDisabled();
        expect(hrApiMocks.recalculateAttendanceFromPunches).toHaveBeenCalledWith(44, 7, 'Reviewed late punch');
        fireEvent.click(dialog.getByRole('button', { name: 'Close' }));

        fireEvent.click(await screen.findByRole('button', { name: 'Review punches' }));
        const refreshedDialog = within(screen.getByRole('dialog', { name: 'Review recorded punches' }));
        fireEvent.change(refreshedDialog.getByLabelText('Reason for recalculating'), { target: { value: 'Reviewed the refreshed log' } });
        hrApiMocks.recalculateAttendanceFromPunches.mockResolvedValue({ id: 44 });
        hrApiMocks.listAttendanceRecords.mockResolvedValue({ ...emptyCollection, data: [{ ...record, manual_override_exists: false }] });
        fireEvent.click(refreshedDialog.getByRole('button', { name: 'Use recorded punches' }));
        expect(await screen.findByText('Attendance recalculated from recorded punches.')).toBeInTheDocument();
        expect(hrApiMocks.recalculateAttendanceFromPunches).toHaveBeenLastCalledWith(44, 8, 'Reviewed the refreshed log');
    });

    it('corrects an overnight missing punch using labeled civil date and time fields', async () => {
        const record = {
            id: 24, row_version: 3, attendance_date: '2026-11-20', status: 'missing_punch', lock_status: 'open',
            total_worked_minutes: 0, overtime_minutes: 0, requires_regularization: true, anomaly_type: 'missing_out',
            employee: { display_name: 'Night Shift Employee' },
        };
        hrApiMocks.listAttendanceRecords.mockResolvedValue({ ...emptyCollection, data: [record] });
        hrApiMocks.quickResolveAttendanceAnomaly.mockResolvedValue({ id: 24 });

        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        fireEvent.click(await screen.findByRole('button', { name: 'Correct punches' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Correct attendance punches' }));
        const save = dialog.getByRole('button', { name: 'Save correction' });
        expect(save).toBeDisabled();
        expect(dialog.queryByLabelText('First clock-in')).toBeNull();
        fireEvent.change(dialog.getByLabelText('Last clock-out'), { target: { value: '06:45' } });
        const outDate = dialog.getByLabelText('Clock-out date');
        expect(outDate).toHaveAttribute('max', '2026-11-21');
        fireEvent.change(outDate, { target: { value: '2026-11-21' } });
        fireEvent.change(dialog.getByLabelText('Reason for correction'), { target: { value: 'Confirmed against the shift log' } });
        fireEvent.click(save);

        expect(await screen.findByText('Attendance correction saved.')).toBeInTheDocument();
        expect(hrApiMocks.quickResolveAttendanceAnomaly).toHaveBeenCalledWith(24, {
            expected_version: 3, out_time: '2026-11-21 06:45', resolution_reason: 'Confirmed against the shift log',
        });
    });

    it('submits the selected UTC offset when a corrected clock time occurs twice', async () => {
        configureBusinessTimeZone('America/New_York');
        hrApiMocks.listAttendanceRecords.mockResolvedValue({ ...emptyCollection, data: [{
            id: 24, row_version: 3, attendance_date: '2026-11-01', status: 'missing_punch', lock_status: 'open',
            requires_regularization: true, anomaly_type: 'missing_out', employee: { display_name: 'Night Shift Employee' },
        }] });
        hrApiMocks.quickResolveAttendanceAnomaly.mockResolvedValue({ id: 24 });

        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        fireEvent.click(await screen.findByRole('button', { name: 'Correct punches' }));
        const dialog = within(screen.getByRole('dialog', { name: 'Correct attendance punches' }));
        fireEvent.change(dialog.getByLabelText('Last clock-out'), { target: { value: '01:30' } });
        const offset = dialog.getByRole('combobox', { name: 'Last clock-out UTC offset' });
        expect(offset).toBeRequired();
        expect(within(offset).getByRole('option', { name: 'UTC-04:00' })).toBeInTheDocument();
        expect(within(offset).getByRole('option', { name: 'UTC-05:00' })).toBeInTheDocument();
        fireEvent.change(offset, { target: { value: '-05:00' } });
        fireEvent.change(dialog.getByLabelText('Reason for correction'), { target: { value: 'Confirmed against the source export' } });
        fireEvent.click(dialog.getByRole('button', { name: 'Save correction' }));

        await waitFor(() => expect(hrApiMocks.quickResolveAttendanceAnomaly).toHaveBeenCalledWith(24, {
            expected_version: 3, out_time: '2026-11-01 01:30-05:00', resolution_reason: 'Confirmed against the source export',
        }));
    });

    it('supports locking an attendance period and displays errors inside the modal', async () => {
        hrApiMocks.lockAttendancePeriod.mockRejectedValueOnce(new ApiError('Period contains unapproved regularizations.', 422));

        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });

        fireEvent.click(screen.getByRole('button', { name: 'Lock Period' }));
        fireEvent.click(screen.getByRole('button', { name: 'Finalize & Lock Period' }));

        await waitFor(() => {
            expect(screen.getByText('Period contains unapproved regularizations.')).toBeInTheDocument();
        });

        hrApiMocks.lockAttendancePeriod.mockResolvedValueOnce({ locked_count: 14 });
        fireEvent.click(screen.getByRole('button', { name: 'Finalize & Lock Period' }));

        await waitFor(() => {
            expect(screen.getByText(/Closed attendance .* Finalized 14 existing records/)).toBeInTheDocument();
        });
    });

    it('invalidates a preview when the source rows change and reports actual import totals', async () => {
        const source = 'employee_code,date,time,punch_type\nEMP-009,2026-11-20,08:00:00,in';
        hrApiMocks.previewAttendanceImport.mockResolvedValue({ total_rows: 1, valid_rows: 1, invalid_rows: 0, rows: [] });
        hrApiMocks.commitAttendanceImport.mockResolvedValue({ processed_rows: 0, skipped_rows: 1 });

        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Import' }));
        const csv = screen.getByLabelText('Or paste CSV rows');
        fireEvent.change(csv, { target: { value: source } });
        fireEvent.click(screen.getByRole('button', { name: 'Preview import' }));
        await screen.findByRole('button', { name: 'Import punches' });

        fireEvent.change(csv, { target: { value: source.replace('08:00', '09:00') } });
        expect(screen.queryByRole('button', { name: 'Import punches' })).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Preview import' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Import punches' }));
        expect(await screen.findByText('Imported 0 punches. Skipped 1 duplicates.')).toBeInTheDocument();
    });

    it('shows invalid import rows first and paginates the full preview', async () => {
        const rows = Array.from({ length: 27 }, (_, index) => ({
            row_number: index + 2,
            employee_code: `EMP-IMPORT-${index + 1}`,
            employee_name: `Import employee ${index + 1}`,
            date: '2026-11-20', time: '08:00:00', punch_type: 'in',
            is_valid: index !== 26,
            errors: index === 26 ? ['Employee number matches multiple profiles.'] : [],
        }));
        hrApiMocks.previewAttendanceImport.mockResolvedValue({ total_rows: 27, valid_rows: 26, invalid_rows: 1, rows });
        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Import' }));
        fireEvent.change(screen.getByLabelText('Or paste CSV rows'), { target: { value: 'employee_number,date,time' } });
        fireEvent.click(screen.getByRole('button', { name: 'Preview import' }));

        const filter = await screen.findByRole('checkbox', { name: 'Show errors only' });
        expect(filter).toBeChecked();
        expect(screen.getAllByText('Employee number matches multiple profiles.').length).toBeGreaterThan(0);
        expect(screen.queryByText('Import employee 1', { exact: true })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Import punches' })).toBeDisabled();

        fireEvent.click(filter);
        expect(screen.getAllByText('Import employee 1', { exact: true }).length).toBeGreaterThan(0);
        expect(screen.queryByText('Import employee 27', { exact: true })).not.toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Next, go to page 2' }));
        expect(screen.getAllByText('Import employee 27', { exact: true }).length).toBeGreaterThan(0);
    });

    it('passes row_version OCC on regularization approve and withdraw', async () => {
        hrApiMocks.listAttendanceRegularizations.mockResolvedValue({
            data: [
                {
                    id: 55,
                    row_version: 3,
                    employee_id: 9,
                    attendance_date: '2026-11-20',
                    regularization_type: 'forgot_to_punch',
                    reason_code: 'forgot_to_punch',
                    employee_notes: 'Forgot morning tap',
                    status: 'pending',
                    employee: { id: 9, display_name: 'Kasun Perera', employee_number: 'EMP-009' },
                },
            ],
            meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
        });
        hrApiMocks.actionAttendanceRegularization.mockResolvedValue({});
        hrApiMocks.cancelAttendanceRegularization.mockResolvedValue({});

        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });

        fireEvent.click(screen.getByRole('tab', { name: /Regularization Requests/ }));

        await waitFor(() => {
            expect(screen.getByText('Kasun Perera')).toBeInTheDocument();
        });

        fireEvent.click(screen.getByRole('button', { name: 'Approve' }));
        await waitFor(() => {
            expect(hrApiMocks.actionAttendanceRegularization).toHaveBeenCalledWith(55, true, undefined, 3);
        });

        fireEvent.click(screen.getByRole('button', { name: 'Withdraw' }));
        const withdrawConfirm = await screen.findByRole('button', { name: 'Withdraw Request' });
        fireEvent.click(withdrawConfirm);

        await waitFor(() => {
            expect(hrApiMocks.cancelAttendanceRegularization).toHaveBeenCalledWith(55, 3);
        });
    });

    it('gates EmployeeCredentialTab actions by canManage and passes expected_version on status update and delete', async () => {
        hrApiMocks.listEmployeeCredentials.mockResolvedValue({
            data: [
                {
                    id: 12,
                    row_version: 4,
                    employee_id: 7,
                    credential_type: 'rfid_card',
                    credential_value: 'CARD-777',
                    label: 'Gate Badge',
                    status: 'active',
                },
            ],
            meta: { current_page: 1, last_page: 1, per_page: 25, total: 1, from: 1, to: 1 },
        });

        const { rerender } = render(<EmployeeCredentialTab employeeId={7} canManage={false} />);

        await waitFor(() => {
            expect(screen.getByText('CARD-777')).toBeInTheDocument();
        });
        expect(screen.queryByRole('button', { name: 'Issue Credential' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Change Status' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Delete' })).not.toBeInTheDocument();

        rerender(<EmployeeCredentialTab employeeId={7} canManage />);

        expect(screen.getByRole('button', { name: 'Issue Credential' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Change Status' }));
        hrApiMocks.updateEmployeeCredentialStatus.mockResolvedValue({});
        fireEvent.click(screen.getByRole('button', { name: 'Save Status' }));

        await waitFor(() => {
            expect(hrApiMocks.updateEmployeeCredentialStatus).toHaveBeenCalledWith(7, 12, {
                status: 'suspended',
                revocation_reason: undefined,
                expected_version: 4,
            });
        });

        hrApiMocks.deleteEmployeeCredential.mockResolvedValue({});
        fireEvent.click(screen.getByRole('button', { name: 'Delete' }));
        const deleteButtons = await screen.findAllByRole('button', { name: 'Delete' });
        fireEvent.click(deleteButtons[deleteButtons.length - 1]);

        await waitFor(() => {
            expect(hrApiMocks.deleteEmployeeCredential).toHaveBeenCalledWith(7, 12, 4);
        });
    });

    it('shows older credentials and omits status changes on permanently revoked credentials', async () => {
        const credential = { id: 31, row_version: 1, credential_type: 'rfid_card', credential_value: 'NEW-UID', status: 'active' };
        hrApiMocks.listEmployeeCredentials
            .mockResolvedValueOnce({ data: [credential], meta: { current_page: 1, last_page: 2, per_page: 25, total: 26, from: 1, to: 25 } })
            .mockResolvedValueOnce({
                data: [{ ...credential, id: 32, credential_value: 'OLD-UID', status: 'revoked' }],
                meta: { current_page: 2, last_page: 2, per_page: 25, total: 26, from: 26, to: 26 },
            });
        render(<EmployeeCredentialTab employeeId={7} canManage />);
        expect(await screen.findByText('NEW-UID')).toBeVisible();
        fireEvent.click(screen.getByRole('button', { name: 'Next, go to page 2' }));

        expect(await screen.findByText('OLD-UID')).toBeVisible();
        expect(screen.queryByRole('button', { name: 'Change Status' })).not.toBeInTheDocument();
        expect(hrApiMocks.listEmployeeCredentials).toHaveBeenLastCalledWith(7, { page: 2 }, expect.any(AbortSignal));
    });

    it('registers a credential through labelled controls', async () => {
        configureBusinessTimeZone('Asia/Colombo');
        hrApiMocks.storeEmployeeCredential.mockResolvedValue({});
        render(<EmployeeCredentialTab employeeId={7} canManage />);

        fireEvent.click(await screen.findByRole('button', { name: 'Issue Credential' }));
        const form = within(screen.getByRole('dialog', { name: 'Issue Attendance Credential' }));
        fireEvent.change(form.getByRole('combobox', { name: 'Credential type' }), { target: { value: 'barcode' } });
        fireEvent.change(form.getByRole('textbox', { name: 'Credential value' }), { target: { value: 'SCAN-314' } });
        fireEvent.change(form.getByRole('textbox', { name: 'Label' }), { target: { value: 'Visitor desk badge' } });
        fireEvent.change(form.getByLabelText('Expiry date'), { target: { value: '2030-01-01' } });
        fireEvent.click(form.getByRole('button', { name: 'Register Credential' }));

        await waitFor(() => expect(hrApiMocks.storeEmployeeCredential).toHaveBeenCalledWith(7, {
            credential_type: 'barcode', credential_value: 'SCAN-314', label: 'Visitor desk badge', expires_at: '2030-01-01T23:59:59+05:30',
        }));
    });

    it('paginates geofences and lets kiosk managers select a fence outside the current page', async () => {
        const user = userEvent.setup();
        const first = { id: 10, code: 'NORTH', name: 'North gate', radius_meters: 150, is_active: true };
        const later = { ...first, id: 28, code: 'SOUTH', name: 'South gate' };
        hrApiMocks.listAttendanceGeofences.mockImplementation(async ({ search, page }) => {
            if (search) return { data: [later] };
            return { data: [page === 2 ? later : first], meta: { current_page: page, last_page: 2, per_page: 25, total: 26 } };
        });
        hrApiMocks.createAttendanceKiosk.mockResolvedValue({});
        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Geofences & Kiosks' }));

        fireEvent.click(await screen.findByRole('button', { name: 'Next, go to page 2' }));
        expect((await screen.findAllByText('South gate'))[0]).toBeVisible();
        fireEvent.click(screen.getByRole('button', { name: 'Previous, go to page 1' }));
        expect((await screen.findAllByText('North gate'))[0]).toBeVisible();
        fireEvent.click(screen.getByRole('button', { name: 'New kiosk' }));

        const dialog = within(screen.getByRole('dialog', { name: 'New Kiosk' }));
        fireEvent.change(dialog.getByRole('textbox', { name: 'Kiosk code' }), { target: { value: 'LOBBY' } });
        fireEvent.change(dialog.getByRole('textbox', { name: 'Kiosk name' }), { target: { value: 'Lobby kiosk' } });
        await user.type(dialog.getByRole('combobox', { name: 'Linked geofence' }), 'South');
        const option = await dialog.findByRole('option', { name: /South gate/ });
        fireEvent.click(option);
        fireEvent.click(dialog.getByRole('button', { name: 'Save Kiosk' }));

        await waitFor(() => expect(hrApiMocks.createAttendanceKiosk).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({ geofence_id: 28 })));
        expect(hrApiMocks.listAttendanceGeofences).toHaveBeenCalledWith(expect.objectContaining({ search: 'South' }), expect.any(AbortSignal));
    });

    it('submits geofence edit with expected_version and skips kiosk QR polling when not manager', async () => {
        hrApiMocks.listAttendanceGeofences.mockResolvedValue({
            data: [
                {
                    id: 10,
                    row_version: 2,
                    code: 'HQ-GF',
                    name: 'HQ Gate',
                    latitude: 6.9271,
                    longitude: 79.8612,
                    radius_meters: 150,
                    is_active: true,
                },
            ],
            meta: { current_page: 1, last_page: 1, per_page: 100, total: 1, from: 1, to: 1 },
        });
        hrApiMocks.listAttendanceKiosks.mockResolvedValue({
            data: [
                {
                    id: 21,
                    row_version: 1,
                    kiosk_code: 'KIOSK-1',
                    name: 'Lobby',
                    rotation_seconds: 20,
                    geofence_id: 10,
                    is_active: true,
                },
            ],
            meta: { current_page: 1, last_page: 1, per_page: 100, total: 1, from: 1, to: 1 },
        });
        hrApiMocks.updateAttendanceGeofence.mockResolvedValue({});

        const { unmount } = render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'Geofences & Kiosks' }));

        await waitFor(() => {
            expect(screen.getAllByText('HQ Gate').length).toBeGreaterThan(0);
        });

        const editButtons = screen.getAllByRole('button', { name: 'Edit' });
        fireEvent.click(editButtons[0]);
        const geofenceDialog = screen.getByRole('dialog', { name: 'Edit Geofence' });
        expect(within(geofenceDialog).getByRole('textbox', { name: /^Name$/ })).toHaveValue('HQ Gate');
        fireEvent.click(within(geofenceDialog).getByRole('button', { name: 'Save Geofence' }));

        await waitFor(() => {
            expect(hrApiMocks.updateAttendanceGeofence).toHaveBeenCalledWith(10, expect.objectContaining({
                code: 'HQ-GF',
                name: 'HQ Gate',
                expected_version: 2,
            }));
        });

        unmount();

        authState.canManage = false;
        render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'QR Kiosk' }));
        await waitFor(() => {
            expect(screen.getByText(/Attendance QR kiosk/)).toBeInTheDocument();
        });
        expect(hrApiMocks.getKioskQrToken).not.toHaveBeenCalled();
    });

    it('renders a generated kiosk QR and submits the scanned token through the punch form', async () => {
        hrApiMocks.listAttendanceKiosks.mockResolvedValue({ data: [{ id: 21, kiosk_code: 'KIOSK-1', name: 'Lobby', is_active: true }] });
        hrApiMocks.getKioskQrToken.mockResolvedValue({ token: 'signed-token', expires_in_seconds: 20, kiosk_code: 'KIOSK-1' });
        hrApiMocks.scanKioskQr.mockResolvedValue({});
        const first = render(<AttendanceManagementPage />, { wrapper: MemoryRouter });
        fireEvent.click(screen.getByRole('tab', { name: 'QR Kiosk' }));
        const qr = await screen.findByRole('img', { name: 'Scan with your phone to open the attendance punch form' });
        expect(qr.querySelectorAll('path').length).toBeGreaterThan(0);
        expect(screen.queryByText('signed-token')).not.toBeInTheDocument();
        first.unmount();

        authState.canManage = false;
        authState.canView = false;
        window.history.replaceState({}, '', '/hr/attendance/kiosk#attendance-qr=signed-token');
        render(<AttendanceKioskPunchPage />);
        const kiosk = screen.getByRole('heading', { name: 'Attendance kiosk' }).parentElement!;
        fireEvent.click(within(kiosk).getByRole('button', { name: 'Choose employee' }));
        fireEvent.click(within(kiosk).getByRole('button', { name: 'Clock In' }));
        await waitFor(() => expect(hrApiMocks.scanKioskQr).toHaveBeenCalledWith(expect.objectContaining({ employee_id: 9, qr_token: 'signed-token', punch_type: 'in' })));
        expect(await screen.findByRole('status')).toHaveTextContent('Clocked in.');
        expect(window.location.hash).toBe('');
        window.history.replaceState({}, '', '/');
    });
});

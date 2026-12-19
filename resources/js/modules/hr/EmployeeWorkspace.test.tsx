/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import EmployeeCreatePage from './EmployeeCreatePage';
import EmployeeEditPage from './EmployeeEditPage';
import EmployeeListPage from './EmployeeListPage';
import { EmployeeContactTab } from './components/EmployeeContactTab';
import { HrMasterDataPanel } from './components/HrMasterDataPanel';
import { contactApi, createEmployeeWithRelations, getEmployee, listEmployees, setEmployeeActive } from './hrApi';
import { listHrMaster, updateHrMaster } from './hrMasterApi';
import { hrPermissions } from './hrPermissions';
import type { Employee, EmployeeContact, HrDepartment } from './hrTypes';

const { permissions } = vi.hoisted(() => ({ permissions: [] as string[] }));

vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({ roles: [], permissions, permissionsLoaded: true }),
}));

vi.mock('./hrApi', async (importOriginal) => ({
    ...await importOriginal<typeof import('./hrApi')>(),
    contactApi: { list: vi.fn(), create: vi.fn(), update: vi.fn(), remove: vi.fn() },
    createEmployeeWithRelations: vi.fn(),
    getEmployee: vi.fn(),
    listEmployees: vi.fn(),
    setEmployeeActive: vi.fn(),
}));

vi.mock('./hrMasterApi', async (importOriginal) => ({
    ...await importOriginal<typeof import('./hrMasterApi')>(),
    listHrMaster: vi.fn(),
    updateHrMaster: vi.fn(),
}));

const employee: Employee = {
    id: 17,
    tenant_id: 1,
    row_version: 3,
    employee_number: 'EMP-017',
    name: 'Ada Perera',
    display_name: 'Ada Perera',
    first_name: 'Ada',
    status: 'active',
    availability_status: 'available',
    allowed_status_transitions: ['inactive'],
    default_hourly_rate: '0',
    default_daily_rate: '0',
    default_service_rate: '0',
};

function pageOf<T>(data: T[], currentPage: number, lastPage: number, total: number) {
    return {
        data,
        meta: { current_page: currentPage, last_page: lastPage, per_page: 25, total, from: null, to: null },
    };
}

function renderWorkspace(path: string) {
    const router = createMemoryRouter([
        { path: '/hr/employees/create', element: <EmployeeCreatePage /> },
        { path: '/hr/employees/17/contacts', element: <EmployeeContactTab employeeId={17} /> },
        { path: '/hr/employees/:id', element: <h1>Employee profile</h1> },
        { path: '/hr/employees/:id/edit', element: <EmployeeEditPage /> },
        { path: '/hr/employees', element: <EmployeeListPage /> },
        { path: '/hr/departments', element: <HrMasterDataPanel kind="departments" /> },
        { path: '/dashboard', element: <h1>Dashboard</h1> },
    ], { initialEntries: [path] });
    render(<RouterProvider router={router} />);
    return router;
}

describe('Employee workspace', () => {
    beforeEach(() => {
        permissions.length = 0;
        vi.resetAllMocks();
    });

    it('confirms a create-only submission in place and lets the user start a fresh form', async () => {
        permissions.push(hrPermissions.employeesCreate);
        vi.mocked(createEmployeeWithRelations).mockResolvedValue(employee);
        const router = renderWorkspace('/hr/employees/create');

        fireEvent.change(screen.getByLabelText('First name'), { target: { value: 'Ada' } });
        fireEvent.click(screen.getByRole('button', { name: 'Create employee' }));

        const confirmation = await screen.findByRole('status');
        expect(confirmation).toHaveTextContent('Ada Perera was saved as EMP-017.');
        expect(confirmation).toHaveFocus();
        expect(router.state.location.pathname).toBe('/hr/employees/create');
        expect(createEmployeeWithRelations).toHaveBeenCalledOnce();

        fireEvent.click(screen.getByRole('button', { name: 'Create another employee' }));
        expect(screen.getByLabelText('First name')).toHaveValue('');
        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
        expect(await screen.findByRole('heading', { name: 'Dashboard' })).toBeVisible();
    });

    it('opens the new profile for a user with employee view permission', async () => {
        permissions.push(hrPermissions.employeesCreate, hrPermissions.employeesView);
        vi.mocked(createEmployeeWithRelations).mockResolvedValue(employee);
        const router = renderWorkspace('/hr/employees/create');

        fireEvent.change(screen.getByLabelText('First name'), { target: { value: 'Ada' } });
        fireEvent.click(screen.getByRole('button', { name: 'Create employee' }));

        expect(await screen.findByRole('heading', { name: 'Employee profile' })).toBeVisible();
        expect(router.state.location.pathname).toBe('/hr/employees/17');
    });

    it('requires employee view access before opening the editor', async () => {
        permissions.push(hrPermissions.employeesUpdate);
        renderWorkspace('/hr/employees/17/edit');

        expect(await screen.findByRole('heading', { name: 'Access denied' })).toBeVisible();
        expect(getEmployee).not.toHaveBeenCalled();
    });

    it('refreshes a status filter and returns to the last available page after deactivation', async () => {
        permissions.push(hrPermissions.employeesView, hrPermissions.employeesUpdate);
        const remaining = { ...employee, id: 11, employee_number: 'EMP-011', name: 'Dilan Silva', display_name: 'Dilan Silva' };
        vi.mocked(listEmployees)
            .mockResolvedValueOnce(pageOf([remaining], 1, 2, 26))
            .mockResolvedValueOnce(pageOf([remaining], 1, 2, 26))
            .mockResolvedValueOnce(pageOf([employee], 2, 2, 26))
            .mockResolvedValueOnce(pageOf([], 2, 1, 25))
            .mockResolvedValueOnce(pageOf([remaining], 1, 1, 25));
        vi.mocked(setEmployeeActive).mockResolvedValue({ ...employee, status: 'inactive', row_version: 4 });
        renderWorkspace('/hr/employees');

        await screen.findByRole('button', { name: 'Next, go to page 2' });
        fireEvent.change(screen.getByRole('combobox', { name: 'Status' }), { target: { value: 'active' } });
        fireEvent.click(await screen.findByRole('button', { name: 'Next, go to page 2' }));
        fireEvent.click((await screen.findAllByRole('button', { name: 'Deactivate Ada Perera' }))[0]);

        await waitFor(() => expect(listEmployees).toHaveBeenLastCalledWith(
            expect.objectContaining({ status: 'active', page: 1 }), expect.any(AbortSignal),
        ));
        expect(setEmployeeActive).toHaveBeenCalledExactlyOnceWith(17, false, 3);
        expect(screen.getByText('Ada Perera was deactivated.')).toBeVisible();
        expect(screen.queryByText('Ada Perera', { exact: true })).not.toBeInTheDocument();
        expect((await screen.findAllByText('Dilan Silva'))[0]).toBeInTheDocument();
    });

    it('returns to the last available contact page after deleting its final row', async () => {
        permissions.push(hrPermissions.employeesView, hrPermissions.employeesUpdate);
        const contact: EmployeeContact = {
            id: 41, row_version: 2, contact_name: 'Contact to remove', is_active: true,
            is_primary: false, is_emergency_contact: false,
        };
        const remaining = { ...contact, id: 23, contact_name: 'Remaining contact' };
        vi.mocked(contactApi.list)
            .mockResolvedValueOnce(pageOf([remaining], 1, 2, 26))
            .mockResolvedValueOnce(pageOf([contact], 2, 2, 26))
            .mockResolvedValueOnce(pageOf([], 2, 1, 25))
            .mockResolvedValueOnce(pageOf([remaining], 1, 1, 25));
        renderWorkspace('/hr/employees/17/contacts');

        fireEvent.click(await screen.findByRole('button', { name: 'Next, go to page 2' }));
        await screen.findAllByText('Contact to remove');
        fireEvent.click(within(screen.getByRole('article')).getByRole('button', { name: 'Delete' }));
        const dialog = await screen.findByRole('dialog', { name: 'Delete employee record' });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

        expect((await screen.findAllByText('Remaining contact'))[0]).toBeVisible();
        expect(contactApi.remove).toHaveBeenCalledExactlyOnceWith(17, 41, 2);
        expect(contactApi.list).toHaveBeenLastCalledWith(17, 1, expect.any(AbortSignal));
    });

    it('preserves a saved department parent when only its id is available', async () => {
        permissions.push(hrPermissions.masterDataView, hrPermissions.masterDataManage);
        const department: HrDepartment = {
            id: 19, tenant_id: 1, row_version: 3, code: 'TRAINING', name: 'Training', is_active: true, parent_id: 9,
        };
        vi.mocked(listHrMaster).mockResolvedValue(pageOf([department], 1, 1, 1));
        vi.mocked(updateHrMaster).mockResolvedValue({ ...department, name: 'Fleet training', row_version: 4 });
        renderWorkspace('/hr/departments');

        fireEvent.click((await screen.findAllByRole('button', { name: 'Edit' }))[0]);
        const dialog = await screen.findByRole('dialog', { name: 'Edit Department' });
        fireEvent.change(within(dialog).getByRole('textbox', { name: 'Name' }), { target: { value: 'Fleet training' } });
        fireEvent.click(within(dialog).getByRole('button', { name: 'Save Department' }));

        await waitFor(() => expect(updateHrMaster).toHaveBeenCalledExactlyOnceWith('departments', 19,
            expect.objectContaining({ name: 'Fleet training', parent_id: 9, expected_version: 3 })));
    });
});

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { createMemoryRouter, RouterProvider } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import EmployeeCreatePage from './EmployeeCreatePage';
import EmployeeListPage from './EmployeeListPage';
import { createEmployeeWithRelations, listEmployees, setEmployeeActive } from './hrApi';
import { hrPermissions } from './hrPermissions';
import type { Employee, EmployeeSummary } from './hrTypes';

const { permissions } = vi.hoisted(() => ({ permissions: [] as string[] }));

vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({ roles: [], permissions, permissionsLoaded: true }),
}));

vi.mock('./hrApi', async (importOriginal) => ({
    ...await importOriginal<typeof import('./hrApi')>(),
    createEmployeeWithRelations: vi.fn(),
    listEmployees: vi.fn(),
    setEmployeeActive: vi.fn(),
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

function employeePage(data: EmployeeSummary[], currentPage: number, lastPage: number, total: number) {
    return {
        data,
        meta: { current_page: currentPage, last_page: lastPage, per_page: 25, total, from: null, to: null },
    };
}

function renderWorkspace(path: string) {
    const router = createMemoryRouter([
        { path: '/hr/employees/create', element: <EmployeeCreatePage /> },
        { path: '/hr/employees/:id', element: <h1>Employee profile</h1> },
        { path: '/hr/employees', element: <EmployeeListPage /> },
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

    it('refreshes a status filter and returns to the last available page after deactivation', async () => {
        permissions.push(hrPermissions.employeesView, hrPermissions.employeesUpdate);
        const remaining = { ...employee, id: 11, employee_number: 'EMP-011', name: 'Dilan Silva', display_name: 'Dilan Silva' };
        vi.mocked(listEmployees)
            .mockResolvedValueOnce(employeePage([remaining], 1, 2, 26))
            .mockResolvedValueOnce(employeePage([remaining], 1, 2, 26))
            .mockResolvedValueOnce(employeePage([employee], 2, 2, 26))
            .mockResolvedValueOnce(employeePage([], 2, 1, 25))
            .mockResolvedValueOnce(employeePage([remaining], 1, 1, 25));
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
});

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useLayoutEffect, useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { DASHBOARD_PATH } from '@/app/routePaths';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Panel } from '@/shared/components/Panel';
import { useMutationFormGuard } from '@/shared/hooks/useMutationFormGuard';
import { createEmployeeWithRelations } from './hrApi';
import { EmployeeForm } from './components/EmployeeForm';
import { hrPermissions } from './hrPermissions';
import type { EmployeeIdentity, EmployeePayload, EmployeeRelationsPayload } from './hrTypes';

export default function EmployeeCreatePage() {
    const navigate = useNavigate();
    const auth = useAuth();
    const canViewEmployees = hasPermission(auth, hrPermissions.employeesView);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [createdEmployee, setCreatedEmployee] = useState<EmployeeIdentity | null>(null);
    const confirmation = useRef<HTMLParagraphElement>(null);
    const formGuard = useMutationFormGuard(submitting);

    useLayoutEffect(() => {
        if (createdEmployee) confirmation.current?.focus();
    }, [createdEmployee]);

    async function submit(employee: EmployeePayload, relations: EmployeeRelationsPayload) {
        if (submitting) return;
        setSubmitting(true);
        setError(null);
        try {
            const created = await createEmployeeWithRelations({ employee, ...relations });
            formGuard.markSaved();
            if (canViewEmployees) {
                navigate(`/hr/employees/${created.id}`);
            } else {
                setCreatedEmployee(created);
            }
        } catch (requestError) {
            setError(toApiError(requestError));
        } finally {
            setSubmitting(false);
        }
    }

    if (createdEmployee) return (
        <div>
            <ContentHeader title="Employee created" />
            <Panel>
                <p ref={confirmation} tabIndex={-1} role="status" className="text-sm text-slate-700">
                    {createdEmployee.display_name} was saved as {createdEmployee.employee_number}.
                </p>
                <div className="mt-4 flex flex-wrap gap-2">
                    <Button onClick={() => setCreatedEmployee(null)}>Create another employee</Button>
                    <LinkButton to={DASHBOARD_PATH} variant="secondary">Dashboard</LinkButton>
                </div>
            </Panel>
        </div>
    );

    return (
        <div>
            <ContentHeader
                title="Create employee"
                description="Enter the employee’s profile and add any related records you have ready."
            />
            <EmployeeForm
                submitting={submitting}
                error={error}
                onDirty={formGuard.markDirty}
                onCancel={() => navigate(canViewEmployees ? '/hr/employees' : DASHBOARD_PATH)}
                onSubmit={submit}
            />
        </div>
    );
}

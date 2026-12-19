/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState } from 'react';
import { useLocation, useNavigate, useParams } from 'react-router-dom';
import { AccessDeniedPage } from '@/app/errors/AccessDeniedPage';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button, LinkButton } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { useApi } from '@/shared/hooks/useApi';
import { useMutationFormGuard } from '@/shared/hooks/useMutationFormGuard';
import { getEmployee, updateEmployee } from './hrApi';
import { EmployeeForm } from './components/EmployeeForm';
import { hrPermissions } from './hrPermissions';
import type { EmployeePayload } from './hrTypes';

export default function EmployeeEditPage() {
    const id = Number(useParams().id);
    const auth = useAuth();

    if (!hasPermission(auth, hrPermissions.employeesView) || !hasPermission(auth, hrPermissions.employeesUpdate)) {
        return <AccessDeniedPage />;
    }

    return <EmployeeEdit key={id} id={id} />;
}

function EmployeeEdit({ id }: { id: number }) {
    const navigate = useNavigate();
    const { search } = useLocation();
    const profilePath = `/hr/employees/${id}`;
    const returnPath = profilePath + search;
    const report = useApi((signal) => getEmployee(id, signal), [id], true, false);
    const [submitting, setSubmitting] = useState(false);
    const [reloading, setReloading] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [reloadError, setReloadError] = useState<ApiError | null>(null);
    const { confirm, confirmDialog } = useConfirmDialog();
    const formGuard = useMutationFormGuard(submitting);
    const employee = report.data;

    if (!employee && report.loading) return <LoadingState label="Loading employee…" />;
    if (!employee) return <div className="space-y-3">
        <ErrorAlert error={report.error} title="Unable to load employee" inline showToast={false} />
        <Button onClick={report.reload}>Try again</Button>
        <LinkButton to={returnPath} variant="secondary">Back to profile</LinkButton>
    </div>;

    if (employee.status === 'terminated') return <div className="space-y-3">
        <ContentHeader title={employee.display_name} description="This employee’s employment has ended. View the retained record in the employee profile." />
        <LinkButton to={returnPath} variant="secondary">Back to profile</LinkButton>
    </div>;

    async function reloadEmployee() {
        if (reloading || submitting) return;
        if (formGuard.dirty && !await confirm({ title: 'Reload employee', message: 'Reload the current employee profile and discard your unsaved edits?', confirmLabel: 'Reload employee' })) return;
        setReloading(true);
        setReloadError(null);
        try {
            report.setData(await getEmployee(id));
            formGuard.markSaved();
            setError(null);
        } catch (failure: unknown) {
            setReloadError(toApiError(failure));
        } finally {
            setReloading(false);
        }
    }

    return (
        <div>
            <ContentHeader title={`Edit ${employee.display_name}`} actions={<LinkButton to={profilePath + '?tab=availability'} variant="secondary">Manage availability</LinkButton>} />
            {error?.status === 409 && <div className="mb-4 space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
                <p>The employee record changed. Reload it to review the latest details before saving.</p>
                <Button variant="secondary" size="sm" loading={reloading} onClick={() => void reloadEmployee()}>Reload employee</Button>
                <ErrorAlert error={reloadError} title="Unable to reload employee" inline showToast={false} />
            </div>}
            <EmployeeForm
                key={employee.row_version}
                initial={employee}
                submitting={submitting}
                reloading={reloading}
                saveDisabled={error?.status === 409}
                error={error}
                onDirty={formGuard.markDirty}
                onCancel={() => navigate(returnPath)}
                onSubmit={async (payload: EmployeePayload) => {
                    if (submitting || reloading || error?.status === 409) return;
                    setSubmitting(true);
                    setError(null);
                    try {
                        await updateEmployee(id, { ...payload, row_version: employee.row_version });
                        formGuard.markSaved();
                        navigate(returnPath);
                    } catch (requestError) {
                        setError(toApiError(requestError));
                    } finally {
                        setSubmitting(false);
                    }
                }}
            />
            {confirmDialog}
        </div>
    );
}

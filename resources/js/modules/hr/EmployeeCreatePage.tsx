/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { useMutationFormGuard } from '@/shared/hooks/useMutationFormGuard';
import { createEmployeeWithRelations } from './hrApi';
import { EmployeeForm } from './components/EmployeeForm';
import type { EmployeePayload, EmployeeRelationsPayload } from './hrTypes';

export default function EmployeeCreatePage() {
    const navigate = useNavigate();
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const formGuard = useMutationFormGuard(submitting);

    async function submit(employee: EmployeePayload, relations: EmployeeRelationsPayload) {
        if (submitting) return;
        setSubmitting(true);
        setError(null);
        try {
            const created = await createEmployeeWithRelations({ employee, ...relations });
            formGuard.markSaved();
            navigate(`/hr/employees/${created.id}`);
        } catch (requestError) {
            setError(toApiError(requestError));
        } finally {
            setSubmitting(false);
        }
    }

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
                onCancel={() => navigate('/hr/employees')}
                onSubmit={submit}
            />
        </div>
    );
}

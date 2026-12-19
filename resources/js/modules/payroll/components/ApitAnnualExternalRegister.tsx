import { useCallback, useEffect, useRef, useState } from 'react';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { useApi } from '@/shared/hooks/useApi';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { getAnnualExternalApitEvidence, searchAnnualExternalApitEmployees } from '../payrollApi';
import { ApitCertificateEmploymentEvidence } from './ApitCertificateEmploymentEvidence';

export function ApitAnnualExternalRegister({ reviewPath, initialEmployee, onBack }: {
    reviewPath: string; initialEmployee?: EmployeeIdentity; onBack: () => void;
}) {
    const [employee, setEmployee] = useState<(EmployeeIdentity & { name: string }) | null>(
        initialEmployee ? { ...initialEmployee, name: initialEmployee.display_name } : null,
    );
    const search = useCallback((params: LookupLoadParams) => searchAnnualExternalApitEmployees(reviewPath, params), [reviewPath]);
    const back = useRef<HTMLButtonElement>(null);
    useEffect(() => { back.current?.focus(); }, []);

    return <section className="space-y-3" aria-label="External payroll register">
        <Button ref={back} size="sm" variant="secondary" onClick={onBack}>Back to annual payroll</Button>
        <p className="text-sm text-slate-700">Choose the employee named in this employer’s external payroll register. Former employees are available in the paying workspace.</p>
        <GenericLookupSelect label="Employee for external payroll" value={employee} search={search} onChange={setEmployee}
            formatLabel={(value) => `${value.employee_number} ${value.display_name}`} loadOnOpen minSearchLength={0} />
        {employee && <EmployeeRegister key={employee.id} evidencePath={`${reviewPath}/external-register/${employee.id}`} />}
    </section>;
}

function EmployeeRegister({ evidencePath }: { evidencePath: string }) {
    const review = useApi((signal) => getAnnualExternalApitEvidence(evidencePath, signal), [evidencePath]);

    return <>
        {review.loading && <p role="status" className="text-sm">Loading register evidence…</p>}
        {review.error && <div className="space-y-2">
            <ErrorAlert error={review.error} title="Unable to load register evidence" inline showToast={false} />
            <Button size="sm" variant="secondary" onClick={review.reload}>Try again</Button>
        </div>}
        {review.data && !review.error && <ApitCertificateEmploymentEvidence evidencePath={evidencePath} external
            review={review.data} canManage refreshing={review.loading} onRefresh={review.reload} />}
    </>;
}

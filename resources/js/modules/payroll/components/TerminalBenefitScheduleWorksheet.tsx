import { useState, type FormEvent } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { endpoints } from '@/shared/api/endpoints';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { exportReportBlob } from '@/shared/utils/reportExport';

export function TerminalBenefitScheduleWorksheet({ year, employerAssessment }: { year: number; employerAssessment: number }) {
    const [confirmed, setConfirmed] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    async function download(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!confirmed || busy) return;
        setBusy(true);
        setError(null);
        try {
            await exportReportBlob({
                url: `${endpoints.payrollTerminalBenefits}/annual-review/schedule02`,
                params: { year, employer_assessment: employerAssessment, branches_confirmed: 1 },
                format: 'csv',
            });
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form aria-label="Download Schedule 02 worksheet" className="space-y-2 border-t border-slate-200 pt-3" onSubmit={(event) => void download(event)}>
        <p className="text-slate-700">Import this worksheet into the current IRD workbook and validate the filing file with the IRD verifier. The worksheet contains employee tax identifiers.</p>
        <label className="flex min-h-6 items-start gap-2 text-slate-900">
            <input type="checkbox" className="mt-0.5 size-4 shrink-0" required checked={confirmed} disabled={busy}
                onChange={(event) => setConfirmed(event.target.checked)} />
            I reconciled the awards with the records of all branches of this legal employer.
        </label>
        <Button size="sm" type="submit" disabled={!confirmed} loading={busy}>Download Schedule 02 worksheet</Button>
        {error && <ErrorAlert error={error} title="Unable to download the Schedule 02 worksheet" inline showToast={false} />}
    </form>;
}

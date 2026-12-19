import { useEffect, useRef, useState, type FormEvent } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDate, formatBusinessDateTime } from '@/shared/utils/businessDate';
import { confirmApitEmployerEvidence, getApitEmployerEvidenceHistory } from '../payrollApi';
import { ApitEmployerEvidenceSource, type ApitCertificateReviewData, type ApitEmployerEvidenceInput } from '../payrollTypes';

function EmployerHistory({ payslipId, version }: { payslipId: number; version: number }) {
    const [page, setPage] = useState(1);
    const history = useApi((signal) => getApitEmployerEvidenceHistory(payslipId, page, signal), [payslipId, page, version]);

    return <div className="mt-2 space-y-2">
        {history.loading && <p role="status">Loading employer history…</p>}
        {history.error && <>
            <ErrorAlert error={history.error} title="Unable to load employer history" inline showToast={false} />
            <Button variant="secondary" size="sm" onClick={history.reload}>Try again</Button>
        </>}
        {history.data && <>
            <ul className="divide-y divide-slate-200">
                {history.data.data.map((entry) => <li key={entry.row_version} className="space-y-1 break-words py-2">
                    <p className="font-medium">{entry.legal_name} · TIN ending {entry.tin_ending}</p>
                    <p>{entry.source === ApitEmployerEvidenceSource.Reviewed ? 'Verified from source records' : 'Profile captured at posting'}
                        {' · '}{formatBusinessDateTime(entry.recorded_at)}
                        {entry.recorder && (' · ' + entry.recorder.first_name + ' ' + entry.recorder.last_name)}</p>
                    <p>{entry.address}</p>
                    {entry.evidence_reference && <p>Evidence reference {entry.evidence_reference}</p>}
                </li>)}
            </ul>
            <Pagination meta={history.data} onPageChange={setPage} />
        </>}
    </div>;
}

export function ApitCertificateEmployerEvidence({ payslipId, review, canConfirm, refreshing, onRefresh }: {
    payslipId: number;
    review: ApitCertificateReviewData;
    canConfirm: boolean;
    refreshing: boolean;
    onRefresh: () => void;
}) {
    const evidence = review.employer_evidence;
    const [draft, setDraft] = useState<ApitEmployerEvidenceInput>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError>();
    const [status, setStatus] = useState('');
    const [historyOpen, setHistoryOpen] = useState(false);
    const heading = useRef<HTMLHeadingElement>(null);
    const firstField = useRef<HTMLInputElement>(null);
    const editing = draft !== undefined;

    useEffect(() => { if (editing) firstField.current?.focus(); }, [editing]);

    function start() {
        setDraft({
            expected_version: evidence?.row_version ?? 0,
            legal_name: evidence?.legal_name ?? '',
            tin: '',
            address: evidence?.address ?? '',
            evidence_reference: '',
            reviewed: false,
        });
        setStatus('');
        setError(undefined);
    }

    function close() {
        setDraft(undefined);
        setError(undefined);
        heading.current?.focus();
    }

    function update(change: Partial<ApitEmployerEvidenceInput>) {
        setDraft((current) => current && { ...current, ...change });
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (draft === undefined || busy) return;
        setBusy(true);
        setError(undefined);
        try {
            await confirmApitEmployerEvidence(payslipId, draft);
            setStatus('Paying employer confirmed.');
            close();
            onRefresh();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    return <section aria-labelledby="apit-paying-employer" className="space-y-3 rounded-lg border border-slate-200 p-3 text-sm">
        <div className="flex flex-wrap items-start justify-between gap-2">
            <div className="min-w-0 space-y-1 break-words">
                <h3 id="apit-paying-employer" tabIndex={-1} ref={heading} className="font-semibold">Paying employer</h3>
                <p>{review.employer_name ?? 'Paying employer needs verification'}</p>
                {review.employer_tin_ending && <p>TIN ending {review.employer_tin_ending}</p>}
                {evidence?.address && <p>{evidence.address}</p>}
                {evidence
                    ? <p className="text-slate-700">
                        {evidence.source === ApitEmployerEvidenceSource.Reviewed
                            ? 'Verified from source records'
                            : 'Profile captured on ' + formatBusinessDate(evidence.observed_on)}
                    </p>
                    : review.employer_name && <p className="text-slate-700">Current workspace legal profile</p>}
            </div>
            {canConfirm && !editing && <Button variant="secondary" size="sm" disabled={refreshing} onClick={start}>
                {review.employer_confirmed ? 'Review paying employer' : 'Verify paying employer'}
            </Button>}
        </div>
        {status && <p role="status" className="text-emerald-800">{status}</p>}
        {draft && <form onSubmit={(event) => void submit(event)} aria-label="Verify paying employer" className="space-y-3 border-t border-slate-200 pt-3">
            {error && <ErrorAlert error={error} title="Unable to save paying employer evidence" inline showToast={false} />}
            <fieldset disabled={busy || error?.status === 409} className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input ref={firstField} label="Employer legal name" required maxLength={255} value={draft.legal_name}
                        error={error?.fields.legal_name?.[0]} onChange={(event) => update({ legal_name: event.target.value })} />
                    <Input label="Employer TIN" required inputMode="numeric" pattern="[0-9]{9}" maxLength={9} value={draft.tin} autoComplete="off"
                        error={error?.fields.tin?.[0]} onChange={(event) => update({ tin: event.target.value })} />
                    <Input label="Employer address" required maxLength={750} value={draft.address}
                        error={error?.fields.address?.[0]} onChange={(event) => update({ address: event.target.value })} />
                    <Input label="Payer evidence reference" required maxLength={120} value={draft.evidence_reference}
                        hint="Use the reference from the original payroll or Finance record."
                        error={error?.fields.evidence_reference?.[0]} onChange={(event) => update({ evidence_reference: event.target.value })} />
                </div>
                <label className="flex items-start gap-2">
                    <input type="checkbox" required checked={draft.reviewed} onChange={(event) => update({ reviewed: event.target.checked })} className="mt-0.5 size-4" />
                    I verified the legal employer for this payroll payment.
                </label>
                <Button type="submit" size="sm" loading={busy}>Save employer evidence</Button>
            </fieldset>
            {error?.status === 409 && <Button variant="secondary" size="sm" onClick={() => { close(); onRefresh(); }}>Reload review</Button>}
            <Button variant="secondary" size="sm" disabled={busy} onClick={close}>Cancel</Button>
        </form>}
        {evidence && <details onToggle={(event) => setHistoryOpen(event.currentTarget.open)}>
            <summary className="cursor-pointer font-medium">Paying employer history</summary>
            {historyOpen && <EmployerHistory payslipId={payslipId} version={evidence.row_version} />}
        </details>}
    </section>;
}

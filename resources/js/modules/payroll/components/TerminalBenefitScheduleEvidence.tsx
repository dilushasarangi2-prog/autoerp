import { useEffect, useRef, useState, type FormEvent } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDate, formatBusinessDateTime } from '@/shared/utils/businessDate';
import { getTerminalBenefitScheduleEvidence, saveTerminalBenefitScheduleEvidence } from '../payrollApi';
import type { TerminalBenefitRecord, TerminalBenefitScheduleIdentity, TerminalBenefitScheduleReviewInput } from '../payrollTypes';

function maskedDocument(identity: TerminalBenefitScheduleIdentity) {
    const type = identity.identity_type === 'nic' ? 'NIC' : 'Passport';
    return identity.identity_ending ? `${type} ending ${identity.identity_ending}` : `${type} reviewed`;
}

export function TerminalBenefitScheduleEvidence({ record, onBusy }: { record: TerminalBenefitRecord; onBusy: (busy: boolean) => void }) {
    const [open, setOpen] = useState(false);
    const [page, setPage] = useState(1);
    const [draft, setDraft] = useState<TerminalBenefitScheduleReviewInput>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [saved, setSaved] = useState(false);
    const trigger = useRef<HTMLButtonElement>(null);
    const firstField = useRef<HTMLInputElement>(null);
    const evidence = useApi((signal) => getTerminalBenefitScheduleEvidence(record.id, page, signal), [record.id, page], open);
    const latest = page === 1 ? evidence.data?.data[0] : undefined;
    const sources = evidence.data?.sources;
    const editing = draft !== undefined;
    useEffect(() => { if (editing) firstField.current?.focus(); }, [editing]);

    function edit() {
        if (!sources?.token) return;
        setError(null);
        setSaved(false);
        setDraft({
            name_with_initials: latest?.name_with_initials ?? '', pay_sheet_serial: latest?.pay_sheet_serial ?? '',
            service_from: latest?.service_from ?? '', evidence_reference: '', expected_version: latest?.row_version ?? 0,
            source_token: sources.token,
        });
    }

    function closeEditor() {
        setDraft(undefined);
        setError(null);
        window.requestAnimationFrame(() => trigger.current?.focus());
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy || !draft) return;
        setBusy(true);
        onBusy(true);
        setError(null);
        try {
            await saveTerminalBenefitScheduleEvidence(record.id, draft);
            closeEditor();
            setSaved(true);
            evidence.reload();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
            onBusy(false);
        }
    }

    return <section aria-label="Schedule 02 employee evidence" className="space-y-3 rounded-lg border border-slate-200 p-3 text-sm">
        <Button ref={trigger} size="sm" variant="secondary" aria-expanded={open} disabled={busy} onClick={() => {
            if (open) closeEditor();
            setOpen(!open);
        }}>Schedule 02 employee evidence</Button>
        {open && <>
            {evidence.loading && <p role="status">Loading employee evidence…</p>}
            {evidence.error && <><ErrorAlert error={evidence.error} title="Unable to load employee evidence" inline showToast={false} />
                <Button size="sm" variant="secondary" onClick={evidence.reload}>Try again</Button></>}
            {saved && <p role="status" className="text-emerald-800">Schedule 02 employee evidence recorded.</p>}
            {sources && <div className="space-y-1 break-words text-slate-700">
                <p>{sources.employer ? `${sources.employer.legal_name} · TIN ending ${sources.employer.tin_ending}` : 'Record the paying employer for this award first.'}</p>
                <p>{sources.employee_identity ? `${sources.employee_identity.legal_name} · ${maskedDocument(sources.employee_identity)}${sources.employee_identity.tin_ending ? ` · TIN ending ${sources.employee_identity.tin_ending}` : ''}`
                    : 'Review the employee’s tax identity in HR first.'}</p>
                {sources.employee_identity && !sources.employee_identity.tin_ending && <p className="text-slate-600">The HR review has no TIN. Confirm the requirement for the filing year.</p>}
                {sources.status === 'stale' && <p className="text-amber-900">Source evidence changed. Review the employee details again.</p>}
            </div>}
            {sources && !draft && page === 1 && <div className="flex flex-wrap gap-2">
                {sources.token && <Button size="sm" onClick={edit}>{latest ? 'Review employee evidence again' : 'Record employee evidence'}</Button>}
                {record.status !== 'reversed' && <Button size="sm" variant="secondary" onClick={evidence.reload}>Refresh sources</Button>}
            </div>}
            {draft && <form aria-label="Record Schedule 02 employee evidence" className="space-y-3" onSubmit={(event) => void submit(event)}>
                <fieldset disabled={busy} className="space-y-3">
                    {error && <ErrorAlert error={error} title="Unable to save employee evidence" inline showToast={false} />}
                    {error?.status === 409 && <Button size="sm" variant="secondary" onClick={() => { closeEditor(); evidence.reload(); }}>Refresh sources</Button>}
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input ref={firstField} label="Name with initials" required maxLength={100} value={draft.name_with_initials} error={fieldError(error, 'name_with_initials')}
                            onChange={(event) => setDraft({ ...draft, name_with_initials: event.target.value })} />
                        <Input label="Pay-sheet serial" required maxLength={10} value={draft.pay_sheet_serial} error={fieldError(error, 'pay_sheet_serial')}
                            onChange={(event) => setDraft({ ...draft, pay_sheet_serial: event.target.value })} />
                        <Input label="Start of employment" type="date" required max={record.termination_date} hint="Use the actual commencement date."
                            value={draft.service_from} error={fieldError(error, 'service_from')} onChange={(event) => setDraft({ ...draft, service_from: event.target.value })} />
                        <Input label="Employee evidence reference" required maxLength={150} hint="Cite the original pay sheet and employment record."
                            value={draft.evidence_reference} error={fieldError(error, 'evidence_reference')} onChange={(event) => setDraft({ ...draft, evidence_reference: event.target.value })} />
                    </div>
                    <label className="flex items-start gap-2"><input className="mt-1" type="checkbox" required />
                        I checked the pay-sheet details, service dates, and source reviews for this award.</label>
                    <div className="flex flex-wrap gap-2"><Button size="sm" variant="secondary" onClick={closeEditor}>Cancel</Button>
                        <Button size="sm" type="submit" loading={busy} disabled={error?.status === 409}>Save employee evidence</Button></div>
                </fieldset>
            </form>}
            {!draft && evidence.data && evidence.data.total > 0 && <>
                <ul className="divide-y divide-slate-100">{evidence.data.data.map((review, index) => <li className="space-y-1 break-words py-2" key={review.row_version}>
                    <p className="font-medium">{review.name_with_initials} · Pay sheet {review.pay_sheet_serial}</p>
                    <p className="text-slate-700">Employment {formatBusinessDate(review.service_from)} to {formatBusinessDate(record.termination_date)}</p>
                    <p className="text-slate-700">{maskedDocument(review.employee_identity)} · Reference {review.evidence_reference}</p>
                    <p className="text-slate-700">Reviewed {formatBusinessDateTime(review.reviewed_at)}{review.reviewer && ` by ${review.reviewer.first_name} ${review.reviewer.last_name}`}</p>
                    {(page > 1 || index > 0) && <p className="text-amber-900">Earlier review</p>}
                </li>)}</ul>
                <Pagination meta={evidence.data} onPageChange={setPage} />
            </>}
        </>}
    </section>;
}

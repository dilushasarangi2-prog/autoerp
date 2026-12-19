import { useEffect, useRef, useState, type FormEvent } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { confirmApitAnnualEmployer, employerAnnualReviewPath, getApitAnnualEmployers, withdrawApitAnnualEmployer } from '../payrollApi';
import type { ApitAnnualEmployer } from '../payrollTypes';
import { ApitAnnualReview } from './ApitAnnualReview';
import { HistoricalApitCertificate } from './HistoricalApitCertificate';

type Edit = { mode: 'confirm'; employer?: ApitAnnualEmployer } | { mode: 'withdraw'; employer: ApitAnnualEmployer };

function yearLabel(employer: ApitAnnualEmployer) {
    const year = Number(employer.assessment_start.slice(0, 4));
    return `${year}/${year + 1}`;
}

export function ApitAnnualEmployers({ canConfirm, canDownload, canManageExternal, canIssue, onClose }: {
    canConfirm: boolean; canDownload: boolean; canManageExternal: boolean; canIssue: boolean; onClose: () => void;
}) {
    const [page, setPage] = useState(1);
    const [selected, setSelected] = useState<ApitAnnualEmployer>();
    const [edit, setEdit] = useState<Edit>();
    const [history, setHistory] = useState<ApitAnnualEmployer>();
    const [status, setStatus] = useState('');
    const [certificateEmployee, setCertificateEmployee] = useState<{ id: number; name: string }>();
    const list = useApi((signal) => getApitAnnualEmployers(page, signal), [page], true, false);
    const heading = useRef<HTMLHeadingElement>(null);
    const returnToList = useRef(false);
    useEffect(() => {
        if (!edit && returnToList.current) {
            heading.current?.focus();
            returnToList.current = false;
        }
    }, [edit]);

    if (selected && certificateEmployee) return <HistoricalApitCertificate employerId={selected.id} employee={certificateEmployee}
        onBack={() => setCertificateEmployee(undefined)} />;

    if (selected) return <ApitAnnualReview reviewPath={employerAnnualReviewPath(selected.id)} canDownload={canDownload} fromEmployerReview
        canManageExternal={canManageExternal} onPrepareCertificate={canIssue && selected.certificate_evidence ? setCertificateEmployee : undefined}
        onClose={onClose} onBack={() => { setSelected(undefined); list.reload(); }} />;

    function closeEditor() {
        returnToList.current = true;
        setEdit(undefined);
    }

    return <Modal open title="Annual APIT employers" onClose={onClose} wide stickyHeader>
        <div className="min-w-0 space-y-3 text-sm">
            {status && <p role="status" className="text-emerald-800">{status}</p>}
            {edit ? <EmployerForm edit={edit} onCancel={closeEditor} onSaved={(employer) => {
                closeEditor();
                setHistory(undefined);
                setStatus(employer.withdrawal_reason ? 'Employer review withdrawn.' : 'Employer review saved.');
                if (page === 1) list.reload();
                else setPage(1);
            }} /> : <>
                <h2 ref={heading} tabIndex={-1} className="font-semibold">Employer reviews in this workspace</h2>
                <p className="text-slate-700">Open an annual review using verified employer records when you cannot start from a paid payslip for that year.</p>
                {canConfirm && <Button size="sm" variant="secondary" onClick={() => { setStatus(''); setEdit({ mode: 'confirm' }); }}>Verify an employer</Button>}
                {list.loading && <p role="status">Loading annual employers…</p>}
                {list.error && <div className="space-y-2">
                    <ErrorAlert error={list.error} title="Unable to load employer reviews" inline showToast={false} />
                    <Button size="sm" variant="secondary" onClick={list.reload}>Try again</Button>
                </div>}
                {list.data && !list.error && <>
                    {list.data.data.length === 0 ? <p className="text-slate-700">No employer reviews have been recorded for this workspace.</p>
                        : <ul className="divide-y divide-slate-200 rounded-lg border border-slate-200">
                            {list.data.data.map((employer) => <li key={employer.id} className="space-y-2 break-words p-3">
                                <h3 className="font-semibold">{employer.legal_name}</h3>
                                <p className="text-slate-700">{yearLabel(employer)} · TIN ending {employer.tin_ending}{employer.withdrawal_reason ? ' · Withdrawn' : ''}</p>
                                {!employer.withdrawal_reason && employer.certificate_evidence && <p className="text-slate-700">T-10 employer evidence verified</p>}
                                <div className="flex flex-wrap gap-2">
                                    {!employer.withdrawal_reason && <Button size="sm" onClick={() => setSelected(employer)}>Open annual review</Button>}
                                    {canConfirm && <Button size="sm" variant="secondary" onClick={() => setEdit({ mode: 'confirm', employer })}>
                                        {employer.withdrawal_reason ? 'Verify again' : 'Review employer evidence'}
                                    </Button>}
                                    {canConfirm && !employer.withdrawal_reason && <Button size="sm" variant="secondary"
                                        onClick={() => setEdit({ mode: 'withdraw', employer })}>Withdraw review</Button>}
                                    <Button size="sm" variant="secondary" aria-expanded={history?.id === employer.id}
                                        onClick={() => setHistory(history?.id === employer.id ? undefined : employer)}>Evidence history</Button>
                                </div>
                                {history?.id === employer.id && <EmployerHistory key={employer.id} employer={employer} />}
                            </li>)}
                        </ul>}
                    <Pagination meta={list.data} disabled={list.loading} onPageChange={setPage} />
                </>}
            </>}
        </div>
    </Modal>;
}

function EmployerForm({ edit, onSaved, onCancel }: { edit: Edit; onSaved: (employer: ApitAnnualEmployer) => void; onCancel: () => void }) {
    const employer = edit.employer;
    const [year, setYear] = useState('');
    const [tin, setTin] = useState('');
    const [name, setName] = useState(employer?.legal_name ?? '');
    const [reference, setReference] = useState(employer?.evidence_reference ?? '');
    const [reason, setReason] = useState('');
    const [reviewed, setReviewed] = useState(false);
    const [forCertificate, setForCertificate] = useState(Boolean(employer?.certificate_evidence));
    const [certificateReviewed, setCertificateReviewed] = useState(false);
    const [address, setAddress] = useState(employer?.certificate_evidence?.address ?? '');
    const [authority, setAuthority] = useState(employer?.certificate_evidence?.authority_reference ?? '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError>();
    const title = useRef<HTMLHeadingElement>(null);
    useEffect(() => { title.current?.focus(); }, []);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        setError(undefined);
        try {
            const saved = edit.mode === 'withdraw'
                ? await withdrawApitAnnualEmployer(edit.employer.id, edit.employer.row_version, reason.trim())
                : await confirmApitAnnualEmployer({
                    expected_version: employer?.row_version ?? 0, legal_name: name.trim(), evidence_reference: reference.trim(), reviewed,
                    certificate_evidence: forCertificate
                        ? { address: address.trim(), authority_reference: authority.trim(), reviewed: certificateReviewed }
                        : null,
                    ...(!employer ? { year: Number(year), tin: tin.trim() } : {}),
                }, employer?.id);
            onSaved(saved);
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    return <form onSubmit={(event) => void submit(event)} className="space-y-3 rounded-lg border border-slate-200 p-3" aria-labelledby="annual-employer-form-title">
        <h3 id="annual-employer-form-title" ref={title} tabIndex={-1} className="font-semibold">{edit.mode === 'withdraw' ? 'Withdraw employer review' : 'Verify annual employer'}</h3>
        {employer && <p className="break-words text-slate-700">{employer.legal_name} · {yearLabel(employer)} · TIN ending {employer.tin_ending}</p>}
        {error && <ErrorAlert error={error} title="Unable to save employer review" inline showToast={false} />}
        <fieldset disabled={busy} className="space-y-3">
            {edit.mode === 'withdraw' ? <Input label="Withdrawal reason" value={reason} maxLength={250} required
                error={error?.fields.reason?.[0]} onChange={(event) => setReason(event.target.value)} /> : <>
                {!employer && <div className="grid gap-2 sm:grid-cols-2">
                    <Input label="Assessment year starts in" inputMode="numeric" pattern="[0-9]{4}" maxLength={4} value={year} required
                        hint="For 2025/2026, enter 2025." error={error?.fields.year?.[0]} onChange={(event) => setYear(event.target.value)} />
                    <Input label="Employer TIN" inputMode="numeric" pattern="[0-9]{9}" maxLength={9} value={tin} required
                        error={error?.fields.tin?.[0]} onChange={(event) => setTin(event.target.value)} />
                </div>}
                <Input label="Registered employer name" value={name} maxLength={255} required
                    error={error?.fields.legal_name?.[0]} onChange={(event) => setName(event.target.value)} />
                <Input label="Employer evidence reference" value={reference} maxLength={150} required
                    hint="Use a source that identifies this legal employer and paying workspace for the selected year."
                    error={error?.fields.evidence_reference?.[0]} onChange={(event) => setReference(event.target.value)} />
                <label className="flex min-h-6 items-start gap-2">
                    <input type="checkbox" required className="mt-0.5 size-4 shrink-0" checked={reviewed} onChange={(event) => setReviewed(event.target.checked)} />
                    I verified the legal employer, TIN and paying workspace against the source records for this assessment year.
                </label>
                <fieldset className="space-y-2">
                    <legend className="font-medium">T-10 employer evidence</legend>
                    <label className="flex min-h-6 items-start gap-2">
                        <input type="checkbox" className="mt-0.5 size-4 shrink-0" checked={forCertificate}
                            onChange={(event) => { setForCertificate(event.target.checked); setCertificateReviewed(false); }} />
                        Use this employer review for T-10 certificates.
                    </label>
                    {forCertificate && <>
                        <Input label="Employer address for T-10" required maxLength={750} value={address}
                            error={error?.fields['certificate_evidence.address']?.[0]}
                            onChange={(event) => { setAddress(event.target.value); setCertificateReviewed(false); }} />
                        <Input label="Authority to issue certificate reference" required maxLength={150} value={authority}
                            hint="Reference the records showing who can issue a T-10 for this legal employer."
                            error={error?.fields['certificate_evidence.authority_reference']?.[0]}
                            onChange={(event) => { setAuthority(event.target.value); setCertificateReviewed(false); }} />
                        <label className="flex min-h-6 items-start gap-2">
                            <input type="checkbox" required className="mt-0.5 size-4 shrink-0" checked={certificateReviewed}
                                onChange={(event) => setCertificateReviewed(event.target.checked)} />
                            I verified the address and authority to issue a T-10 for this employer and assessment year.
                        </label>
                    </>}
                </fieldset>
            </>}
            <div className="flex flex-wrap gap-2">
                <Button size="sm" type="submit" loading={busy}>{edit.mode === 'withdraw' ? 'Confirm withdrawal' : 'Save employer review'}</Button>
                <Button size="sm" variant="secondary" onClick={onCancel}>Cancel</Button>
            </div>
        </fieldset>
    </form>;
}

function EmployerHistory({ employer }: { employer: ApitAnnualEmployer }) {
    const [page, setPage] = useState(1);
    const history = useApi((signal) => getApitAnnualEmployers(page, signal, employer.id), [page, employer.id]);

    return <section className="space-y-2 rounded-lg bg-slate-50 p-3" aria-label="Employer evidence history">
        {history.loading && <p role="status">Loading employer evidence history…</p>}
        {history.error && <>
            <ErrorAlert error={history.error} title="Unable to load employer evidence history" inline showToast={false} />
            <Button size="sm" variant="secondary" onClick={history.reload}>Try again</Button>
        </>}
        {history.data && <>
            <ul className="divide-y divide-slate-200">
                {history.data.data.map((revision) => <li key={revision.id} className="break-words py-2">
                    <p className="font-medium">{revision.withdrawal_reason ? 'Review withdrawn' : revision.legal_name}</p>
                    <p>{formatBusinessDateTime(revision.reviewed_at)}{revision.reviewer && ` · ${revision.reviewer.first_name} ${revision.reviewer.last_name}`}</p>
                    <p>{revision.withdrawal_reason ?? revision.evidence_reference}</p>
                    {!revision.withdrawal_reason && revision.certificate_evidence && <p>Certificate authority · {revision.certificate_evidence.authority_reference}</p>}
                </li>)}
            </ul>
            <Pagination meta={history.data} onPageChange={setPage} />
        </>}
    </section>;
}

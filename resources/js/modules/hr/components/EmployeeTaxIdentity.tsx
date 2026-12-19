/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useRef, useState, type FormEvent } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { getEmployeeTaxIdentity, getEmployeeTaxIdentityHistory, saveEmployeeTaxIdentity, withdrawEmployeeTaxIdentity } from '../hrApi';
import type { EmployeeTaxIdentityInput, EmployeeTaxIdentityRevision, EmployeeTaxIdentityType } from '../hrTypes';

const identityLabels = {
    nic: 'National identity card (NIC)',
    passport: 'Passport',
} satisfies Record<EmployeeTaxIdentityType, string>;

const identityTypes = Object.entries(identityLabels).map(([value, label]) => ({ value, label }));
const tinOptions = [
    { value: 'recorded', label: 'Record a TIN' },
    { value: 'not_required', label: 'TIN is not required for this assessment year' },
];
const blankIdentity: EmployeeTaxIdentityInput = {
    legal_name: '', tin: '', tin_not_required_year: null, tin_not_required_reference: null,
    identity_type: 'nic', identity_number: '', evidence_reference: '', reviewed: false,
};

function maskedIdentity(revision: EmployeeTaxIdentityRevision) {
    const document = revision.identity_type && identityLabels[revision.identity_type];
    const documentSummary = revision.identity_last_four ? `${document} ending ${revision.identity_last_four}` : `${document} on file`;
    const year = revision.tin_not_required_year;
    const registration = year ? `TIN not required for ${year}/${year + 1}` : `TIN ending ${revision.tin_last_four}`;
    return `${registration} · ${documentSummary}`;
}

function reviewedBy({ reviewer, recorded_at }: EmployeeTaxIdentityRevision) {
    const actor = reviewer && [reviewer.first_name, reviewer.last_name].filter(Boolean).join(' ');
    return [actor, formatBusinessDateTime(recorded_at)].filter(Boolean).join(' · ');
}

export function EmployeeTaxIdentity({ employeeId }: { employeeId: number }) {
    const reviewButton = useRef<HTMLButtonElement>(null);
    const [view, setView] = useState<'review' | 'withdraw' | 'history' | null>(null);
    const [form, setForm] = useState(blankIdentity);
    const [reason, setReason] = useState('');
    const [historyPage, setHistoryPage] = useState(1);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [feedback, setFeedback] = useState('');
    const identity = useApi((signal) => getEmployeeTaxIdentity(employeeId, signal), [employeeId]);
    const history = useApi((signal) => getEmployeeTaxIdentityHistory(employeeId, historyPage, signal), [employeeId, historyPage], view === 'history');
    const current = identity.data;

    function open(next: typeof view) {
        setForm(blankIdentity);
        setReason('');
        setError(null);
        setView(next);
        if (next === 'history') setHistoryPage(1);
    }

    async function submit(event: FormEvent) {
        event.preventDefault();
        const version = current?.row_version ?? 0;
        const withdrawing = view === 'withdraw';
        setBusy(true);
        setError(null);
        setFeedback('');
        try {
            const saved = withdrawing
                ? await withdrawEmployeeTaxIdentity(employeeId, reason.trim(), version)
                : await saveEmployeeTaxIdentity(employeeId, form, version);
            identity.setData(saved);
            open(null);
            setFeedback(withdrawing ? 'Tax identity withdrawn.' : 'Reviewed tax identity saved.');
            if (withdrawing) window.requestAnimationFrame(() => reviewButton.current?.focus());
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <section aria-label="Sri Lanka tax identity" className="space-y-3 rounded-xl border border-slate-200 p-4">
            <h2 className="text-sm font-semibold text-slate-900">Sri Lanka tax identity</h2>
            {identity.loading && <LoadingState label="Loading tax identity…" />}
            {identity.error && <div className="space-y-2">
                <ErrorAlert error={identity.error} inline showToast={false} />
                <Button size="sm" variant="secondary" onClick={identity.reload}>Retry</Button>
            </div>}
            {!identity.loading && !identity.error && <>
                {current?.status === 'reviewed' ? <div className="space-y-1 text-sm text-slate-700">
                    <p className="break-words">{maskedIdentity(current)}</p>
                    <p>Reviewed {reviewedBy(current)}</p>
                </div> : <p className="text-sm text-slate-700">
                    {current ? 'The last review was withdrawn.' : 'Add reviewed details for APIT reporting.'}
                </p>}
                <div className="flex flex-wrap gap-2">
                    <Button ref={reviewButton} size="sm" variant="secondary" onClick={() => open('review')}>
                        {current?.status === 'reviewed' ? 'Review replacement' : 'Record tax identity'}
                    </Button>
                    {current?.status === 'reviewed' && <Button size="sm" variant="secondary" onClick={() => open('withdraw')}>Withdraw review</Button>}
                    {current && <Button size="sm" variant="ghost" onClick={() => open('history')}>Review history</Button>}
                </div>
            </>}
            {feedback && <p role="status" className="text-sm text-slate-700">{feedback}</p>}

            {view === 'history' && <Modal open title="Tax identity history" onClose={() => open(null)}>
                {history.loading && <LoadingState label="Loading review history…" />}
                {history.error && <div className="space-y-2">
                    <ErrorAlert error={history.error} inline showToast={false} />
                    <Button size="sm" variant="secondary" onClick={history.reload}>Retry</Button>
                </div>}
                {history.data && <>
                    <ul className="divide-y divide-slate-200 text-sm text-slate-700">
                        {history.data.data.map((entry) => <li key={entry.row_version} className="space-y-1 break-words py-3">
                            <p className="font-medium text-slate-900">{entry.status === 'reviewed' ? maskedIdentity(entry) : 'Review withdrawn'}</p>
                            {entry.evidence_reference && <p>Evidence reference <span className="font-medium">{entry.evidence_reference}</span></p>}
                            {entry.tin_not_required_reference && <p>TIN review basis <span className="font-medium">{entry.tin_not_required_reference}</span></p>}
                            {entry.withdrawal_reason && <p>{entry.withdrawal_reason}</p>}
                            <p>{reviewedBy(entry)}</p>
                        </li>)}
                    </ul>
                    <Pagination meta={history.data.meta} onPageChange={setHistoryPage} />
                </>}
            </Modal>}

            {(view === 'review' || view === 'withdraw') && <Modal open
                title={view === 'review' ? 'Review employee tax identity' : 'Withdraw tax identity review'}
                onClose={() => open(null)} closeDisabled={busy}>
                <form autoComplete="off" className="space-y-4" onSubmit={submit}>
                    <ErrorAlert error={error} inline showToast={false} />
                    {view === 'review' ? <>
                        <Input label="Verified full name" value={form.legal_name} required maxLength={255}
                            error={fieldError(error, 'legal_name')}
                            onChange={(event) => setForm({ ...form, legal_name: event.target.value, reviewed: false })} />
                        <Select label="Taxpayer registration" options={tinOptions} required value={form.tin === null ? 'not_required' : 'recorded'}
                            onChange={({ target }) => {
                                const withoutTin = target.value === 'not_required';
                                setForm({ ...form, tin: withoutTin ? null : '', tin_not_required_year: withoutTin ? '' : null,
                                    tin_not_required_reference: withoutTin ? '' : null, reviewed: false });
                            }} />
                        {form.tin === null ? <>
                            <Input label="Assessment year start" value={form.tin_not_required_year ?? ''} inputMode="numeric" required pattern="[0-9]{4}" maxLength={4}
                                hint="Enter the April start year, such as 2026 for 2026/2027."
                                error={fieldError(error, 'tin_not_required_year')}
                                onChange={({ target }) => setForm({ ...form, tin_not_required_year: target.value, reviewed: false })} />
                            <Input label="TIN review basis and reference" value={form.tin_not_required_reference ?? ''} required maxLength={150}
                                hint="Record why registration is not required and where to find the supporting evidence."
                                error={fieldError(error, 'tin_not_required_reference')}
                                onChange={({ target }) => setForm({ ...form, tin_not_required_reference: target.value, reviewed: false })} />
                        </> : <Input label="Taxpayer identification number (TIN)" value={form.tin} inputMode="numeric" required pattern="[0-9]{9}" maxLength={9}
                            hint="Enter the nine digits shown on the employee’s IRD record."
                            error={fieldError(error, 'tin')}
                            onChange={(event) => setForm({ ...form, tin: event.target.value, reviewed: false })} />}
                        <Select label="Identity document" value={form.identity_type} options={identityTypes}
                            onChange={(event) => setForm({ ...form, identity_type: event.target.value as EmployeeTaxIdentityType, identity_number: '', reviewed: false })}
                            error={fieldError(error, 'identity_type')} />
                        <Input label="Identity document number" value={form.identity_number} required maxLength={form.identity_type === 'nic' ? 12 : 25}
                            error={fieldError(error, 'identity_number')}
                            onChange={(event) => setForm({ ...form, identity_number: event.target.value, reviewed: false })} />
                        <Input label="Evidence reference" value={form.evidence_reference} required maxLength={150}
                            hint="Use a file or review reference that lets the next reviewer locate the source documents."
                            error={fieldError(error, 'evidence_reference')}
                            onChange={(event) => setForm({ ...form, evidence_reference: event.target.value, reviewed: false })} />
                        <label className="flex items-start gap-2 text-sm text-slate-800">
                            <input type="checkbox" className="mt-0.5 size-4 shrink-0" required checked={form.reviewed}
                                onChange={(event) => setForm({ ...form, reviewed: event.target.checked })} />
                            I checked the identity documents and the employee’s registration requirements.
                        </label>
                    </> : <>
                        <p className="text-sm text-slate-700">The employee will need a new tax identity review. The original review stays in history.</p>
                        <Textarea label="Reason" value={reason} required maxLength={500}
                            onChange={(event) => setReason(event.target.value)} error={fieldError(error, 'reason')} />
                    </>}
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={busy} onClick={() => open(null)}>Cancel</Button>
                        {error?.status === 409 ? <Button onClick={() => { open(null); identity.reload(); }}>Refresh review</Button>
                            : <Button type="submit" variant={view === 'withdraw' ? 'danger' : 'primary'} loading={busy}>
                                {view === 'review' ? 'Save reviewed details' : 'Withdraw review'}
                            </Button>}
                    </div>
                </form>
            </Modal>}
        </section>
    );
}

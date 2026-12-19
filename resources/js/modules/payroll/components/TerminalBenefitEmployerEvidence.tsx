import { useEffect, useRef, useState, type FormEvent } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { getTerminalBenefitEmployerEvidence, saveTerminalBenefitEmployerEvidence } from '../payrollApi';
import type { TerminalBenefitRecord } from '../payrollTypes';

const blank = { legal_name: '', tin: '', address: '', evidence_reference: '' };

export function TerminalBenefitEmployerEvidence({ record, onBusy }: { record: TerminalBenefitRecord; onBusy: (busy: boolean) => void }) {
    const [open, setOpen] = useState(false);
    const [edit, setEdit] = useState(false);
    const [page, setPage] = useState(1);
    const [form, setForm] = useState(blank);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [saved, setSaved] = useState(false);
    const trigger = useRef<HTMLButtonElement>(null);
    const firstField = useRef<HTMLInputElement>(null);
    const evidence = useApi((signal) => getTerminalBenefitEmployerEvidence(record.id, page, signal), [record.id, page], open);
    const latest = page === 1 ? evidence.data?.data[0] : undefined;
    useEffect(() => { if (edit) firstField.current?.focus(); }, [edit]);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy || !evidence.data) return;
        setBusy(true);
        onBusy(true);
        setError(null);
        try {
            await saveTerminalBenefitEmployerEvidence(record.id, { ...form, expected_version: latest?.row_version ?? 0, reviewed: true });
            setEdit(false);
            setSaved(true);
            evidence.reload();
            trigger.current?.focus();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
            onBusy(false);
        }
    }

    return <section aria-label="Paying employer evidence" className="space-y-3 rounded-lg border border-slate-200 p-3 text-sm">
        <Button ref={trigger} size="sm" variant="secondary" aria-expanded={open} disabled={busy} onClick={() => setOpen(!open)}>Paying employer</Button>
        {open && <>
            {evidence.loading && <p role="status">Loading employer evidence…</p>}
            {evidence.error && <><ErrorAlert error={evidence.error} title="Unable to load employer evidence" inline showToast={false} />
                <Button size="sm" variant="secondary" onClick={evidence.reload}>Try again</Button></>}
            {saved && <p role="status" className="text-emerald-800">Paying employer evidence recorded.</p>}
            {evidence.data?.total === 0 && <p className="text-slate-700">Record the legal employer responsible for this award before preparing a letter or reviewing it for Schedule 02.</p>}
            {evidence.data && !edit && page === 1 && record.status !== 'reversed' && <Button size="sm" onClick={() => {
                setSaved(false); setError(null); setForm(blank); setEdit(true);
            }}>{latest ? 'Review employer replacement' : 'Record paying employer'}</Button>}
            {edit && <form aria-label="Record paying employer evidence" className="space-y-3" onSubmit={(event) => void submit(event)}>
                <fieldset disabled={busy} className="space-y-3">
                    {error && <ErrorAlert error={error} title="Unable to save employer evidence" inline showToast={false} />}
                    {error?.status === 409 && <Button size="sm" variant="secondary" onClick={() => { setError(null); setEdit(false); evidence.reload(); }}>Refresh employer evidence</Button>}
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input ref={firstField} label="Legal employer name" required maxLength={255} value={form.legal_name} error={fieldError(error, 'legal_name')}
                            onChange={(event) => setForm({ ...form, legal_name: event.target.value })} />
                        <Input label="Employer TIN" required inputMode="numeric" pattern="[0-9]{9}" maxLength={9} value={form.tin} error={fieldError(error, 'tin')}
                            onChange={(event) => setForm({ ...form, tin: event.target.value })} />
                        <Textarea label="Legal address" required maxLength={500} rows={2} value={form.address} error={fieldError(error, 'address')}
                            onChange={(event) => setForm({ ...form, address: event.target.value })} />
                        <Input label="Employer evidence reference" required maxLength={150} hint="Use a reference to the original award, tax, or payment records."
                            value={form.evidence_reference} error={fieldError(error, 'evidence_reference')}
                            onChange={(event) => setForm({ ...form, evidence_reference: event.target.value })} />
                    </div>
                    <label className="flex items-start gap-2"><input className="mt-1" type="checkbox" required />
                        I verified the legal employer responsible for this award.</label>
                    <div className="flex flex-wrap gap-2"><Button size="sm" variant="secondary" onClick={() => { setEdit(false); trigger.current?.focus(); }}>Cancel</Button>
                        <Button size="sm" type="submit" loading={busy} disabled={error?.status === 409}>Save employer evidence</Button></div>
                </fieldset>
            </form>}
            {!edit && evidence.data && evidence.data.total > 0 && <>
                <ul className="divide-y divide-slate-100">{evidence.data.data.map((revision, index) => <li className="space-y-1 break-words py-2" key={revision.row_version}>
                    <p className="font-medium">{revision.legal_name} · TIN ending {revision.tin_ending}</p>
                    <p className="text-slate-700">{revision.address}</p>
                    <p className="text-slate-700">Reference {revision.evidence_reference} · {formatBusinessDateTime(revision.recorded_at)}</p>
                    {revision.recorder && <p className="text-slate-700">Reviewed by {revision.recorder.first_name} {revision.recorder.last_name}</p>}
                    {(page > 1 || index > 0) && <p className="text-amber-900">Earlier review</p>}
                </li>)}</ul>
                <Pagination meta={evidence.data} onPageChange={setPage} />
            </>}
        </>}
    </section>;
}

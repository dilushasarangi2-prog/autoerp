import { useEffect, useRef, useState, type FormEvent } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { exportReportBlob } from '@/shared/utils/reportExport';
import { apitCertificateFilePath, getIssuedApitCertificates, publishApitCertificate, recordApitCertificateDelivery } from '../payrollApi';
import { APIT_DELIVERY_LABELS, type ApitCertificateDeliveryMethod, type IssuedApitCertificate } from '../payrollTypes';

const options = Object.entries(APIT_DELIVERY_LABELS).map(([value, label]) => ({ value, label }));

function CertificateRow({ record, onRecorded }: { record: IssuedApitCertificate; onRecorded: () => void }) {
    const [open, setOpen] = useState(false);
    const [showShare, setShowShare] = useState(false);
    const [deliveredOn, setDeliveredOn] = useState('');
    const [method, setMethod] = useState<ApitCertificateDeliveryMethod | ''>('');
    const [reference, setReference] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError>();
    const [status, setStatus] = useState('');
    const firstField = useRef<HTMLInputElement>(null);
    const shareConfirm = useRef<HTMLButtonElement>(null);
    const result = useRef<HTMLHeadingElement>(null);
    const recipient = record.portal_recipient;

    useEffect(() => { if (open) firstField.current?.focus(); }, [open]);
    useEffect(() => { if (showShare) shareConfirm.current?.focus(); }, [showShare]);

    async function download() {
        setError(undefined);
        try {
            await exportReportBlob({ url: apitCertificateFilePath(record.id), format: 'pdf', filename: record.certificate_number + '.pdf' });
        } catch (failure: unknown) {
            setError(toApiError(failure));
        }
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!method || busy) return;
        setBusy(true);
        setError(undefined);
        try {
            await recordApitCertificateDelivery(record.id, {
                expected_version: record.row_version, delivered_on: deliveredOn, delivery_method: method, delivery_reference: reference.trim(),
            });
            setOpen(false);
            setStatus('Delivery recorded.');
            result.current?.focus();
            onRecorded();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    async function share() {
        if (!recipient || busy) return;
        setBusy(true);
        setError(undefined);
        try {
            await publishApitCertificate(record.id, recipient.id, record.row_version);
            setShowShare(false);
            setStatus('Certificate shared with the employee.');
            result.current?.focus();
            onRecorded();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    return <li className="space-y-3 break-words rounded-lg border border-slate-200 p-3">
        <div className="flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0 space-y-1">
                <h3 ref={result} tabIndex={-1} className="font-semibold">{record.employee_name}</h3>
                <p>{record.employer_name} · {record.certificate_number}</p>
                <p>{formatBusinessDate(record.assessment_start)} to {formatBusinessDate(record.assessment_end)}</p>
                <p>Signed {formatBusinessDate(record.signed_on)} · Delivery due {formatBusinessDate(record.due_on)}</p>
                {record.superseded && <p className="font-medium text-amber-900">Superseded</p>}
                {record.delivered_on && <p>Delivered {formatBusinessDate(record.delivered_on)}
                    {record.delivery_method && ' · ' + APIT_DELIVERY_LABELS[record.delivery_method]}
                    {record.delivery_reference && ' · ' + record.delivery_reference}</p>}
                {recipient?.published && <p>Employee portal · {recipient.acknowledged_on
                    ? `Receipt confirmed ${formatBusinessDate(recipient.acknowledged_on)}` : 'Shared, awaiting confirmation'}</p>}
                {!record.superseded && recipient === null && <p className="text-slate-600">Employee portal unavailable. The employee needs an active linked account.</p>}
            </div>
            <div className="flex flex-wrap gap-2">
                <Button size="sm" variant="secondary" onClick={() => void download()}>Download PDF</Button>
                {recipient && !recipient.published && !record.superseded && !showShare && !open && <Button size="sm" variant="secondary" onClick={() => {
                    setError(undefined);
                    setShowShare(true);
                }}>Share with employee</Button>}
                {!record.delivered_on && !record.superseded && !open && !showShare && <Button size="sm" variant="secondary" onClick={() => {
                    setError(undefined);
                    setOpen(true);
                }}>Record delivery</Button>}
            </div>
        </div>
        {record.external_source && <details className="rounded-lg border border-slate-200 px-3 py-2">
            <summary className="cursor-pointer font-medium">External payroll evidence</summary>
            <dl className="mt-2 grid gap-2 text-slate-700 sm:grid-cols-2">
                <div><dt className="font-medium">Payroll records</dt><dd>{record.external_source.reference}</dd></div>
                <div><dt className="font-medium">External payout dates</dt>
                    <dd>{formatBusinessDate(record.external_source.payout_from)} to {formatBusinessDate(record.external_source.payout_through)}</dd></div>
                {record.external_source.remittance_reference && <div><dt className="font-medium">Remittance records</dt>
                    <dd>{record.external_source.remittance_reference}</dd></div>}
            </dl>
        </details>}
        {status && <p role="status" className="text-emerald-800">{status}</p>}
        {error && <ErrorAlert error={error} title="Unable to complete the certificate action" inline showToast={false} />}
        {showShare && recipient && <div className="space-y-3 border-t border-slate-200 pt-3">
            <p>This will make the signed PDF available to <strong>{recipient.email}</strong> in My tax certificates. {record.delivered_on
                ? 'Their confirmation will appear alongside the existing delivery record.'
                : 'The register records delivery when the employee confirms receipt.'}</p>
            <div className="flex flex-wrap gap-2">
                <Button ref={shareConfirm} size="sm" loading={busy} disabled={error?.status === 409} onClick={() => void share()}>Share certificate</Button>
                {error?.status === 409 && <Button size="sm" variant="secondary" onClick={() => { setShowShare(false); setError(undefined); onRecorded(); }}>Reload certificates</Button>}
                <Button size="sm" variant="secondary" disabled={busy} onClick={() => { setShowShare(false); setError(undefined); result.current?.focus(); }}>Cancel</Button>
            </div>
        </div>}
        {open && <form onSubmit={(event) => void submit(event)} aria-label="Record T-10 delivery" className="space-y-3 border-t border-slate-200 pt-3">
            <fieldset disabled={busy || error?.status === 409} className="grid gap-3 sm:grid-cols-2">
                <Input ref={firstField} label="Date delivered" type="date" required min={record.signed_on} max={businessDateInputValue()}
                    value={deliveredOn} onChange={(event) => setDeliveredOn(event.target.value)} error={error?.fields.delivered_on?.[0]} />
                <Select label="Delivery method" value={method} required options={options}
                    onChange={(event) => setMethod(event.target.value as ApitCertificateDeliveryMethod | '')} />
                <Input label="Delivery evidence reference" value={reference} required maxLength={200}
                    hint="Use the acknowledgement, postal tracking, or secure delivery reference."
                    onChange={(event) => setReference(event.target.value)} />
            </fieldset>
            <div className="flex flex-wrap items-center gap-2">
                <Button type="submit" size="sm" loading={busy} disabled={error?.status === 409}>Save delivery date</Button>
                {error?.status === 409 && <Button size="sm" variant="secondary" onClick={() => {
                    setOpen(false);
                    setError(undefined);
                    onRecorded();
                }}>Reload certificates</Button>}
                <Button size="sm" variant="secondary" disabled={busy} onClick={() => {
                    setOpen(false);
                    setError(undefined);
                    result.current?.focus();
                }}>Cancel</Button>
            </div>
        </form>}
    </li>;
}

export function IssuedApitCertificates({ onClose }: { onClose: () => void }) {
    const [page, setPage] = useState(1);
    const [search, setSearch] = useState('');
    const [input, setInput] = useState('');
    const records = useApi((signal) => getIssuedApitCertificates(search, page, signal), [search, page], true, false);

    return <Modal open title="Issued T-10 certificates" onClose={onClose} wide stickyHeader>
        <div className="space-y-4 text-sm">
            <form onSubmit={(event) => {
                event.preventDefault();
                setPage(1);
                setSearch(input.trim());
            }} className="flex flex-wrap items-end gap-2">
                <div className="min-w-0 grow"><Input label="Search certificates" value={input} maxLength={100}
                    placeholder="Certificate number or employee" onChange={(event) => setInput(event.target.value)} /></div>
                <Button type="submit">Search</Button>
            </form>
            {records.loading && <p role="status">Loading issued certificates…</p>}
            {records.error && <div className="space-y-2">
                <ErrorAlert error={records.error} title="Unable to load issued certificates" inline showToast={false} />
                <Button size="sm" variant="secondary" onClick={records.reload}>Try again</Button>
            </div>}
            {records.data?.data.length === 0 && <p>No issued certificates found.</p>}
            {records.data && <>
                <ul className="space-y-3">{records.data.data.map((record) => <CertificateRow key={record.id} record={record} onRecorded={records.reload} />)}</ul>
                <Pagination meta={records.data} disabled={records.loading} onPageChange={setPage} />
            </>}
        </div>
    </Modal>;
}

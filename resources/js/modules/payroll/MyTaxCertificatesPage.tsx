/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useRef, useState } from 'react';
import { useAuth } from '@/modules/auth/AuthProvider';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Pagination } from '@/shared/components/Pagination';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { exportReportBlob } from '@/shared/utils/reportExport';
import { acknowledgeMyTaxCertificate, getMyTaxCertificates, getMyTerminalBenefitLetters, myTaxCertificateFilePath, myTerminalBenefitLetterFilePath } from './payrollApi';
import type { MyTaxCertificate } from './payrollTypes';
import { TerminalBenefitLetterDownload } from './components/TerminalBenefitLetterDownload';

function Certificate({ certificate, reload }: { certificate: MyTaxCertificate; reload: () => void }) {
    const heading = useRef<HTMLHeadingElement>(null);
    const [error, setError] = useState<ApiError>();
    const [busy, setBusy] = useState<'download' | 'acknowledge'>();
    const [confirmed, setConfirmed] = useState(false);

    async function download() {
        setError(undefined);
        setBusy('download');
        try {
            await exportReportBlob({ url: myTaxCertificateFilePath(certificate.id), format: 'pdf', filename: certificate.certificate_number + '.pdf' });
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(undefined);
        }
    }

    async function acknowledge() {
        setError(undefined);
        setBusy('acknowledge');
        try {
            await acknowledgeMyTaxCertificate(certificate.id, certificate.row_version);
            setConfirmed(true);
            heading.current?.focus();
            reload();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(undefined);
        }
    }

    return <li className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:p-5">
        <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="min-w-0 space-y-1.5 break-words">
                <h2 ref={heading} tabIndex={-1} className="font-semibold text-slate-900">{certificate.employer_name}</h2>
                <p className="text-sm text-slate-700">{formatBusinessDate(certificate.assessment_start)} to {formatBusinessDate(certificate.assessment_end)}</p>
                <p className="text-sm text-slate-600">{certificate.certificate_number} · Signed {formatBusinessDate(certificate.signed_on)}</p>
                {certificate.superseded && <p className="text-sm font-medium text-amber-900">Superseded by a later certificate</p>}
                <div role="status" className="text-sm font-medium text-emerald-800">
                    {certificate.acknowledged_on ? `Receipt confirmed ${formatBusinessDate(certificate.acknowledged_on)}` : confirmed ? 'Receipt confirmed.' : null}
                </div>
            </div>
            <div className="flex flex-wrap gap-2">
                <Button variant="secondary" loading={busy === 'download'} disabled={busy === 'acknowledge'}
                    aria-label={`Download PDF for ${certificate.certificate_number}`} onClick={() => void download()}>Download PDF</Button>
                {!certificate.superseded && !certificate.acknowledged_on && !confirmed && <Button loading={busy === 'acknowledge'}
                    disabled={busy === 'download' || error?.status === 409} aria-label={`Confirm receipt of ${certificate.certificate_number}`}
                    onClick={() => void acknowledge()}>
                    Confirm receipt
                </Button>}
            </div>
        </div>
        {error && <div className="mt-3 space-y-2">
            <ErrorAlert error={error} title="Unable to complete the certificate action" inline showToast={false} />
            {(error.status === 404 || error.status === 409) && <Button variant="secondary" onClick={() => { setError(undefined); reload(); }}>Refresh certificates</Button>}
        </div>}
    </li>;
}

function CertificateList() {
    const [page, setPage] = useState(1);
    const records = useApi((signal) => getMyTaxCertificates(page, signal), [page], true, false);

    return <section aria-label="T-10 certificates" className="space-y-4">
        <p className="text-sm text-slate-600">Download the signed T-10 certificates Payroll shared with you. Confirm receipt once you have your certificate.</p>
        {records.loading && <p role="status" className="text-sm text-slate-600">Loading certificates…</p>}
        {records.error && <div className="space-y-2">
            <ErrorAlert error={records.error} title="Unable to load your certificates" inline showToast={false} />
            <Button variant="secondary" onClick={records.reload}>Try again</Button>
        </div>}
        {!records.loading && !records.error && records.data?.data.length === 0 && <p className="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-700">
            Payroll has yet to share any certificates with your account.
        </p>}
        {!records.error && records.data && records.data.data.length > 0 && <>
            <ul aria-busy={records.loading} className="space-y-3">{records.data.data.map((certificate) => <Certificate key={certificate.id} certificate={certificate} reload={records.reload} />)}</ul>
            <Pagination meta={records.data} disabled={records.loading} onPageChange={setPage} />
        </>}
    </section>;
}

function LetterList() {
    const [page, setPage] = useState(1);
    const records = useApi((signal) => getMyTerminalBenefitLetters(page, signal), [page]);

    return <section aria-label="Terminal benefit letters" className="space-y-4">
        {records.loading && <p role="status" className="text-sm text-slate-600">Loading employer letters…</p>}
        {records.error && <div className="space-y-2">
            <ErrorAlert error={records.error} title="Unable to load your employer letters" inline showToast={false} />
            <Button variant="secondary" onClick={records.reload}>Try again</Button>
        </div>}
        {records.data && <>
            {records.data.total === 0 && <p className="rounded-xl border border-slate-200 bg-white p-4 text-sm text-slate-700">Payroll has yet to share any terminal benefit letters with your account.</p>}
            <ul className="space-y-3">{records.data.data.map((letter) => <li key={letter.id} className="flex flex-wrap items-start justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:p-5">
                <div className="min-w-0 space-y-1 break-words">
                    <h2 className="font-semibold text-slate-900">{letter.employer_name}</h2>
                    <p className="text-sm text-slate-700">{letter.number} · Signed {formatBusinessDate(letter.signed_on)}</p>
                    {letter.assessment_updated && <p className="text-sm text-amber-900">Payroll updated the assessment after this letter was signed.</p>}
                </div>
                <TerminalBenefitLetterDownload number={letter.number} url={myTerminalBenefitLetterFilePath(letter.id)} />
            </li>)}</ul>
            {records.data.last_page < page && <Button size="sm" variant="secondary" onClick={() => setPage(1)}>Back to first page</Button>}
            <Pagination meta={records.data} onPageChange={setPage} />
        </>}
    </section>;
}

function TaxDocuments() {
    const [view, setView] = useState<'certificates' | 'letters'>('certificates');
    const heading = useRef<HTMLHeadingElement>(null);
    useEffect(() => { heading.current?.focus(); }, []);

    return <div className="mx-auto max-w-4xl space-y-4">
        <h1 ref={heading} tabIndex={-1} className="text-2xl font-semibold text-slate-900">My tax certificates</h1>
        <div className="flex flex-wrap gap-2" role="group" aria-label="Tax documents">
            <Button size="sm" variant={view === 'certificates' ? 'primary' : 'secondary'} aria-pressed={view === 'certificates'} onClick={() => setView('certificates')}>T-10 certificates</Button>
            <Button size="sm" variant={view === 'letters' ? 'primary' : 'secondary'} aria-pressed={view === 'letters'} onClick={() => setView('letters')}>Terminal benefit letters</Button>
        </div>
        {view === 'certificates' ? <CertificateList /> : <LetterList />}
    </div>;
}

export default function MyTaxCertificatesPage() {
    const { tenant, user } = useAuth();
    return <TaxDocuments key={`${tenant?.id}:${user?.id}`} />;
}

import { useEffect, useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { formatMoney } from '@/shared/utils/formatMoney';
import { getTerminalBenefitLetters, prepareTerminalBenefitLetter, recordTerminalBenefitLetter, shareTerminalBenefitLetter, terminalBenefitLetterFilePath } from '../payrollApi';
import type { TerminalBenefitLetterDetails, TerminalBenefitLetterWorksheet, TerminalBenefitRecord } from '../payrollTypes';
import { TerminalBenefitLetterDownload } from './TerminalBenefitLetterDownload';

const schemeOptions = [{ value: 'yes', label: 'Under a uniform scheme' }, { value: 'no', label: 'Outside a uniform scheme' }];
const awardLabels: Record<string, string> = {
    retiring_gratuity: 'Retiring gratuity', commuted_pension: 'Commuted pension', approved_compensation: 'Approved compensation',
    unapproved_compensation: 'Unapproved compensation', other_retirement_cash: 'Other retirement cash', retirement_non_cash: 'Non-cash benefits', exempt_cash: 'Exempt cash',
};
const releaseGuide = 'https://www.ird.gov.lk/en/Shared%20Documents/Terminal_Benefits_2025_E.pdf#page=2';

function LetterWorksheet({ worksheet }: Pick<TerminalBenefitLetterWorksheet, 'worksheet'>) {
    const { employer, award_descriptions: conditions, resolution } = worksheet;
    const amounts = [
        ...Object.entries(worksheet.awards).map(([award, amount]) => [awardLabels[award] ?? award, amount]),
        ['Original tax retained', worksheet.retained], ['Cash award paid', worksheet.award_paid],
        ['Retained tax paid back to employee', worksheet.released], ['Tax actually remitted to IRD', worksheet.remitted],
    ];
    return <div className="space-y-3 rounded-lg border border-slate-200 p-3 text-sm">
        <dl className="grid gap-3 break-words sm:grid-cols-2">
            <div><dt className="font-medium">Paying employer</dt><dd>{employer.name}</dd><dd>{employer.address}</dd>{employer.tin && <dd>TIN {employer.tin}</dd>}</div>
            <div><dt className="font-medium">Employee and service</dt><dd>{worksheet.employee_name} ({worksheet.employee_number})</dd>
                <dd>{formatBusinessDate(worksheet.service_from)} to {formatBusinessDate(worksheet.service_through)}</dd></div>
            <div><dt className="font-medium">Assessment reference</dt><dd>{worksheet.assessment_reference}</dd></div>
            <div><dt className="font-medium">Letter signing date</dt><dd>{formatBusinessDate(worksheet.signed_on)}</dd></div>
            {worksheet.direction_deadline && <div><dt className="font-medium">Retention and direction deadline</dt>
                <dd>Held from {formatBusinessDate(worksheet.retention_date)} · Direction due {formatBusinessDate(worksheet.direction_deadline)}</dd></div>}
            {resolution && <div><dt className="font-medium">Resolution</dt>
                <dd>{resolution.kind === 'direction' ? 'IRD direction' : 'Expiry'} · {formatBusinessDate(resolution.date)} · {resolution.reference}</dd>
                {resolution.direction_issued_on && <dd>Direction issued {formatBusinessDate(resolution.direction_issued_on)}</dd>}
                <dd>Directed for release {formatMoney(resolution.release_due, 'LKR')} · Payable to IRD {formatMoney(resolution.remit_due, 'LKR')}</dd></div>}
            {conditions.gratuity_basis && <div><dt className="font-medium">Gratuity calculation</dt><dd>{conditions.gratuity_basis}</dd>
                <dd>{schemeOptions.find(({ value }) => value === conditions.gratuity_uniform)?.label}</dd></div>}
            {conditions.pension_uniform && <div><dt className="font-medium">Commuted pension scheme</dt>
                <dd>{schemeOptions.find(({ value }) => value === conditions.pension_uniform)?.label}</dd></div>}
            {conditions.other_cash_description && <div><dt className="font-medium">Other award</dt><dd>{conditions.other_cash_description}</dd></div>}
            {worksheet.scheme_approval_reference && <div><dt className="font-medium">Scheme approval</dt><dd>{worksheet.scheme_approval_reference}</dd></div>}
            {amounts.map(([label, amount]) => <div key={label}><dt>{label}</dt><dd className="font-medium">{formatMoney(amount, 'LKR')}</dd></div>)}
        </dl>
    </div>;
}

function PrepareBenefitLetter({ record, cancel, saved, onBusy, onRefresh }: {
    record: TerminalBenefitRecord; cancel: () => void; saved: (number: string) => void; onBusy: (busy: boolean) => void; onRefresh: () => void;
}) {
    const [details, setDetails] = useState<TerminalBenefitLetterDetails>({
        expected_version: record.row_version, service_from: '', signed_on: businessDateInputValue(),
        gratuity_basis: '', gratuity_uniform: '', pension_uniform: '', other_cash_description: '',
    });
    const [prepared, setPrepared] = useState<TerminalBenefitLetterWorksheet | null>(null);
    const [pdf, setPdf] = useState<File>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const firstField = useRef<HTMLInputElement>(null);
    useEffect(() => { if (prepared) heading.current?.focus(); else firstField.current?.focus(); }, [prepared]);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy || (prepared && !pdf)) return;
        setBusy(true);
        onBusy(true);
        setError(null);
        try {
            if (prepared && pdf) saved((await recordTerminalBenefitLetter(record.id, details, prepared, pdf)).number);
            else setPrepared(await prepareTerminalBenefitLetter(record.id, details));
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
            onBusy(false);
        }
    }

    const bind = (key: keyof Omit<TerminalBenefitLetterDetails, 'expected_version'>) => ({
        value: details[key], error: fieldError(error, key), onChange: (event: ChangeEvent<HTMLInputElement | HTMLSelectElement>) => {
            setDetails((current) => ({ ...current, [key]: event.target.value }));
        },
    });
    const generalErrors = Object.entries(error?.fields ?? {}).filter(([key]) => prepared ? key !== 'letter' : !(key in details));
    return <div className="space-y-3">
        {error && <ErrorAlert error={error} title="Unable to continue with the letter" inline showToast={false} />}
        {generalErrors.length > 0 && <ul className="list-disc space-y-1 break-words pl-5 text-sm text-rose-800">
            {[...new Set(generalErrors.flatMap(([, messages]) => messages))].map((message) => <li key={message}>{message}</li>)}
        </ul>}
        {error?.status === 409 && <Button size="sm" variant="secondary" onClick={onRefresh}>Refresh assessment</Button>}
        {prepared ? <>
            <h4 tabIndex={-1} ref={heading} className="font-semibold">Letter signing worksheet</h4>
            <p className="text-sm text-slate-700">Use these figures in the employer’s letter. Have the employer sign it and upload the signed PDF.</p>
            <LetterWorksheet worksheet={prepared.worksheet} />
            <form aria-label="Record signed terminal benefit letter" onSubmit={(event) => void submit(event)}>
                <fieldset disabled={busy} className="space-y-3">
                    <Input label="Signed employer letter (PDF)" required type="file" accept="application/pdf" hint="Maximum 5 MB."
                        error={fieldError(error, 'letter')} onChange={(event) => setPdf(event.target.files?.[0])} />
                    <label className="flex items-start gap-2 text-sm"><input className="mt-1" type="checkbox" required />The employer signed this letter and its contents match the worksheet.</label>
                    {prepared.replaces_number && <label className="flex items-start gap-2 break-words text-sm"><input className="mt-1" type="checkbox" required />
                        <span>This letter replaces {prepared.replaces_number}.</span></label>}
                    <div className="flex flex-wrap gap-2">
                        <Button size="sm" variant="secondary" onClick={() => { setPrepared(null); setPdf(undefined); setError(null); }}>Edit worksheet details</Button>
                        <Button size="sm" type="submit" loading={busy}>Record signed letter</Button>
                    </div>
                </fieldset>
            </form>
        </> : <form aria-label="Prepare terminal benefit letter" onSubmit={(event) => void submit(event)}>
            <fieldset disabled={busy} className="space-y-3">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input ref={firstField} label="Verified service start" type="date" required max={record.termination_date} {...bind('service_from')} />
                    <Input label="Signing date" type="date" required min={record.retention_date} max={businessDateInputValue()} {...bind('signed_on')} />
                    {isPositiveDecimal(record.inputs.retiring_gratuity ?? '0') && <>
                        <Input label="Gratuity calculation basis" required maxLength={200} hint="For example, the applicable basic or gross salary basis." {...bind('gratuity_basis')} />
                        <Select label="Gratuity scheme" required options={schemeOptions} {...bind('gratuity_uniform')} />
                    </>}
                    {isPositiveDecimal(record.inputs.commuted_pension ?? '0') && <Select label="Commuted pension scheme" required options={schemeOptions} {...bind('pension_uniform')} />}
                    {isPositiveDecimal(record.inputs.other_retirement_cash ?? '0') && <Input label="Other cash award description" required maxLength={200} {...bind('other_cash_description')} />}
                </div>
                <a className="inline-block rounded text-sm text-blue-700 underline" href={releaseGuide} target="_blank" rel="noreferrer">IRD terminal benefit letter requirements</a>
                <div className="flex flex-wrap gap-2"><Button size="sm" variant="secondary" onClick={cancel}>Cancel</Button><Button size="sm" type="submit" loading={busy}>Prepare worksheet</Button></div>
            </fieldset>
        </form>}
    </div>;
}

export function TerminalBenefitLetters({ record, onBusy, onRefresh }: { record: TerminalBenefitRecord; onBusy: (busy: boolean) => void; onRefresh: () => void }) {
    const [expanded, setExpanded] = useState(false);
    const [preparing, setPreparing] = useState(false);
    const [page, setPage] = useState(1);
    const [shareId, setShareId] = useState<number>();
    const [sharing, setSharing] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [feedback, setFeedback] = useState('');
    const launch = useRef<HTMLButtonElement>(null);
    const records = useApi((signal) => getTerminalBenefitLetters(record.id, page, signal), [record.id, page], expanded);
    const recipient = records.data?.recipient;

    async function share(letter: number) {
        if (!recipient || sharing) return;
        setSharing(true);
        onBusy(true);
        setError(null);
        try {
            await shareTerminalBenefitLetter(record.id, letter, recipient.id, record.row_version);
            setShareId(undefined);
            setFeedback('Letter shared with the employee.');
            records.reload();
            launch.current?.focus();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setSharing(false);
            onBusy(false);
        }
    }

    return <section aria-label="Employer letters" className="space-y-3 rounded-lg border border-slate-200 p-3 text-sm">
        <Button ref={launch} size="sm" variant="secondary" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>Employer letters</Button>
        {expanded && <>
            <p role="status" className="text-sm text-emerald-800">{feedback}</p>
            {record.status !== 'reversed' && !preparing && <Button size="sm" onClick={() => { setFeedback(''); setPreparing(true); }}>Prepare employer letter</Button>}
            {preparing && <PrepareBenefitLetter record={record} onBusy={onBusy} onRefresh={onRefresh}
                cancel={() => { setPreparing(false); launch.current?.focus(); }} saved={(number) => {
                    setPreparing(false); setFeedback(`Signed letter ${number} recorded.`); setPage(1); records.reload(); launch.current?.focus();
                }} />}
            {records.loading && <p role="status" className="text-slate-700">Loading employer letters…</p>}
            {records.error && <><ErrorAlert error={records.error} title="Unable to load letters" inline showToast={false} /><Button size="sm" variant="secondary" onClick={records.reload}>Try again</Button></>}
            {error && <><ErrorAlert error={error} title="Unable to share the letter" inline showToast={false} />
                {error.status === 409 && <Button size="sm" variant="secondary" onClick={onRefresh}>Refresh assessment</Button>}</>}
            {records.data && !records.error && <>
                {records.data.total === 0 && <p className="text-slate-700">No signed employer letters have been recorded.</p>}
                <ul className="divide-y divide-slate-100">{records.data.data.map((letter) => <li key={letter.id} className="space-y-2 py-2">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <div className="min-w-0 break-words"><p className="font-medium">{letter.number}</p><p>Signed {formatBusinessDate(letter.signed_on)}</p>
                            {letter.superseded && <p className="text-amber-900">Superseded</p>}
                            {letter.employer_changed ? <p className="text-amber-900">Paying employer changed. Record a corrected letter before sharing.</p>
                                : letter.assessment_updated && <p className="text-amber-900">Assessment updated after signing</p>}
                            {letter.shared_with_recipient && <p className="text-emerald-800">Shared with the linked account</p>}</div>
                        <TerminalBenefitLetterDownload number={letter.number} url={terminalBenefitLetterFilePath(record.id, letter.id)} />
                    </div>
                    {record.status !== 'reversed' && !letter.superseded && !letter.shared_with_recipient && !letter.employer_changed && (recipient ? (
                        shareId === letter.id ? <div className="space-y-2 rounded bg-slate-50 p-2">
                            <p className="break-words">Share this signed letter with <strong>{recipient.email}</strong> in My tax certificates?</p>
                            <div className="flex flex-wrap gap-2"><Button size="sm" variant="secondary" disabled={sharing} onClick={() => setShareId(undefined)}>Cancel</Button>
                                <Button size="sm" loading={sharing} onClick={() => void share(letter.id)}>Confirm sharing</Button></div>
                        </div> : <Button size="sm" variant="secondary" onClick={() => { setError(null); setShareId(letter.id); }}>Share with employee</Button>
                    ) : <p className="text-slate-700">The employee has no active linked sign-in account. Download the PDF for delivery.</p>)}
                </li>)}</ul>
                <Pagination meta={records.data} onPageChange={setPage} />
            </>}
        </>}
    </section>;
}

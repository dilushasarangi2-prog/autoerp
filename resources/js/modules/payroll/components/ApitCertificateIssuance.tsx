import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { prepareApitCertificate, recordSignedApitCertificate } from '../payrollApi';
import {
    APIT_CERTIFICATE_AMOUNT_LABELS,
    APIT_EMPLOYMENT_LABELS,
    type ApitCertificateAmounts,
    type ApitCertificateIssueDetails,
    type ApitCertificateReviewData,
    type ApitCertificateWorksheet,
    type IssuedApitCertificate,
} from '../payrollTypes';

const IRD_FORMS = 'https://www.ird.gov.lk/en/Downloads/SitePages/Forms.aspx';

function worksheetMoney(amount: string): string {
    const fraction = (amount.split('.')[1] ?? '').replace(/0+$/, '');
    return `LKR ${formatMoney(amount, '', Math.max(2, fraction.length))}`;
}

type ExternalPreparation = {
    fields: ReactNode;
    canPrepare: boolean;
    serviceFrom?: string | null;
    serviceThrough?: string | null;
    prepare: (details: ApitCertificateIssueDetails) => Promise<ApitCertificateWorksheet>;
    issue: (details: ApitCertificateIssueDetails, fingerprint: string, pdf: File, replaces: boolean) => Promise<IssuedApitCertificate>;
};

export function ApitCertificateIssuance({ review, external }: { review: ApitCertificateReviewData; external?: never } | { review?: never; external: ExternalPreparation }) {
    const [open, setOpen] = useState(external !== undefined);
    const assessmentStart = review?.assessment_start;
    const assessmentEnd = review?.assessment_end;
    const reviewedThrough = review?.reviewed_through ?? businessDateInputValue();
    const [prepared, setPrepared] = useState<ApitCertificateWorksheet>();
    const [details, setDetails] = useState<ApitCertificateIssueDetails>(() => ({
        service_from: external?.serviceFrom ?? (review?.recorded_service_from && review.recorded_service_from >= review.assessment_start ? review.recorded_service_from : ''),
        service_through: external?.serviceThrough ?? (review?.recorded_service_through && review.recorded_service_through <= review.assessment_end ? review.recorded_service_through : ''),
        signed_on: reviewedThrough,
        cessation_date: null,
        cessation_reference: null,
        form_reference: '',
        passport_instruction_reference: null,
    }));
    const [file, setFile] = useState<File>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError>();
    const [issued, setIssued] = useState('');
    const heading = useRef<HTMLHeadingElement>(null);
    const opening = useRef<HTMLButtonElement>(null);
    const updated = useRef<HTMLParagraphElement>(null);

    useEffect(() => {
        const focusFrame = window.requestAnimationFrame(() => {
            if (issued) updated.current?.focus();
            else if (open) heading.current?.focus();
        });
        return () => window.cancelAnimationFrame(focusFrame);
    }, [issued, open, prepared]);

    function update(values: Partial<ApitCertificateIssueDetails>) {
        setDetails((current) => ({ ...current, ...values }));
    }

    function close() {
        setOpen(false);
        setPrepared(undefined);
        setFile(undefined);
        setError(undefined);
        opening.current?.focus();
    }

    async function prepare(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy || (external && !external.canPrepare)) return;
        setBusy(true);
        setError(undefined);
        try {
            setPrepared(await (external ? external.prepare(details) : prepareApitCertificate(review.payslip_id, details)));
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    async function issue(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy || !prepared || !file) return;
        setBusy(true);
        setError(undefined);
        try {
            const replaces = prepared.replaces_number !== null;
            const record = await (external ? external.issue(details, prepared.fingerprint, file, replaces)
                : recordSignedApitCertificate(review.payslip_id, details, prepared.fingerprint, file, replaces));
            setIssued(record.certificate_number);
            close();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    const worksheet = prepared?.worksheet;
    const passportError = fieldError(error ?? null, 'passport_instruction_reference');

    return <section className="space-y-3 border-t border-slate-200 pt-4 text-sm">
        {!open && !issued && <Button ref={opening} size="sm" variant="primary" onClick={() => setOpen(true)}>Prepare T-10</Button>}
        {issued && <p ref={updated} tabIndex={-1} role="status" className="break-words text-emerald-800">
            Signed certificate {issued} recorded. Delivery can be recorded in Issued T-10 certificates.
        </p>}
        {open && <>
            <div className="flex flex-wrap items-start justify-between gap-2">
                <h3 ref={heading} tabIndex={-1} className="text-base font-semibold">{worksheet ? 'T-10 signing worksheet' : 'Prepare T-10'}</h3>
                <Button size="sm" variant="secondary" disabled={busy} onClick={close}>Cancel preparation</Button>
            </div>
            {error && <div className="space-y-1">
                <ErrorAlert error={error} title="Unable to continue certificate issuance" inline showToast={false} />
                {Object.keys(error.fields).length > 0 && <ul className="list-disc space-y-1 break-words pl-5 text-rose-800">
                    {[...new Set(Object.values(error.fields).flat())].map((message) => <li key={message}>{message}</li>)}
                </ul>}
            </div>}
            {!worksheet ? <form aria-label="Prepare T-10 worksheet" onSubmit={(event) => void prepare(event)} className="space-y-3">
                {external && <fieldset disabled={busy} className="space-y-4">{external.fields}</fieldset>}
                <fieldset disabled={busy} className="grid gap-3 sm:grid-cols-2">
                    <Input label="Verified service from" type="date" required min={assessmentStart} max={assessmentEnd}
                        value={details.service_from} onChange={(event) => update({ service_from: event.target.value })} />
                    <Input label="Verified service through" type="date" required min={details.service_from || assessmentStart} max={assessmentEnd}
                        value={details.service_through} onChange={(event) => update({ service_through: event.target.value })} />
                    <Input label="Signing date" type="date" required max={reviewedThrough}
                        value={details.signed_on} onChange={(event) => update({ signed_on: event.target.value })} />
                    <Input label="Employment cessation date" type="date" min={assessmentStart} max={assessmentEnd}
                        hint="Enter this for a departure certificate."
                        value={details.cessation_date ?? ''} onChange={(event) => update({
                            cessation_date: event.target.value || null, cessation_reference: event.target.value ? details.cessation_reference : null,
                        })} />
                    {details.cessation_date && <Input label="Cessation evidence reference" required maxLength={120}
                        value={details.cessation_reference ?? ''} onChange={(event) => update({ cessation_reference: event.target.value })} />}
                    <Input label="Prescribed T-10 form version" required maxLength={120} value={details.form_reference}
                        hint="Use the assessment year and version printed on the official form."
                        onChange={(event) => update({ form_reference: event.target.value })} />
                    {(external || review?.employee_identity_type === 'passport' || passportError) && <Input label="IRD passport instruction reference"
                        required={review?.employee_identity_type === 'passport' || Boolean(passportError)} maxLength={150}
                        value={details.passport_instruction_reference ?? ''} error={passportError}
                        hint="For an employee identified by passport, cite the IRD instruction for completing the applicable T-10."
                        onChange={({ target }) => update({ passport_instruction_reference: target.value || null })} />}
                </fieldset>
                <a className="inline-block rounded text-blue-700 underline" href={IRD_FORMS} target="_blank" rel="noreferrer">IRD forms register</a>
                <div><Button type="submit" size="sm" loading={busy} disabled={external && !external.canPrepare}>Prepare worksheet</Button></div>
            </form> : <>
                <p>Use these figures to complete and sign the prescribed form. Upload the signed PDF below.</p>
                <dl className="grid gap-3 break-words rounded-lg border border-slate-200 p-3 sm:grid-cols-2">
                    <div><dt className="font-medium">Employee</dt><dd>{worksheet.employee.legal_name}</dd>
                        <dd>{worksheet.employee.tin ? `TIN ${worksheet.employee.tin}` : 'TIN not required for this assessment year'}</dd>
                        <dd>{worksheet.employee.identity_type === 'nic' ? 'NIC' : 'Passport'} {worksheet.employee.identity_number}</dd>
                        {worksheet.employee.identity_type === 'passport' && <dd>Follow IRD instruction {worksheet.passport_instruction_reference}</dd>}</div>
                    <div><dt className="font-medium">Legal employer</dt><dd>{worksheet.employer.legal_name}</dd>
                        <dd>TIN {worksheet.employer.tin}</dd><dd>{worksheet.employer.address}</dd></div>
                    <div><dt className="font-medium">Employer pay sheet</dt><dd>{worksheet.pay_sheet_serial}</dd>
                        <dd>{APIT_EMPLOYMENT_LABELS[worksheet.employment_classification]} employment</dd>
                        {worksheet.external_reference && <dd>External records {worksheet.external_reference}</dd>}</div>
                    <div><dt className="font-medium">Dates</dt>
                        <dd>Service {formatBusinessDate(worksheet.service_from)} to {formatBusinessDate(worksheet.service_through)}</dd>
                        <dd>Signed {formatBusinessDate(worksheet.signed_on)} · Due {formatBusinessDate(worksheet.due_on)}</dd></div>
                    {(Object.keys(APIT_CERTIFICATE_AMOUNT_LABELS) as (keyof ApitCertificateAmounts)[]).map((key) =>
                        <div key={key}><dt>{external && key === 'remitted' ? 'Recorded IRD remittances' : APIT_CERTIFICATE_AMOUNT_LABELS[key]}</dt>
                            <dd className="font-medium tabular-nums">{worksheetMoney(worksheet.amounts[key])}</dd></div>)}
                </dl>
                <form aria-label="Record signed T-10" className="space-y-3" onSubmit={(event) => void issue(event)}>
                    <fieldset disabled={busy || error?.status === 409} className="space-y-3">
                        <Input label="Signed certificate (PDF)" type="file" required accept=".pdf,application/pdf"
                            hint="Maximum 5 MB." onChange={(event) => setFile(event.target.files?.[0])} />
                        <label className="flex items-start gap-2">
                            <input type="checkbox" required className="mt-0.5 size-4" />
                            The authorized employer signed this form, and its contents match the worksheet.
                        </label>
                        {prepared.replaces_number && <label className="flex items-start gap-2 break-words">
                            <input type="checkbox" required className="mt-0.5 size-4 shrink-0" />
                            This signed certificate replaces {prepared.replaces_number}.
                        </label>}
                        <Button type="submit" size="sm" loading={busy}>Record signed certificate</Button>
                    </fieldset>
                    <Button size="sm" variant="secondary" disabled={busy} onClick={() => {
                        setPrepared(undefined);
                        setFile(undefined);
                        setError(undefined);
                    }}>Reopen preparation</Button>
                </form>
            </>}
        </>}
    </section>;
}

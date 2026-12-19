/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useRef, useState, type FormEvent } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDate, formatBusinessDateTime } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { getApitCertificateEvidenceHistory, recordApitCertificateEvidence, withdrawApitCertificateEvidence } from '../payrollApi';
import { APIT_EMPLOYMENT_LABELS, type ApitEmploymentEvidenceContext, type ApitEmploymentPeriod } from '../payrollTypes';
import { ApitAnnualFilingFields, type ApitFilingDraft } from './ApitAnnualFilingFields';
import { ApitExternalOpeningFields, emptyExternalPayment, type ExternalPaymentDraft } from './ApitExternalOpeningFields';

const options = Object.entries(APIT_EMPLOYMENT_LABELS).map(([value, label]) => ({ value, label }));

type PeriodDraft = Omit<ApitEmploymentPeriod, 'classification'> & { key: number; classification: ApitEmploymentPeriod['classification'] | '' };

const emptyPeriod = (key: number): PeriodDraft => ({ key, from: '', through: '', classification: '', evidence_reference: '' });

function EvidenceHistory({ evidencePath, version }: { evidencePath: string; version: number }) {
    const [page, setPage] = useState(1);
    const history = useApi((signal) => getApitCertificateEvidenceHistory(evidencePath, page, signal), [evidencePath, page, version]);

    return <div className="mt-2 space-y-2">
        {history.loading && <p role="status">Loading evidence history…</p>}
        {history.error && <>
            <ErrorAlert error={history.error} title="Unable to load evidence history" inline showToast={false} />
            <Button size="sm" variant="secondary" onClick={history.reload}>Try again</Button>
        </>}
        {history.data && <>
            <ul className="divide-y divide-slate-200">
                {history.data.data.map((entry) => <li key={entry.row_version} className="space-y-1 break-words py-2">
                    <p className="font-medium">{entry.pay_sheet_serial ? 'Employment evidence recorded' : 'Evidence withdrawn'}</p>
                    <p>{formatBusinessDateTime(entry.reviewed_at)}{entry.reviewer && ` · ${entry.reviewer.first_name} ${entry.reviewer.last_name}`}</p>
                    {entry.employer_tin_ending && <p>Employer TIN ending {entry.employer_tin_ending}</p>}
                    {entry.pay_sheet_serial && <p>Pay-sheet serial {entry.pay_sheet_serial}</p>}
                    {entry.periods.map((period) => <p key={period.from}>
                        {APIT_EMPLOYMENT_LABELS[period.classification]} · {formatBusinessDate(period.from)} to {formatBusinessDate(period.through)} · {period.evidence_reference}
                    </p>)}
                    {entry.opening_review && <p>{entry.opening_review.prior_employer_tin_ending
                        ? 'Prior employer TIN ending ' + entry.opening_review.prior_employer_tin_ending
                        : 'Earlier payroll for this employer'} · {entry.opening_review.evidence_reference}</p>}
                    {entry.external_register && <p>External payroll register · {entry.external_register.evidence_reference}</p>}
                    {entry.external_register_removal_reason && <p>External register removed · {entry.external_register_removal_reason}</p>}
                    {entry.withdrawal_reason && <p>{entry.withdrawal_reason}</p>}
                </li>)}
            </ul>
            <Pagination meta={history.data} onPageChange={setPage} />
        </>}
    </div>;
}

export function ApitCertificateEmploymentEvidence({ evidencePath, review, canManage, refreshing, onRefresh, external = false }: {
    evidencePath: string;
    review: ApitEmploymentEvidenceContext;
    canManage: boolean;
    refreshing: boolean;
    onRefresh: () => void;
    external?: boolean;
}) {
    const evidence = review.employment_evidence;
    const version = evidence?.row_version ?? 0;
    const active = Boolean(evidence?.pay_sheet_serial);
    const opening = review.opening_balance;
    const [mode, setMode] = useState<'edit' | 'withdraw' | null>(null);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [serial, setSerial] = useState('');
    const [periods, setPeriods] = useState<PeriodDraft[]>([]);
    const [includeFiling, setIncludeFiling] = useState(false);
    const [filing, setFiling] = useState<ApitFilingDraft>({
        name_with_initials: '', designation: '', employment_from: '', employment_through: '',
        evidence_reference: '', below_threshold_confirmed: false, address: '', removeAddress: false,
    });
    const [reviewed, setReviewed] = useState(false);
    const [openingAction, setOpeningAction] = useState<'keep' | 'prior' | 'external' | 'remove'>('keep');
    const [priorTin, setPriorTin] = useState('');
    const [priorReference, setPriorReference] = useState('');
    const [externalReference, setExternalReference] = useState('');
    const [externalPayments, setExternalPayments] = useState<ExternalPaymentDraft[]>([]);
    const [registerAction, setRegisterAction] = useState<'keep' | 'record' | 'remove'>('keep');
    const [registerReference, setRegisterReference] = useState('');
    const [registerRemovalReason, setRegisterRemovalReason] = useState('');
    const [registerPayments, setRegisterPayments] = useState<ExternalPaymentDraft[]>([]);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError>();
    const [status, setStatus] = useState('');
    const [basedOn, setBasedOn] = useState<{ version: number; employerToken: string; identityVersion: number | null }>({
        version: 0, employerToken: '', identityVersion: null,
    });
    const nextKey = useRef(0);
    const heading = useRef<HTMLHeadingElement>(null);
    const initialField = useRef<HTMLInputElement>(null);

    useEffect(() => { if (mode) initialField.current?.focus(); }, [mode]);

    function start(nextMode: 'edit' | 'withdraw') {
        const prior = review.employment_evidence_employer_changed ? null : evidence;
        setBasedOn({ version, employerToken: review.employer_token ?? '', identityVersion: review.employee_identity_version });
        setSerial(prior?.pay_sheet_serial ?? '');
        setPeriods(prior?.periods.length ? prior.periods.map((period) => ({ ...period, key: ++nextKey.current })) : [emptyPeriod(++nextKey.current)]);
        const particulars = prior?.filing;
        setIncludeFiling((Boolean(particulars) || external) && review.employee_identity_version != null);
        setFiling({
            name_with_initials: particulars?.name_with_initials ?? '',
            designation: particulars?.designation ?? '',
            employment_from: particulars?.employment_from ?? '',
            employment_through: particulars?.employment_through ?? '',
            evidence_reference: particulars?.evidence_reference ?? '',
            below_threshold_confirmed: particulars?.below_threshold_confirmed ?? false,
            threshold_review: particulars?.threshold_review ?? null,
            address: '',
            removeAddress: false,
        });
        setReviewed(false);
        setOpeningAction('keep');
        setPriorTin('');
        setPriorReference('');
        setExternalReference(opening?.external_payroll?.evidence_reference ?? '');
        setExternalPayments(opening?.external_payroll?.payments.map((payment) => ({ ...payment, key: ++nextKey.current }))
            ?? [emptyExternalPayment(++nextKey.current)]);
        setRegisterAction(external && !review.external_register ? 'record' : 'keep');
        setRegisterReference(review.external_register?.evidence_reference ?? '');
        setRegisterRemovalReason('');
        setRegisterPayments(review.external_register?.payments.map((payment) => ({ ...payment, key: ++nextKey.current }))
            ?? [emptyExternalPayment(++nextKey.current)]);
        setReason('');
        setError(undefined);
        setStatus('');
        setMode(nextMode);
    }

    function closeForm() {
        setError(undefined);
        setMode(null);
        heading.current?.focus();
    }

    function updatePeriod(key: number, change: Partial<PeriodDraft>) {
        setPeriods((current) => current.map((period) => period.key === key ? { ...period, ...change } : period));
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (busy || mode === null) return;
        setBusy(true);
        setError(undefined);
        try {
            if (mode === 'withdraw') {
                await withdrawApitCertificateEvidence(evidencePath, basedOn.version, reason.trim());
                setStatus('Employment evidence withdrawn.');
            } else {
                const records = periods.flatMap(({ from, through, classification, evidence_reference }) => classification
                    ? [{ from, through, classification, evidence_reference: evidence_reference.trim() }] : []);
                if (records.length !== periods.length) return;
                const { address, removeAddress, ...particulars } = filing;
                const identityVersion = basedOn.identityVersion;
                let openingReview: Parameters<typeof recordApitCertificateEvidence>[1]['opening_review'];
                if (openingAction === 'prior' && identityVersion != null) {
                    openingReview = { prior_employer_tin: priorTin.trim(), evidence_reference: priorReference.trim(), expected_identity_version: identityVersion };
                } else if (openingAction === 'external' && identityVersion != null) {
                    openingReview = { evidence_reference: externalReference.trim(), expected_identity_version: identityVersion,
                        payments: externalPayments.map(({ key: _key, ...payment }) => payment) };
                } else if (openingAction === 'remove') {
                    openingReview = null;
                }
                await recordApitCertificateEvidence(evidencePath, {
                    expected_version: basedOn.version, employer_token: basedOn.employerToken, pay_sheet_serial: serial.trim(), reviewed, periods: records,
                    filing: includeFiling && basedOn.identityVersion != null
                        ? { ...particulars, address: removeAddress ? null : address.trim() || undefined, expected_identity_version: basedOn.identityVersion }
                        : basedOn.identityVersion != null && evidence?.filing ? null : undefined,
                    opening_review: openingReview,
                    external_register: registerAction === 'record' && identityVersion != null
                        ? { evidence_reference: registerReference.trim(), expected_identity_version: identityVersion,
                            payments: registerPayments.map(({ key: _key, ...payment }) => payment) }
                        : registerAction === 'remove' ? null : undefined,
                    external_register_removal_reason: registerAction === 'remove' ? registerRemovalReason.trim() : undefined,
                });
                setStatus('Employment evidence recorded.');
            }
            closeForm();
            onRefresh();
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    return <section aria-labelledby="apit-employment-evidence" className="space-y-3 rounded-lg border border-slate-200 p-3 text-sm">
        <div className="flex flex-wrap items-start justify-between gap-2">
            <div className="min-w-0 space-y-1 break-words">
                <h3 id="apit-employment-evidence" tabIndex={-1} ref={heading} className="font-semibold">Employment evidence</h3>
                {!external && <p>{review.employment_classification ? `${APIT_EMPLOYMENT_LABELS[review.employment_classification]} employment` : 'Classification needs review'}</p>}
                {active && !review.employment_evidence_employer_changed && <p>Pay-sheet serial {evidence?.pay_sheet_serial}</p>}
                {evidence?.filing && !review.employment_evidence_employer_changed && <p>Annual filing particulars recorded.</p>}
                {opening?.prior_employer_reviewed && <p>Earlier withholding verified against a different employer’s T-10.</p>}
                {opening?.external_payroll_reviewed && <p>Earlier payroll reconciled for this employer’s annual worksheets.</p>}
                {review.external_register && <p>{review.external_register_current ? 'External payroll register reviewed.' : 'External payroll register needs review.'}</p>}
            </div>
            {canManage && mode === null && <div className="flex flex-wrap gap-2">
                {review.employer_token && <Button size="sm" variant="secondary"
                    disabled={refreshing || (external && review.employee_identity_version == null)} onClick={() => start('edit')}>
                    {active ? 'Review evidence' : 'Record evidence'}
                </Button>}
                {active && !external && <Button size="sm" variant="secondary" disabled={refreshing} onClick={() => start('withdraw')}>Withdraw evidence</Button>}
            </div>}
        </div>
        {external && review.employee_identity_version == null && <p>Review the employee’s tax identity in HR before recording external payroll.</p>}
        {status && <p role="status" className="text-emerald-800">{status}</p>}
        {mode && <form onSubmit={(event) => void submit(event)} className="space-y-3 border-t border-slate-200 pt-3" aria-label={mode === 'edit' ? 'Record employment evidence' : 'Withdraw employment evidence'}>
            {error && <ErrorAlert error={error} title="Unable to save employment evidence" inline showToast={false} />}
            <fieldset disabled={busy || error?.status === 409} className="space-y-3">
                {mode === 'withdraw' ? <Input ref={initialField} label="Reason for withdrawal" required maxLength={250} value={reason}
                    error={error?.fields.reason?.[0]} onChange={(event) => setReason(event.target.value)} /> : <>
                    <Input ref={initialField} label="Pay-sheet serial" required maxLength={includeFiling ? 10 : 60} value={serial}
                        error={error?.fields.pay_sheet_serial?.[0]} onChange={(event) => setSerial(event.target.value)} />
                    {periods.map((period, index) => <fieldset key={period.key} className="space-y-2 rounded-lg border border-slate-200 p-2.5">
                        <legend className="px-1 font-medium">Employment period{periods.length > 1 ? ` ${index + 1}` : ''}</legend>
                        <div className="grid gap-2 sm:grid-cols-2">
                            <Input label="From" type="date" min={review.assessment_start} max={review.assessment_end} required value={period.from}
                                error={error?.fields[`periods.${index}.from`]?.[0]} onChange={(event) => updatePeriod(period.key, { from: event.target.value })} />
                            <Input label="Through" type="date" min={period.from || review.assessment_start} max={review.assessment_end} required value={period.through}
                                error={error?.fields[`periods.${index}.through`]?.[0]} onChange={(event) => updatePeriod(period.key, { through: event.target.value })} />
                            <Select label="Employment classification" options={options} required value={period.classification}
                                error={error?.fields[`periods.${index}.classification`]?.[0]}
                                onChange={(event) => updatePeriod(period.key, { classification: event.target.value as PeriodDraft['classification'] })} />
                            <Input label="Evidence reference" hint="Use the reference on the declaration or sole-employment review." required maxLength={120} value={period.evidence_reference}
                                error={error?.fields[`periods.${index}.evidence_reference`]?.[0]}
                                onChange={(event) => updatePeriod(period.key, { evidence_reference: event.target.value })} />
                        </div>
                        {periods.length > 1 && <Button size="sm" variant="secondary" type="button" aria-label={`Remove period ${index + 1}`}
                            onClick={() => setPeriods((current) => current.filter((item) => item.key !== period.key))}>Remove period</Button>}
                    </fieldset>)}
                    <Button size="sm" variant="secondary" type="button" disabled={periods.length >= 366} onClick={() => {
                        const next = emptyPeriod(++nextKey.current);
                        setPeriods((current) => [...current, next]);
                    }}>Add employment period</Button>
                    {basedOn.identityVersion != null ? <label className="flex min-h-6 items-start gap-2">
                        <input type="checkbox" checked={includeFiling} className="mt-0.5 size-4 shrink-0"
                            onChange={(event) => setIncludeFiling(event.target.checked)} />
                        {evidence?.filing ? 'Keep annual filing particulars in this revision' : 'Record annual filing particulars'}
                    </label> : <p className="text-slate-700">Verify the employee tax identity in HR before recording annual filing particulars.</p>}
                    {includeFiling && <ApitAnnualFilingFields values={filing} hasAddress={Boolean(evidence?.filing?.has_address) && !review.employment_evidence_employer_changed}
                        start={review.assessment_start} end={review.assessment_end} error={error} onChange={setFiling} />}
                    {opening && review.employer_confirmed && basedOn.identityVersion != null && <fieldset className="min-w-0 space-y-2 rounded-lg border border-slate-200 p-3">
                        <legend className="px-1 font-medium">Earlier withholding balance</legend>
                        <p className="text-slate-700">Through {formatBusinessDate(opening.through)} · {formatMoney(opening.taxable_pay, 'LKR')} taxable pay · {formatMoney(opening.withheld, 'LKR')} withheld</p>
                        <Select label="Earlier withholding source" value={openingAction}
                            onChange={(event) => setOpeningAction(event.target.value as typeof openingAction)}
                            options={[
                                { value: 'keep', label: evidence?.opening_review ? 'Keep saved review' : 'Review later' },
                                { value: 'prior', label: 'Different employer’s T-10' },
                                { value: 'external', label: 'This employer’s earlier payroll' },
                                ...(evidence?.opening_review ? [{ value: 'remove', label: 'Remove saved review' }] : []),
                            ]} />
                        {openingAction === 'prior' && <div className="grid gap-3 sm:grid-cols-2">
                            <Input label="Prior employer TIN" required inputMode="numeric" pattern="[0-9]{9}" maxLength={9} value={priorTin}
                                error={error?.fields['opening_review.prior_employer_tin']?.[0]} onChange={(event) => setPriorTin(event.target.value)} />
                            <Input label="Prior employer T-10 reference" required maxLength={150} value={priorReference}
                                hint="Use the T-10 that agrees with the recorded date and amounts."
                                error={error?.fields['opening_review.evidence_reference']?.[0]} onChange={(event) => setPriorReference(event.target.value)} />
                        </div>}
                        {openingAction === 'external' && <ApitExternalOpeningFields payments={externalPayments} reference={externalReference}
                            start={review.assessment_start} through={opening.through} error={error} onReference={setExternalReference} onChange={setExternalPayments}
                            onAdd={() => {
                                const entry = emptyExternalPayment(++nextKey.current);
                                setExternalPayments((current) => [...current, entry]);
                            }} />}
                    </fieldset>}
                    {review.employer_confirmed && basedOn.identityVersion != null && <fieldset className="min-w-0 space-y-2 rounded-lg border border-slate-200 p-3">
                        <legend className="px-1 font-medium">External payroll register</legend>
                        <Select label="Payroll register action" value={registerAction}
                            onChange={(event) => setRegisterAction(event.target.value as typeof registerAction)}
                            options={[
                                ...((!external || review.external_register) ? [{ value: 'keep', label: review.external_register ? 'Keep saved register' : 'No external register' }] : []),
                                { value: 'record', label: review.external_register ? 'Review external payouts' : 'Record external payouts' },
                                ...(review.external_register ? [{ value: 'remove', label: 'Remove saved register' }] : []),
                            ]} />
                        {registerAction === 'record' && <ApitExternalOpeningFields
                            source="external_register" payments={registerPayments} reference={registerReference} start={review.assessment_start}
                            through={review.reviewed_through < review.assessment_end ? review.reviewed_through : review.assessment_end}
                            error={error} onReference={setRegisterReference} onChange={setRegisterPayments}
                            onAdd={() => {
                                const entry = emptyExternalPayment(++nextKey.current);
                                setRegisterPayments((current) => [...current, entry]);
                            }} />}
                        {registerAction === 'remove' && <Input label="Reason for removing this register" required maxLength={250} value={registerRemovalReason}
                            error={error?.fields.external_register_removal_reason?.[0]} onChange={(event) => setRegisterRemovalReason(event.target.value)} />}
                    </fieldset>}
                    <label className="flex min-h-6 items-start gap-2">
                        <input type="checkbox" required checked={reviewed} onChange={(event) => setReviewed(event.target.checked)} className="mt-0.5 size-4 shrink-0" />
                        {includeFiling ? 'I verified the employment evidence and annual filing particulars for this employer.'
                            : 'I verified the pay-sheet serial and employment evidence for this employer.'}
                    </label>
                </>}
                <Button type="submit" size="sm" loading={busy}>{mode === 'withdraw' ? 'Confirm withdrawal' : 'Save evidence'}</Button>
            </fieldset>
            {error?.status === 409 && <Button type="button" size="sm" variant="secondary" onClick={() => { closeForm(); onRefresh(); }}>Reload review</Button>}
            <Button type="button" disabled={busy} size="sm" variant="secondary" onClick={closeForm}>Cancel</Button>
        </form>}
        {(version > 0 || review.employment_evidence_employer_changed) && <details onToggle={(event) => setHistoryOpen(event.currentTarget.open)}>
            <summary className="cursor-pointer font-medium">Evidence history</summary>
            {historyOpen && <EvidenceHistory evidencePath={evidencePath} version={version} />}
        </details>}
    </section>;
}

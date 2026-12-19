/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useCallback, useEffect, useRef, useState, type FormEvent } from 'react';
import { parseEnabledTenantModules, TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { financePermissions } from '@/modules/finance/financePermissions';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { Input } from '@/shared/components/Input';
import { Textarea } from '@/shared/components/Textarea';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { formatDecimalInputDisplay, subtractDecimal, sumDecimals } from '@/shared/utils/decimal';
import { formatMoney } from '@/shared/utils/formatMoney';
import { completeTerminalBenefitDirectionEvidence, searchTerminalBenefitFundingReceipts, transitionTerminalBenefit } from '../payrollApi';
import { terminalBenefitStatusLabels, type TerminalBenefitAction, type TerminalBenefitFundingReceipt, type TerminalBenefitRecord } from '../payrollTypes';
import { AssessmentResult } from './TerminalBenefitAssessmentForm';
import { TerminalBenefitPayments } from './TerminalBenefitPayments';
import { TerminalBenefitLetters } from './TerminalBenefitLetters';
import { TerminalBenefitEmployerEvidence } from './TerminalBenefitEmployerEvidence';
import { TerminalBenefitScheduleEvidence } from './TerminalBenefitScheduleEvidence';

const actionLabels: Record<TerminalBenefitAction, string> = {
    approve: 'Approve assessment',
    cancel: 'Cancel draft',
    post: 'Post benefit',
    direction: 'Record IRD direction',
    expiry: 'Record expired direction window',
    reverse: 'Reverse benefit',
    reverse_resolution: 'Reverse resolution',
};

const eventLabels: Record<TerminalBenefitAction, string> = {
    approve: 'Approved', cancel: 'Cancelled', post: 'Benefit posted', direction: 'IRD direction posted',
    expiry: 'Expiry remittance payable posted', reverse: 'Benefit reversed', reverse_resolution: 'Resolution reversed',
};

const inputLabels: Record<keyof Omit<TerminalBenefitRecord['inputs'], 'termination_date' | 'retention_date' | 'scheme_approval_reference'>, string> = {
    taxable_remuneration: 'Taxable remuneration through termination',
    commuted_pension: 'Commuted pension',
    retiring_gratuity: 'Retiring gratuity',
    approved_compensation: 'Approved compensation',
    unapproved_compensation: 'Unapproved compensation',
    other_retirement_cash: 'Other taxable retirement cash',
    retirement_non_cash: 'Non-cash benefits',
    exempt_cash: 'Exempt cash',
};

function getActionLabel(record: TerminalBenefitRecord, action: TerminalBenefitAction): string {
    if (record.assessment.gross_cash === '0.00' && record.assessment.retention_shortfall === '0.00') {
        if (action === 'post') return 'Finalize non-cash benefit';
        if (action === 'reverse' && record.status === 'posted') return 'Reverse finalization';
    }
    return actionLabels[action];
}

function fundingScale(amount: string): number {
    const fraction = (amount.split('.')[1] ?? '').replace(/0+$/, '');
    return Math.max(2, fraction.length);
}

function formatFundingAmount(amount: string): string {
    return formatMoney(amount, 'LKR', fundingScale(amount));
}

const fundingAmountPattern = '[0-9]{1,14}([.][0-9]{1,6})?';

function validFundingAmount(amount: string, available: string): boolean {
    return new RegExp(`^${fundingAmountPattern}$`).test(amount) && subtractDecimal(amount, '0') !== '0.000000'
        && !subtractDecimal(available, amount).startsWith('-');
}

export function TerminalBenefitDetail({ record, onBusy, onChanged, onRefresh }: {
    record: TerminalBenefitRecord;
    onBusy: (busy: boolean) => void;
    onChanged: (record: TerminalBenefitRecord) => void;
    onRefresh: () => void;
}) {
    const auth = useAuth();
    const canPrepare = hasPermission(auth, 'payroll.pay-runs.calculate');
    const canApprove = hasPermission(auth, 'payroll.pay-runs.approve');
    const canPost = hasPermission(auth, 'payroll.pay-runs.pay');
    const canReverse = hasPermission(auth, 'payroll.pay-runs.reverse');
    const today = businessDateInputValue();
    const hasDirection = record.events?.some((event) => event.action === 'direction');
    const currentResolution = record.status === 'resolved'
        ? record.events?.slice().reverse().find((event) => event.action === 'direction' || event.action === 'expiry')
        : undefined;
    const needsFunding = record.assessment.retention_shortfall !== '0.00';
    const modules = parseEnabledTenantModules(auth.enabledModules ?? null);
    const canUseReceipts = auth.enabledModulesLoaded && (modules === null || modules.has(TENANT_MODULE_CODE.FINANCE))
        && hasPermission(auth, financePermissions.journalsView);
    const canPostBenefit = canPost && (!needsFunding || canUseReceipts);
    const dateLabel = record.direction_deadline ? 'Retention date' : 'Benefit date';
    const reversedPayments = new Set(record.payments?.map((payment) => payment.reversal_of_id));
    const activePayments = record.payments?.filter((payment) => payment.reversal_of_id === null && !reversedPayments.has(payment.id)) ?? [];
    const awardPaid = activePayments.some((payment) => payment.payable === 'award');
    const resolutionPaid = activePayments.some((payment) => payment.payable !== 'award');
    const actions: TerminalBenefitAction[] = [];

    if (record.status === 'draft' && canApprove) actions.push('approve');
    if (record.status === 'draft' && canPrepare) actions.push('cancel');
    if (record.status === 'approved' && canPostBenefit && record.retention_date <= today) actions.push('post');
    if (record.status === 'posted' && canPost && record.direction_deadline) {
        actions.push('direction');
        if (!hasDirection && record.direction_deadline < today) actions.push('expiry');
    }
    if ((record.status === 'approved' || record.status === 'posted') && canReverse && !awardPaid) actions.push('reverse');
    if (record.status === 'resolved' && canReverse && !resolutionPaid) actions.push('reverse_resolution');

    const [action, setAction] = useState<TerminalBenefitAction | null>(null);
    const [issueEventId, setIssueEventId] = useState<number | null>(null);
    const [editingPayment, setEditingPayment] = useState(false);
    const heading = useRef<HTMLHeadingElement>(null);

    useEffect(() => { heading.current?.focus(); }, []);

    return (
        <div className="space-y-4 p-4 sm:p-6">
            <header className="space-y-1">
                <h3 ref={heading} tabIndex={-1} className="break-words font-semibold text-slate-900">{record.employee_name} ({record.employee_number})</h3>
                <p className="break-words text-sm text-slate-600">{record.assessment_reference} · Last employment day {formatBusinessDate(record.termination_date)}</p>
                <p className="text-sm text-slate-600">{dateLabel} {formatBusinessDate(record.retention_date)}</p>
                <p className="text-sm font-medium text-slate-900">
                    {record.status === 'posted' && record.assessment.gross_cash === '0.00' && !record.direction_deadline ? 'Finalized' : terminalBenefitStatusLabels[record.status]}
                </p>
            </header>
            {currentResolution && <p className="break-words rounded-lg bg-blue-50 p-3 text-sm text-blue-950">
                Retention resolution posted on {formatBusinessDate(currentResolution.business_date)}.
            </p>}
            <TerminalBenefitPayments record={record} disabled={action !== null || issueEventId !== null} onFormChange={setEditingPayment}
                onBusy={onBusy} onChanged={onChanged} onRefresh={onRefresh} />
            <AssessmentResult result={record.assessment} label={currentResolution ? 'Original retention' : 'Retention amount'}
                showDirectionGuidance={record.status === 'posted'} showFundingGuidance={record.status === 'draft' || record.status === 'approved'} />
            {canPost && ['posted', 'resolved', 'reversed'].includes(record.status) && <>
                <TerminalBenefitEmployerEvidence record={record} onBusy={onBusy} />
                <TerminalBenefitScheduleEvidence record={record} onBusy={onBusy} />
                <TerminalBenefitLetters record={record} onBusy={onBusy} onRefresh={onRefresh} />
            </>}
            {record.status === 'approved' && canPostBenefit && record.retention_date > today && <p className="text-sm text-slate-700">This benefit can be recorded on or after {formatBusinessDate(record.retention_date)}.</p>}
            {record.status === 'approved' && needsFunding && canPost && !canUseReceipts && <p className="text-sm text-slate-700">Finance journal access is required to select a funding receipt.</p>}
            <details className="rounded-lg border border-slate-200 p-3 text-sm text-slate-700">
                <summary className="cursor-pointer font-medium">Reviewed inputs and references</summary>
                <dl className="mt-2 grid gap-2 sm:grid-cols-2">
                    {Object.entries(inputLabels).map(([field, label]) => {
                        const value = record.inputs[field as keyof typeof inputLabels];
                        if (!value) return null;
                        return <div key={field}><dt>{label}</dt><dd className="break-words font-medium">{formatMoney(value, 'LKR')}</dd></div>;
                    })}
                    {record.inputs.scheme_approval_reference && <div><dt>IRD scheme approval reference</dt><dd className="break-words">{record.inputs.scheme_approval_reference}</dd></div>}
                    {record.non_cash_reference && <div><dt>Non-cash benefit reference</dt><dd className="break-words">{record.non_cash_reference}</dd></div>}
                </dl>
            </details>
            {!action && !editingPayment && issueEventId === null && actions.length > 0 && <div className="flex flex-wrap gap-2">
                {actions.map((item) => <Button key={item} variant={['approve', 'post', 'direction'].includes(item) ? 'primary' : 'secondary'}
                    onClick={() => setAction(item)}>{getActionLabel(record, item)}</Button>)}
            </div>}
            {action && <TerminalBenefitActionForm key={action} record={record} action={action}
                onBack={() => setAction(null)} onBusy={onBusy} onChanged={onChanged} onRefresh={onRefresh} />}
            {(record.events?.length ?? 0) > 0 && (
                <section aria-label="Assessment history" className="space-y-2 border-t border-slate-200 pt-3">
                    <h3 className="font-semibold text-slate-900">Assessment history</h3>
                    <ol className="divide-y divide-slate-100 text-sm text-slate-700">
                        {record.events?.map((event) => (
                            <li key={event.id} className="space-y-1 py-2">
                                <p className="font-medium">{event.action === 'post' && !event.journal ? 'Non-cash benefit finalized' : eventLabels[event.action]} · {formatBusinessDate(event.business_date)}</p>
                                {event.actor && <p>{event.actor.first_name} {event.actor.last_name}</p>}
                                {event.reference && <p className="break-words">Reference {event.reference}</p>}
                                {event.direction_received_date && <p>Direction received {formatBusinessDate(event.direction_received_date)}</p>}
                                {event.direction_evidence && <p>
                                    Direction issued {formatBusinessDate(event.direction_evidence.issued_date)}
                                    {event.direction_evidence.actor && ` · Date recorded by ${event.direction_evidence.actor.first_name} ${event.direction_evidence.actor.last_name}`}
                                </p>}
                                {event.action === 'direction' && !event.direction_evidence && <p className="font-medium text-amber-900">Direction issue date missing</p>}
                                {event.journal && <p>Finance journal {event.journal.journal_number}</p>}
                                {event.funding_receipts?.map((receipt) => <p key={receipt.id} className="break-words">
                                    Funding receipt {receipt.journal_number} · {formatFundingAmount(receipt.allocated_amount ?? receipt.total_credit)} applied
                                </p>)}
                                {!event.funding_receipts && event.funding_receipt && <p>Funding receipt {event.funding_receipt.journal_number}</p>}
                                {event.release_amount !== null && <p className="break-words">Employee payable {formatMoney(event.release_amount, 'LKR')}</p>}
                                {event.remit_amount !== null && <p className="break-words">IRD payable {formatMoney(event.remit_amount, 'LKR')}</p>}
                                {event.reason && <p className="break-words">{event.reason}</p>}
                                {canPost && event.direction_received_date && !event.direction_evidence && !action && !editingPayment &&
                                    (issueEventId === event.id
                                        ? <DirectionIssueDateForm receivedDate={event.direction_received_date}
                                            onSave={async (issuedDate) => onChanged(await completeTerminalBenefitDirectionEvidence(record.id, event.id, {
                                                expected_version: record.row_version, direction_issued_date: issuedDate,
                                            }))}
                                            onBack={() => {
                                                setIssueEventId(null);
                                                requestAnimationFrame(() => document.getElementById(`direction-issue-${event.id}`)?.focus());
                                            }} onBusy={onBusy} onRefresh={onRefresh} />
                                        : <Button id={`direction-issue-${event.id}`} type="button" size="sm" variant="secondary"
                                            aria-label={`Add direction issue date for ${event.reference ?? formatBusinessDate(event.business_date)}`}
                                            disabled={issueEventId !== null}
                                            onClick={() => setIssueEventId(event.id)}>Add direction issue date</Button>)}
                            </li>
                        ))}
                    </ol>
                </section>
            )}
        </div>
    );
}

function DirectionIssueDateForm({ receivedDate, onSave, onBack, onBusy, onRefresh }: {
    receivedDate: string;
    onSave: (issuedDate: string) => Promise<void>;
    onBack: () => void;
    onBusy: (busy: boolean) => void;
    onRefresh: () => void;
}) {
    const [issuedDate, setIssuedDate] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const errorPanel = useRef<HTMLDivElement>(null);

    useEffect(() => { heading.current?.focus(); }, []);
    useEffect(() => { if (error) errorPanel.current?.focus(); }, [error]);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setBusy(true);
        onBusy(true);
        setError(null);
        try {
            await onSave(issuedDate);
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
            onBusy(false);
        }
    }

    return (
        <form aria-label="Add direction issue date" onSubmit={submit} className="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3">
            <h4 ref={heading} tabIndex={-1} className="font-semibold text-slate-900">Add direction issue date</h4>
            {error && <div ref={errorPanel} tabIndex={-1}>
                <ErrorAlert error={error} title="Unable to record issue date" inline showToast={false} />
                {error.status === 409 && <Button type="button" variant="secondary" size="sm" className="mt-2" onClick={onRefresh}>Refresh assessment</Button>}
            </div>}
            <fieldset disabled={busy} className="min-w-0 space-y-3">
                <legend className="sr-only">Direction evidence</legend>
                <Input name="direction_issued_date" label="Direction issue date" type="date" required max={receivedDate}
                    hint="Use the issue date shown on the written IRD direction."
                    value={issuedDate} error={fieldError(error, 'direction_issued_date')} onChange={(event) => setIssuedDate(event.target.value)} />
                <div className="flex flex-wrap gap-2">
                    <Button type="button" variant="secondary" onClick={onBack}>Back</Button>
                    <Button type="submit" loading={busy} disabled={error?.status === 409}>Save issue date</Button>
                </div>
            </fieldset>
        </form>
    );
}

function TerminalBenefitActionForm({ record, action, onBack, onBusy, onChanged, onRefresh }: {
    record: TerminalBenefitRecord;
    action: TerminalBenefitAction;
    onBack: () => void;
    onBusy: (busy: boolean) => void;
    onChanged: (record: TerminalBenefitRecord) => void;
    onRefresh: () => void;
}) {
    const [date, setDate] = useState(businessDateInputValue);
    const [received, setReceived] = useState('');
    const [issued, setIssued] = useState('');
    const [reference, setReference] = useState('');
    const [reason, setReason] = useState('');
    const [release, setRelease] = useState('');
    const [remit, setRemit] = useState('');
    const [fundingReceipts, setFundingReceipts] = useState<(TerminalBenefitFundingReceipt & { amount: string })[]>([]);
    const [receiptError, setReceiptError] = useState('');
    const [error, setError] = useState<ApiError | null>(null);
    const [busy, setBusy] = useState(false);
    const formHeading = useRef<HTMLHeadingElement>(null);
    const errorPanel = useRef<HTMLDivElement>(null);
    const fundingStatus = useRef<HTMLParagraphElement>(null);
    const resolution = action === 'direction' || action === 'expiry';
    const reversal = action === 'reverse' || action === 'reverse_resolution';
    const usesReference = action === 'post' || resolution;
    const needsReceipt = action === 'post' && record.assessment.retention_shortfall !== '0.00';
    const remaining = subtractDecimal(record.assessment.retention_shortfall, sumDecimals(fundingReceipts.map((receipt) => receipt.amount)));
    const overfunded = remaining.startsWith('-');
    const funded = !needsReceipt || (remaining === '0.000000' && fundingReceipts.every(({ amount, available }) => validFundingAmount(amount, available)));
    const nonCashWithoutRetention = record.assessment.gross_cash === '0.00' && !record.direction_deadline;
    const actionLabel = getActionLabel(record, action);
    const loadReceipts = useCallback((params: LookupLoadParams) => searchTerminalBenefitFundingReceipts(record.id, params), [record.id]);

    useEffect(() => { formHeading.current?.focus(); }, []);
    useEffect(() => { if (error) errorPanel.current?.focus(); }, [error]);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!funded) return;
        setBusy(true);
        onBusy(true);
        setError(null);
        try {
            onChanged(await transitionTerminalBenefit(record.id, action, {
                expected_version: record.row_version,
                business_date: resolution || reversal ? date : undefined,
                reference: usesReference ? reference.trim() : undefined,
                reason: reason.trim() || undefined,
                direction_issued_date: action === 'direction' ? issued : undefined,
                direction_received_date: action === 'direction' ? received : undefined,
                release_amount: action === 'direction' ? release : undefined,
                remit_amount: action === 'direction' ? remit : undefined,
                funding_allocations: needsReceipt ? fundingReceipts.map(({ id, amount }) => ({ journal_id: id, amount })) : undefined,
            }));
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
            onBusy(false);
        }
    }

    function addReceipt(receipt: TerminalBenefitFundingReceipt | null) {
        if (receipt === null || fundingReceipts.some(({ id }) => id === receipt.id)) return;
        if (receipt.available === '0.000000') {
            setReceiptError('This receipt has no balance available for the retention date.');
            return false;
        }
        const amount = subtractDecimal(remaining, receipt.available).startsWith('-') ? remaining : receipt.available;
        setFundingReceipts([...fundingReceipts, { ...receipt, amount: formatDecimalInputDisplay(amount, fundingScale(amount)) }]);
        setReceiptError('');
        if (amount === remaining) fundingStatus.current?.focus();
    }

    return (
        <form aria-label={actionLabel} onSubmit={submit} className="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3 sm:p-4">
            <h3 ref={formHeading} tabIndex={-1} className="font-semibold text-slate-900">{actionLabel}</h3>
            {error && <div ref={errorPanel} tabIndex={-1}>
                <ErrorAlert error={error} title="Unable to update assessment" inline showToast={false} />
                {error.status === 409 && <Button type="button" variant="secondary" size="sm" className="mt-2" onClick={onRefresh}>Refresh assessment</Button>}
            </div>}
            {action === 'post' && <p className="text-sm text-slate-700">
                {needsReceipt
                    ? <>Select the posted Finance receipts for this employee and confirm the retention date was {formatBusinessDate(record.retention_date)}.</>
                    : nonCashWithoutRetention
                    ? <>Confirm the benefit was provided on {formatBusinessDate(record.retention_date)}. Payroll keeps this evidence with the approved assessment. Record any asset or expense entries in Finance.</>
                    : <>Confirm the {record.direction_deadline ? 'retention' : 'benefit'} date was {formatBusinessDate(record.retention_date)}. Posting records the cash award and any required retention in Finance.</>}
            </p>}
            {action === 'direction' && <p className="text-sm text-slate-700">The written direction determines how much becomes payable to the employee and to the IRD.</p>}
            {action === 'expiry' && <p className="text-sm text-slate-700">Confirm no IRD direction or advice was received before the deadline. Finance records the full retained amount as payable to the IRD.</p>}
            {reversal && record.status !== 'approved' && <p className="text-sm text-slate-700">
                {nonCashWithoutRetention ? 'Review the delivery evidence and any corresponding Finance entries before reversing this assessment.'
                    : 'Review existing cash payments before reversing this assessment or its resolution.'}
            </p>}
            <fieldset disabled={busy} className="min-w-0 space-y-3">
                <legend className="sr-only">Review evidence</legend>
                {needsReceipt && <>
                    <GenericLookupSelect label="Add funding receipt" value={null} search={loadReceipts} onChange={addReceipt}
                        disabled={overfunded || remaining === '0.000000'} excludeIds={fundingReceipts.map((receipt) => receipt.id)}
                        placeholder="Search journal number or reference"
                        formatLabel={(receipt) => [receipt.journal_number, formatBusinessDate(receipt.journal_date), `${formatFundingAmount(receipt.available)} available`,
                            receipt.description].filter(Boolean).join(' · ')}
                        error={receiptError || fieldError(error, 'funding_allocations')} />
                    {fundingReceipts.length > 0 && <ul aria-label="Selected funding receipts" className="divide-y divide-slate-200">
                        {fundingReceipts.map((receipt) => <li key={receipt.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                            <Input label={`Amount from ${receipt.journal_number} (LKR)`} inputMode="decimal" required pattern={fundingAmountPattern}
                                value={receipt.amount} hint={`${formatFundingAmount(receipt.available)} available`}
                                error={validFundingAmount(receipt.amount, receipt.available) ? undefined : 'Enter a positive amount within the available balance.'}
                                onChange={(event) => {
                                    const amount = event.target.value;
                                    setFundingReceipts((receipts) => receipts.map((entry) =>
                                        entry.id === receipt.id ? { ...entry, amount } : entry));
                                }} />
                            <Button type="button" size="sm" variant="secondary" aria-label={`Remove receipt ${receipt.journal_number}`}
                                onClick={() => {
                                    setFundingReceipts(fundingReceipts.filter(({ id }) => id !== receipt.id));
                                    setReceiptError('');
                                    fundingStatus.current?.focus();
                                }}>
                                Remove
                            </Button>
                        </li>)}
                    </ul>}
                    <p ref={fundingStatus} role="status" tabIndex={-1} className="text-sm text-slate-700">
                        {funded ? 'Retention shortfall covered.' : overfunded
                            ? `Reduce the selected amounts by ${formatFundingAmount(remaining.slice(1))}.`
                            : remaining === '0.000000' ? 'Review the selected amounts.' : `${formatFundingAmount(remaining)} still needed.`}
                    </p>
                </>}
                {(resolution || reversal) && <Input name="business_date" label={reversal ? 'Reversal date' : 'Resolution date'} required type="date"
                    max={businessDateInputValue()} value={date} error={fieldError(error, 'business_date')} onChange={(event) => setDate(event.target.value)} />}
                {usesReference && <Input name="reference" label={action === 'direction' ? 'IRD direction reference' : action === 'expiry' ? 'Expiry review reference' : nonCashWithoutRetention ? 'Benefit delivery reference' : 'Payout or retention reference'}
                    required maxLength={120} value={reference} error={fieldError(error, 'reference')} onChange={(event) => setReference(event.target.value)}
                    hint={action === 'direction' ? 'Use the serial from the written direction for Schedule 02.' : undefined} />}
                {action === 'direction' && <>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input name="direction_issued_date" label="Direction issue date" required type="date"
                            max={received || date} value={issued} hint="Use the date shown on the written IRD direction."
                            error={fieldError(error, 'direction_issued_date')} onChange={(event) => setIssued(event.target.value)} />
                        <Input name="direction_received_date" label="Direction received date" required type="date" min={record.retention_date}
                            max={date} value={received} error={fieldError(error, 'direction_received_date')} onChange={(event) => setReceived(event.target.value)} />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input name="release_amount" label="Employee payable (LKR)" required inputMode="decimal" pattern="[0-9]{1,14}([.][0-9]{1,2})?"
                            value={release} error={fieldError(error, 'release_amount')} onChange={(event) => setRelease(event.target.value)} />
                        <Input name="remit_amount" label="IRD payable (LKR)" required inputMode="decimal" pattern="[0-9]{1,14}([.][0-9]{1,2})?"
                            value={remit} error={fieldError(error, 'remit_amount')} onChange={(event) => setRemit(event.target.value)} />
                    </div>
                </>}
                {(action === 'approve' || action === 'cancel' || reversal) && <Textarea name="reason" label={action === 'approve' ? 'Review note' : 'Reason'}
                    required={action !== 'approve'} maxLength={1000} rows={2} value={reason} error={fieldError(error, 'reason')}
                    onChange={(event) => setReason(event.target.value)} />}
                <div className="flex flex-wrap gap-2">
                    <Button type="button" variant="secondary" onClick={onBack}>Back</Button>
                    <Button type="submit" loading={busy} disabled={error?.status === 409 || !funded}>{actionLabel}</Button>
                </div>
            </fieldset>
        </form>
    );
}

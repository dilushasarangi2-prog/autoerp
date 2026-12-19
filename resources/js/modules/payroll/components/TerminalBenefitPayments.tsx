/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useCallback, useEffect, useLayoutEffect, useRef, useState, type FormEvent } from 'react';
import { parseEnabledTenantModules, TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { financePermissions } from '@/modules/finance/financePermissions';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import {
    matchTerminalBenefitPayment, recordTerminalBenefitPayment, removeTerminalBenefitPaymentMatch, reverseTerminalBenefitPayment,
    searchTerminalBenefitFinancePayments, searchTerminalBenefitFundingAccounts,
} from '../payrollApi';
import type {
    TerminalBenefitFinanceCandidate, TerminalBenefitFundingAccount, TerminalBenefitPayable, TerminalBenefitPayment, TerminalBenefitPaymentBalance, TerminalBenefitRecord,
} from '../payrollTypes';

const payableLabels: Record<TerminalBenefitPayable, string> = {
    award: 'Original employee benefit',
    employee_release: 'Employee release',
    ird_remittance: 'IRD remittance',
};

type PaymentAction =
    | { mode: 'record' | 'match'; balance: TerminalBenefitPaymentBalance }
    | { mode: 'reverse' | 'unmatch'; reversal: TerminalBenefitPayment };

const actionLabels = {
    record: 'Record completed payment',
    match: 'Match Finance payment',
    reverse: 'Reverse recorded payment',
    unmatch: 'Remove Finance match',
} as const;

const referenceLabels = {
    record: 'Payment reference',
    match: 'Match reference',
    reverse: 'Reversal reference',
    unmatch: 'Removal reference',
} as const;

export function TerminalBenefitPayments({ record, disabled, onFormChange, onBusy, onChanged, onRefresh }: {
    record: TerminalBenefitRecord;
    disabled: boolean;
    onFormChange: (open: boolean) => void;
    onBusy: (busy: boolean) => void;
    onChanged: (record: TerminalBenefitRecord) => void;
    onRefresh: () => void;
}) {
    const auth = useAuth();
    const modules = parseEnabledTenantModules(auth.enabledModules ?? null);
    const financeEnabled = auth.enabledModulesLoaded && (modules === null || modules.has(TENANT_MODULE_CODE.FINANCE));
    const canRecord = financeEnabled && hasPermission(auth, 'payroll.pay-runs.pay') && hasPermission(auth, financePermissions.journalsPost);
    const canReverse = financeEnabled && hasPermission(auth, 'payroll.pay-runs.reverse') && hasPermission(auth, financePermissions.journalsReverse);
    const canMatch = financeEnabled && hasPermission(auth, 'payroll.pay-runs.pay') && hasPermission(auth, financePermissions.journalsView);
    const canRemoveMatch = financeEnabled && hasPermission(auth, 'payroll.pay-runs.reverse') && hasPermission(auth, financePermissions.journalsView);
    const [action, setAction] = useState<PaymentAction | null>(null);
    const balances = record.payment_balances ?? [];
    const payments = record.payments ?? [];
    const reversedIds = new Set(payments.flatMap((payment) => payment.reversal_of_id === null ? [] : [payment.reversal_of_id]));
    const matchedIds = new Set(payments.filter((payment) => payment.finance_match).map((payment) => payment.id));

    if (balances.length === 0 && payments.length === 0) return null;

    function choose(next: PaymentAction | null) {
        setAction(next);
        onFormChange(next !== null);
    }

    return (
        <section aria-label="Payment reconciliation" className="space-y-3 rounded-lg border border-slate-200 p-2 sm:p-4">
            <h3 className="font-semibold text-slate-900">Payment reconciliation</h3>
            <ul className="divide-y divide-slate-100">
                {balances.map((balance) => (
                    <li key={balance.payable} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                        <div className="min-w-0">
                            <p className="font-medium text-slate-900">{payableLabels[balance.payable]}</p>
                            <p className="break-words text-slate-700">{formatMoney(balance.paid, 'LKR')} paid · {formatMoney(balance.outstanding, 'LKR')} outstanding</p>
                        </div>
                        {balance.outstanding !== '0.00' && !action && <div className="flex flex-wrap gap-2">
                            {canRecord && <Button variant="secondary" size="sm" disabled={disabled}
                                aria-label={`Record payment for ${payableLabels[balance.payable]}`} onClick={() => choose({ mode: 'record', balance })}>Record payment</Button>}
                            {canMatch && <Button variant="secondary" size="sm" disabled={disabled}
                                aria-label={`Match Finance payment for ${payableLabels[balance.payable]}`} onClick={() => choose({ mode: 'match', balance })}>Match Finance payment</Button>}
                        </div>}
                    </li>
                ))}
            </ul>
            {action && <PaymentForm record={record} action={action} onBack={() => choose(null)} onBusy={onBusy}
                onChanged={(updated) => { choose(null); onChanged(updated); }} onRefresh={onRefresh} />}
            {payments.length > 0 && <details className="border-t border-slate-200 pt-3">
                <summary className="cursor-pointer text-sm font-medium text-slate-900">Payment history</summary>
                <ol className="mt-1 divide-y divide-slate-100 text-sm text-slate-700">
                    {payments.map((payment) => {
                        const journal = payment.journal ?? payment.finance_match?.journal;
                        const canCorrect = payment.finance_match ? canRemoveMatch : canReverse;
                        const removal = payment.reversal_of_id !== null && matchedIds.has(payment.reversal_of_id);
                        const correction = payment.finance_match ? 'Remove match' : 'Reverse payment';
                        return (
                        <li key={payment.id} className="flex flex-wrap items-start justify-between gap-2 py-2">
                            <div className="min-w-0 space-y-1 break-words">
                                <p className="font-medium text-slate-900">
                                    {payableLabels[payment.payable]} · {formatMoney(payment.amount, 'LKR')} · {formatBusinessDate(payment.payment_date)}
                                </p>
                                <p>{payment.funding_account.code} {payment.funding_account.name} · Reference {payment.reference}</p>
                                {journal && <p>{payment.finance_match ? 'Matched Finance journal' : 'Finance journal'} {journal.journal_number}
                                    {payment.finance_match?.funding_line && ` · Funding credit line ${payment.finance_match.funding_line.line_number}`}</p>}
                                {payment.reversal_reason && <p>{removal ? 'Match removal reason' : 'Reversal reason'} {payment.reversal_reason}</p>}
                                {reversedIds.has(payment.id) && <p className="font-medium">{payment.finance_match ? 'Match removed' : 'Reversed'}</p>}
                            </div>
                            {canCorrect && !action && payment.reversal_of_id === null && !reversedIds.has(payment.id) && (
                                <Button variant="secondary" size="sm" disabled={disabled}
                                    aria-label={`${correction} ${payment.reference}`}
                                    onClick={() => choose({ mode: payment.finance_match ? 'unmatch' : 'reverse', reversal: payment })}>{correction}</Button>
                            )}
                        </li>
                        );
                    })}
                </ol>
            </details>}
        </section>
    );
}

function PaymentForm({ record, action, onBack, onBusy, onChanged, onRefresh }: {
    record: TerminalBenefitRecord;
    action: PaymentAction;
    onBack: () => void;
    onBusy: (value: boolean) => void;
    onChanged: (record: TerminalBenefitRecord) => void;
    onRefresh: () => void;
}) {
    const [account, setAccount] = useState<TerminalBenefitFundingAccount | null>(null);
    const [financePayment, setFinancePayment] = useState<TerminalBenefitFinanceCandidate | null>(null);
    const payable = 'balance' in action ? action.balance.payable : 'award';
    const loadFinancePayments = useCallback((params: LookupLoadParams) => searchTerminalBenefitFinancePayments(record.id, payable, params),
        [record.id, payable]);
    const [fundingLineId, setFundingLineId] = useState<number | null>(null);
    const [date, setDate] = useState(businessDateInputValue);
    const [amount, setAmount] = useState(action.mode === 'record' ? action.balance.outstanding : '');
    const [reference, setReference] = useState('');
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const errorPanel = useRef<HTMLDivElement>(null);
    const title = actionLabels[action.mode];
    const submitLabel = action.mode === 'record' ? 'Post payment' : action.mode === 'reverse' ? 'Post reversal' : title;
    const selectedCredit = financePayment?.funding_lines.find((line) => line.id === fundingLineId);
    const hasFundingSelection = financePayment !== null && selectedCredit !== undefined;

    useLayoutEffect(() => { heading.current?.focus(); }, []);
    useEffect(() => { if (error) errorPanel.current?.focus(); }, [error]);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if ((action.mode === 'record' && !account) || (action.mode === 'match' && !hasFundingSelection)) return;
        const evidence = { expected_version: record.row_version, reference: reference.trim() };
        setBusy(true);
        onBusy(true);
        setError(null);
        try {
            if (action.mode === 'record' && account) {
                onChanged(await recordTerminalBenefitPayment(record.id, { ...evidence, payment_date: date,
                    payable: action.balance.payable, amount, funding_account_id: account.id }));
            }
            if (action.mode === 'match' && financePayment && selectedCredit) {
                onChanged(await matchTerminalBenefitPayment(record.id, { ...evidence, liability_line_id: financePayment.id,
                    funding_line_id: selectedCredit.id, payable: action.balance.payable, amount }));
            }
            if (action.mode === 'reverse') {
                onChanged(await reverseTerminalBenefitPayment(record.id, action.reversal.id, { ...evidence, payment_date: date, reason: reason.trim() }));
            }
            if (action.mode === 'unmatch') {
                onChanged(await removeTerminalBenefitPaymentMatch(record.id, action.reversal.id, { ...evidence, reason: reason.trim() }));
            }
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
            onBusy(false);
        }
    }

    return (
        <form aria-label={title} onSubmit={submit} className="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-2 sm:p-4">
            <h4 ref={heading} tabIndex={-1} className="font-semibold text-slate-900">{title}</h4>
            <p className="text-sm text-slate-700">
                {'balance' in action && `${payableLabels[action.balance.payable]} · ${formatMoney(action.balance.outstanding, 'LKR')} outstanding. `}
                {'reversal' in action && `${action.reversal.reference} · ${formatMoney(action.reversal.amount, 'LKR')}. `}
                {action.mode === 'record' && 'Use the date the transfer was made. Payroll checks the available balance on that date and later payment dates.'}
                {action.mode === 'match' && 'Confirm the recipient and payment evidence before linking the posted Finance debit.'}
                {action.mode === 'reverse' && 'Use the date the transfer was reversed. Finance records the reversal and reopens this amount.'}
                {action.mode === 'unmatch' && 'Removing this link reopens the payable. Reverse the journal separately in Finance if required.'}
            </p>
            {error && <div ref={errorPanel} tabIndex={-1}>
                <ErrorAlert error={error} title="Unable to record payment" inline showToast={false} />
                {error.status === 409 && <Button type="button" size="sm" variant="secondary" className="mt-2" onClick={onRefresh}>Refresh assessment</Button>}
            </div>}
            <fieldset disabled={busy} className="min-w-0 space-y-3">
                <legend className="sr-only">Payment evidence</legend>
                {action.mode === 'record' && (
                    <GenericLookupSelect label="Funding account" required value={account} search={searchTerminalBenefitFundingAccounts}
                        formatLabel={(entry) => `${entry.code} · ${entry.name}`} error={fieldError(error, 'funding_account_id')} onChange={setAccount} />
                )}
                {action.mode === 'match' && (
                    <GenericLookupSelect label="Posted Finance debit" required value={financePayment} placeholder="Search journal number or reference"
                        search={loadFinancePayments}
                        formatLabel={(entry) => `${entry.journal_number} · Debit line ${entry.line_number} · ${formatBusinessDate(entry.journal_date)} · ${entry.funding_account?.name ?? `${entry.funding_lines.length} funding credits`} · ${formatMoney(entry.available, 'LKR')} available`}
                        error={fieldError(error, 'liability_line_id')} onChange={(line) => {
                            if (line && (line.available === '0.00' || line.funding_lines.every((credit) => credit.available === '0.00'))) return false;
                            setFinancePayment(line);
                            setFundingLineId(line?.funding_lines.length === 1 ? line.funding_lines[0].id : null);
                            if (line) setReference((current) => current || line.source_number || line.journal_number);
                        }} />
                )}
                {action.mode === 'match' && financePayment && financePayment.funding_lines.length > 1 && (
                    <Select name="funding_line_id" label="Funding credit" placeholder="Choose credit" required
                        hint="Use the credit shown in your payment evidence."
                        value={fundingLineId ?? ''} error={fieldError(error, 'funding_line_id')}
                        onChange={(event) => setFundingLineId(event.target.value === '' ? null : Number(event.target.value))}
                        options={financePayment.funding_lines.filter((credit) => credit.available !== '0.00').map((credit) => ({
                            value: credit.id,
                            label: `Line ${credit.line_number} · ${credit.account.name} · ${formatMoney(credit.available, 'LKR')} available`,
                        }))} />
                )}
                {action.mode === 'match' && selectedCredit && (
                    <p className="text-sm text-slate-700">{formatMoney(selectedCredit.available, 'LKR')} available on funding credit line {selectedCredit.line_number}.</p>
                )}
                {'balance' in action && (
                    <Input name="amount" label="Amount (LKR)" required inputMode="decimal" maxLength={17}
                        pattern="[0-9]{1,14}([.][0-9]{1,2})?" value={amount} error={fieldError(error, 'amount')}
                        onChange={(event) => setAmount(event.target.value)} />
                )}
                {(action.mode === 'record' || action.mode === 'reverse') && (
                    <Input name="payment_date" label={'balance' in action ? 'Payment date' : 'Reversal date'} required type="date"
                        min={'balance' in action ? action.balance.due_from : action.reversal.payment_date} max={businessDateInputValue()}
                        value={date} error={fieldError(error, 'payment_date')} onChange={(event) => setDate(event.target.value)} />
                )}
                <Input name="reference" label={referenceLabels[action.mode]} required maxLength={120}
                    value={reference} error={fieldError(error, 'reference')} onChange={(event) => setReference(event.target.value)} />
                {'reversal' in action && <Textarea name="reason" label={action.mode === 'unmatch' ? 'Reason for removing the match' : 'Reason for reversal'} required maxLength={1000} rows={2}
                    value={reason} error={fieldError(error, 'reason')} onChange={(event) => setReason(event.target.value)} />}
                <div className="flex flex-wrap gap-2">
                    <Button type="button" variant="secondary" onClick={onBack}>Back</Button>
                    <Button type="submit" loading={busy} disabled={(action.mode === 'record' && !account) || (action.mode === 'match' && !hasFundingSelection) || error?.status === 409}>
                        {submitLabel}
                    </Button>
                </div>
            </fieldset>
        </form>
    );
}

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useEffect, useRef, useState, type FormEvent } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { compareDecimalStrings } from '@/shared/utils/decimal';
import { formatMoney } from '@/shared/utils/formatMoney';
import { getApitPaymentHistory, recordApitPaymentReview, withdrawApitPaymentReview } from '../payrollApi';
import type { ApitPaymentComparison, ApitPaymentReview } from '../payrollTypes';

const statusLabels: Record<ApitPaymentComparison['status'], string> = {
    missing: 'This month has no verified IRD amounts.',
    verified: 'Verified against IRD records',
    stale: 'The matched payments or their coverage changed. Review the IRD amounts again.',
    withdrawn: 'The payment review was withdrawn.',
    outside_access: 'A payment review exists in a workspace outside your access.',
};

export function ApitPaymentReconciliation({ reviewPath, month, comparison, fromEmployerReview, canManage, refreshing, onReload }: {
    reviewPath: string; month: string; comparison: ApitPaymentComparison; fromEmployerReview: boolean;
    canManage: boolean; refreshing: boolean; onReload: () => void;
}) {
    const [edit, setEdit] = useState<'record' | 'withdraw'>();
    const [showHistory, setShowHistory] = useState(false);
    const [notice, setNotice] = useState('');
    const heading = useRef<HTMLHeadingElement>(null);
    const record = comparison.review;

    function closeEditor(saved?: string) {
        setEdit(undefined);
        setNotice(saved ?? '');
        if (saved) onReload();
        heading.current?.focus();
    }

    return <section aria-label="IRD payment reconciliation" className="space-y-3 rounded-lg border border-slate-200 p-3">
        <h4 tabIndex={-1} ref={heading} className="font-semibold text-slate-900">IRD payment reconciliation</h4>
        {notice && <p role="status" className="sr-only">{notice}</p>}
        <p className={comparison.status === 'stale' || comparison.status === 'outside_access' ? 'text-amber-900' : 'text-slate-700'}>{statusLabels[comparison.status]}</p>
        {comparison.status === 'verified' && record && <ReviewedAmounts record={record} />}
        {comparison.status === 'withdrawn' && record?.withdrawal_reason && <p className="break-words text-slate-700">{record.withdrawal_reason}</p>}
        {edit ? <ReviewForm mode={edit} reviewPath={reviewPath} month={month} comparison={comparison} onClose={closeEditor}
            onRefresh={() => { closeEditor(); onReload(); }} /> : fromEmployerReview && comparison.status !== 'outside_access' && <div className="flex flex-wrap gap-2">
            {canManage && comparison.can_record && <Button variant="secondary" size="sm" disabled={refreshing} onClick={() => setEdit('record')}>
                {record?.regular_paid != null ? 'Review IRD amounts again' : 'Record IRD amounts'}
            </Button>}
            {canManage && record && record.withdrawal_reason === null && <Button variant="secondary" size="sm" disabled={refreshing} onClick={() => setEdit('withdraw')}>Withdraw review</Button>}
            {record && <Button variant="secondary" size="sm" aria-expanded={showHistory} onClick={() => setShowHistory(!showHistory)}>
                {showHistory ? 'Hide payment review history' : 'Payment review history'}
            </Button>}
        </div>}
        {fromEmployerReview && comparison.status !== 'outside_access' && showHistory && <PaymentHistory reviewPath={reviewPath} month={month} version={comparison.row_version} />}
        {!fromEmployerReview && <p className="text-slate-700">Open this employer from Annual APIT employers to review payment evidence.</p>}
        {fromEmployerReview && canManage && comparison.status === 'missing' && !comparison.can_record &&
            <p className="text-slate-700">You can review completed months once remittance coverage is complete.</p>}
    </section>;
}

function ReviewedAmounts({ record }: { record: ApitPaymentReview }) {
    return <div className="space-y-2">
        <dl className="grid gap-2 sm:grid-cols-2">
            <div><dt className="text-slate-700">D · IRD regular payments</dt><dd className="break-words font-medium tabular-nums">{formatMoney(record.regular_paid, 'LKR')}</dd></div>
            <div><dt className="text-slate-700">G · IRD terminal payments</dt><dd className="break-words font-medium tabular-nums">{formatMoney(record.terminal_paid, 'LKR')}</dd></div>
        </dl>
        <p className="break-words text-slate-700">{record.reference}</p>
        {record.difference_reason && <p className="break-words text-slate-700">{record.difference_reason}</p>}
    </div>;
}

const amountPattern = '[0-9]{1,14}([.][0-9]{1,2})?';
const validAmount = new RegExp(`^${amountPattern}$`);

function ReviewForm({ mode, reviewPath, month, comparison, onClose, onRefresh }: {
    mode: 'record' | 'withdraw'; reviewPath: string; month: string; comparison: ApitPaymentComparison;
    onClose: (message?: string) => void; onRefresh: () => void;
}) {
    const [regular, setRegular] = useState(comparison.review?.regular_paid ?? '');
    const [terminal, setTerminal] = useState(comparison.review?.terminal_paid ?? '');
    const [reference, setReference] = useState(comparison.review?.reference ?? '');
    const [reason, setReason] = useState(mode === 'record' ? comparison.review?.difference_reason ?? '' : '');
    const [confirmed, setConfirmed] = useState(false);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError>();
    const firstField = useRef<HTMLInputElement>(null);
    const withdrawalReason = useRef<HTMLTextAreaElement>(null);
    const regularMatched = comparison.regular_matched;
    const terminalMatched = comparison.terminal_matched;
    const difference = regularMatched !== null && terminalMatched !== null && validAmount.test(regular) && validAmount.test(terminal)
        && (compareDecimalStrings(regular, regularMatched) !== 0 || compareDecimalStrings(terminal, terminalMatched) !== 0);
    useEffect(() => { (firstField.current ?? withdrawalReason.current)?.focus(); }, []);

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (saving || comparison.row_version === null) return;
        if (mode === 'record' && (!confirmed || regularMatched === null || terminalMatched === null)) return;
        const base = { month, expected_version: comparison.row_version };
        setSaving(true);
        setError(undefined);
        try {
            if (mode === 'withdraw') {
                await withdrawApitPaymentReview(reviewPath, { ...base, reason });
            } else if (regularMatched !== null && terminalMatched !== null) {
                await recordApitPaymentReview(reviewPath, { ...base, reference, regular_paid: regular, terminal_paid: terminal, difference_reason: reason,
                    expected_regular_matched: regularMatched, expected_terminal_matched: terminalMatched, reviewed: confirmed });
            }
            onClose(mode === 'withdraw' ? 'Payment review withdrawn.' : 'Payment review recorded.');
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setSaving(false);
        }
    }

    return <form onSubmit={submit} className="space-y-3">
        {error && <ErrorAlert error={error} title="Unable to save payment review" inline showToast={false} />}
        {error?.status === 409 && <Button size="sm" variant="secondary" onClick={onRefresh}>Refresh payment review</Button>}
        {mode === 'record' && <>
            <p className="text-slate-700">Enter the full amounts paid in this month for this employer. Exclude penalties and interest. Enter 0 where the IRD records show no payment.</p>
            <div className="grid gap-3 sm:grid-cols-2">
                <Input ref={firstField} label="Regular APIT paid (LKR)" required inputMode="decimal" pattern={amountPattern} maxLength={17} disabled={saving}
                    value={regular} onChange={(event) => setRegular(event.target.value)} error={error?.fields.regular_paid?.[0]} />
                <Input label="Terminal APIT paid (LKR)" required inputMode="decimal" pattern={amountPattern} maxLength={17} disabled={saving}
                    value={terminal} onChange={(event) => setTerminal(event.target.value)} error={error?.fields.terminal_paid?.[0]} />
            </div>
            <Textarea label="IRD ledger or receipt references" rows={2} required maxLength={200} disabled={saving}
                value={reference} onChange={(event) => setReference(event.target.value)} error={error?.fields.reference?.[0]} />
        </>}
        <Textarea ref={withdrawalReason} rows={2} label={mode === 'withdraw' ? 'Reason for withdrawal' : 'Reason for any difference'}
            required={mode === 'withdraw' || difference} maxLength={350} disabled={saving}
            value={reason} onChange={(event) => setReason(event.target.value)} error={error?.fields[mode === 'withdraw' ? 'reason' : 'difference_reason']?.[0]} />
        {mode === 'record' && <label className="flex min-h-6 items-start gap-2">
            <input type="checkbox" className="mt-0.5 size-4 shrink-0" checked={confirmed} disabled={saving} onChange={(event) => setConfirmed(event.target.checked)} />
            I checked the IRD payment records for every branch of this employer, including payments outside AutoERP.
        </label>}
        <div className="flex flex-wrap gap-2">
            <Button type="submit" size="sm" loading={saving} disabled={mode === 'record' && !confirmed}>{mode === 'withdraw' ? 'Withdraw review' : 'Save payment review'}</Button>
            <Button size="sm" variant="secondary" disabled={saving} onClick={() => onClose()}>Cancel</Button>
        </div>
    </form>;
}

function PaymentHistory({ reviewPath, month, version }: { reviewPath: string; month: string; version: number | null }) {
    const [page, setPage] = useState(1);
    const history = useApi((signal) => getApitPaymentHistory(reviewPath, month, page, signal), [reviewPath, month, page, version]);
    return <section className="space-y-2 border-t border-slate-200 pt-3" aria-label="Payment review history">
        {history.loading && <p role="status">Loading payment reviews…</p>}
        {history.error && <>
            <ErrorAlert error={history.error} title="Unable to load payment review history" inline showToast={false} />
            <Button size="sm" variant="secondary" onClick={history.reload}>Try again</Button>
        </>}
        {history.data && <>
            <ul className="divide-y divide-slate-200">
                {history.data.data.map((record) => <li className="space-y-2 py-2" key={record.row_version}>
                    <p className="font-medium">{record.withdrawal_reason ? 'Withdrawn' : 'Reviewed'} · {formatBusinessDateTime(record.reviewed_at)}
                        {record.reviewer && ` · ${[record.reviewer.first_name, record.reviewer.last_name].filter(Boolean).join(' ')}`}</p>
                    {record.withdrawal_reason ? <p className="break-words">{record.withdrawal_reason}</p> : <>
                        <ReviewedAmounts record={record} />
                        <p className="text-slate-700">Amounts matched at review · {formatMoney(record.regular_matched, 'LKR')} regular and {formatMoney(record.terminal_matched, 'LKR')} terminal</p>
                    </>}
                </li>)}
            </ul>
            <Pagination meta={history.data} disabled={history.loading} onPageChange={setPage} />
        </>}
    </section>;
}

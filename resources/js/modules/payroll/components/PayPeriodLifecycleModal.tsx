/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import { firstFieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { changePayPeriodState, getPayPeriod, getPayPeriodHistory } from '../payrollApi';
import { isPayPeriodClosed, type PayPeriod } from '../payrollTypes';
import { PayPeriodSelect } from './PayPeriodSelect';

export function PayPeriodLifecycleModal({ initialPeriod, onClose, onChanged }: {
    initialPeriod: PayPeriod | null;
    onClose: () => void;
    onChanged: (period: PayPeriod) => void;
}) {
    const [period, setPeriod] = useState(initialPeriod);
    const [reason, setReason] = useState('');
    const [notice, setNotice] = useState('');
    const [error, setError] = useState<ApiError | null>(null);
    const [busy, setBusy] = useState(false);
    const [showHistory, setShowHistory] = useState(false);
    const [historyPage, setHistoryPage] = useState(1);
    const periodId = period?.id;
    const history = useApi((signal) => getPayPeriodHistory(periodId!, historyPage, signal), [periodId, historyPage], Boolean(periodId && showHistory));
    const closed = isPayPeriodClosed(period);
    const tenantWideClosure = period?.organization_unit_id === null && period.is_closed;

    function choosePeriod(value: PayPeriod | null) {
        setPeriod(value);
        setReason('');
        setError(null);
        setNotice('');
        setHistoryPage(1);
    }

    async function refresh() {
        if (!period || busy) return;
        setBusy(true);
        setError(null);
        try {
            setPeriod(await getPayPeriod(period.id));
            history.reload();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    async function save(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!period || !reason.trim() || busy || tenantWideClosure) return;
        setBusy(true);
        setError(null);
        setNotice('');
        try {
            const updated = await changePayPeriodState(period.id, !closed, period.row_version, reason.trim());
            setPeriod(updated);
            setReason('');
            setHistoryPage(1);
            history.reload();
            setNotice(closed ? 'Pay period reopened.' : 'Pay period closed.');
            onChanged(updated);
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    return (
        <Modal open title="Manage pay period" onClose={onClose} closeDisabled={busy}>
            <form onSubmit={save} className="space-y-4">
                <PayPeriodSelect label="Pay period" value={period} onChange={choosePeriod} disabled={busy} required />
                {period && (
                    <>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <StatusBadge status={closed ? 'closed' : 'open'} label={tenantWideClosure ? 'Closed tenant-wide' : undefined} />
                            <Button variant="ghost" type="button" aria-expanded={showHistory} onClick={() => setShowHistory(!showHistory)}>
                                {showHistory ? 'Hide history' : 'Show history'}
                            </Button>
                        </div>
                        {notice && <p role="status" className="text-sm text-slate-800">{notice}</p>}
                        {error && <div role="alert" className="flex flex-wrap items-center gap-2 text-sm text-rose-700">
                            <span>{firstFieldError(error, ['pay_period_id', 'reason']) ?? error.message}</span>
                            {error.status === 409 && <Button variant="secondary" size="sm" type="button" onClick={() => void refresh()}>Refresh period</Button>}
                        </div>}
                        {!tenantWideClosure && <Textarea label="Reason for the change" required maxLength={500} disabled={busy}
                            value={reason} onChange={(event) => setReason(event.target.value)} />}
                        {showHistory && <section aria-label="Pay period history" className="space-y-2 rounded-lg border border-slate-200 p-3">
                            {history.loading && <LoadingState label="Loading period history…" />}
                            {history.error && <p role="alert" className="text-sm text-rose-700">{history.error.message}</p>}
                            {history.data?.data.length === 0 && <p className="text-sm text-slate-600">No period changes recorded.</p>}
                            {Boolean(history.data?.data.length) && <ul className="divide-y divide-slate-100">
                                {history.data?.data.map((entry) => <li key={entry.id} className="space-y-1 py-2 text-sm">
                                    <p className="font-medium text-slate-800">{entry.is_closed ? 'Closed' : 'Reopened'}</p>
                                    <p className="break-words text-slate-700">{entry.reason}</p>
                                    <p className="break-words text-xs text-slate-600">
                                        {formatBusinessDateTime(entry.occurred_at)}
                                        {entry.actor && ` · ${entry.actor.first_name} ${entry.actor.last_name}`}
                                    </p>
                                </li>)}
                            </ul>}
                            <Pagination meta={history.data?.meta} onPageChange={setHistoryPage} />
                        </section>}
                    </>
                )}
                <div className="flex flex-wrap justify-end gap-2">
                    <Button type="button" variant="secondary" disabled={busy} onClick={onClose}>Done</Button>
                    {period && !tenantWideClosure && <Button type="submit" loading={busy} disabled={!reason.trim()}>
                        {closed ? 'Reopen period' : 'Close period'}
                    </Button>}
                </div>
            </form>
        </Modal>
    );
}

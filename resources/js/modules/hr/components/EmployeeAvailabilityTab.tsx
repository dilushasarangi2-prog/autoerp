/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { DataTable } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, businessTimeOffsets, businessTimeZoneLabel, formatBusinessDate, formatBusinessDateTime } from '@/shared/utils/businessDate';
import { humanize } from '@/shared/utils/object';
import { availabilityApi, changeEmployeeAvailability, getEmployee } from '../hrApi';
import { hrPermissions } from '../hrPermissions';
import type { Employee, EmployeeAvailability, EmployeeAvailabilityPayload, EmployeeAvailabilityStatus } from '../hrTypes';

type AvailabilityPeriod = 'ongoing' | 'date' | 'window';
type AvailabilityTime = { date: string; clock: string; offset?: string };

const periodOptions = [
    { value: 'ongoing', label: 'Ongoing' },
    { value: 'date', label: 'Specific date' },
    { value: 'window', label: 'Time window' },
];

const availabilityStatuses: EmployeeAvailabilityStatus[] = ['available', 'assigned', 'on_leave', 'unavailable', 'suspended', 'inactive'];

function availabilityPeriod(entry: EmployeeAvailability) {
    if (entry.starts_at && entry.ends_at) return `${formatBusinessDateTime(entry.starts_at)} to ${formatBusinessDateTime(entry.ends_at)}`;
    if (entry.starts_at) return `From ${formatBusinessDateTime(entry.starts_at)}`;
    if (entry.ends_at) return `Until ${formatBusinessDateTime(entry.ends_at)}`;
    return entry.availability_date ? formatBusinessDate(entry.availability_date) : 'Ongoing';
}

function availabilityTimestamp(time: AvailabilityTime): string | undefined {
    const local = `${time.date}T${time.clock}`;
    const offsets = businessTimeOffsets(local);
    const offset = offsets.length === 1 ? offsets[0] : offsets.find((candidate) => candidate === time.offset);
    return offset ? local + offset : undefined;
}

function AvailabilityTimeField({ boundary, time, error, onChange }: {
    boundary: 'Start' | 'End';
    time: AvailabilityTime;
    error?: string;
    onChange: (time: AvailabilityTime) => void;
}) {
    const offsets = businessTimeOffsets(`${time.date}T${time.clock}`);

    return <div className="min-w-0 space-y-2">
        <div className="grid gap-3 lg:grid-cols-2">
            <Input label={`${boundary} date`} type="date" value={time.date} required
                onChange={(event) => onChange({ date: event.target.value, clock: time.clock })} />
            <Input label={`${boundary} time`} type="time" value={time.clock} error={error} required
                onChange={(event) => onChange({ date: time.date, clock: event.target.value })} />
        </div>
        {offsets.length > 1 && <Select label={`${boundary} time UTC offset`} value={time.offset ?? ''} required
            placeholder="Choose an occurrence" hint="This local time occurs twice. Choose which occurrence to use."
            options={offsets.map((offset) => ({ value: offset, label: `UTC${offset}` }))}
            onChange={(event) => onChange({ ...time, offset: event.target.value })} />}
    </div>;
}

export function EmployeeAvailabilityTab({ employee, onEmployeeChange }: { employee: Employee; onEmployeeChange: (employee: Employee) => void }) {
    const employeeId = employee.id;
    const auth = useAuth();
    const canManage = employee.status !== 'terminated' && hasPermission(auth, hrPermissions.employeesUpdate);
    const [page, setPage] = useState(1);
    const history = useApi((signal) => availabilityApi.list(employeeId, page, signal), [employeeId, page], true, false);
    const [period, setPeriod] = useState<AvailabilityPeriod>('ongoing');
    const [status, setStatus] = useState(employee.availability_status);
    const [date, setDate] = useState(businessDateInputValue);
    const [start, setStart] = useState<AvailabilityTime>(() => ({ date: businessDateInputValue(), clock: '' }));
    const [end, setEnd] = useState<AvailabilityTime>(() => ({ date: businessDateInputValue(), clock: '' }));
    const [reason, setReason] = useState('');
    const [error, setError] = useState<ApiError | null>(null);
    const [timeErrors, setTimeErrors] = useState<{ start?: string; end?: string }>({});
    const [stale, setStale] = useState(false);
    const [recorded, setRecorded] = useState(false);
    const [saving, setSaving] = useState(false);
    const [reloading, setReloading] = useState(false);

    const refreshHistory = () => {
        if (page === 1) history.reload();
        else setPage(1);
    };

    const reloadEmployee = async () => {
        setReloading(true);
        try {
            onEmployeeChange(await getEmployee(employeeId));
            setStale(false);
            setError(null);
            refreshHistory();
        } catch (requestError) {
            setError(toApiError(requestError));
        } finally {
            setReloading(false);
        }
    };

    const save = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!canManage || saving || stale) return;
        setRecorded(false);
        setError(null);
        setTimeErrors({});
        const payload: EmployeeAvailabilityPayload = { availability_status: status, reason: reason.trim() || null };
        if (period === 'date') payload.availability_date = date;
        if (period === 'window') {
            const startsAt = availabilityTimestamp(start);
            const endsAt = availabilityTimestamp(end);
            if (!startsAt || !endsAt) {
                const message = 'Choose a time that exists in the workspace time zone.';
                setTimeErrors({ start: startsAt ? undefined : message, end: endsAt ? undefined : message });
                return;
            }
            if (Date.parse(startsAt) > Date.parse(endsAt)) {
                setTimeErrors({ end: 'End time must be on or after the start time.' });
                return;
            }
            payload.starts_at = startsAt;
            payload.ends_at = endsAt;
        }

        setSaving(true);
        try {
            onEmployeeChange(await changeEmployeeAvailability(employeeId, { ...payload, row_version: employee.row_version }));
            setReason('');
            setRecorded(true);
            refreshHistory();
        } catch (requestError) {
            const apiError = toApiError(requestError);
            setStale(apiError.status === 409);
            setError(apiError);
        } finally {
            setSaving(false);
        }
    };

    return <div className="space-y-5">
        <section className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:p-5">
            <div className="flex flex-wrap items-center gap-2">
                <h2 className="font-semibold text-slate-900">Ongoing availability</h2>
                <StatusBadge status={employee.availability_status} />
            </div>
            {canManage && <form className="space-y-4" onSubmit={(event) => void save(event)}>
                <ErrorAlert error={error && !Object.keys(error.fields).length ? error : null} title="Availability could not be saved" inline showToast={false} />
                {stale && <p className="text-sm text-slate-700">Reload availability to review the latest status before saving your draft.</p>}
                <fieldset className="space-y-4" disabled={saving || reloading}>
                    <legend className="sr-only">Record availability</legend>
                    <div className="grid items-start gap-4 sm:grid-cols-2">
                        <Select label="Applies to" value={period} options={periodOptions} onChange={(event) => {
                            const next = event.target.value as AvailabilityPeriod;
                            setPeriod(next);
                            setError(null);
                            setTimeErrors({});
                            setRecorded(false);
                            if (next === 'window' && status === 'available') setStatus('unavailable');
                        }} />
                        <Select label="Availability status" value={status} error={fieldError(error, 'availability_status')}
                            options={availabilityStatuses.filter((value) => period !== 'window' || value !== 'available').map((value) => ({ value, label: humanize(value) }))}
                            onChange={(event) => { setStatus(event.target.value as EmployeeAvailabilityStatus); setRecorded(false); }} />
                    </div>
                    {period === 'date' && <Input label="Date" type="date" value={date} required error={fieldError(error, 'availability_date')}
                        onChange={(event) => { setDate(event.target.value); setRecorded(false); }} />}
                    {period === 'window' && <div className="space-y-2">
                        <p className="text-sm text-slate-600">Times are in {businessTimeZoneLabel()}.</p>
                        <div className="grid items-start gap-4 sm:grid-cols-2">
                            <AvailabilityTimeField boundary="Start" time={start} error={timeErrors.start ?? fieldError(error, 'starts_at')}
                                onChange={(value) => { setStart(value); setTimeErrors({}); setRecorded(false); }} />
                            <AvailabilityTimeField boundary="End" time={end} error={timeErrors.end ?? fieldError(error, 'ends_at')}
                                onChange={(value) => { setEnd(value); setTimeErrors({}); setRecorded(false); }} />
                        </div>
                    </div>}
                    <Input label="Reason (optional)" value={reason} error={fieldError(error, 'reason')}
                        onChange={(event) => { setReason(event.target.value); setRecorded(false); }} />
                    <div className="flex flex-wrap items-center gap-3">
                        <Button type="submit" loading={saving} disabled={stale}>Record availability</Button>
                        {stale && <Button variant="secondary" loading={reloading} onClick={() => void reloadEmployee()}>Reload availability</Button>}
                        <span role="status" className="text-sm text-emerald-800">{recorded ? 'Availability recorded.' : ''}</span>
                    </div>
                </fieldset>
            </form>}
        </section>

        <section aria-label="Availability history" aria-busy={history.loading} className="space-y-3">
            <h2 className="font-semibold text-slate-900">Availability history</h2>
            {history.error && <div className="space-y-2">
                <ErrorAlert error={history.error} title="Availability history could not be loaded" inline showToast={false} />
                <Button variant="secondary" onClick={history.reload}>Retry history</Button>
            </div>}
            {history.loading && <LoadingState label="Loading availability history..." />}
            {history.data && <>
                <DataTable rows={history.data.data} rowKey={(entry) => entry.id} emptyMessage="No availability changes recorded." columns={[
                    { key: 'period', header: 'Applies to', render: availabilityPeriod },
                    { key: 'status', header: 'Status', render: (entry) => <StatusBadge status={entry.availability_status} /> },
                    { key: 'reason', header: 'Reason', render: (entry) => <span className="break-words">{entry.reason || '—'}</span> },
                    { key: 'source', header: 'Source', render: (entry) => entry.source_type ? humanize(entry.source_type) : '—' },
                ]} />
                <Pagination meta={history.data.meta} onPageChange={setPage} disabled={history.loading} />
            </>}
        </section>
    </div>;
}

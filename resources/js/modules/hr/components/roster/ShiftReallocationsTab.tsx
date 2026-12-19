/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useLayoutEffect, useRef, useState, type FormEvent } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import {
    cancelShiftReallocation,
    getShiftReallocation,
    listShiftReallocations,
    reallocateShiftCover,
    searchShiftSwapPeers,
    updateShiftReallocation,
} from '../../hrApi';
import { getShiftReallocationReasonLabel, SHIFT_REALLOCATION_REASON_OPTIONS } from '../../hrConstants';
import type { EmployeeIdentity, HrShift, HrShiftReallocation, ShiftReallocationReason } from '../../hrTypes';
import { EmployeeLookupSelect } from '../EmployeeLookupSelect';
import { HrShiftSelect } from '../HrShiftSelect';
import { extractHrApiError } from './rosterError';
import { StaffingIssueBadges } from './StaffingIssueBadges';

function EmployeeName({ employee }: { employee?: EmployeeIdentity | null }) {
    return employee ? <div className="wrap-anywhere">
        <div className="font-medium text-slate-900">{employee.display_name}</div>
        <div className="text-xs text-slate-600">{employee.employee_number}</div>
    </div> : '—';
}

export function ShiftReallocationsTab({ canManage }: { canManage: boolean }) {
    const { confirm, confirmDialog } = useConfirmDialog();
    const [page, setPage] = useState(1);
    const [filterDate, setFilterDate] = useState('');
    const [filterAbsent, setFilterAbsent] = useState<EmployeeIdentity | null>(null);
    const [filterCover, setFilterCover] = useState<EmployeeIdentity | null>(null);
    const list = useApi((signal) => listShiftReallocations({
        reallocation_date: filterDate || undefined,
        absent_employee_id: filterAbsent?.id,
        cover_employee_id: filterCover?.id,
        page,
        per_page: 25,
    }, signal), [filterDate, filterAbsent?.id, filterCover?.id, page]);

    const [showModal, setShowModal] = useState(false);
    const [editing, setEditing] = useState<HrShiftReallocation | null>(null);
    const [absentEmployee, setAbsentEmployee] = useState<EmployeeIdentity | null>(null);
    const [coverEmployee, setCoverEmployee] = useState<EmployeeIdentity | null>(null);
    const [shift, setShift] = useState<HrShift | null>(null);
    const [reallocationDate, setReallocationDate] = useState(businessDateInputValue);
    const [reasonCode, setReasonCode] = useState<ShiftReallocationReason>('sick_cover');
    const [notes, setNotes] = useState('');
    const [saving, setSaving] = useState(false);
    const [reloading, setReloading] = useState(false);
    const [stale, setStale] = useState(false);
    const [modalError, setModalError] = useState<ApiError | null>(null);
    const [removeError, setRemoveError] = useState<ApiError | null>(null);
    const [removingId, setRemovingId] = useState<number | null>(null);
    const [notice, setNotice] = useState('');
    const saveErrorSummary = useRef<HTMLDivElement>(null);
    const removeErrorSummary = useRef<HTMLDivElement>(null);
    const recoverableError = modalError?.status === 422 || modalError?.status === 409;

    useLayoutEffect(() => { if (modalError) saveErrorSummary.current?.focus(); }, [modalError]);
    useLayoutEffect(() => { if (removeError) removeErrorSummary.current?.focus(); }, [removeError]);

    const openForm = (item: HrShiftReallocation | null) => {
        setEditing(item);
        setAbsentEmployee(item?.absent_employee ?? null);
        setCoverEmployee(item?.cover_employee ?? null);
        setShift(item?.shift ?? null);
        setReallocationDate(item ? item.reallocation_date.slice(0, 10) : businessDateInputValue());
        setReasonCode(item?.reason_code ?? 'sick_cover');
        setNotes(item?.notes ?? '');
        setModalError(null);
        setStale(false);
        setNotice('');
        setShowModal(true);
    };

    const save = async (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        if (!absentEmployee || !coverEmployee || !shift || saving || stale) return;
        setSaving(true);
        setModalError(null);
        const payload = {
            absent_employee_id: absentEmployee.id,
            cover_employee_id: coverEmployee.id,
            shift_id: shift.id,
            reallocation_date: reallocationDate,
            reason_code: reasonCode,
            notes: notes.trim() || null,
        };
        try {
            if (editing) await updateShiftReallocation(editing.id, { ...payload, expected_version: editing.row_version });
            else await reallocateShiftCover(payload);

            setShowModal(false);
            setNotice(editing ? 'Shift reallocation updated.' : 'Shift cover assigned.');
            if (editing || page === 1) list.reload();
            else setPage(1);
        } catch (error) {
            const apiError = toApiError(error);
            setStale(apiError.status === 409);
            setModalError(apiError);
        } finally {
            setSaving(false);
        }
    };

    const reloadSaved = async () => {
        if (!editing) return;
        setReloading(true);
        try {
            const stored = await getShiftReallocation(editing.id);
            if (stored.attendance_finalized) {
                setShowModal(false);
                setNotice('Attendance is finalized. The saved cover is read-only.');
            } else {
                openForm(stored);
            }
            list.reload();
        } catch (error) {
            setModalError(toApiError(error));
        } finally {
            setReloading(false);
        }
    };

    const remove = async (item: HrShiftReallocation) => {
        const approved = await confirm({
            title: 'Remove shift cover',
            message: `Remove the cover arrangement for ${formatBusinessDate(item.reallocation_date.slice(0, 10))}?`,
            confirmLabel: 'Remove cover',
        });
        if (!approved) return;
        setRemovingId(item.id);
        setRemoveError(null);
        setNotice('');
        try {
            await cancelShiftReallocation(item.id, item.row_version);
            if (page > 1 && list.data?.data.length === 1) setPage(page - 1);
            else list.reload();
            setNotice('Shift cover removed.');
        } catch (error) {
            setRemoveError(toApiError(error));
            list.reload();
        } finally {
            setRemovingId(null);
        }
    };

    const actions = (item: HrShiftReallocation) => item.attendance_finalized
        ? <StatusBadge status="completed" label="Attendance finalized" />
        : <div className="flex flex-wrap justify-end gap-2">
            <Button variant="secondary" size="sm" onClick={() => openForm(item)}>Edit</Button>
            <Button variant="danger" size="sm" loading={removingId === item.id} disabled={removingId !== null} onClick={() => void remove(item)}>Remove</Button>
        </div>;

    const columns: DataColumn<HrShiftReallocation>[] = [
        { key: 'date', header: 'Date', render: (item) => formatBusinessDate(item.reallocation_date.slice(0, 10)) },
        { key: 'absent', header: 'Absent employee', render: (item) => <EmployeeName employee={item.absent_employee} /> },
        { key: 'cover', header: 'Cover employee', render: (item) => <EmployeeName employee={item.cover_employee} /> },
        { key: 'shift', header: 'Shift', render: (item) => item.shift ? `${item.shift.code} · ${item.shift.name}` : '—' },
        { key: 'reason', header: 'Reason', render: (item) => <div className="wrap-anywhere">
            {getShiftReallocationReasonLabel(item.reason_code)}
            {item.notes && <p className="mt-1 text-xs text-slate-600">{item.notes}</p>}
            <StaffingIssueBadges issues={item.staffing_issues} />
        </div> },
    ];
    if (canManage) columns.push({ key: 'actions', header: 'Actions', mobile: false, className: 'text-right', render: actions });

    return <div className="space-y-4">
        {confirmDialog}
        {removeError && <div ref={removeErrorSummary} tabIndex={-1} className="scroll-mt-24">
            {removeError.status === 422 ? <p className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800" role="alert">
                {extractHrApiError(removeError, 'Shift cover could not be removed.')}
            </p> : <ErrorAlert error={removeError} title="Shift cover could not be removed" inline showToast={false} />}
        </div>}
        <div className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
            <div className="grid items-end gap-3 sm:grid-cols-3">
                <Input label="Filter by date" type="date" value={filterDate}
                    onChange={(event) => { setFilterDate(event.target.value); setPage(1); }} />
                <EmployeeLookupSelect label="Filter by absent employee" value={filterAbsent} loadEmployees={searchShiftSwapPeers}
                    onChange={(employee) => { setFilterAbsent(employee); setPage(1); }} />
                <EmployeeLookupSelect label="Filter by cover employee" value={filterCover} loadEmployees={searchShiftSwapPeers}
                    onChange={(employee) => { setFilterCover(employee); setPage(1); }} />
            </div>
            {canManage && <div className="flex justify-end"><Button onClick={() => openForm(null)}>Assign shift cover</Button></div>}
        </div>
        <div role="status" className={notice ? 'text-sm text-emerald-800' : 'sr-only'}>{notice}</div>
        {list.error && <div className="space-y-2">
            <ErrorAlert error={list.error} title="Shift reallocations could not be loaded" inline showToast={false} />
            <Button variant="secondary" onClick={list.reload}>Retry shift reallocations</Button>
        </div>}
        {list.loading && <LoadingState label="Loading shift reallocations..." />}
        {list.data && <>
            <DataTable rows={list.data.data} columns={columns} rowKey={(item) => item.id}
                emptyMessage="No shift reallocations found." mobileActions={canManage ? actions : undefined} />
            <Pagination meta={list.data.meta} onPageChange={setPage} disabled={list.loading} />
        </>}

        <Modal open={showModal} title={editing ? 'Edit shift cover' : 'Assign shift cover'} closeDisabled={saving || reloading} onClose={() => setShowModal(false)}>
            <form onSubmit={(event) => void save(event)} className="space-y-4">
                {modalError && <div ref={saveErrorSummary} tabIndex={-1}>
                    {recoverableError ? <p className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800" role="alert">
                        {extractHrApiError(modalError, 'Shift cover could not be saved.')}
                    </p> : <ErrorAlert error={modalError} title="Shift cover could not be saved" inline showToast={false} />}
                </div>}
                {stale && <div className="space-y-2">
                    <p className="text-sm text-slate-600">Reload the saved reallocation to review the latest details. This replaces your draft.</p>
                    <Button variant="secondary" loading={reloading} onClick={() => void reloadSaved()}>Reload saved reallocation</Button>
                </div>}
                <fieldset disabled={saving || reloading || stale} className="min-w-0 space-y-4">
                    <legend className="sr-only">Cover arrangement</legend>
                    <Input label="Reallocation date" type="date" value={reallocationDate} onChange={(event) => setReallocationDate(event.target.value)} required />
                    <HrShiftSelect label="Cover shift" value={shift} onChange={setShift} />
                    <EmployeeLookupSelect label="Absent employee" value={absentEmployee} onChange={setAbsentEmployee}
                        excludeId={coverEmployee?.id} loadEmployees={searchShiftSwapPeers} />
                    <EmployeeLookupSelect label="Cover employee" value={coverEmployee} onChange={setCoverEmployee}
                        excludeId={absentEmployee?.id} loadEmployees={searchShiftSwapPeers} />
                    <Select label="Reason" value={reasonCode} placeholder={null} options={[...SHIFT_REALLOCATION_REASON_OPTIONS]}
                        onChange={(event) => setReasonCode(event.target.value as ShiftReallocationReason)} />
                    <Textarea label="Notes (optional)" rows={2} value={notes} onChange={(event) => setNotes(event.target.value)} />
                </fieldset>
                <div className="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4">
                    <Button variant="secondary" disabled={saving || reloading} onClick={() => setShowModal(false)}>Cancel</Button>
                    <Button type="submit" loading={saving} disabled={stale || !absentEmployee || !coverEmployee || !shift}>
                        {editing ? 'Save changes' : 'Assign cover'}
                    </Button>
                </div>
            </form>
        </Modal>
    </div>;
}

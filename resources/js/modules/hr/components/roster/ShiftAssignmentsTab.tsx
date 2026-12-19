/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useEffect, useRef, useState } from 'react';
import { Button } from '@/shared/components/Button';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { formatShiftTime } from '../../formatShiftTime';
import {
    assignShift,
    cancelShiftAssignment,
    listShiftAssignments,
    searchShiftSwapPeers,
    updateShiftAssignment,
} from '../../hrApi';
import {
    DAY_OF_WEEK_OPTIONS,
    getDayOfWeekLabel,
    SHIFT_ASSIGNMENT_TYPE_OPTIONS,
} from '../../hrConstants';
import type { EmployeeIdentity, HrShift, HrShiftAssignment, ShiftAssignmentType } from '../../hrTypes';
import { EmployeeLookupSelect } from '../EmployeeLookupSelect';
import { HrShiftSelect } from '../HrShiftSelect';
import { extractHrApiError } from './rosterError';

interface ShiftAssignmentsTabProps {
    canManage: boolean;
}

export function ShiftAssignmentsTab({ canManage }: ShiftAssignmentsTabProps) {
    const [page, setPage] = useState(1);
    const [modalError, setModalError] = useState<string | null>(null);
    const assignmentError = useRef<HTMLDivElement>(null);
    const [notice, setNotice] = useState('');

    useEffect(() => {
        if (modalError) assignmentError.current?.focus();
    }, [modalError]);

    // Filters
    const [filterEmployee, setFilterEmployee] = useState<EmployeeIdentity | null>(null);
    const [filterShift, setFilterShift] = useState<HrShift | null>(null);
    const [filterCancelled, setFilterCancelled] = useState<'all' | 'active' | 'cancelled'>('active');

    // Create / Edit Modal
    const [showModal, setShowModal] = useState(false);
    const [editing, setEditing] = useState<HrShiftAssignment | null>(null);
    const [employee, setEmployee] = useState<EmployeeIdentity | null>(null);
    const [shift, setShift] = useState<HrShift | null>(null);
    const [assignmentType, setAssignmentType] = useState<ShiftAssignmentType>('specific_date');
    const [dayOfWeek, setDayOfWeek] = useState(1);
    const [startDate, setStartDate] = useState(() => businessDateInputValue());
    const [endDate, setEndDate] = useState(() => businessDateInputValue());
    const [isCustomTiming, setIsCustomTiming] = useState(false);
    const [customStartTime, setCustomStartTime] = useState('09:00');
    const [customEndTime, setCustomEndTime] = useState('17:00');
    const [saving, setSaving] = useState(false);

    // Cancel Modal
    const [cancellingItem, setCancellingItem] = useState<HrShiftAssignment | null>(null);
    const [cancelReason, setCancelReason] = useState('');
    const [cancelling, setCancelling] = useState(false);

    const list = useApi((signal) => listShiftAssignments({
        employee_id: filterEmployee?.id,
        shift_id: filterShift?.id,
        is_cancelled: filterCancelled === 'all' ? undefined : filterCancelled === 'cancelled',
        page,
        per_page: 25,
    }, signal), [filterCancelled, filterEmployee?.id, filterShift?.id, page]);

    const openCreate = () => {
        setEditing(null);
        setEmployee(null);
        setShift(null);
        setAssignmentType('specific_date');
        setDayOfWeek(1);
        setStartDate(businessDateInputValue());
        setEndDate(businessDateInputValue());
        setIsCustomTiming(false);
        setCustomStartTime('09:00');
        setCustomEndTime('17:00');
        setModalError(null);
        setNotice('');
        setShowModal(true);
    };

    const openEdit = (item: HrShiftAssignment) => {
        setEditing(item);
        setEmployee(item.employee ?? null);
        setShift(item.shift ?? null);
        setAssignmentType(item.assignment_type);
        setDayOfWeek(item.day_of_week ?? 1);
        setStartDate(item.start_date?.slice(0, 10) ?? (item.assignment_type === 'recurring' ? '' : businessDateInputValue()));
        setEndDate(item.end_date?.slice(0, 10) ?? (item.assignment_type === 'recurring' ? '' : businessDateInputValue()));
        setIsCustomTiming(item.is_custom_timing);
        setCustomStartTime(item.custom_start_time ?? '09:00');
        setCustomEndTime(item.custom_end_time ?? '17:00');
        setModalError(null);
        setNotice('');
        setShowModal(true);
    };

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!employee || !shift || saving) return;
        setSaving(true);
        setModalError(null);
        try {
            const payload = {
                employee_id: employee.id,
                shift_id: shift.id,
                assignment_type: assignmentType,
                day_of_week: assignmentType === 'recurring' ? dayOfWeek : null,
                start_date: startDate || null,
                end_date: assignmentType === 'specific_date' ? null : endDate || null,
                is_custom_timing: isCustomTiming,
                custom_start_time: isCustomTiming ? customStartTime : null,
                custom_end_time: isCustomTiming ? customEndTime : null,
            };
            if (editing) {
                await updateShiftAssignment(editing.id, {
                    ...payload,
                    expected_version: editing.row_version,
                });
            } else {
                await assignShift(payload);
            }
            setShowModal(false);
            setNotice(editing ? 'Shift assignment updated.' : 'Shift assigned.');
            if (editing || page === 1) list.reload();
            else setPage(1);
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to save shift assignment'));
        } finally {
            setSaving(false);
        }
    };

    const handleCancelConfirm = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!cancellingItem || cancelling) return;
        setCancelling(true);
        setModalError(null);
        try {
            await cancelShiftAssignment(cancellingItem.id, cancelReason.trim(), cancellingItem.row_version);
            setCancellingItem(null);
            setCancelReason('');
            setNotice('Shift assignment cancelled.');
            if (filterCancelled === 'active' && page > 1 && list.data?.data.length === 1) setPage(page - 1);
            else list.reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to cancel shift assignment'));
        } finally {
            setCancelling(false);
        }
    };

    const actions = (item: HrShiftAssignment) => item.is_cancelled ? null : <div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" size="sm" onClick={() => openEdit(item)}>Edit</Button>
        <Button variant="danger" size="sm" onClick={() => {
            setModalError(null);
            setNotice('');
            setCancellingItem(item);
            setCancelReason('');
        }}>Cancel assignment</Button>
    </div>;

    const columns: DataColumn<HrShiftAssignment>[] = [
        { key: 'employee', header: 'Employee', render: (item) => <div className="wrap-anywhere">
            <div className="font-medium text-slate-900">{item.employee?.display_name ?? '—'}</div>
            {item.employee && <div className="text-xs text-slate-600">{item.employee.employee_number}</div>}
        </div> },
        { key: 'shift', header: 'Shift', render: (item) => <div className="wrap-anywhere">
            <div className="font-medium text-slate-900">{item.shift?.name ?? '—'}</div>
            {item.shift && <div className="text-xs text-slate-600">{item.shift.code}</div>}
            {item.is_custom_timing && item.custom_start_time && item.custom_end_time && <div className="mt-1 text-xs text-slate-700">
                Custom hours {formatShiftTime(item.custom_start_time)} to {formatShiftTime(item.custom_end_time)}
            </div>}
        </div> },
        { key: 'schedule', header: 'Schedule', render: (item) => {
            if (item.assignment_type === 'recurring') return <>
                Every {getDayOfWeekLabel(item.day_of_week)}
                {item.start_date && <div className="text-xs text-slate-600">From {formatBusinessDate(item.start_date.slice(0, 10))}</div>}
                {item.end_date && <div className="text-xs text-slate-600">Through {formatBusinessDate(item.end_date.slice(0, 10))}</div>}
            </>;
            const start = formatBusinessDate(item.start_date?.slice(0, 10));
            return item.assignment_type === 'date_range' ? `${start} to ${formatBusinessDate(item.end_date?.slice(0, 10))}` : start;
        } },
        { key: 'status', header: 'Status', render: (item) => <>
            <StatusBadge status={item.is_cancelled ? 'cancelled' : 'active'} />
            {item.is_cancelled && item.cancellation_reason && <div className="mt-1 wrap-anywhere text-xs text-slate-600">{item.cancellation_reason}</div>}
        </> },
    ];
    if (canManage) columns.push({ key: 'actions', header: 'Actions', mobile: false, className: 'text-right', render: actions });

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-end justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                <div className="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-3">
                    <EmployeeLookupSelect
                        label="Filter by Employee"
                        value={filterEmployee}
                        loadEmployees={searchShiftSwapPeers}
                        onChange={(val) => {
                            setFilterEmployee(val);
                            setPage(1);
                        }}
                    />
                    <HrShiftSelect
                        label="Filter by Shift"
                        value={filterShift}
                        onChange={(val) => {
                            setFilterShift(val);
                            setPage(1);
                        }}
                    />
                    <Select label="Status" value={filterCancelled} placeholder={null}
                        options={[
                            { value: 'active', label: 'Active only' },
                            { value: 'cancelled', label: 'Cancelled only' },
                            { value: 'all', label: 'All assignments' },
                        ]}
                        onChange={(event) => {
                            setFilterCancelled(event.target.value as typeof filterCancelled);
                            setPage(1);
                        }} />
                </div>
                {canManage && (
                    <Button onClick={openCreate}>
                        Assign shift
                    </Button>
                )}
            </div>

            <div role="status" className={notice ? 'text-sm text-emerald-800' : 'sr-only'}>{notice}</div>
            {list.error && <div className="space-y-2">
                <ErrorAlert error={list.error} title="Shift assignments could not be loaded" inline showToast={false} />
                <Button variant="secondary" onClick={list.reload}>Retry shift assignments</Button>
            </div>}
            {list.loading && <LoadingState label="Loading shift assignments..." />}
            {list.data && <>
                <DataTable rows={list.data.data} columns={columns} rowKey={(item) => item.id}
                    emptyMessage="No shift assignments found." mobileActions={canManage ? actions : undefined} />
                <Pagination meta={list.data.meta} onPageChange={setPage} disabled={list.loading} />
            </>}

            {/* Create / Edit Modal */}
            <Modal open={showModal} title={editing ? 'Edit Shift Assignment' : 'Assign Shift'} onClose={() => { if (!saving) setShowModal(false); }}>
                <form onSubmit={handleSave} className="space-y-4">
                    {modalError && <div ref={assignmentError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    <EmployeeLookupSelect label="Employee" value={employee} onChange={setEmployee} loadEmployees={searchShiftSwapPeers} />
                    <HrShiftSelect label="Shift" value={shift} onChange={setShift} />
                    <Select label="Assignment type" value={assignmentType} placeholder={null} options={[...SHIFT_ASSIGNMENT_TYPE_OPTIONS]}
                        onChange={(event) => {
                            const nextType = event.target.value as ShiftAssignmentType;
                            if (nextType === 'recurring' && assignmentType === 'specific_date') {
                                setStartDate('');
                                setEndDate('');
                            }
                            setAssignmentType(nextType);
                        }} />

                    {assignmentType === 'specific_date' && (
                        <Input label="Date" type="date" value={startDate} onChange={(event) => setStartDate(event.target.value)} required />
                    )}

                    {assignmentType === 'date_range' && (
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Input label="Start date" type="date" value={startDate} onChange={(event) => setStartDate(event.target.value)} required />
                            <Input label="End date" type="date" value={endDate} min={startDate || undefined} onChange={(event) => setEndDate(event.target.value)} required />
                        </div>
                    )}

                    {assignmentType === 'recurring' && (
                        <>
                            <Select label="Day of week" value={dayOfWeek} placeholder={null} options={[...DAY_OF_WEEK_OPTIONS]}
                                onChange={(event) => setDayOfWeek(Number(event.target.value))} />
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Input label="Effective from" type="date" value={startDate} onChange={(event) => setStartDate(event.target.value)} />
                                <Input label="Effective through" type="date" value={endDate} min={startDate || undefined}
                                    onChange={(event) => setEndDate(event.target.value)} />
                            </div>
                        </>
                    )}

                    <label className="flex items-center gap-2 text-sm text-slate-700">
                        <input type="checkbox" checked={isCustomTiming} onChange={(e) => setIsCustomTiming(e.target.checked)} />
                        Override shift timing for this assignment
                    </label>

                    {isCustomTiming && (
                        <div className="grid gap-3 rounded-md bg-slate-50 p-3 sm:grid-cols-2">
                            <Input label="Custom start time" type="time" step={1} value={customStartTime} onChange={(event) => setCustomStartTime(event.target.value)} required />
                            <Input label="Custom end time" type="time" step={1} value={customEndTime} onChange={(event) => setCustomEndTime(event.target.value)} required />
                        </div>
                    )}

                    <div className="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={saving} onClick={() => setShowModal(false)}>Cancel</Button>
                        <Button type="submit" variant="primary" loading={saving} disabled={!employee || !shift}>
                            {editing ? 'Update Assignment' : 'Save Assignment'}
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* Cancel Assignment Modal */}
            <Modal open={cancellingItem !== null} title="Cancel Shift Assignment" onClose={() => { if (!cancelling) setCancellingItem(null); }}>
                <form onSubmit={handleCancelConfirm} className="space-y-4">
                    {modalError && <div ref={assignmentError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    <p className="text-sm text-slate-600">
                        Cancel shift assignment for <span className="font-semibold text-slate-900">{cancellingItem?.employee?.display_name}</span>?
                    </p>
                    <Input label="Cancellation reason" value={cancelReason} onChange={(event) => setCancelReason(event.target.value)} maxLength={255} required />
                    <div className="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={cancelling} onClick={() => setCancellingItem(null)}>Keep assignment</Button>
                        <Button type="submit" variant="danger" loading={cancelling} disabled={!cancelReason.trim()}>
                            Cancel assignment
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}

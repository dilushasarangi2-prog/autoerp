/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useEffect, useRef, useState } from 'react';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import {
    createHoliday,
    createHolidayCalendar,
    deleteHoliday,
    deleteHolidayCalendar,
    listHolidayCalendars,
    listHolidays,
    updateHoliday,
    updateHolidayCalendar,
} from '../../hrApi';
import { DEFAULT_OVERTIME_MULTIPLIER } from '../../hrConstants';
import type { HrHoliday, HrHolidayCalendar } from '../../hrTypes';
import { extractHrApiError } from './rosterError';

interface HolidayCalendarsTabProps {
    canManage: boolean;
}

export function HolidayCalendarsTab({ canManage }: HolidayCalendarsTabProps) {
    const { confirm, confirmDialog } = useConfirmDialog();
    const [error, setError] = useState<string | null>(null);
    const [modalError, setModalError] = useState<string | null>(null);
    const pageError = useRef<HTMLDivElement>(null);
    const formError = useRef<HTMLDivElement>(null);
    const holidayHeading = useRef<HTMLHeadingElement>(null);

    useEffect(() => {
        if (error) pageError.current?.focus();
    }, [error]);

    useEffect(() => {
        if (modalError) formError.current?.focus();
    }, [modalError]);

    // Calendars
    const [calPage, setCalPage] = useState(1);
    const [calYearFilter, setCalYearFilter] = useState<string>('');
    const [selectedCalendarId, setSelectedCalendarId] = useState<number | null>(null);
    const filterYear = Number(calYearFilter);
    const calendarYear = Number.isInteger(filterYear) && filterYear >= 2000 && filterYear <= 2100 ? filterYear : undefined;
    const calendarQuery = useApi((signal) => listHolidayCalendars({ calendar_year: calendarYear, page: calPage, per_page: 25 }, signal), [calendarYear, calPage], true, false);
    const calendars = calendarQuery.data?.data ?? [];
    const selectedCalendar = calendars.find((calendar) => calendar.id === selectedCalendarId) ?? calendars[0];
    const calendarId = selectedCalendar?.id;

    // Calendar Modal
    const [showCalModal, setShowCalModal] = useState(false);
    const [editingCal, setEditingCal] = useState<HrHolidayCalendar | null>(null);
    const [calCode, setCalCode] = useState('');
    const [calName, setCalName] = useState('');
    const [calYear, setCalYear] = useState(() => Number(businessDateInputValue().slice(0, 4)));
    const [calIsDefault, setCalIsDefault] = useState(false);
    const [savingCal, setSavingCal] = useState(false);

    // Holidays
    const [holPage, setHolPage] = useState(1);
    const holidayQuery = useApi(async (signal) => calendarId === undefined ? null : {
        calendarId,
        page: holPage,
        result: await listHolidays(calendarId, { page: holPage, per_page: 50 }, signal),
    }, [calendarId, holPage], calendarId !== undefined);
    const holidayPage = holidayQuery.data?.calendarId === calendarId && holidayQuery.data?.page === holPage ? holidayQuery.data.result : undefined;

    // Holiday Modal
    const [showHolModal, setShowHolModal] = useState(false);
    const [editingHol, setEditingHol] = useState<HrHoliday | null>(null);
    const [holName, setHolName] = useState('');
    const [holDate, setHolDate] = useState(() => businessDateInputValue());
    const [holMandatory, setHolMandatory] = useState(true);
    const [holCompOff, setHolCompOff] = useState(true);
    const [holMultiplier, setHolMultiplier] = useState(DEFAULT_OVERTIME_MULTIPLIER);
    const [holDesc, setHolDesc] = useState('');
    const [savingHol, setSavingHol] = useState(false);

    // Calendar handlers
    const openCreateCal = () => {
        setEditingCal(null);
        setCalCode('');
        setCalName('');
        setCalYear(Number(businessDateInputValue().slice(0, 4)));
        setCalIsDefault(false);
        setModalError(null);
        setShowCalModal(true);
    };

    const openEditCal = (cal: HrHolidayCalendar) => {
        setEditingCal(cal);
        setCalCode(cal.code);
        setCalName(cal.name);
        setCalYear(cal.calendar_year);
        setCalIsDefault(cal.is_default);
        setModalError(null);
        setShowCalModal(true);
    };

    const handleSaveCal = async (e: React.FormEvent) => {
        e.preventDefault();
        setSavingCal(true);
        setModalError(null);
        try {
            const payload = {
                code: calCode,
                name: calName,
                calendar_year: calYear,
                is_default: calIsDefault,
            };
            if (editingCal) {
                await updateHolidayCalendar(editingCal.id, {
                    ...payload,
                    expected_version: editingCal.row_version,
                });
            } else {
                await createHolidayCalendar(payload);
            }
            setShowCalModal(false);
            calendarQuery.reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to save holiday calendar'));
        } finally {
            setSavingCal(false);
        }
    };

    const handleDeleteCal = async (cal: HrHolidayCalendar) => {
        const ok = await confirm({
            title: 'Delete Holiday Calendar',
            message: `Delete holiday calendar "${cal.code} - ${cal.name}" (${cal.calendar_year})?`,
            confirmLabel: 'Delete',
        });
        if (!ok) return;
        setError(null);
        try {
            await deleteHolidayCalendar(cal.id, cal.row_version);
            if (selectedCalendar?.id === cal.id) {
                setSelectedCalendarId(null);
                setHolPage(1);
            }
            calendarQuery.reload();
        } catch (err) {
            setError(extractHrApiError(err, 'Failed to delete holiday calendar'));
        }
    };

    // Holiday handlers
    const openCreateHol = () => {
        if (!selectedCalendar) return;
        const today = businessDateInputValue();
        setEditingHol(null);
        setHolName('');
        setHolDate(today.startsWith(`${selectedCalendar.calendar_year}-`) ? today : `${selectedCalendar.calendar_year}-01-01`);
        setHolMandatory(true);
        setHolCompOff(true);
        setHolMultiplier(DEFAULT_OVERTIME_MULTIPLIER);
        setHolDesc('');
        setModalError(null);
        setShowHolModal(true);
    };

    const openEditHol = (hol: HrHoliday) => {
        setEditingHol(hol);
        setHolName(hol.name);
        setHolDate(hol.holiday_date.slice(0, 10));
        setHolMandatory(hol.is_mandatory);
        setHolCompOff(hol.is_comp_off_eligible);
        setHolMultiplier(String(hol.overtime_multiplier ?? DEFAULT_OVERTIME_MULTIPLIER));
        setHolDesc(hol.description ?? '');
        setModalError(null);
        setShowHolModal(true);
    };

    const handleSaveHol = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedCalendar) return;
        setSavingHol(true);
        setModalError(null);
        try {
            const payload = {
                name: holName,
                holiday_date: holDate,
                is_mandatory: holMandatory,
                is_comp_off_eligible: holCompOff,
                overtime_multiplier: holMultiplier,
                description: holDesc.trim() || null,
            };
            if (editingHol) {
                await updateHoliday(editingHol.id, {
                    ...payload,
                    expected_version: editingHol.row_version,
                });
            } else {
                await createHoliday(selectedCalendar.id, payload);
            }
            setShowHolModal(false);
            holidayQuery.reload();
            calendarQuery.reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to save holiday'));
        } finally {
            setSavingHol(false);
        }
    };

    const handleDeleteHol = async (hol: HrHoliday) => {
        if (!selectedCalendar) return;
        const ok = await confirm({
            title: 'Delete Holiday',
            message: `Delete holiday "${hol.name}" on ${hol.holiday_date.slice(0, 10)}?`,
            confirmLabel: 'Delete',
        });
        if (!ok) return;
        setError(null);
        try {
            await deleteHoliday(hol.id, hol.row_version);
            holidayQuery.reload();
            calendarQuery.reload();
        } catch (err) {
            setError(extractHrApiError(err, 'Failed to delete holiday'));
        }
    };

    const calendarActions = (calendar: HrHolidayCalendar) => <div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" size="sm" aria-pressed={selectedCalendar?.id === calendar.id} onClick={() => {
            setSelectedCalendarId(calendar.id);
            setHolPage(1);
            holidayHeading.current?.focus();
        }}>View holidays</Button>
        {canManage && <>
            <Button variant="secondary" size="sm" aria-label={`Edit ${calendar.name}`} onClick={() => openEditCal(calendar)}>Edit</Button>
            <Button variant="danger" size="sm" aria-label={`Delete ${calendar.name}`} onClick={() => void handleDeleteCal(calendar)}>Delete</Button>
        </>}
    </div>;
    const calendarColumns: DataColumn<HrHolidayCalendar>[] = [
        { key: 'calendar', header: 'Calendar', render: (calendar) => <div className="wrap-anywhere">
            <div className="font-semibold text-slate-900">{calendar.name}</div>
            <div className="text-xs text-slate-600">{calendar.code}</div>
        </div> },
        { key: 'year', header: 'Year', render: (calendar) => calendar.calendar_year },
        { key: 'default', header: 'Default', render: (calendar) => calendar.is_default ? <StatusBadge status="active" label="Default" /> : '—' },
        { key: 'holidays', header: 'Holidays', render: (calendar) => calendar.holidays_count ?? 0 },
        { key: 'actions', header: 'Actions', mobile: false, className: 'text-right', render: calendarActions },
    ];
    const holidayActions = (holiday: HrHoliday) => <div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" size="sm" aria-label={`Edit ${holiday.name}`} onClick={() => openEditHol(holiday)}>Edit</Button>
        <Button variant="danger" size="sm" aria-label={`Delete ${holiday.name}`} onClick={() => void handleDeleteHol(holiday)}>Delete</Button>
    </div>;
    const holidayColumns: DataColumn<HrHoliday>[] = [
        { key: 'name', header: 'Holiday', render: (holiday) => <div className="wrap-anywhere">
            <div className="font-semibold text-slate-900">{holiday.name}</div>
            {holiday.description && <div className="text-xs text-slate-600">{holiday.description}</div>}
        </div> },
        { key: 'date', header: 'Date', render: (holiday) => holiday.holiday_date.slice(0, 10) },
        { key: 'rules', header: 'Rules', render: (holiday) => `${holiday.is_mandatory ? 'Mandatory' : 'Optional'} · ${holiday.is_comp_off_eligible ? 'Comp-off eligible' : 'No comp-off'}` },
        { key: 'multiplier', header: 'Overtime multiplier', render: (holiday) => `${holiday.overtime_multiplier}×` },
    ];
    if (canManage) holidayColumns.push({ key: 'actions', header: 'Actions', mobile: false, className: 'text-right', render: holidayActions });

    return (
        <div className="space-y-6">
            {confirmDialog}
            {error && <div ref={pageError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700" role="alert">{error}</div>}

            {/* Holiday Calendars */}
            <div className="space-y-4">
                <div className="flex flex-wrap items-end justify-between gap-4 rounded-lg border border-slate-200 bg-white p-4 shadow-2xs">
                    <div className="w-32">
                        <Input
                            label="Calendar year"
                            type="number"
                            min={2000}
                            max={2100}
                            placeholder="All years"
                            value={calYearFilter}
                            onChange={(e) => {
                                setCalYearFilter(e.target.value);
                                setCalPage(1);
                                    setHolPage(1);
                            }}
                        />
                    </div>
                    {canManage && (
                        <Button variant="primary" size="sm" onClick={openCreateCal}>
                            + New Holiday Calendar
                        </Button>
                    )}
                </div>

                {calendarQuery.error && <div className="space-y-2">
                    <ErrorAlert error={calendarQuery.error} title="Holiday calendars could not be loaded" inline showToast={false} />
                    <Button variant="secondary" onClick={calendarQuery.reload}>Retry calendars</Button>
                </div>}
                {calendarQuery.loading ? (
                    <LoadingState label="Loading holiday calendars..." />
                ) : calendarQuery.data && (
                    <DataTable rows={calendars} columns={calendarColumns} rowKey={(calendar) => calendar.id} emptyMessage="No holiday calendars found." mobileActions={calendarActions} rowClassName={(calendar) => calendar.id === selectedCalendar?.id ? 'bg-blue-50/70' : undefined} />
                )}
                <Pagination meta={calendarQuery.data?.meta} onPageChange={(page) => { setCalPage(page); setHolPage(1); }} disabled={calendarQuery.loading} />
            </div>

            {/* Holidays for Selected Calendar */}
            {selectedCalendar && (
                <div className="space-y-4 rounded-lg border border-slate-200 bg-white p-4 shadow-2xs">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 ref={holidayHeading} tabIndex={-1} className="wrap-anywhere text-base font-semibold text-slate-900">
                                Holidays — {selectedCalendar.name} ({selectedCalendar.calendar_year})
                            </h3>
                        </div>
                        {canManage && (
                            <Button variant="primary" size="sm" onClick={openCreateHol}>
                                + Add Holiday
                            </Button>
                        )}
                    </div>

                    {holidayQuery.error && <div className="space-y-2">
                        <ErrorAlert error={holidayQuery.error} title="Holidays could not be loaded" inline showToast={false} />
                        <Button variant="secondary" onClick={holidayQuery.reload}>Retry holidays</Button>
                    </div>}
                    {holidayQuery.loading || (!holidayPage && !holidayQuery.error) ? (
                        <LoadingState label="Loading holidays..." />
                    ) : holidayPage && (
                        <DataTable rows={holidayPage.data} columns={holidayColumns} rowKey={(holiday) => holiday.id} emptyMessage="No holidays added to this calendar yet." mobileActions={canManage ? holidayActions : undefined} />
                    )}
                    <Pagination meta={holidayPage?.meta} onPageChange={setHolPage} disabled={holidayQuery.loading} />
                </div>
            )}

            {/* Calendar Modal */}
            <Modal open={showCalModal} title={editingCal ? `Edit Calendar: ${editingCal.code}` : 'Create Holiday Calendar'} closeDisabled={savingCal} onClose={() => setShowCalModal(false)}>
                <form onSubmit={handleSaveCal} className="space-y-4">
                    {modalError && <div ref={formError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <Input label="Code" value={calCode} onChange={(e) => setCalCode(e.target.value)} maxLength={32} required />
                        <div className="sm:col-span-2">
                            <Input label="Calendar name" value={calName} onChange={(e) => setCalName(e.target.value)} maxLength={100} required />
                        </div>
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Calendar year" type="number" min={2000} max={2100} value={calYear} onChange={(e) => setCalYear(Number(e.target.value))} required />
                        <label className="flex min-h-10 items-center gap-2 text-sm text-slate-700 sm:self-end">
                            <input type="checkbox" checked={calIsDefault} onChange={(e) => setCalIsDefault(e.target.checked)} />
                            Set as default calendar for year
                        </label>
                    </div>
                    <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={savingCal} onClick={() => setShowCalModal(false)}>Cancel</Button>
                        <Button type="submit" variant="primary" loading={savingCal}>
                            {editingCal ? 'Update Calendar' : 'Create Calendar'}
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* Holiday Modal */}
            <Modal open={showHolModal} title={editingHol ? `Edit Holiday: ${editingHol.name}` : 'Add Holiday'} closeDisabled={savingHol} onClose={() => setShowHolModal(false)}>
                <form onSubmit={handleSaveHol} className="space-y-4">
                    {modalError && <div ref={formError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    <Input label="Holiday name" value={holName} onChange={(e) => setHolName(e.target.value)} maxLength={100} required />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Date" type="date" min={selectedCalendar && `${selectedCalendar.calendar_year}-01-01`} max={selectedCalendar && `${selectedCalendar.calendar_year}-12-31`} value={holDate} onChange={(e) => setHolDate(e.target.value)} required />
                        <Input label="Overtime multiplier" type="number" step="0.01" min={1} max={10} value={holMultiplier} onChange={(e) => setHolMultiplier(e.target.value)} required />
                    </div>
                    <div className="flex flex-wrap gap-4 text-sm text-slate-700">
                        <label className="flex items-center gap-2">
                            <input type="checkbox" checked={holMandatory} onChange={(e) => setHolMandatory(e.target.checked)} />
                            Mandatory Holiday
                        </label>
                        <label className="flex items-center gap-2">
                            <input type="checkbox" checked={holCompOff} onChange={(e) => setHolCompOff(e.target.checked)} />
                            Comp-Off Eligible
                        </label>
                    </div>
                    <Textarea label="Description (optional)" rows={2} value={holDesc} onChange={(e) => setHolDesc(e.target.value)} />
                    <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={savingHol} onClick={() => setShowHolModal(false)}>Cancel</Button>
                        <Button type="submit" variant="primary" loading={savingHol}>
                            {editingHol ? 'Update Holiday' : 'Add Holiday'}
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}

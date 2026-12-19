/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useLayoutEffect, useRef, useState } from 'react';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { StaffingIssueBadges } from './StaffingIssueBadges';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { formatShiftTime } from '../../formatShiftTime';
import {
    cancelShiftSwap,
    listShiftSwaps,
    managerActionShiftSwap,
    peerActionShiftSwap,
    requestShiftSwap,
    reverseApprovedShiftSwap,
    searchShiftSwapPeers,
    searchShiftSwapRequesters,
} from '../../hrApi';
import { SHIFT_SWAP_STATUS_OPTIONS } from '../../hrConstants';
import type { EmployeeIdentity, HrShiftSwap, ShiftSwapStatus } from '../../hrTypes';
import { EmployeeLookupSelect } from '../EmployeeLookupSelect';
import { extractHrApiError } from './rosterError';

const swapBadgeStatus: Record<ShiftSwapStatus, string> = {
    pending_peer: 'pending',
    peer_accepted: 'submitted',
    peer_rejected: 'rejected',
    manager_approved: 'approved',
    manager_rejected: 'rejected',
    cancelled: 'cancelled',
};

function ShiftOffer({ swap, party }: { swap: HrShiftSwap; party: 'requester' | 'target' }) {
    const employee = swap[`${party}_employee`];
    const shift = swap[`${party}_shift`];
    const date = party === 'requester' ? swap.swap_date : swap.target_swap_date;
    const startTime = swap.schedule?.[`${party}_start_time`] ?? shift?.start_time;
    const endTime = swap.schedule?.[`${party}_end_time`] ?? shift?.end_time;
    const endsNextDay = swap.schedule?.[`${party}_ends_next_day`] ?? shift?.is_overnight;

    return (
        <div className="min-w-0 space-y-0.5">
            <div className="font-medium text-slate-900 wrap-anywhere">{employee?.display_name ?? 'Employee unavailable'}</div>
            <div className="text-xs text-slate-600">{formatBusinessDate(date)}</div>
            {startTime && endTime ? (
                <div className="text-xs text-slate-700 tabular-nums">
                    <div className="flex flex-wrap items-baseline gap-x-1">
                        {shift?.code && <span className="font-medium wrap-anywhere">{shift.code}</span>}
                        <span className="whitespace-nowrap">{formatShiftTime(startTime)}–{formatShiftTime(endTime)}</span>
                    </div>
                    {endsNextDay && <div className="text-slate-600">Ends next day</div>}
                </div>
            ) : <div className="text-xs text-slate-600">Shift unavailable</div>}
        </div>
    );
}

function ShiftOffers({ swap }: { swap: HrShiftSwap }) {
    return (
        <div className="grid gap-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm sm:grid-cols-2">
            <ShiftOffer swap={swap} party="requester" />
            <ShiftOffer swap={swap} party="target" />
        </div>
    );
}

export function ShiftSwapsTab() {
    const { confirm, confirmDialog } = useConfirmDialog();

    const [page, setPage] = useState(1);
    const [error, setError] = useState<string | null>(null);
    const [modalError, setModalError] = useState<string | null>(null);

    // Filters
    const [filterStatus, setFilterStatus] = useState<ShiftSwapStatus | ''>('');
    const [filterEmployee, setFilterEmployee] = useState<EmployeeIdentity | null>(null);

    // Request Swap Modal
    const [showRequestModal, setShowRequestModal] = useState(false);
    const [requester, setRequester] = useState<EmployeeIdentity | null>(null);
    const [target, setTarget] = useState<EmployeeIdentity | null>(null);
    const [swapDate, setSwapDate] = useState(() => businessDateInputValue());
    const [targetSwapDate, setTargetSwapDate] = useState(() => businessDateInputValue());
    const [reason, setReason] = useState('');
    const [submitting, setSubmitting] = useState(false);

    // Manager Action Modal
    const [managerTarget, setManagerTarget] = useState<{ swap: HrShiftSwap; approve: boolean } | null>(null);
    const [managerNotes, setManagerNotes] = useState('');
    const [reversalTarget, setReversalTarget] = useState<HrShiftSwap | null>(null);
    const [reversalReason, setReversalReason] = useState('');
    const actionError = useRef<HTMLDivElement>(null);
    useLayoutEffect(() => {
        if (modalError) actionError.current?.focus();
    }, [modalError]);

    const { data, loading, reload, error: loadError } = useApi(
        (signal) => listShiftSwaps({
            status: filterStatus || undefined,
            employee_id: filterEmployee?.id,
            page,
            per_page: 25,
        }, signal),
        [filterStatus, filterEmployee?.id, page],
    );
    const swaps = data?.data ?? [];

    const handleRequestSwap = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!requester || !target) return;
        setSubmitting(true);
        setModalError(null);
        try {
            await requestShiftSwap({
                requester_employee_id: requester.id,
                target_employee_id: target.id,
                swap_date: swapDate,
                target_swap_date: targetSwapDate,
                reason,
            });
            setShowRequestModal(false);
            setReason('');
            reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to submit swap request'));
        } finally {
            setSubmitting(false);
        }
    };

    const handlePeerAction = async (swap: HrShiftSwap, accept: boolean) => {
        const ok = await confirm({
            title: accept ? 'Accept Shift Swap' : 'Reject Shift Swap',
            message: <ShiftOffers swap={swap} />,
            confirmLabel: accept ? 'Accept Swap' : 'Reject Swap',
            danger: !accept,
        });
        if (!ok) return;
        setError(null);
        try {
            await peerActionShiftSwap(swap.id, swap.target_employee_id, accept, swap.row_version);
            reload();
        } catch (err) {
            setError(extractHrApiError(err, 'Peer action failed'));
        }
    };

    const handleManagerAction = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!managerTarget) return;
        setSubmitting(true);
        setModalError(null);
        try {
            await managerActionShiftSwap(
                managerTarget.swap.id,
                managerTarget.approve,
                managerNotes.trim() || undefined,
                managerTarget.swap.row_version,
            );
            setManagerTarget(null);
            setManagerNotes('');
            reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Manager action failed'));
            reload();
        } finally {
            setSubmitting(false);
        }
    };

    const handleCancelSwap = async (swap: HrShiftSwap) => {
        const ok = await confirm({
            title: 'Withdraw Shift Swap',
            message: `Cancel/withdraw swap request between ${swap.requester_employee?.display_name ?? 'requester'} and ${swap.target_employee?.display_name ?? 'peer'}?`,
            confirmLabel: 'Withdraw',
        });
        if (!ok) return;
        setError(null);
        try {
            await cancelShiftSwap(swap.id, swap.row_version);
            reload();
        } catch (err) {
            setError(extractHrApiError(err, 'Failed to cancel shift swap'));
        }
    };

    const handleReversal = async (event: React.FormEvent) => {
        event.preventDefault();
        if (!reversalTarget || submitting || !reversalReason.trim()) return;
        setSubmitting(true);
        setModalError(null);
        try {
            await reverseApprovedShiftSwap(reversalTarget.id, reversalTarget.row_version, reversalReason.trim());
            setReversalTarget(null);
            reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Could not reverse the approved swap'));
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="space-y-4">
            {confirmDialog}
            {error && <div className="rounded-md border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700" role="alert">{error}</div>}

            <div className="grid gap-4 rounded-lg border border-slate-200 bg-white p-4 shadow-2xs lg:flex lg:items-end">
                <div className="grid min-w-0 flex-1 gap-3 sm:grid-cols-2">
                    <EmployeeLookupSelect
                        label="Filter by Employee"
                        value={filterEmployee}
                        loadEmployees={searchShiftSwapPeers}
                        onChange={(val) => {
                            setFilterEmployee(val);
                            setPage(1);
                        }}
                    />
                    <Select label="Swap status" value={filterStatus} placeholder="All statuses" options={[...SHIFT_SWAP_STATUS_OPTIONS]}
                        onChange={(event) => {
                            setFilterStatus(event.target.value as ShiftSwapStatus | '');
                            setPage(1);
                        }} />
                </div>
                {data?.canRequestSwap && (
                    <Button variant="primary" size="sm" className="w-full lg:w-auto" onClick={() => { setModalError(null); setShowRequestModal(true); }}>
                        + Request Swap
                    </Button>
                )}
            </div>

            {loading ? (
                <LoadingState label="Loading shift swaps..." />
            ) : (
                <div role="region" aria-label="Shift swap requests" tabIndex={0}
                    className="overflow-x-auto rounded-lg border border-slate-200 bg-white shadow-2xs focus-visible:outline-2 focus-visible:outline-blue-600">
                    <table role="table" className="block w-full divide-y divide-slate-200 text-sm xl:table">
                        <thead role="rowgroup" className="sr-only bg-slate-50 xl:not-sr-only xl:table-header-group">
                            <tr role="row">
                                <th role="columnheader" scope="col" className="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Requester offers</th>
                                <th role="columnheader" scope="col" className="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Peer offers</th>
                                <th role="columnheader" scope="col" className="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Reason</th>
                                <th role="columnheader" scope="col" className="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-700">Status</th>
                                <th role="columnheader" scope="col" className="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-700">Actions</th>
                            </tr>
                        </thead>
                        <tbody role="rowgroup" className="block divide-y divide-slate-200 xl:table-row-group">
                            {swaps.length === 0 ? (
                                <tr role="row" className="block xl:table-row">
                                    <td role="cell" colSpan={5} className="block px-4 py-8 text-center text-slate-600 xl:table-cell">
                                        {loadError ? (
                                            <div role="alert" className="space-y-2">
                                                <p>{extractHrApiError(loadError, 'Failed to load shift swaps')}</p>
                                                <Button variant="secondary" size="sm" onClick={reload}>Retry</Button>
                                            </div>
                                        ) : 'No shift swap requests found.'}
                                    </td>
                                </tr>
                            ) : (
                                swaps.map((swap) => (
                                    <tr key={swap.id} role="row" className="grid grid-cols-2 gap-3 p-3 hover:bg-slate-50 xl:table-row xl:p-0">
                                        <td role="cell" className="min-w-0 xl:px-4 xl:py-3">
                                            <div className="mb-1 text-xs font-medium text-slate-600 xl:hidden" aria-hidden="true">Requester offers</div>
                                            <ShiftOffer swap={swap} party="requester" />
                                        </td>
                                        <td role="cell" className="min-w-0 xl:px-4 xl:py-3">
                                            <div className="mb-1 text-xs font-medium text-slate-600 xl:hidden" aria-hidden="true">Peer offers</div>
                                            <ShiftOffer swap={swap} party="target" />
                                        </td>
                                        <td role="cell" className="col-span-2 min-w-0 text-slate-600 xl:max-w-xs xl:px-4 xl:py-3">
                                            <div className="wrap-anywhere">{swap.reason}</div>
                                            {swap.manager_notes && (
                                                <div className="mt-1 text-xs text-slate-600 wrap-anywhere">Manager note {swap.manager_notes}</div>
                                            )}
                                            {swap.reversal && <div className="mt-1 text-xs text-slate-700 wrap-anywhere">Reversal reason {swap.reversal.reason}</div>}
                                        </td>
                                        <td role="cell" className="col-span-2 xl:px-4 xl:py-3">
                                            <StatusBadge status={swapBadgeStatus[swap.status]} label={SHIFT_SWAP_STATUS_OPTIONS.find(({ value }) => value === swap.status)?.label} />
                                            {swap.reversal && <div className="mt-1 text-xs text-slate-700">
                                                {swap.reversal.requester_restored && swap.reversal.target_restored ? 'Both shifts restored'
                                                    : swap.reversal.requester_restored ? 'Requester’s shift restored' : 'Peer’s shift restored'}
                                            </div>}
                                            <StaffingIssueBadges issues={swap.staffing_issues} />
                                            {swap.actions?.approval_blocked && <div className="mt-1 text-xs text-slate-700">Attendance finalized</div>}
                                        </td>
                                        <td role="cell" className="col-span-2 xl:px-4 xl:py-3 xl:text-right">
                                            <div className="flex flex-wrap gap-1.5 xl:justify-end">
                                                {swap.actions?.respond && (
                                                    <>
                                                        <Button variant="primary" size="sm" onClick={() => handlePeerAction(swap, true)}>
                                                            Peer Accept
                                                        </Button>
                                                        <Button variant="danger" size="sm" onClick={() => handlePeerAction(swap, false)}>
                                                            Peer Reject
                                                        </Button>
                                                    </>
                                                )}
                                                {swap.actions?.review && (
                                                    <>
                                                        {!swap.actions.approval_blocked && <Button
                                                            variant="primary"
                                                            size="sm"
                                                            onClick={() => {
                                                                setModalError(null);
                                                                setManagerTarget({ swap, approve: true });
                                                                setManagerNotes('');
                                                            }}
                                                        >
                                                            Approve
                                                        </Button>}
                                                        <Button
                                                            variant="danger"
                                                            size="sm"
                                                            onClick={() => {
                                                                setModalError(null);
                                                                setManagerTarget({ swap, approve: false });
                                                                setManagerNotes('');
                                                            }}
                                                        >
                                                            Reject
                                                        </Button>
                                                    </>
                                                )}
                                                {swap.actions?.withdraw && (
                                                    <Button variant="secondary" size="sm" onClick={() => handleCancelSwap(swap)}>
                                                        Withdraw
                                                    </Button>
                                                )}
                                                {swap.actions?.reverse_approval && <Button variant="secondary" size="sm" onClick={() => {
                                                    setReversalReason('');
                                                    setModalError(null);
                                                    setReversalTarget(swap);
                                                }}>Reverse approved swap</Button>}
                                            </div>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            )}

            <Pagination meta={data?.meta} onPageChange={setPage} disabled={loading} />

            {/* Request Swap Modal */}
            <Modal open={showRequestModal} title="Request Shift Swap" onClose={() => setShowRequestModal(false)} closeDisabled={submitting}>
                <form onSubmit={handleRequestSwap} className="space-y-4">
                    {modalError && <div ref={actionError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    <EmployeeLookupSelect label="Requester Employee" value={requester} onChange={setRequester}
                        loadEmployees={searchShiftSwapRequesters} loadOnOpen excludeId={target?.id} />
                    <Input label="Requester shift date" type="date" value={swapDate} onChange={(event) => setSwapDate(event.target.value)} required />
                    <EmployeeLookupSelect label="Target Peer Employee" value={target} onChange={setTarget}
                        loadEmployees={searchShiftSwapPeers} excludeId={requester?.id} />
                    <Input label="Target peer shift date" type="date" value={targetSwapDate} onChange={(event) => setTargetSwapDate(event.target.value)} required />
                    <Textarea label="Reason" rows={2} value={reason} onChange={(event) => setReason(event.target.value)} required />
                    <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={submitting} onClick={() => setShowRequestModal(false)}>Cancel</Button>
                        <Button type="submit" variant="primary" loading={submitting} disabled={!requester || !target || !reason.trim()}>
                            Submit Swap
                        </Button>
                    </div>
                </form>
            </Modal>

            <Modal open={reversalTarget !== null} title="Reverse approved swap" onClose={() => setReversalTarget(null)} closeDisabled={submitting}>
                <form onSubmit={handleReversal} className="space-y-4">
                    {modalError && <div ref={actionError} tabIndex={-1} role="alert" className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800">{modalError}</div>}
                    <p className="text-sm text-slate-700">Restore future shifts that have no recorded attendance. The original approval stays in the history.</p>
                    {reversalTarget && <ShiftOffers swap={reversalTarget} />}
                    <Textarea label="Reversal reason" rows={2} maxLength={1000} required value={reversalReason} onChange={(event) => setReversalReason(event.target.value)} />
                    <div className="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={submitting} onClick={() => setReversalTarget(null)}>Cancel</Button>
                        <Button type="submit" variant="danger" loading={submitting} disabled={!reversalReason.trim()}>Restore shifts</Button>
                    </div>
                </form>
            </Modal>

            {/* Manager Action Modal */}
            <Modal
                open={managerTarget !== null}
                title={managerTarget?.approve ? 'Approve Shift Swap' : 'Reject Shift Swap'}
                onClose={() => setManagerTarget(null)}
                closeDisabled={submitting}
            >
                <form onSubmit={handleManagerAction} className="space-y-4">
                    {modalError && <div ref={actionError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    {managerTarget && <ShiftOffers swap={managerTarget.swap} />}
                    <Textarea label="Manager notes" rows={2} value={managerNotes} onChange={(event) => setManagerNotes(event.target.value)} />
                    <div className="flex justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={submitting} onClick={() => setManagerTarget(null)}>Cancel</Button>
                        <Button type="submit" variant={managerTarget?.approve ? 'primary' : 'danger'} loading={submitting}>
                            {managerTarget?.approve ? 'Approve Swap' : 'Reject Swap'}
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}

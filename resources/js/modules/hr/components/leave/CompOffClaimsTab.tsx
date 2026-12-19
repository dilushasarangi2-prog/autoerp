/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState } from 'react';
import { Button } from '@/shared/components/Button';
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
import { EmployeeLookupSelect } from '../EmployeeLookupSelect';
import { extractHrApiError } from '../roster/rosterError';
import { actionCompOffClaim, claimCompOff, listCompOffClaims } from '../../hrApi';
import { COMP_OFF_STATUS_OPTIONS } from '../../hrConstants';
import type { EmployeeIdentity, HrCompOffClaim } from '../../hrTypes';

interface CompOffClaimsTabProps {
    canApply: boolean;
    canManage: boolean;
}

export function CompOffClaimsTab({ canApply, canManage }: CompOffClaimsTabProps) {
    const [selectedEmployee, setSelectedEmployee] = useState<EmployeeIdentity | null>(null);
    const [statusFilter, setStatusFilter] = useState('');
    const [page, setPage] = useState(1);
    const [action, setAction] = useState<{ id: number; approve: boolean } | null>(null);
    const [actionError, setActionError] = useState<{ id: number; message: string } | null>(null);

    // Claim Modal
    const [showClaimModal, setShowClaimModal] = useState(false);
    const [claimEmployee, setClaimEmployee] = useState<EmployeeIdentity | null>(null);
    const [workedDate, setWorkedDate] = useState(() => businessDateInputValue());
    const [claimedDays, setClaimedDays] = useState('1.00');
    const [reason, setReason] = useState('');
    const [modalError, setModalError] = useState<string | null>(null);
    const [submitting, setSubmitting] = useState(false);

    const employeeFilter = canManage ? selectedEmployee?.id : undefined;
    const claimsList = useApi((signal) => listCompOffClaims({
        employee_id: employeeFilter,
        status: statusFilter || undefined,
        page,
        per_page: 25,
    }, signal), [employeeFilter, statusFilter, page]);
    const claims = claimsList.data?.data ?? [];
    const meta = claimsList.data?.meta;

    const openClaimModal = () => {
        setClaimEmployee(canManage ? selectedEmployee : null);
        setWorkedDate(businessDateInputValue());
        setClaimedDays('1.00');
        setReason('');
        setModalError(null);
        setShowClaimModal(true);
    };

    const handleClaimSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!claimEmployee || submitting) return;
        setSubmitting(true);
        setModalError(null);
        try {
            await claimCompOff({
                employee_id: claimEmployee.id,
                worked_date: workedDate,
                claimed_days: claimedDays,
                reason,
            });
            setShowClaimModal(false);
            if (page === 1) claimsList.reload();
            else setPage(1);
        } catch (err) {
            setModalError(extractHrApiError(err, 'Comp-off claim failed'));
        } finally {
            setSubmitting(false);
        }
    };

    const handleAction = async (claim: HrCompOffClaim, approve: boolean) => {
        if (action !== null) return;
        setAction({ id: claim.id, approve });
        setActionError(null);
        try {
            await actionCompOffClaim(claim.id, approve, claim.row_version);
            claimsList.reload();
        } catch (err) {
            setActionError({ id: claim.id, message: extractHrApiError(err, 'Could not save the comp-off decision.') });
        } finally {
            setAction(null);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-wrap items-end justify-between gap-4 rounded-lg bg-white p-4 shadow-sm dark:bg-gray-800">
                <div className="flex flex-wrap items-end gap-4">
                    {canManage && (
                        <div className="w-full sm:w-64">
                            <EmployeeLookupSelect label="Filter by Employee" value={selectedEmployee}
                                onChange={(employee) => { setSelectedEmployee(employee); setPage(1); setActionError(null); }} />
                        </div>
                    )}
                    <Select label="Claim status" value={statusFilter} placeholder="All statuses" options={[...COMP_OFF_STATUS_OPTIONS]}
                        onChange={(event) => { setStatusFilter(event.target.value); setPage(1); setActionError(null); }} />
                    {(selectedEmployee || statusFilter) && (
                        <Button
                            variant="secondary"
                            onClick={() => {
                                setSelectedEmployee(null);
                                setStatusFilter('');
                                setPage(1);
                                setActionError(null);
                            }}
                        >
                            Clear Filters
                        </Button>
                    )}
                </div>
                {canApply && (
                    <Button variant="primary" onClick={openClaimModal}>
                        + Claim Comp-Off
                    </Button>
                )}
            </div>

            <div className="rounded-lg border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div className="border-b border-gray-200 p-4 dark:border-gray-700">
                    <h3 className="text-base font-semibold text-gray-900 dark:text-gray-100">Compensatory Off Claims</h3>
                </div>
                {claimsList.error ? (
                    <div className="space-y-3 p-4">
                        <ErrorAlert error={claimsList.error} inline />
                        <Button variant="secondary" size="sm" onClick={claimsList.reload}>Retry</Button>
                    </div>
                ) : claimsList.loading ? (
                    <LoadingState label="Loading comp-off claims..." />
                ) : (
                    <div className="overflow-x-auto">
                        <table role="table" aria-label="Compensatory off claims" className="block w-full divide-y divide-slate-200 text-left text-sm dark:divide-slate-700 xl:table">
                            <thead role="rowgroup" className="sr-only bg-slate-50 text-slate-700 dark:bg-slate-900 dark:text-slate-300 xl:not-sr-only xl:table-header-group">
                                <tr role="row">
                                    <th scope="col" role="columnheader" className="px-4 py-3 font-medium">Employee</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3 font-medium">Date worked</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3 text-right font-medium">Claimed days</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3 font-medium">Reason</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3 font-medium">Expiry date</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3 font-medium">Status</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3 font-medium">Actions</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup" className="block divide-y divide-slate-200 dark:divide-slate-700 xl:table-row-group">
                                {claims.length === 0 ? (
                                    <tr role="row" className="block xl:table-row">
                                        <td role="cell" colSpan={7} className="block py-8 text-center text-slate-600 dark:text-slate-300 xl:table-cell">
                                            No compensatory off claims found.
                                        </td>
                                    </tr>
                                ) : (
                                    claims.map((claim) => (
                                        <tr key={claim.id} role="row" className="grid grid-cols-2 gap-x-3 gap-y-2 p-4 xl:table-row xl:p-0 xl:hover:bg-slate-50 dark:xl:hover:bg-slate-900">
                                            <th scope="row" role="rowheader" className="col-span-2 wrap-anywhere text-left font-medium text-slate-900 dark:text-slate-100 xl:px-4 xl:py-3">
                                                {claim.employee?.display_name}
                                            </th>
                                            <td role="cell" className="col-span-2 text-slate-700 dark:text-slate-300 xl:whitespace-nowrap xl:px-4 xl:py-3">
                                                <span aria-hidden="true" className="mr-1 xl:hidden">Worked</span>
                                                {formatBusinessDate(claim.worked_date)}
                                            </td>
                                            <td role="cell" className="font-semibold tabular-nums text-slate-900 dark:text-slate-100 xl:px-4 xl:py-3 xl:text-right">
                                                {claim.claimed_days}
                                                <span aria-hidden="true" className="ml-1 font-normal xl:hidden">days</span>
                                            </td>
                                            <td role="cell" className="order-1 col-span-2 wrap-anywhere text-slate-700 dark:text-slate-300 xl:px-4 xl:py-3">
                                                {claim.reason}
                                            </td>
                                            <td role="cell" className="order-1 col-span-2 text-slate-700 dark:text-slate-300 xl:whitespace-nowrap xl:px-4 xl:py-3">
                                                {claim.expiry_date
                                                    ? <><span aria-hidden="true" className="mr-1 xl:hidden">Expires</span>{formatBusinessDate(claim.expiry_date)}</>
                                                    : <span className="sr-only xl:not-sr-only">—</span>}
                                            </td>
                                            <td role="cell" className="text-right xl:px-4 xl:py-3 xl:text-left">
                                                <StatusBadge status={claim.status} />
                                            </td>
                                            <td role="cell" className="order-2 col-span-2 xl:px-4 xl:py-3">
                                                {canManage && claim.status === 'pending' && (
                                                    <div className="flex flex-wrap gap-2 xl:flex-nowrap">
                                                        <Button size="sm" variant="primary" disabled={action !== null}
                                                            loading={action?.id === claim.id && action.approve} onClick={() => handleAction(claim, true)}>
                                                            Approve
                                                        </Button>
                                                        <Button size="sm" variant="danger" disabled={action !== null}
                                                            loading={action?.id === claim.id && !action.approve} onClick={() => handleAction(claim, false)}>
                                                            Reject
                                                        </Button>
                                                    </div>
                                                )}
                                                {actionError?.id === claim.id && (
                                                    <p role="alert" className="mt-2 text-xs text-rose-700 dark:text-rose-300 xl:max-w-64">{actionError.message}</p>
                                                )}
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                )}
                {meta && <Pagination meta={meta} onPageChange={setPage} />}
            </div>

            <Modal open={showClaimModal} onClose={() => setShowClaimModal(false)} title="Claim Compensatory Off" closeDisabled={submitting}>
                <form onSubmit={handleClaimSubmit} className="space-y-4">
                    {modalError && (
                        <div role="alert" className="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/50 dark:text-red-300">
                            {modalError}
                        </div>
                    )}
                    <EmployeeLookupSelect
                        label="Employee"
                        value={claimEmployee}
                        onChange={setClaimEmployee}
                        selfOnly={!canManage}
                    />
                    <Input label="Date worked" hint="Choose the holiday or rest day you worked." type="date"
                        max={businessDateInputValue()} value={workedDate} onChange={(event) => setWorkedDate(event.target.value)} required />
                    <Input label="Claimed days" type="number" step="0.01" min="0.50" max="1.00"
                        value={claimedDays} onChange={(event) => setClaimedDays(event.target.value)} required />
                    <Textarea label="Duties performed" rows={2} value={reason}
                        onChange={(event) => setReason(event.target.value)} required />
                    <div className="flex justify-end gap-2 pt-2">
                        <Button variant="secondary" disabled={submitting} onClick={() => setShowClaimModal(false)}>
                            Cancel
                        </Button>
                        <Button variant="primary" type="submit" disabled={submitting || !claimEmployee || !reason.trim()}>
                            {submitting ? 'Submitting...' : 'Submit Claim'}
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}

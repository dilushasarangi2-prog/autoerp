/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, businessTimestampWithOffset, formatBusinessDateTime } from '@/shared/utils/businessDate';
import {
    deleteEmployeeCredential,
    listEmployeeCredentials,
    storeEmployeeCredential,
    updateEmployeeCredentialStatus,
} from '../hrApi';
import type { CredentialStatus, CredentialType, HrEmployeeAttendanceCredential } from '../hrTypes';

interface Props {
    employeeId: number;
    canManage?: boolean;
}

const credentialTypes = {
    rfid_card: 'RFID smart card',
    nfc_tag: 'NFC tag',
    barcode: 'Barcode',
    mobile_device_uuid: 'Mobile device UUID',
} satisfies Record<CredentialType, string>;

const credentialTypeOptions = Object.entries(credentialTypes).map(([value, label]) => ({ value, label }));
const credentialStatusOptions = [
    { value: 'active', label: 'Active' },
    { value: 'suspended', label: 'Suspended' },
    { value: 'lost', label: 'Lost' },
    { value: 'revoked', label: 'Revoked' },
] satisfies { value: CredentialStatus; label: string }[];

export function EmployeeCredentialTab({ employeeId, canManage = false }: Props) {
    const [page, setPage] = useState(1);
    const result = useApi((signal) => listEmployeeCredentials(employeeId, { page }, signal), [employeeId, page]);
    const credentials = result.data?.data ?? [];
    const [deleteError, setDeleteError] = useState<ApiError | null>(null);
    const [modalError, setModalError] = useState<ApiError | null>(null);
    const [submitting, setSubmitting] = useState(false);
    const { confirm, confirmDialog } = useConfirmDialog();

    // Issue Modal
    const [showIssueModal, setShowIssueModal] = useState(false);
    const [type, setType] = useState<CredentialType>('rfid_card');
    const [value, setValue] = useState('');
    const [label, setLabel] = useState('');
    const [expiresAt, setExpiresAt] = useState('');

    // Status Action Modal
    const [selectedCred, setSelectedCred] = useState<HrEmployeeAttendanceCredential | null>(null);
    const [newStatus, setNewStatus] = useState<CredentialStatus>('suspended');
    const [revocationReason, setRevocationReason] = useState('');

    const handleIssueSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!canManage || submitting) return;
        setSubmitting(true);
        setModalError(null);
        try {
            await storeEmployeeCredential(employeeId, {
                credential_type: type,
                credential_value: value,
                label: label || undefined,
                expires_at: expiresAt ? businessTimestampWithOffset(`${expiresAt}T23:59:59`) : undefined,
            });
            setShowIssueModal(false);
            setValue('');
            setLabel('');
            setExpiresAt('');
            if (page === 1) result.reload();
            else setPage(1);
        } catch (err: unknown) {
            setModalError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    };

    const handleStatusSubmit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!canManage || !selectedCred || submitting) return;
        setSubmitting(true);
        setModalError(null);
        try {
            await updateEmployeeCredentialStatus(employeeId, selectedCred.id, {
                status: newStatus,
                revocation_reason: revocationReason || undefined,
                expected_version: selectedCred.row_version,
            });
            setSelectedCred(null);
            setRevocationReason('');
            result.reload();
        } catch (err: unknown) {
            setModalError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    };

    const handleDelete = async (cred: HrEmployeeAttendanceCredential) => {
        if (!canManage) return;
        const confirmed = await confirm({
            title: 'Delete Credential',
            message: `Delete ${cred.credential_type.replace('_', ' ')} credential "${cred.credential_value}"?`,
            confirmLabel: 'Delete',
            danger: true,
        });
        if (!confirmed) return;
        setDeleteError(null);
        try {
            await deleteEmployeeCredential(employeeId, cred.id, cred.row_version);
            if (credentials.length === 1 && page > 1) setPage(page - 1);
            else result.reload();
        } catch (err: unknown) {
            setDeleteError(toApiError(err));
        }
    };

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 className="text-base font-semibold text-gray-900 dark:text-gray-100">
                        Attendance Credentials & Smart Badges
                    </h3>
                    <p className="text-sm text-gray-500 dark:text-gray-400">
                        Manage physical RFID smart cards, NFC tags, barcode badges, and mobile device identifiers.
                    </p>
                </div>
                {canManage && (
                    <Button
                        variant="primary"
                        onClick={() => {
                            setModalError(null);
                            setShowIssueModal(true);
                        }}
                    >
                        Issue Credential
                    </Button>
                )}
            </div>

            <ErrorAlert error={result.error ?? deleteError} inline />

            {result.error && <Button variant="secondary" size="sm" onClick={result.reload}>Retry credentials</Button>}
            {result.loading && <LoadingState label="Loading credentials..." />}
            {!result.loading && !result.error && (
                <div className="rounded-lg border border-slate-200 dark:border-slate-700">
                    <table role="table" aria-label="Attendance credentials" className="block w-full text-left text-sm xl:table">
                        <thead role="rowgroup" className="sr-only bg-slate-50 text-slate-700 dark:bg-slate-800 dark:text-slate-300 xl:not-sr-only xl:table-header-group">
                            <tr role="row">
                                <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Type</th>
                                <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Credential value</th>
                                <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Label</th>
                                <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Status</th>
                                <th role="columnheader" scope="col" className="px-4 py-3 font-medium">Issued and expires</th>
                                {canManage && <th role="columnheader" scope="col" className="px-4 py-3 text-right font-medium">Actions</th>}
                            </tr>
                        </thead>
                        <tbody role="rowgroup" className="block divide-y divide-slate-200 dark:divide-slate-700 xl:table-row-group">
                            {credentials.length === 0 ? (
                                <tr role="row" className="block xl:table-row">
                                    <td role="cell" colSpan={canManage ? 6 : 5} className="block px-4 py-6 text-center text-slate-600 dark:text-slate-300 xl:table-cell">
                                        No attendance credentials registered for this employee.
                                    </td>
                                </tr>
                            ) : (
                                credentials.map((credential) => (
                                    <tr key={credential.id} role="row" className="grid grid-cols-2 gap-2 p-4 xl:table-row xl:p-0">
                                        <th role="rowheader" scope="row" className="col-span-2 font-medium text-slate-900 dark:text-slate-100 xl:px-4 xl:py-3">
                                            {credentialTypes[credential.credential_type]}
                                        </th>
                                        <td role="cell" className="col-span-2 wrap-anywhere font-mono text-xs text-slate-700 dark:text-slate-300 xl:px-4 xl:py-3">
                                            {credential.credential_value}
                                        </td>
                                        <td role="cell" className="col-span-2 wrap-anywhere text-slate-700 dark:text-slate-300 xl:px-4 xl:py-3">
                                            {credential.label || '—'}
                                        </td>
                                        <td role="cell" className="col-span-2 xl:px-4 xl:py-3">
                                            <StatusBadge
                                                status={credential.status === 'suspended' ? 'pending' : credential.status}
                                                label={credentialStatusOptions.find(({ value }) => value === credential.status)?.label}
                                            />
                                        </td>
                                        <td role="cell" className="col-span-2 space-y-1 text-xs text-slate-600 dark:text-slate-300 xl:px-4 xl:py-3">
                                            <div>{credential.issued_at ? `Issued ${formatBusinessDateTime(credential.issued_at)}` : 'Issue date unavailable'}</div>
                                            <div>{credential.expires_at ? `Expires ${formatBusinessDateTime(credential.expires_at)}` : 'No expiry'}</div>
                                        </td>
                                        {canManage && (
                                            <td role="cell" className="col-span-2 xl:px-4 xl:py-3">
                                                <div className="flex flex-wrap gap-2 xl:justify-end">
                                                    {credential.status !== 'revoked' && <Button
                                                        variant="secondary"
                                                        onClick={() => {
                                                            setModalError(null);
                                                            setSelectedCred(credential);
                                                            setNewStatus(credential.status === 'active' ? 'suspended' : 'active');
                                                            setRevocationReason('');
                                                        }}
                                                    >
                                                        Change Status
                                                    </Button>}
                                                    <Button variant="danger" onClick={() => handleDelete(credential)}>
                                                        Delete
                                                    </Button>
                                                </div>
                                            </td>
                                        )}
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            )}
            <Pagination meta={result.data?.meta} onPageChange={(nextPage) => {
                setDeleteError(null);
                setPage(nextPage);
            }} />

            {/* Modal: Issue Credential */}
            <Modal
                open={showIssueModal}
                title="Issue Attendance Credential"
                onClose={() => setShowIssueModal(false)}
                closeDisabled={submitting}
            >
                <form onSubmit={handleIssueSubmit} className="space-y-4">
                    <ErrorAlert error={modalError} inline showToast={false} />
                    <Select label="Credential type" options={credentialTypeOptions} value={type}
                        onChange={(event) => setType(event.target.value as CredentialType)} />
                    <Input label="Credential value" value={value} maxLength={128} onChange={(event) => setValue(event.target.value)}
                        hint="Enter the card UID, barcode, or registered device UUID." required />
                    <Input label="Label" value={label} maxLength={120} onChange={(event) => setLabel(event.target.value)} />
                    <Input label="Expiry date" type="date" value={expiresAt} min={businessDateInputValue()}
                        onChange={(event) => setExpiresAt(event.target.value)} />
                    <div className="mt-6 flex justify-end gap-2">
                        <Button variant="secondary" type="button" disabled={submitting} onClick={() => setShowIssueModal(false)}>
                            Cancel
                        </Button>
                        <Button variant="primary" type="submit" loading={submitting} disabled={!value.trim()}>
                            Register Credential
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* Modal: Update Status */}
            <Modal
                open={selectedCred !== null}
                title="Update Credential Status"
                onClose={() => setSelectedCred(null)}
                closeDisabled={submitting}
            >
                <form onSubmit={handleStatusSubmit} className="space-y-4">
                    <ErrorAlert error={modalError} inline showToast={false} />
                    <Select label="New status" options={credentialStatusOptions} value={newStatus}
                        onChange={(event) => {
                            setNewStatus(event.target.value as CredentialStatus);
                            setRevocationReason('');
                        }} />
                    {(newStatus === 'lost' || newStatus === 'revoked') && (
                        <Input label="Revocation reason" value={revocationReason} maxLength={255}
                            onChange={(event) => setRevocationReason(event.target.value)} required />
                    )}
                    <div className="mt-6 flex justify-end gap-2">
                        <Button variant="secondary" type="button" disabled={submitting} onClick={() => setSelectedCred(null)}>
                            Cancel
                        </Button>
                        <Button variant="primary" type="submit" loading={submitting}>
                            Save Status
                        </Button>
                    </div>
                </form>
            </Modal>

            {confirmDialog}
        </div>
    );
}

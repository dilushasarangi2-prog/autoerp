/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { ReactNode } from 'react';
import { Button } from '@/shared/components/Button';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { FormDrawer } from '@/shared/components/Drawer';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import type { ApiError } from '@/shared/api/apiError';
import type { ApiCollection } from '@/shared/types/api';
import { humanize, readableRelation } from '@/shared/utils/object';

export function EmployeeRelationTab<T extends { id: number }>({ title, fields, result, open, editing, submitting, actionError, canManage, onCreate, onEdit, onDelete, rowAction, onClose, onSubmit, children }: {
    title: string; fields: string[]; result: { data: ApiCollection<T> | null; loading: boolean; error: ApiError | null; page: number; setPage: (page: number) => void; confirmDialog?: ReactNode };
    open: boolean; editing: T | null; submitting: boolean; actionError: ApiError | null; canManage: boolean; onCreate: () => void; onEdit?: (row: T) => void; onDelete?: (row: T) => void; rowAction?: (row: T) => ReactNode; onClose: () => void; onSubmit: () => void; children: ReactNode;
}) {
    const columns: DataColumn<T>[] = fields.map((field) => ({
        key: field,
        header: humanize(field),
        render: (row: T) => {
            const value = (row as Record<string, unknown>)[field];
            return field === 'status' && typeof value === 'string'
                ? <StatusBadge status={value} />
                : <span className="wrap-anywhere">{renderRelationValue(value)}</span>;
        },
    }));

    const actions = rowAction || (canManage && (onEdit || onDelete))
        ? (row: T) => <div className="flex flex-wrap items-center gap-2 md:justify-end">
            {rowAction?.(row)}
            {canManage && onEdit && <Button size="sm" variant="ghost" onClick={() => onEdit(row)}>Edit</Button>}
            {canManage && onDelete && <Button size="sm" variant="secondary" onClick={() => onDelete(row)}>Delete</Button>}
        </div>
        : undefined;

    if (actions) {
        columns.push({
            key: 'actions',
            header: 'Actions',
            className: 'text-right',
            mobile: false,
            render: actions,
        });
    }

    return <div className="space-y-4">
        {canManage && <div className="flex justify-end"><Button onClick={onCreate}>Add {title}</Button></div>}
        <ErrorAlert error={result.error ?? (!open ? actionError : null)} inline />
        {result.loading ? <LoadingState label={`Loading ${title.toLowerCase()}...`} /> : <>
            <DataTable rows={result.data?.data ?? []} columns={columns} rowKey={(row) => row.id} mobileActions={actions} emptyMessage={`No ${title.toLowerCase()} records yet.`} />
            <Pagination meta={result.data?.meta} onPageChange={result.setPage} />
        </>}
        {canManage && <FormDrawer open={open} title={`${editing ? 'Edit' : 'Add'} ${title}`} onClose={onClose} closeDisabled={submitting}>
            <form className="space-y-4" onSubmit={(event) => { event.preventDefault(); if (!submitting) onSubmit(); }}>
                <ErrorAlert error={actionError} inline showToast={false} />
                <fieldset disabled={submitting} className="min-w-0 space-y-4">{children}</fieldset>
                <div className="flex flex-wrap justify-end gap-2">
                    <Button variant="secondary" onClick={onClose} disabled={submitting}>Cancel</Button>
                    <Button type="submit" loading={submitting}>Save {title.toLowerCase()}</Button>
                </div>
            </form>
        </FormDrawer>}
        {result.confirmDialog}
    </div>;
}

function renderRelationValue(value: unknown): string {
    if (value === null || value === undefined || value === '') return '-';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    if (typeof value === 'object') return readableRelation(value);
    return String(value);
}

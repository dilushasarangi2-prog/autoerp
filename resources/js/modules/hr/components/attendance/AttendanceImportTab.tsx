/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useRef, useState } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Pagination } from '@/shared/components/Pagination';
import { Panel } from '@/shared/components/Panel';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Textarea } from '@/shared/components/Textarea';
import { humanize } from '@/shared/utils/object';
import { commitAttendanceImport, previewAttendanceImport } from '../../hrApi';
import type { BatchImportPreview } from '../../hrTypes';

const PAGE_SIZE = 25;
const columns: DataColumn<BatchImportPreview['rows'][number]>[] = [
    { key: 'employee', header: 'Employee', render: (row) => <div className="wrap-anywhere">
        <p className="font-medium">{row.employee_name || row.employee_code || 'Unmatched employee'}</p>
        {row.employee_name && <p className="text-xs text-slate-600">{row.employee_code}</p>}
    </div> },
    { key: 'row', header: 'File row', render: (row) => row.row_number },
    { key: 'time', header: 'Date and time', render: (row) => <span className="wrap-anywhere">{[row.date, row.time].filter(Boolean).join(' ') || 'Missing'}</span> },
    { key: 'type', header: 'Punch type', render: (row) => <span className="wrap-anywhere">{humanize(row.punch_type)}</span> },
    { key: 'validation', header: 'Validation', render: (row) => row.is_valid
        ? <StatusBadge status="verified" label="Valid" />
        : <ul className="list-disc space-y-1 pl-4 text-sm text-rose-800 wrap-anywhere">
            {row.errors.map((message) => <li key={message}>{message}</li>)}
        </ul> },
];

export function AttendanceImportTab({ onImported }: { onImported: () => void }) {
    const [file, setFile] = useState<File | null>(null);
    const [csv, setCsv] = useState('');
    const [preview, setPreview] = useState<BatchImportPreview | null>(null);
    const [operation, setOperation] = useState<'preview' | 'import' | null>(null);
    const [error, setError] = useState<ApiError | null>(null);
    const [success, setSuccess] = useState('');
    const [page, setPage] = useState(1);
    const [errorsOnly, setErrorsOnly] = useState(false);
    const fileInput = useRef<HTMLInputElement>(null);

    function resetPreview() {
        setPreview(null);
        setError(null);
        setSuccess('');
        setPage(1);
    }

    function clearFile() {
        setFile(null);
        if (fileInput.current) fileInput.current.value = '';
    }

    async function requestPreview() {
        if (operation || (!file && !csv.trim())) return;
        resetPreview();
        setOperation('preview');
        try {
            const result = await previewAttendanceImport(file ? { file } : { csv_content: csv });
            setErrorsOnly(result.invalid_rows > 0);
            setPreview(result);
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setOperation(null);
        }
    }

    async function importPunches() {
        if (operation || !preview || preview.valid_rows === 0 || preview.invalid_rows > 0) return;
        setOperation('import');
        setError(null);
        try {
            const result = await commitAttendanceImport(file ? { file } : { file_name: 'manual_paste.csv', csv_content: csv });
            resetPreview();
            clearFile();
            setCsv('');
            setSuccess(`Imported ${result.processed_rows} punches. Skipped ${result.skipped_rows} duplicates.`);
            onImported();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setOperation(null);
        }
    }

    const rows = preview?.rows.filter((row) => !errorsOnly || !row.is_valid) ?? [];
    const offset = (page - 1) * PAGE_SIZE;

    return <div className="space-y-4">
        <Panel title="Import attendance" description="Preview and validate a CSV or Excel file before recording its punches.">
            <div className="grid gap-4 md:grid-cols-2">
                <div className="min-w-0">
                    <Input ref={fileInput} label="Upload CSV or Excel file" type="file" accept=".csv,.txt,.xlsx" disabled={operation !== null}
                        onChange={(event) => { setFile(event.target.files?.[0] ?? null); resetPreview(); }} />
                    {file && <Button size="sm" variant="ghost" className="mt-2" disabled={operation !== null}
                        onClick={() => { clearFile(); resetPreview(); }}>Remove file</Button>}
                </div>
                <div className="min-w-0">
                    <Textarea label="Or paste CSV rows" value={csv} rows={4} className="font-mono text-xs"
                        disabled={operation !== null || file !== null}
                        placeholder={'employee_number,date,time,punch_type,notes\nEMP-01,2026-11-25,08:00:00,in,Morning shift'}
                        hint="Use the employee number on the profile. Include the UTC offset for a repeated clock time, such as 01:30:00-04:00."
                        onChange={(event) => { setCsv(event.target.value); resetPreview(); }} />
                </div>
            </div>
            <Button className="mt-4" onClick={() => void requestPreview()} loading={operation === 'preview'} loadingLabel="Validating rows"
                disabled={operation !== null || (!file && !csv.trim())}>Preview import</Button>
        </Panel>

        <ErrorAlert error={error} title="Attendance import failed" inline showToast={false} />
        {success && <p role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{success}</p>}

        {preview && <Panel title="Import preview" headerAction={<Button onClick={() => void importPunches()}
            loading={operation === 'import'} loadingLabel="Importing punches"
            disabled={preview.invalid_rows > 0 || preview.valid_rows === 0 || operation !== null}>Import punches</Button>}>
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3 text-sm text-slate-700">
                <p role="status">{preview.total_rows} total · {preview.valid_rows} valid · {preview.invalid_rows} invalid</p>
                {preview.invalid_rows > 0 && <label className="flex items-center gap-2">
                    <input type="checkbox" checked={errorsOnly} onChange={(event) => { setErrorsOnly(event.target.checked); setPage(1); }} />
                    Show errors only
                </label>}
            </div>
            <DataTable rows={rows.slice(offset, offset + PAGE_SIZE)} columns={columns} rowKey={(row) => row.row_number}
                emptyMessage="No attendance rows found." />
            <Pagination meta={{ current_page: page, last_page: Math.max(1, Math.ceil(rows.length / PAGE_SIZE)), per_page: PAGE_SIZE,
                from: rows.length > 0 ? offset + 1 : null, to: Math.min(offset + PAGE_SIZE, rows.length), total: rows.length }} onPageChange={setPage} />
        </Panel>}
    </div>;
}

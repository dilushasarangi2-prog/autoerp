/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { createWithholdingAssignment, getWithholdingAssignmentPage, searchAssignableTaxTables, updateWithholdingAssignment } from '../payrollApi';
import type { EmployeeWithholdingAssignment, PayrollWithholdingOpening, TaxTable } from '../payrollTypes';
import { PayrollEmployeeSelect } from './PayrollEmployeeSelect';
import { PayrollSetupList, PayrollSetupRecord } from './PayrollSetupList';

type AssignmentTable = Pick<TaxTable, 'id' | 'code' | 'name' | 'is_active' | 'withholding_basis' | 'effective_from'>;

interface WithholdingDraft {
    employee: EmployeeIdentity | null;
    table: AssignmentTable | null;
    effectiveFrom: string;
    effectiveThrough: string;
    reference: string;
    opening: PayrollWithholdingOpening | null;
}

function assessmentYearEnd(table: AssignmentTable | null | undefined): string | undefined {
    if (table?.withholding_basis !== 'assessment_year' || !table.effective_from) return undefined;
    return `${Number(table.effective_from.slice(0, 4)) + 1}-03-31`;
}

export function WithholdingAssignmentsTab({ canManage }: { canManage: boolean }) {
    const [filter, setFilter] = useState<EmployeeIdentity | null>(null);
    const [page, setPage] = useState(1);
    const [draft, setDraft] = useState<WithholdingDraft | null>(null);
    const [editing, setEditing] = useState<EmployeeWithholdingAssignment | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [notice, setNotice] = useState('');
    const results = useApi((signal) => getWithholdingAssignmentPage(page, filter?.id, signal), [page, filter?.id]);
    const yearEnd = assessmentYearEnd(draft?.table);

    function edit(assignment: EmployeeWithholdingAssignment | null) {
        setEditing(assignment);
        setError(null);
        setDraft({
            employee: assignment?.employee ?? filter,
            table: assignment?.tax_table ?? null,
            effectiveFrom: assignment?.effective_from ?? businessDateInputValue(),
            effectiveThrough: assignment?.effective_through ?? '',
            reference: assignment?.assessment_reference ?? '',
            opening: assignment?.opening ?? null,
        });
    }

    function selectTable(table: AssignmentTable | null) {
        setDraft((current) => {
            if (!current || current.table?.id === table?.id) return current;
            const end = assessmentYearEnd(table);
            const start = table?.effective_from;
            const effectiveFrom = end && start && (current.effectiveFrom < start || current.effectiveFrom > end)
                ? start : current.effectiveFrom;
            const effectiveThrough = end || assessmentYearEnd(current.table) ? '' : current.effectiveThrough;

            return { ...current, table, effectiveFrom, effectiveThrough, opening: end ? current.opening : null };
        });
    }

    function changeOpening(field: keyof PayrollWithholdingOpening, value: string) {
        setDraft((current) => current?.opening ? { ...current, opening: { ...current.opening, [field]: value } } : current);
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (!draft?.table || saving || (!editing && !draft.employee)) return;
        setSaving(true);
        setError(null);
        const payload = {
            tax_table_id: draft.table.id,
            effective_from: draft.effectiveFrom,
            effective_through: (yearEnd ?? draft.effectiveThrough) || null,
            assessment_reference: draft.reference.trim(),
            opening: yearEnd ? draft.opening : null,
        };
        try {
            if (editing) {
                await updateWithholdingAssignment(editing.id, { ...payload, expected_version: editing.row_version });
            } else {
                await createWithholdingAssignment({ ...payload, employee_id: draft.employee?.id });
                setPage(1);
            }
            setNotice(editing ? 'Withholding assignment updated.' : 'Withholding assigned.');
            setDraft(null);
            results.reload();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setSaving(false);
        }
    }

    return (
        <div className="space-y-4">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <PayrollEmployeeSelect label="Filter by employee" assignmentScope value={filter} onChange={(employee) => {
                    setFilter(employee);
                    setPage(1);
                }} />
                {canManage && <Button onClick={() => edit(null)}>Assign withholding</Button>}
            </div>
            {notice && <p role="status" className="text-sm text-slate-700">{notice}</p>}
            <PayrollSetupList response={results.data} loading={results.loading} error={results.error} empty="No withholding assignments found."
                onPageChange={setPage} render={(assignment) => (
                    <PayrollSetupRecord title={assignment.employee?.display_name ?? 'Archived employee'}
                        detail={`${assignment.employee?.employee_number ?? ''} · ${assignment.tax_table?.name ?? 'Tax table unavailable'}`}
                        actions={canManage && <Button variant="secondary" onClick={() => edit(assignment)}>Edit</Button>}>
                        <p className="mt-2 text-sm text-slate-700">
                            {formatBusinessDate(assignment.effective_from)} to {assignment.effective_through ? formatBusinessDate(assignment.effective_through) : 'present'}
                        </p>
                        <p className="mt-1 wrap-anywhere text-sm text-slate-700">Assessment reference {assignment.assessment_reference}</p>
                        {assignment.opening && <p className="mt-1 text-sm text-slate-700">
                            Opening balance through {formatBusinessDate(assignment.opening.covered_through)}
                        </p>}
                    </PayrollSetupRecord>
                )} />
            <Modal open={draft !== null} title={editing ? 'Edit withholding assignment' : 'Assign withholding'} closeDisabled={saving} onClose={() => setDraft(null)}>
                {draft && <form onSubmit={save} className="space-y-4">
                    <ErrorAlert error={error} inline showToast={false} />
                    {editing ? <p className="font-medium">{editing.employee?.display_name ?? 'Archived employee'}</p>
                        : <PayrollEmployeeSelect assignmentScope value={draft.employee}
                            onChange={(employee) => setDraft({ ...draft, employee })} error={fieldError(error, 'employee_id')} />}
                    <GenericLookupSelect label="Tax table" value={draft.table} onChange={selectTable}
                        search={searchAssignableTaxTables} formatLabel={(table) => `${table.code} · ${table.name}`}
                        required loadOnOpen minSearchLength={0} error={fieldError(error, 'tax_table_id')} />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Effective from" type="date" value={draft.effectiveFrom} required max={(yearEnd ?? draft.effectiveThrough) || undefined}
                            min={yearEnd ? draft.table?.effective_from : undefined}
                            onChange={(event) => setDraft({ ...draft, effectiveFrom: event.target.value })} error={fieldError(error, 'effective_from')} />
                        <Input label="Effective through" type="date" value={yearEnd ?? draft.effectiveThrough} min={draft.effectiveFrom} readOnly={Boolean(yearEnd)}
                            hint={yearEnd ? 'Ends with the assessment year.' : undefined}
                            onChange={(event) => setDraft({ ...draft, effectiveThrough: event.target.value })} error={fieldError(error, 'effective_through')} />
                    </div>
                    <Input label="Assessment reference" value={draft.reference} required maxLength={120}
                        onChange={(event) => setDraft({ ...draft, reference: event.target.value })} error={fieldError(error, 'assessment_reference')} />
                    {yearEnd && (draft.opening ? (
                        <fieldset className="min-w-0 space-y-3 rounded-lg border border-slate-200 p-3">
                            <legend className="px-1 text-sm font-medium">Opening balance</legend>
                            <p className="text-sm text-slate-600">Enter taxable pay and tax already withheld from a verified T-10 certificate or prior payroll record.</p>
                            <div className="grid gap-3 sm:grid-cols-2">
                                <Input label="Covered through" type="date" required value={draft.opening.covered_through}
                                    min={draft.table?.effective_from} max={draft.effectiveFrom}
                                    onChange={(event) => changeOpening('covered_through', event.target.value)} error={fieldError(error, 'opening.covered_through')} />
                                <Input label="Opening record reference" required maxLength={120} value={draft.opening.reference}
                                    onChange={(event) => changeOpening('reference', event.target.value)} error={fieldError(error, 'opening.reference')} />
                                <Input label="Prior taxable pay" type="number" min={0} step="0.000001" required value={draft.opening.taxable_pay}
                                    onChange={(event) => changeOpening('taxable_pay', event.target.value)} error={fieldError(error, 'opening.taxable_pay')} />
                                <Input label="Prior tax withheld" type="number" min={0} step="0.000001" required value={draft.opening.withheld}
                                    onChange={(event) => changeOpening('withheld', event.target.value)} error={fieldError(error, 'opening.withheld')} />
                            </div>
                            <Button variant="ghost" onClick={() => setDraft({ ...draft, opening: null })}>Remove opening balance</Button>
                        </fieldset>
                    ) : <Button variant="secondary" onClick={() => setDraft({ ...draft, opening: { covered_through: '', taxable_pay: '', withheld: '', reference: '' } })}>
                        Add opening balance
                    </Button>)}
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="secondary" disabled={saving} onClick={() => setDraft(null)}>Cancel</Button>
                        <Button type="submit" loading={saving} disabled={!draft.table || (!editing && !draft.employee)}>Save assignment</Button>
                    </div>
                </form>}
            </Modal>
        </div>
    );
}

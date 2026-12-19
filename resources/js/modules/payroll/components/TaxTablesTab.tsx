/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useRef, useState, type FormEvent } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { createTaxTable, getTaxTablePage, updateTaxTable } from '../payrollApi';
import type { PayrollTaxablePayBasis, PayrollTaxCalculationMethod, PayrollWithholdingBasis, TaxBracket, TaxTable } from '../payrollTypes';
import { PayrollSetupList, PayrollSetupRecord } from './PayrollSetupList';

type DraftBracket = Omit<TaxBracket, 'bracket_order'> & { key: number };
type Draft = Pick<TaxTable, 'code' | 'name' | 'standard_personal_relief' | 'is_active'> & {
    effectiveFrom: string; brackets: DraftBracket[]; withholdingBasis: PayrollWithholdingBasis; taxablePayBasis: PayrollTaxablePayBasis;
    employeeOnly: boolean; calculationMethod: PayrollTaxCalculationMethod;
};

function effectiveFrom(table: TaxTable): string {
    return table.effective_from ?? `${String(table.effective_year).padStart(4, '0')}-01-01`;
}

const withholdingBases = [
    { value: 'pay_run', label: 'Each pay run' },
    { value: 'calendar_month', label: 'Calendar month' },
    { value: 'assessment_year', label: 'Assessment year (April to March)' },
    { value: 'employer_calendar_month', label: 'Employer-paid APIT (calendar month)' },
    { value: 'employer_lump_sum', label: 'Employer-paid APIT (lump sum)' },
];

const taxablePayBases = [
    { value: 'after_employee_contributions', label: 'After employee contributions' },
    { value: 'before_employee_contributions', label: 'Before employee contributions' },
];

const calculationMethods = [
    { value: 'marginal', label: 'Marginal brackets' },
    { value: 'whole_income', label: 'Rate on full taxable pay' },
];

export function TaxTablesTab({ canManage }: { canManage: boolean }) {
    const [page, setPage] = useState(1);
    const results = useApi((signal) => getTaxTablePage(page, signal), [page]);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [editing, setEditing] = useState<TaxTable | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [notice, setNotice] = useState('');
    const nextBracketKey = useRef(1);
    const wholeIncome = draft?.calculationMethod === 'whole_income';
    const assessmentYear = draft?.withholdingBasis === 'assessment_year' || draft?.withholdingBasis === 'employer_lump_sum';
    const restrictedSchedule = assessmentYear || draft?.withholdingBasis === 'employer_calendar_month';
    const employerLumpSum = draft?.withholdingBasis === 'employer_lump_sum';

    function edit(table: TaxTable | null) {
        setEditing(table);
        setError(null);
        setDraft({
            code: table?.code ?? '', name: table?.name ?? '',
            effectiveFrom: table ? effectiveFrom(table) : `${businessDateInputValue().slice(0, 4)}-01-01`,
            withholdingBasis: table?.withholding_basis ?? 'pay_run',
            taxablePayBasis: table?.taxable_pay_basis ?? 'after_employee_contributions',
            employeeOnly: table?.employee_only ?? false,
            calculationMethod: table?.calculation_method ?? 'marginal',
            standard_personal_relief: table?.standard_personal_relief ?? '0', is_active: table?.is_active ?? true,
            brackets: table?.brackets?.map((bracket) => ({ ...bracket, key: nextBracketKey.current++ }))
                ?? [{ key: nextBracketKey.current++, threshold_from: '0', threshold_to: null, rate_percentage: '' }],
        });
    }

    function revise(key: number, patch: Partial<DraftBracket>) {
        setDraft((current) => current && { ...current, brackets: current.brackets.map((bracket) => bracket.key === key ? { ...bracket, ...patch } : bracket) });
    }

    function changeWithholdingBasis(withholdingBasis: PayrollWithholdingBasis) {
        setDraft((current) => {
            if (!current || ['pay_run', 'calendar_month'].includes(withholdingBasis)) return current && { ...current, withholdingBasis };
            const date = current.effectiveFrom || businessDateInputValue();

            return {
                ...current,
                withholdingBasis,
                effectiveFrom: withholdingBasis === 'employer_calendar_month' ? `${date.slice(0, 7)}-01` : `${date.slice(0, 4)}-04-01`,
                employeeOnly: true,
                taxablePayBasis: 'before_employee_contributions',
                calculationMethod: 'whole_income',
            };
        });
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (!draft || saving || draft.brackets.length === 0) return;
        setSaving(true);
        setError(null);
        const payload = {
            code: draft.code, name: draft.name,
            ...(!editing || draft.effectiveFrom !== effectiveFrom(editing) ? { effective_from: draft.effectiveFrom } : {}),
            withholding_basis: draft.withholdingBasis,
            taxable_pay_basis: draft.taxablePayBasis,
            calculation_method: draft.calculationMethod,
            ...(!editing ? { employee_only: draft.employeeOnly } : {}),
            standard_personal_relief: wholeIncome ? 0 : draft.standard_personal_relief || 0, is_active: draft.is_active,
            brackets: draft.brackets.map((bracket, index) => ({
                bracket_order: index + 1, threshold_from: bracket.threshold_from,
                threshold_to: bracket.threshold_to === '' ? null : bracket.threshold_to, rate_percentage: bracket.rate_percentage,
                ...(wholeIncome ? { fixed_deduction: bracket.fixed_deduction } : {}),
            })),
        };
        try {
            if (editing) await updateTaxTable(editing.id, { ...payload, expected_version: editing.row_version });
            else await createTaxTable(payload);
            setNotice(editing ? 'Tax table updated.' : 'Tax table created.');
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
            {canManage && <div className="flex flex-col sm:items-end"><Button onClick={() => edit(null)}>New tax table</Button></div>}
            {notice && <p role="status" className="text-sm text-slate-700">{notice}</p>}
            <PayrollSetupList response={results.data} loading={results.loading} error={results.error} empty="No tax tables found." onPageChange={setPage}
                render={(table) => <PayrollSetupRecord title={table.name} detail={`${table.code} · From ${formatBusinessDate(effectiveFrom(table))} · ${withholdingBases.find(({ value }) => value === (table.withholding_basis ?? 'pay_run'))?.label}${table.employee_only && table.withholding_basis !== 'employer_lump_sum' ? ' · Employee assignments only' : ''}`} active={table.is_active}
                    actions={canManage && <Button variant="secondary" onClick={() => edit(table)}>Edit</Button>}>
                    <details className="mt-3 text-sm text-slate-700">
                        <summary className="cursor-pointer font-medium">Tax brackets</summary>
                        <p className="mt-2">{table.calculation_method === 'whole_income'
                            ? 'Rate on full taxable pay'
                            : `Marginal brackets · Personal relief ${table.standard_personal_relief}`}</p>
                        <p className="mt-1">Taxable pay {table.taxable_pay_basis === 'before_employee_contributions' ? 'before' : 'after'} employee contributions</p>
                        <ul className="mt-1 space-y-1">
                            {table.brackets?.map((bracket) => <li key={bracket.bracket_order}>
                                {bracket.threshold_from} to {bracket.threshold_to ?? 'no upper limit'} · {bracket.rate_percentage}%
                                {table.calculation_method === 'whole_income' && ` less ${bracket.fixed_deduction ?? '0'}`}
                            </li>)}
                        </ul>
                    </details>
                </PayrollSetupRecord>} />
            <Modal open={draft !== null} title={editing ? 'Edit tax table' : 'New tax table'} closeDisabled={saving} onClose={() => setDraft(null)}>
                {draft && <form onSubmit={save} className="space-y-4">
                    <ErrorAlert error={error} inline showToast={false} />
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="Code" required maxLength={32} disabled={Boolean(editing)} value={draft.code}
                            onChange={(event) => setDraft({ ...draft, code: event.target.value.toUpperCase() })} error={fieldError(error, 'code')} />
                        <Input label="Name" required maxLength={100} value={draft.name}
                            onChange={(event) => setDraft({ ...draft, name: event.target.value })} error={fieldError(error, 'name')} />
                        <Input label="Effective from" type="date" max="9999-12-31" required value={draft.effectiveFrom}
                            onChange={(event) => setDraft({ ...draft, effectiveFrom: event.target.value })}
                            hint={assessmentYear ? 'Enter April 1 of the assessment year.' : undefined}
                            error={fieldError(error, 'effective_from') ?? fieldError(error, 'effective_year')} />
                        <Select label="Table use" disabled={Boolean(editing) || restrictedSchedule} value={draft.employeeOnly ? 'employee_only' : 'default'}
                            options={[{ value: 'default', label: 'Workplace default' }, { value: 'employee_only', label: employerLumpSum ? 'Off-cycle payroll only' : 'Employee assignments only' }]}
                            onChange={(event) => setDraft({ ...draft, employeeOnly: event.target.value === 'employee_only' })}
                            error={fieldError(error, 'employee_only')} />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Select label="Withholding basis" required value={draft.withholdingBasis}
                            options={editing && !editing.employee_only ? withholdingBases.filter(({ value }) => ['pay_run', 'calendar_month'].includes(value)) : withholdingBases}
                            onChange={(event) => changeWithholdingBasis(event.target.value as PayrollWithholdingBasis)}
                            error={fieldError(error, 'withholding_basis')}
                            hint={draft.withholdingBasis === 'calendar_month' ? 'Starts on the first day of a month and combines regular payments in that month.' : undefined} />
                        <Select label="Taxable pay basis" required options={taxablePayBases} value={draft.taxablePayBasis} disabled={restrictedSchedule}
                            onChange={(event) => setDraft({ ...draft, taxablePayBasis: event.target.value as PayrollTaxablePayBasis })}
                            error={fieldError(error, 'taxable_pay_basis')} />
                    </div>
                    <label className="flex min-h-8 items-center gap-3 text-sm text-slate-700"><input type="checkbox" checked={draft.is_active}
                        onChange={(event) => setDraft({ ...draft, is_active: event.target.checked })} /> Active</label>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Select label="Calculation method" required options={calculationMethods} value={draft.calculationMethod} disabled={restrictedSchedule}
                            onChange={(event) => setDraft({ ...draft, calculationMethod: event.target.value as PayrollTaxCalculationMethod })}
                            error={fieldError(error, 'calculation_method')}
                            hint={wholeIncome ? 'Uses the rate and fixed deduction from the matching bracket.' : undefined} />
                        {!wholeIncome && <Input label="Personal relief" type="number" min={0} step="0.000001" value={draft.standard_personal_relief}
                            onChange={(event) => setDraft({ ...draft, standard_personal_relief: event.target.value })} error={fieldError(error, 'standard_personal_relief')} />}
                    </div>
                    <section aria-label="Tax brackets" className="space-y-3">
                        {draft.brackets.map((bracket, index) => <fieldset key={bracket.key} className="min-w-0 space-y-3 rounded-lg border border-slate-200 p-3">
                            <legend className="px-1 text-sm font-medium">Tax bracket {index + 1}</legend>
                            <div className={`grid gap-3 ${wholeIncome ? 'sm:grid-cols-2' : 'sm:grid-cols-3'}`}>
                                <Input label="Lower threshold" type="number" min={0} step="0.000001" required value={bracket.threshold_from}
                                    onChange={(event) => revise(bracket.key, { threshold_from: event.target.value })} error={fieldError(error, `brackets.${index}.threshold_from`)} />
                                <Input label="Upper threshold" type="number" min={0} step="0.000001" value={bracket.threshold_to ?? ''}
                                    hint="Leave blank for an unbounded last bracket" onChange={(event) => revise(bracket.key, { threshold_to: event.target.value })}
                                    error={fieldError(error, `brackets.${index}.threshold_to`)} />
                                <Input label="Rate (%)" type="number" min={0} max={100} step="0.01" required value={bracket.rate_percentage}
                                    onChange={(event) => revise(bracket.key, { rate_percentage: event.target.value })} error={fieldError(error, `brackets.${index}.rate_percentage`)} />
                                {wholeIncome && <Input label="Fixed deduction" type="number" min={0} step="0.000001" required value={bracket.fixed_deduction ?? ''}
                                    onChange={(event) => revise(bracket.key, { fixed_deduction: event.target.value })}
                                    error={fieldError(error, `brackets.${index}.fixed_deduction`)} />}
                            </div>
                            {draft.brackets.length > 1 && <Button variant="ghost" onClick={() => setDraft({ ...draft, brackets: draft.brackets.filter(({ key }) => key !== bracket.key) })}>Remove bracket</Button>}
                        </fieldset>)}
                        <Button variant="secondary" onClick={() => setDraft({ ...draft, brackets: [...draft.brackets, {
                            key: nextBracketKey.current++, threshold_from: draft.brackets.at(-1)?.threshold_to ?? '', threshold_to: null, rate_percentage: '',
                        }] })}>Add bracket</Button>
                    </section>
                    <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <Button variant="secondary" disabled={saving} onClick={() => setDraft(null)}>Cancel</Button>
                        <Button type="submit" loading={saving} disabled={draft.brackets.length === 0}>Save tax table</Button>
                    </div>
                </form>}
            </Modal>
        </div>
    );
}

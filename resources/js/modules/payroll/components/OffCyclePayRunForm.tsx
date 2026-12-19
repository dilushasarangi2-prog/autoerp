/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState, type FormEvent } from 'react';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import type { PaginationMeta } from '@/shared/types/pagination';
import { formatMoney } from '@/shared/utils/formatMoney';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { createOffCyclePayRun, getAdjustmentPage, searchAssessmentYearTaxTables, searchSalaryArrearsTaxTables } from '../payrollApi';
import { ADJUSTMENT_TYPE_LABELS, isExcludedReimbursement, isPayPeriodClosed, type OffCyclePayRunType, type PayrollAdjustment, type PayPeriod, type PayRun, type TaxTable } from '../payrollTypes';
import { PayPeriodSelect } from './PayPeriodSelect';
import { PayrollEmployeeSelect } from './PayrollEmployeeSelect';
import { SalaryArrearsCreditFields, type SalaryArrearsPeriod } from './SalaryArrearsCreditFields';

const initialArrearsPeriod: SalaryArrearsPeriod = {
    key: 0, start_date: '', end_date: '', arrears: '', taxable_pay: '', tax_withheld: '', recomputed_tax: '',
};

export function OffCyclePayRunForm({ initialPeriod, onClose, onSaved }: {
    initialPeriod: PayPeriod | null;
    onClose: () => void;
    onSaved: (run: PayRun) => void;
}) {
    const [type, setType] = useState<OffCyclePayRunType>('supplementary');
    const [employee, setEmployee] = useState<EmployeeIdentity | null>(null);
    const [period, setPeriod] = useState<PayPeriod | null>(isPayPeriodClosed(initialPeriod) ? null : initialPeriod);
    const [page, setPage] = useState(1);
    const [refresh, setRefresh] = useState(0);
    const [options, setOptions] = useState<PayrollAdjustment[]>([]);
    const [meta, setMeta] = useState<PaginationMeta>();
    const [selected, setSelected] = useState<PayrollAdjustment[]>([]);
    const [withholding, setWithholding] = useState('');
    const [withholdingMethod, setWithholdingMethod] = useState('reviewed');
    const [worksheetReference, setWorksheetReference] = useState('');
    const [arrearsPeriods, setArrearsPeriods] = useState([initialArrearsPeriod]);
    const [taxTable, setTaxTable] = useState<TaxTable | null>(null);
    const [projectedRegularPay, setProjectedRegularPay] = useState('');
    const [projectedRegularTax, setProjectedRegularTax] = useState('');
    const [projectedLumpSumPay, setProjectedLumpSumPay] = useState('');
    const [employeeContribution, setEmployeeContribution] = useState('');
    const [employerContribution, setEmployerContribution] = useState('');
    const [reference, setReference] = useState('');
    const [loading, setLoading] = useState(Boolean(initialPeriod && !isPayPeriodClosed(initialPeriod)));
    const [busy, setBusy] = useState(false);
    const [listError, setListError] = useState<string>();
    const [error, setError] = useState<ApiError | null>(null);

    const employeeId = employee?.id;
    const periodId = period?.id;
    const selectedEmployeeId = selected[0]?.employee_id;
    const eligibleForArrearsAssessment = selected.length > 0 && selected.every(({ adjustment_type }) => adjustment_type === 'retro_pay');
    const excludedOnly = selected.length > 0 && selected.every(({ adjustment_type }) => isExcludedReimbursement(adjustment_type));
    const assessLumpSum = !excludedOnly && withholdingMethod !== 'reviewed';
    const assessArrears = assessLumpSum && withholdingMethod === 'arrears';
    useEffect(() => {
        if (periodId === undefined) return;
        const controller = new AbortController();
        getAdjustmentPage({ employee_id: employeeId, pay_period_id: periodId, status: 'pending', off_cycle_type: type, page }, controller.signal)
            .then(({ data, meta }) => {
                if (controller.signal.aborted) return;
                setOptions(data);
                setMeta(meta);
            })
            .catch((failure: unknown) => {
                if (!controller.signal.aborted) setListError(toApiError(failure).message);
            })
            .finally(() => { if (!controller.signal.aborted) setLoading(false); });
        return () => controller.abort();
    }, [employeeId, periodId, type, page, refresh]);

    function resetSelection(ready: boolean) {
        if (assessArrears) setWithholdingMethod('reviewed');
        setWorksheetReference('');
        setArrearsPeriods([initialArrearsPeriod]);
        setSelected([]);
        setOptions([]);
        setMeta(undefined);
        setListError(undefined);
        setLoading(ready);
        setPage(1);
        setRefresh((key) => key + 1);
    }

    function selectAdjustment(option: PayrollAdjustment, checked: boolean) {
        const next = checked ? [...selected, option] : selected.filter((current) => current.id !== option.id);
        if (next.length === 0 || (assessArrears && next.some(({ adjustment_type }) => adjustment_type !== 'retro_pay'))) {
            if (assessArrears) setWithholdingMethod('reviewed');
            setWorksheetReference('');
            setArrearsPeriods([initialArrearsPeriod]);
        }
        setSelected(next);
    }

    async function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!period || selected.length === 0 || (assessLumpSum && !taxTable)) return;
        setBusy(true);
        setError(null);
        try {
            const run = await createOffCyclePayRun({
                pay_period_id: period.id,
                pay_run_type: type,
                adjustments: selected.map((adjustment) => ({ id: adjustment.id, expected_version: adjustment.row_version })),
                employee_contribution: excludedOnly ? '0' : employeeContribution,
                employer_contribution: excludedOnly ? '0' : employerContribution,
                ...(assessLumpSum && taxTable ? { lump_sum: {
                    tax_table_id: taxTable.id,
                    projected_regular_pay: projectedRegularPay,
                    projected_regular_tax: projectedRegularTax,
                    projected_lump_sum_pay: projectedLumpSumPay,
                    ...(assessArrears && { arrears_credit: {
                        worksheet_reference: worksheetReference.trim(),
                        prior_periods: arrearsPeriods.map(({ key: _key, ...evidence }) => evidence),
                    } }),
                } } : { withholding_tax: excludedOnly ? '0' : withholding }),
                assessment_reference: reference.trim(),
            });
            onSaved(run);
        } catch (failure: unknown) {
            const conflict = toApiError(failure);
            setError(conflict);
            if (conflict.status === 409) resetSelection(true);
        } finally {
            setBusy(false);
        }
    }

    return (
        <Modal open title="Start off-cycle run" wide closeDisabled={busy} onClose={onClose}>
            <form onSubmit={submit} className="space-y-4">
                {error && <p role="alert" className="text-sm text-rose-700">{error.message}</p>}
                <div className="grid gap-4 sm:grid-cols-2">
                    <Select label="Run type" value={type} placeholder={null} options={[
                        { value: 'supplementary', label: 'Supplementary' }, { value: 'bonus', label: 'Bonus' },
                    ]} onChange={(event) => { setType(event.target.value as OffCyclePayRunType); resetSelection(Boolean(period)); }} />
                    <PayPeriodSelect label="Pay period" value={period} error={fieldError(error, 'pay_period_id')} required openOnly
                        onChange={(value) => { setPeriod(value); setTaxTable(null); resetSelection(Boolean(value)); }} />
                    <PayrollEmployeeSelect label="Filter by employee" value={employee}
                        onChange={(value) => { setEmployee(value); resetSelection(Boolean(period)); }} />
                </div>
                {period && <fieldset className="min-w-0 space-y-2 rounded-lg border border-slate-200 p-3">
                    <legend className="px-1 text-sm font-semibold text-slate-900">Pending adjustments</legend>
                    {listError && <div role="alert" className="flex flex-wrap items-center gap-2 text-sm text-rose-700">
                        <span>{listError}</span><Button size="sm" variant="secondary" onClick={() => resetSelection(true)}>Refresh adjustments</Button>
                    </div>}
                    {loading ? <p role="status" className="text-sm text-slate-600">Loading adjustments…</p> : options.map((option) => (
                        <label key={option.id} className="flex items-start gap-3 rounded-md p-2 text-sm hover:bg-slate-50">
                            <input type="checkbox" className="mt-1" checked={selected.some((current) => current.id === option.id)}
                                disabled={busy || (selectedEmployeeId !== undefined && selectedEmployeeId !== option.employee_id)}
                                onChange={(event) => selectAdjustment(option, event.target.checked)} />
                            <span className="min-w-0 break-words">
                                <span className="block font-medium">{option.reason}</span>
                                {!employee && option.employee && <span className="block text-slate-700">{option.employee.display_name} · {option.employee.employee_number}</span>}
                                <span className="text-slate-600">{ADJUSTMENT_TYPE_LABELS[option.adjustment_type]} {formatMoney(option.amount, '')}</span>
                            </span>
                        </label>
                    ))}
                    {!loading && !listError && options.length === 0 && <p className="text-sm text-slate-600">No eligible pending adjustments.</p>}
                    {selected.length > 0 && <p className="text-sm text-slate-700">{selected.length} selected</p>}
                    {fieldError(error, 'adjustments') && <p className="text-sm text-rose-700">{fieldError(error, 'adjustments')}</p>}
                    <Pagination meta={meta} disabled={loading || busy} onPageChange={(value) => { setLoading(true); setPage(value); }} />
                </fieldset>}

                <fieldset className="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-3">
                    <legend className="px-1 text-sm font-semibold text-slate-900">Reviewed withholding and contributions</legend>
                    {excludedOnly ? <p className="text-sm text-slate-700 sm:col-span-3">This run contains only excluded reimbursements. Withholding and contributions are zero.</p> : <>
                    <div className="sm:col-span-3">
                        <Select label="Withholding method" value={withholdingMethod} placeholder={null} options={[
                            { value: 'reviewed', label: 'Enter reviewed amount' }, { value: 'lump_sum', label: 'Calculate APIT lump-sum withholding' },
                            ...(eligibleForArrearsAssessment ? [{ value: 'arrears', label: 'Calculate APIT with salary arrears credit' }] : []),
                        ]} onChange={(event) => { setWithholdingMethod(event.target.value); setTaxTable(null); }} />
                    </div>
                    {assessLumpSum ? <>
                        <div className="min-w-0 sm:col-span-3">
                            <GenericLookupSelect label="Assessment-year tax table" value={taxTable} onChange={setTaxTable}
                                search={assessArrears ? searchSalaryArrearsTaxTables : searchAssessmentYearTaxTables} required loadOnOpen minSearchLength={0}
                                formatLabel={(table) => `${table.code} · ${table.name}${table.withholding_basis === 'employer_lump_sum' ? ' · Employer-paid APIT' : ''}${table.effective_from ? ` · ${formatBusinessDate(table.effective_from)}` : ''}`}
                                error={fieldError(error, 'lump_sum.tax_table_id')} />
                        </div>
                        <Input label="Projected regular taxable pay" value={projectedRegularPay} type="number" min="0" step="0.000001" required
                            hint="Remaining regular pay this assessment year. Paid payroll is included automatically."
                            onChange={(event) => setProjectedRegularPay(event.target.value)} error={fieldError(error, 'lump_sum.projected_regular_pay')} />
                        <Input label="Projected regular withholding" value={projectedRegularTax} type="number" min="0" step="0.000001" required
                            hint="Withholding due on the projected regular pay."
                            onChange={(event) => setProjectedRegularTax(event.target.value)} error={fieldError(error, 'lump_sum.projected_regular_tax')} />
                        <Input label="Other projected lump sums" value={projectedLumpSumPay} type="number" min="0" step="0.000001" required
                            hint="Exclude the selected adjustments and payments already posted."
                            onChange={(event) => setProjectedLumpSumPay(event.target.value)} error={fieldError(error, 'lump_sum.projected_lump_sum_pay')} />
                        {assessArrears && <SalaryArrearsCreditFields reference={worksheetReference} periods={arrearsPeriods}
                            error={error} onReference={setWorksheetReference} onPeriods={setArrearsPeriods} />}
                    </> : <Input label="Withholding tax" value={withholding} type="number" min="0" step="0.01" required
                        onChange={(event) => setWithholding(event.target.value)} error={fieldError(error, 'withholding_tax')} />}
                    <Input label="Employee contributions" value={employeeContribution} type="number" min="0" step="0.01" required
                        onChange={(event) => setEmployeeContribution(event.target.value)} error={fieldError(error, 'employee_contribution')} />
                    <Input label="Employer contributions" value={employerContribution} type="number" min="0" step="0.01" required
                        onChange={(event) => setEmployerContribution(event.target.value)} error={fieldError(error, 'employer_contribution')} />
                    </>}
                    <div className="sm:col-span-3">
                        <Input label="Assessment reference" value={reference} maxLength={200} required
                            onChange={(event) => setReference(event.target.value)} error={fieldError(error, 'assessment_reference')} />
                    </div>
                </fieldset>
                <div className="flex flex-wrap justify-end gap-2">
                    <Button variant="secondary" disabled={busy} onClick={onClose}>Cancel</Button>
                    <Button type="submit" loading={busy} disabled={selected.length === 0 || !reference.trim() || (assessLumpSum && !taxTable)}>Create draft for approval</Button>
                </div>
            </form>
        </Modal>
    );
}

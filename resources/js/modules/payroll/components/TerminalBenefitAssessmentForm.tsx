/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { Input } from '@/shared/components/Input';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { calculateTerminalBenefitAssessment, createTerminalBenefit, searchTerminalBenefitEmployees } from '../payrollApi';
import type { TerminalBenefitAssessment, TerminalBenefitAssessmentInput, TerminalBenefitEmployee, TerminalBenefitRecord } from '../payrollTypes';

type AmountField = Exclude<keyof TerminalBenefitAssessmentInput, 'termination_date' | 'retention_date' | 'scheme_approval_reference'>;

const decimalPattern = '[0-9]{1,14}([.][0-9]{1,2})?';

const initialInput: TerminalBenefitAssessmentInput = {
    termination_date: '',
    retention_date: '',
    taxable_remuneration: '',
};

export function TerminalBenefitAssessmentForm({ onSaved }: { onSaved?: (benefit: TerminalBenefitRecord) => void }) {
    const [input, setInput] = useState(initialInput);
    const [employee, setEmployee] = useState<TerminalBenefitEmployee | null>(null);
    const [assessmentReference, setAssessmentReference] = useState('');
    const [nonCashReference, setNonCashReference] = useState('');
    const [result, setResult] = useState<TerminalBenefitAssessment | null>(null);
    const [error, setError] = useState<ApiError | null>(null);
    const [busy, setBusy] = useState(false);
    const resultHeading = useRef<HTMLHeadingElement>(null);
    const errorPanel = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (result) resultHeading.current?.focus();
        if (error) errorPanel.current?.focus();
    }, [error, result]);

    function change(field: keyof TerminalBenefitAssessmentInput, value: string) {
        setInput((current) => ({ ...current, [field]: value }));
        setError(null);
        setResult(null);
    }

    async function calculate(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setBusy(true);
        setError(null);
        setResult(null);
        try {
            setResult(await calculateTerminalBenefitAssessment(input));
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    async function save() {
        if (!onSaved || !employee || !result || !assessmentReference.trim()) return;
        setBusy(true);
        setError(null);
        try {
            onSaved(await createTerminalBenefit({
                ...input,
                employee_id: employee.id,
                assessment_reference: assessmentReference.trim(),
                non_cash_reference: nonCashReference.trim() || undefined,
            }));
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    function amount(field: AmountField, label: string, hint?: string, required = false) {
        return <Input name={field} label={label} hint={hint} required={required} placeholder="0.00"
            inputMode="decimal" pattern={decimalPattern} maxLength={17} value={input[field] ?? ''}
            error={fieldError(error, field)} onChange={(event) => change(field, event.target.value)} />;
    }

    const approvalRequired = /[1-9]/.test(input.approved_compensation ?? '');
    const nonCash = result !== null && result.non_cash_value !== '0.00';

    return (
            <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,3fr)_minmax(21rem,2fr)]">
                <form className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:p-6" onSubmit={calculate}>
                    {error && (
                        <div ref={errorPanel} tabIndex={-1}>
                            <ErrorAlert error={error} title="Unable to complete assessment" inline showToast={false} />
                        </div>
                    )}
                    <fieldset disabled={busy} className="min-w-0 space-y-5">
                        <legend className="sr-only">Terminal benefit assessment</legend>
                        <AssessmentFields title="Employment and payment">
                            {onSaved && <div className="sm:col-span-2">
                                <GenericLookupSelect label="Terminated employee" value={employee} search={searchTerminalBenefitEmployees}
                                    hint="Select an employee with a recorded last working day to save an assessment."
                                    formatLabel={(person) => `${person.display_name} (${person.employee_number})`}
                                    onChange={(person) => {
                                        setEmployee(person);
                                        setAssessmentReference('');
                                        setNonCashReference('');
                                        change('termination_date', person?.resigned_date ?? '');
                                    }} />
                            </div>}
                            <Input name="termination_date" label="Last day of employment" type="date" required
                                readOnly={employee !== null}
                                value={input.termination_date} error={fieldError(error, 'termination_date')}
                                onChange={(event) => change('termination_date', event.target.value)} />
                            <Input name="retention_date" label="Benefit or retention date" type="date" required
                                hint="Use the benefit date when no tax is retained."
                                min={input.termination_date || undefined} value={input.retention_date}
                                error={fieldError(error, 'retention_date')} onChange={(event) => change('retention_date', event.target.value)} />
                            <div className="sm:col-span-2">
                                {amount('taxable_remuneration', 'Taxable remuneration through termination',
                                    'Enter taxable remuneration paid or payable from 1 April through termination, excluding the benefits below. Enter 0 if none.', true)}
                            </div>
                        </AssessmentFields>
                        <AssessmentFields title="Concessionary benefits">
                            {amount('commuted_pension', 'Commuted pension')}
                            {amount('retiring_gratuity', 'Retiring gratuity')}
                            {amount('approved_compensation', 'Approved loss-of-employment compensation', 'The IRD must have approved the uniformly applicable scheme.')}
                            {approvalRequired && <Input name="scheme_approval_reference" label="IRD scheme approval reference" required maxLength={120}
                                value={input.scheme_approval_reference ?? ''} error={fieldError(error, 'scheme_approval_reference')}
                                onChange={(event) => change('scheme_approval_reference', event.target.value)} />}
                        </AssessmentFields>
                        <AssessmentFields title="Other terminal benefits">
                            {amount('unapproved_compensation', 'Unapproved loss-of-employment compensation')}
                            {amount('other_retirement_cash', 'Other taxable retirement payments')}
                            {amount('retirement_non_cash', 'Retirement non-cash benefits', 'Use market value on the benefit date.')}
                            {amount('exempt_cash', 'Exempt employer-paid cash', 'Include only amounts you have verified qualify for an exemption.')}
                        </AssessmentFields>
                        <p className="text-sm text-slate-600">Enter only this employer’s benefits. Payments from ETF or another payer require a separate review.</p>
                        <Button type="submit" disabled={busy}>{busy && !result ? 'Calculating…' : 'Calculate retention'}</Button>
                    </fieldset>
                </form>
                <section aria-labelledby="retention-heading" className="min-w-0 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:p-6">
                    <h2 id="retention-heading" tabIndex={-1} ref={resultHeading} className="text-lg font-semibold text-slate-900">Retention preview</h2>
                    <div className="mt-3">
                        {result ? <AssessmentResult result={result} /> : <p className="text-sm text-slate-600">Calculate to see estimated retention, remaining cash and the IRD direction deadline.</p>}
                    </div>
                    {onSaved && result && employee && <div className="mt-4 space-y-3 border-t border-slate-200 pt-4">
                        <Input name="assessment_reference" label="Reviewed award reference" required maxLength={120}
                            value={assessmentReference} error={fieldError(error, 'assessment_reference')} disabled={busy}
                            onChange={(event) => setAssessmentReference(event.target.value)} />
                        {nonCash && <Input name="non_cash_reference" label="Non-cash benefit or valuation reference" required maxLength={120}
                            value={nonCashReference} error={fieldError(error, 'non_cash_reference')} disabled={busy}
                            onChange={(event) => setNonCashReference(event.target.value)} />}
                        <Button type="button" onClick={() => void save()} loading={busy}
                            disabled={busy || !assessmentReference.trim() || (nonCash && !nonCashReference.trim())}>Save draft</Button>
                    </div>}
                </section>
            </div>
    );
}

function AssessmentFields({ title, children }: { title: string; children: ReactNode }) {
    return (
        <fieldset className="min-w-0 border-b border-slate-200 pb-4">
            <legend className="mb-3 text-base font-semibold text-slate-900">{title}</legend>
            <div className="grid gap-3 sm:grid-cols-2">{children}</div>
        </fieldset>
    );
}

export function AssessmentResult({ result, label = 'Estimated amount to retain', showDirectionGuidance = true, showFundingGuidance = true }: {
    result: TerminalBenefitAssessment;
    label?: string;
    showDirectionGuidance?: boolean;
    showFundingGuidance?: boolean;
}) {
    const money = (amount: string) => formatMoney(amount, result.currency);
    const rows = [
        ['Gross cash benefit', result.gross_cash],
        ['Exempt cash included', result.exempt_cash],
        ['Non-cash benefit value', result.non_cash_value],
        ['Concessionary retention', result.concessionary_retention],
        ['Standard retention', result.standard_retention],
    ].filter(([, value]) => value !== '0.00');
    if (result.gross_cash !== '0.00') rows.push(['Cash remaining', result.cash_after_retention]);

    return (
        <div className="space-y-4">
            <div className="rounded-lg bg-slate-50 p-3">
                <p className="text-sm font-medium text-slate-700">{label}</p>
                <p className="mt-1 break-words text-2xl font-semibold tabular-nums text-slate-900">{money(result.retention_total)}</p>
            </div>
            <dl className="divide-y divide-slate-100 text-sm">
                {rows.map(([label, value]) => (
                    <div key={label} className="flex flex-wrap justify-between gap-x-2 gap-y-1 py-2">
                        <dt className="text-slate-600">{label}</dt>
                        <dd className="break-words font-medium tabular-nums text-slate-900">{money(value)}</dd>
                    </div>
                ))}
            </dl>
            <details className="rounded-lg border border-slate-200 p-3 text-sm text-slate-700">
                <summary className="cursor-pointer rounded font-medium text-slate-900 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">Calculation details</summary>
                <dl className="mt-2 space-y-2">
                    <div>
                        <dt>Assessment year starts</dt>
                        <dd className="font-medium">{formatBusinessDate(result.assessment_year_start)}</dd>
                    </div>
                    <div>
                        <dt>Concessionary benefits above the threshold</dt>
                        <dd className="break-words font-medium tabular-nums">{money(result.concessionary_excess)}</dd>
                    </div>
                    <div>
                        <dt>Standard benefits included in the threshold test</dt>
                        <dd className="break-words font-medium tabular-nums">{money(result.standard_benefits)}</dd>
                    </div>
                    <div>
                        <dt>Taxable remuneration plus standard benefits</dt>
                        <dd className="break-words font-medium tabular-nums">{money(result.standard_threshold_base)}</dd>
                    </div>
                </dl>
            </details>
            {showFundingGuidance && result.retention_shortfall !== '0.00' && (
                <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950">
                    Taxable cash falls short by <strong>{money(result.retention_shortfall)}</strong>. Link the posted Finance receipts that cover this amount when you post the benefit.
                </p>
            )}
            {showDirectionGuidance && result.direction_deadline && (
                <div className="space-y-1 text-sm text-slate-700">
                    <p>IRD direction window ends <strong>{formatBusinessDate(result.direction_deadline)}</strong>.</p>
                    <p>Follow the written IRD direction. If the window expires without direction or advice, remit the retained amount to the IRD.</p>
                </div>
            )}
            <a href={result.source_url} target="_blank" rel="noreferrer" className="inline-flex rounded text-sm font-semibold text-blue-700 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">
                View the IRD Table 03 instructions
                <span className="sr-only"> (opens in a new tab)</span>
            </a>
        </div>
    );
}

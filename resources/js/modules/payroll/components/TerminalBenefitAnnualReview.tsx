/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useRef, useState, type ReactNode } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import type { PaginationMeta } from '@/shared/types/pagination';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { formatDecimalInputDisplay, sumDecimals } from '@/shared/utils/decimal';
import { formatMoney } from '@/shared/utils/formatMoney';
import { getTerminalBenefitReviewAssessments, getTerminalBenefitReviewMonths } from '../payrollApi';
import { terminalBenefitStatusLabels, type TerminalBenefitEmployerCoverage, type TerminalBenefitEmployerScope, type TerminalBenefitReviewAssessment, type TerminalBenefitReviewMonth, type TerminalBenefitScheduleCheck } from '../payrollTypes';
import { TerminalBenefitScheduleWorksheet } from './TerminalBenefitScheduleWorksheet';

const monthFields = {
    employee_cash: 'Cash paid to employees',
    non_cash: 'Posted non-cash value',
    retained: 'Tax retained',
    ird_payable: 'Tax made payable to IRD',
    ird_remitted: 'Remitted to IRD',
} as const;

const monthFormat = new Intl.DateTimeFormat('en', { month: 'long', year: 'numeric', timeZone: 'UTC' });

const resolutionMovementLabels = {
    direction: 'Direction posted',
    expiry: 'Expiry posted',
    reverse_resolution: 'Resolution reversed',
    reverse: 'Award or approval reversed',
} as const;

const checkMessages: Record<TerminalBenefitScheduleCheck, string> = {
    award_outside_year: 'Employment or award dates fall outside the selected year. Confirm the filing year.',
    remittance_outside_year: 'Tax was remitted outside the selected year.',
    split_remittance: 'Several remittance dates are recorded. Confirm how to complete the single payment date in Schedule 02.',
    direction_window: 'Check the Schedule 02 exclusion for tax liability that was unresolved after 90 days.',
    pending_direction: 'Retained tax has no recorded resolution.',
    award_cash_outstanding: 'Part of the cash award or employee release is still outstanding.',
    tax_outstanding: 'The full tax payable has yet to be remitted.',
    duplicate_pay_sheet: 'Another reviewed award for this employer uses the same pay-sheet serial.',
    duplicate_nic: 'Another reviewed award for this employer uses the same NIC.',
    duplicate_passport: 'Another reviewed award for this employer uses the same passport number.',
    duplicate_tin: 'Another reviewed award for this employer uses the same employee TIN.',
};

export function TerminalBenefitAnnualReview({ onClose, canDownload = false }: { onClose: () => void; canDownload?: boolean }) {
    const [year, setYear] = useState(() => businessDateInputValue() < '2026-04-01' ? 2025 : 2026);
    const [view, setView] = useState<'months' | 'assessments'>('months');
    const [page, setPage] = useState(1);
    const [employerAssessment, setEmployerAssessment] = useState<number>();
    const [reload, setReload] = useState(0);

    return (
        <Modal open title="Annual terminal benefit review" onClose={onClose} wide>
            <div className="min-w-0 space-y-4 p-3 sm:p-5">
                <p className="text-sm text-slate-700">Review recorded benefits and settlements across your authorized workspaces before preparing APIT Schedule 02.</p>
                <Select label="Year of assessment" value={year} onChange={(event) => { setYear(Number(event.target.value)); setPage(1); setEmployerAssessment(undefined); }}
                    options={[{ value: 2025, label: 'April 2025 to March 2026' }, { value: 2026, label: 'April 2026 to March 2027' }]} />
                <div role="group" aria-label="Annual review view" className="flex flex-wrap gap-2">
                    <Button size="sm" variant={view === 'months' ? 'primary' : 'secondary'} aria-pressed={view === 'months'}
                        onClick={() => setView('months')}>Monthly totals</Button>
                    <Button size="sm" variant={view === 'assessments' ? 'primary' : 'secondary'} aria-pressed={view === 'assessments'}
                        onClick={() => setView('assessments')}>Assessment evidence</Button>
                </div>
                <ReviewResults key={`${year}:${view}:${page}:${reload}:${employerAssessment}`} year={year} view={view} page={page}
                    employerAssessment={employerAssessment} onEmployerChange={(id) => { setEmployerAssessment(id); setPage(1); }}
                    onPageChange={setPage} onRetry={() => setReload((value) => value + 1)} canDownload={canDownload} />
                <a href="https://www.ird.gov.lk/en/Downloads/Other_PAYE_Doc/Asmt_APIT_Guide_2025_2026_E.pdf#page=3"
                    target="_blank" rel="noreferrer" className="inline-block text-sm font-medium text-blue-700 underline">
                    IRD Schedule 02 guidance for 2025/2026 <span className="sr-only">(opens in a new tab)</span>
                </a>
            </div>
        </Modal>
    );
}

function ReviewResults({ year, view, page, employerAssessment, onEmployerChange, onPageChange, onRetry, canDownload }: {
    year: number;
    view: 'months' | 'assessments';
    page: number;
    employerAssessment?: number;
    onEmployerChange: (id?: number) => void;
    onPageChange: (page: number) => void;
    onRetry: () => void;
    canDownload: boolean;
}) {
    const [months, setMonths] = useState<{ data: TerminalBenefitReviewMonth[]; coverage: TerminalBenefitEmployerScope | null } | null>(null);
    const [assessments, setAssessments] = useState<{ data: TerminalBenefitReviewAssessment[]; meta: PaginationMeta; coverage: TerminalBenefitEmployerCoverage | null } | null>(null);
    const [error, setError] = useState<ApiError | null>(null);

    useEffect(() => {
        const request = new AbortController();
        const load = view === 'months'
            ? getTerminalBenefitReviewMonths(year, request.signal, employerAssessment).then((data) => { if (!request.signal.aborted) setMonths(data); })
            : getTerminalBenefitReviewAssessments(year, page, request.signal, employerAssessment).then((data) => { if (!request.signal.aborted) setAssessments(data); });
        load.catch((failure: unknown) => { if (!request.signal.aborted) setError(toApiError(failure)); });
        return () => request.abort();
    }, [view, year, page, employerAssessment]);

    if (error) return <>
        <ErrorAlert error={error} title="Unable to load the annual review" inline showToast={false} />
        <Button variant="secondary" size="sm" onClick={onRetry}>Try again</Button>
        {employerAssessment !== undefined && <Button variant="secondary" size="sm" onClick={() => onEmployerChange()}>Clear employer filter</Button>}
    </>;
    if (!months && !assessments) return <p role="status" className="text-sm text-slate-700">Loading annual review…</p>;
    if (months) return <>
        {months.coverage && <EmployerCoverage coverage={months.coverage} clear={() => onEmployerChange()} />}
        <MonthlyTotals months={months.data} />
    </>;
    if (!assessments) return null;
    return (
        <section aria-label="Assessment evidence" className="space-y-3">
            <p className="text-sm text-slate-700">Assessments include employment endings, settlements, resolutions, and corrections with activity in the selected year. Balances show the latest recorded position.</p>
            {assessments.coverage && <EmployerCoverage coverage={assessments.coverage} duplicateAwards={assessments.coverage.awards_with_duplicate_fields} clear={() => onEmployerChange()}>
                {canDownload && employerAssessment !== undefined && !assessments.coverage.confirmed_awards_outside_access
                    && !assessments.coverage.awards_without_employer_review && assessments.coverage.awards_with_duplicate_fields === 0
                    && <TerminalBenefitScheduleWorksheet year={year} employerAssessment={employerAssessment} />}
            </EmployerCoverage>}
            {assessments.data.length === 0 && <p className="text-sm text-slate-700">No matching assessments were found in your authorized workspaces.</p>}
            {assessments.data.length > 0 && <ul className="divide-y divide-slate-200 rounded-lg border border-slate-200 px-3">
                {assessments.data.map((row) => (
                    <li key={row.id} className="space-y-2 py-3 text-sm">
                        <div>
                            <p className="break-words font-medium text-slate-900">{row.employee_name} · {row.employee_number}</p>
                            <p className="break-words text-slate-700">{row.workspace} · {row.reference} · Left {formatBusinessDate(row.termination_date)}</p>
                            <p className="text-slate-700">{terminalBenefitStatusLabels[row.status]}
                                {row.direction_late ? ' · Direction received after deadline' : row.resolution_action === 'expiry' ? ' · Direction window expired' : ''}
                            </p>
                            {row.employer ? <p className="break-words text-slate-700">{row.employer.legal_name} · TIN ending {row.employer.tin_ending}</p>
                                : ['posted', 'resolved'].includes(row.status) && <p className="text-amber-900">Paying employer evidence missing</p>}
                            {row.schedule_employee_evidence === 'current' && <p className="text-slate-700">Schedule 02 employee evidence reviewed</p>}
                            {row.schedule_employee_evidence === 'missing' && <p className="text-amber-900">Schedule 02 employee evidence missing</p>}
                            {row.schedule_employee_evidence === 'stale' && <p className="text-amber-900">Schedule 02 employee evidence needs a fresh review</p>}
                        </div>
                        <dl className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                            <ReviewAmount label="Assessed cash award" value={row.gross_cash} />
                            <ReviewAmount label="Assessed tax retention" value={row.assessed_retention} />
                            <ReviewAmount label="Employee cash paid" value={row.employee_cash_paid} />
                            <ReviewAmount label="Employee cash outstanding" value={row.employee_cash_due} />
                            {row.ird_payable !== null && <ReviewAmount label="IRD payable from resolution" value={row.ird_payable} />}
                            <ReviewAmount label="IRD remitted" value={row.ird_remitted} />
                            {row.non_cash !== '0.00' && <ReviewAmount label="Assessed non-cash value" value={row.non_cash} />}
                        </dl>
                        {row.resolution_reference && <p className="break-words text-slate-700">Resolution evidence {row.resolution_reference}
                            {row.direction_received_date && ` · Direction received ${formatBusinessDate(row.direction_received_date)}`}</p>}
                        {row.resolution_action === 'direction' && (row.direction_issued_date
                            ? <p className="text-slate-700">Direction issued {formatBusinessDate(row.direction_issued_date)}</p>
                            : <p className="font-medium text-amber-900">Direction issue date missing</p>)}
                        {row.status === 'posted' && row.direction_deadline && <p className="text-slate-700">
                            Direction deadline {formatBusinessDate(row.direction_deadline)}.
                        </p>}
                        {row.award_payment_dates.length > 0 && <p className="break-words text-slate-700">Award paid {row.award_payment_dates.map((date) => formatBusinessDate(date)).join(', ')}</p>}
                        {row.employee_release_dates.length > 0 && <p className="break-words text-slate-700">Retention paid back {row.employee_release_dates.map((date) => formatBusinessDate(date)).join(', ')}</p>}
                        {row.remittance_dates.length > 0 && <p className="break-words text-slate-700">Tax remitted {row.remittance_dates.map((date) => formatBusinessDate(date)).join(', ')}</p>}
                        {row.resolution_movements.length > 0 && <p className="break-words text-slate-700">
                            {row.resolution_movements.map(({ action, date }) => `${resolutionMovementLabels[action]} ${formatBusinessDate(date)}`).join(' · ')}
                        </p>}
                        {row.schedule_checks.length > 0 && <ul className="list-disc space-y-1 pl-5 text-amber-900" aria-label="Schedule 02 checks">
                            {row.schedule_checks.map((issue) => <li key={issue}>{checkMessages[issue]}</li>)}
                        </ul>}
                        {row.employer && !assessments.coverage && <Button size="sm" variant="secondary" onClick={() => onEmployerChange(row.id)}
                            aria-label={`Review this employer for ${row.reference}`}>Review this employer</Button>}
                    </li>
                ))}
            </ul>}
            <Pagination meta={assessments.meta} onPageChange={onPageChange} />
        </section>
    );
}

function EmployerCoverage({ coverage, clear, duplicateAwards = 0, children }: {
    coverage: TerminalBenefitEmployerScope; clear: () => void; duplicateAwards?: number; children?: ReactNode;
}) {
    const heading = useRef<HTMLHeadingElement>(null);
    useEffect(() => { heading.current?.focus(); }, []);
    return <div className="space-y-2 rounded-lg border border-slate-200 p-3 text-sm">
        <div className="flex flex-wrap items-start justify-between gap-2">
            <h3 ref={heading} tabIndex={-1} className="min-w-0 break-words font-medium">{coverage.legal_name} · TIN ending {coverage.tin_ending}</h3>
            <Button size="sm" variant="secondary" onClick={clear}>Clear employer filter</Button>
        </div>
        {coverage.confirmed_awards_outside_access && <p className="text-amber-900">This employer has verified awards in workspaces outside your access.</p>}
        {coverage.awards_without_employer_review && <p className="text-amber-900">Some awards in the tenant still need employer review and may affect branch coverage.</p>}
        {duplicateAwards > 0 && <p className="text-amber-900">{duplicateAwards} accessible awards contain duplicate Schedule 02 fields.</p>}
        {children ?? <p className="text-slate-700">Reconcile the results with the legal employer’s full branch records before filing.</p>}
    </div>;
}

function MonthlyTotals({ months }: { months: TerminalBenefitReviewMonth[] }) {
    const [selectedMonth, setSelectedMonth] = useState('');
    const fields = Object.keys(monthFields) as (keyof typeof monthFields)[];
    const total = (field: Exclude<keyof TerminalBenefitReviewMonth, 'month'>) => sumDecimals(months.map((month) => month[field]));
    const selected = months.find((month) => month.month === selectedMonth);
    return (
        <section aria-label="Monthly totals" className="space-y-2">
            <p className="text-sm text-slate-700">These are recorded movements in LKR. The IRD payable is based on the resolution date. Reversals reduce the totals in the month they occurred.</p>
            <section aria-label="Review one month" className="space-y-3 md:hidden">
                <Select label="Month to review" value={selectedMonth} onChange={(event) => setSelectedMonth(event.target.value)}
                    options={[{ value: '', label: 'Year total' }, ...months.map(({ month }) => ({ value: month, label: monthlyLabel(month) }))]} />
                <dl className="divide-y divide-slate-100 rounded-lg border border-slate-200 px-3 text-sm">
                    {fields.map((field) => <div key={field} className="flex flex-wrap justify-between gap-x-3 gap-y-1 py-2.5">
                        <dt className="text-slate-700">{monthFields[field]}</dt>
                        <dd className="ml-auto min-w-0 break-words text-right font-medium tabular-nums text-slate-900">
                            {formatMoney(selected?.[field] ?? total(field), 'LKR')}
                            {field === 'employee_cash' && <RetentionReturned amount={selected?.employee_release ?? total('employee_release')} />}
                        </dd>
                    </div>)}
                </dl>
            </section>
            <div className="hidden overflow-x-auto rounded-lg border border-slate-200 md:block" role="region" aria-label="Monthly terminal benefit totals" tabIndex={0}>
                <table className="w-full border-collapse text-sm">
                    <caption className="sr-only">Terminal benefit movements by month</caption>
                    <thead className="bg-slate-50 text-slate-700">
                        <tr><th scope="col" className="sticky left-0 z-10 border-r border-slate-200 bg-slate-50 p-2 text-left">Month</th>
                            {Object.values(monthFields).map((label) => <th key={label} scope="col" className="p-2 text-right">{label}</th>)}</tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 text-slate-900">
                        {months.map((row) => <tr key={row.month}>
                            <th scope="row" className="sticky left-0 z-10 whitespace-nowrap border-r border-slate-200 bg-white p-2 text-left font-medium">{monthlyLabel(row.month)}</th>
                            {fields.map((field) => <MonthlyAmount key={field} value={row[field]}
                                retentionReturned={field === 'employee_cash' ? row.employee_release : undefined} />)}
                        </tr>)}
                    </tbody>
                    <tfoot className="border-t border-slate-200 bg-slate-50 font-semibold text-slate-900">
                        <tr><th scope="row" className="sticky left-0 z-10 border-r border-slate-200 bg-slate-50 p-2 text-left">Year total</th>
                            {fields.map((field) => <MonthlyAmount key={field} value={total(field)}
                                retentionReturned={field === 'employee_cash' ? total('employee_release') : undefined} />)}
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    );
}

function monthlyLabel(month: string): string {
    return monthFormat.format(new Date(`${month}-01T00:00:00Z`));
}

function MonthlyAmount({ value, retentionReturned }: { value: string; retentionReturned?: string }) {
    return <td className="whitespace-nowrap p-2 text-right tabular-nums">
        {formatMoney(value, 'LKR')}
        {retentionReturned && <RetentionReturned amount={retentionReturned} />}
    </td>;
}

function RetentionReturned({ amount }: { amount: string }) {
    return formatDecimalInputDisplay(amount) === '0.00' ? null : <span className="block text-xs font-normal text-slate-700">
        Retention returned {formatMoney(amount, 'LKR')}
    </span>;
}

function ReviewAmount({ label, value }: { label: string; value: string }) {
    return <div className="min-w-0"><dt className="text-slate-700">{label}</dt>
        <dd className="break-words font-medium tabular-nums text-slate-900">{formatMoney(value, 'LKR')}</dd>
    </div>;
}

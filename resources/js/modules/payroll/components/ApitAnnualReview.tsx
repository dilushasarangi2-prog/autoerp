import { useEffect, useRef, useState } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { exportReportBlob } from '@/shared/utils/reportExport';
import { getApitAnnualReview } from '../payrollApi';
import type { ApitAnnualCheck, ApitAnnualEmployee, ApitAnnualSchedule } from '../payrollTypes';
import { ApitAnnualExternalRegister } from './ApitAnnualExternalRegister';
import { ApitStatementTotals } from './ApitStatementTotals';

const scheduleLabels: Record<ApitAnnualSchedule, string> = {
    schedule_01: 'Schedule 01',
    schedule_03_candidate: 'Schedule 03 threshold candidate',
    review: 'Schedule needs review',
};

const checkLabels: Record<ApitAnnualCheck, string> = {
    employment_classification: 'Review the primary or secondary employment dates in the APIT certificate review.',
    pay_sheet_serial: 'Confirm one pay-sheet serial for this employee at this employer.',
    tax_identity: 'Review the employee’s tax identity in HR.',
    employee_tin: 'Verify the employee TIN for this schedule and assessment year.',
    payment_evidence: 'Reconcile the paid payslip items with their withholding evidence and posted LKR journal.',
    external_payroll: 'Recheck the external payroll register or the payslip that used the earlier withholding balance.',
    external_payroll_overlap: 'Check the earlier payout dates against posted payslips and other payroll registers for this employer.',
    zero_tax_review: 'Verify why no APIT was deducted and which schedule applies.',
    duplicate_serial: 'Another employee at this employer uses the same pay-sheet serial.',
    duplicate_identity: 'Another employee at this employer uses the same identity document number.',
    duplicate_tin: 'Another employee at this employer uses the same TIN.',
    filing_particulars: 'Review the annual filing particulars in the APIT certificate review for every paying workspace.',
    filing_branch_conflict: 'Use the same employer service dates and filing particulars in every paying workspace.',
    filing_service_dates: 'Check that the employer service dates cover the recorded service in this assessment year.',
    filing_serial_format: 'Use a plain-text pay-sheet serial of up to 10 characters.',
    filing_amounts: 'Reconcile the annual amounts. The IRD worksheet requires nonnegative values.',
    filing_address: 'Record the verified address for Schedule 03.',
    filing_threshold: 'Confirm the Schedule 03 threshold review in the annual filing particulars.',
    filing_threshold_basis: 'Record the applicable Schedule 03 basis in Employment evidence. Update earlier reviews if the payroll totals or last payout changed.',
};

export function ApitAnnualReview({ reviewPath, canDownload, canManageExternal, fromEmployerReview = false, onClose, onBack, onPrepareCertificate }: {
    reviewPath: string; canDownload: boolean; canManageExternal: boolean; onClose: () => void; onBack?: () => void;
    fromEmployerReview?: boolean;
    onPrepareCertificate?: (employee: { id: number; name: string }) => void;
}) {
    const [page, setPage] = useState(1);
    const [editingRegister, setEditingRegister] = useState<{ employee?: EmployeeIdentity }>();
    const [statementOpen, setStatementOpen] = useState(false);
    const statementButton = useRef<HTMLButtonElement>(null);
    const returnToStatementButton = useRef(false);
    const registerButton = useRef<HTMLButtonElement>(null);
    const registerReturnFocus = useRef<{ employeeId?: number }>(null);
    const reviewBody = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (!editingRegister && registerReturnFocus.current) {
            const { employeeId } = registerReturnFocus.current;
            const button = employeeId === undefined ? undefined
                : reviewBody.current?.querySelector<HTMLButtonElement>(`[data-register-employee-id="${employeeId}"]`);
            (button ?? registerButton.current)?.focus();
            registerReturnFocus.current = null;
        }
    }, [editingRegister]);
    useEffect(() => {
        if (!statementOpen && returnToStatementButton.current) {
            statementButton.current?.focus();
            returnToStatementButton.current = false;
        }
    }, [statementOpen]);
    const report = useApi((signal) => getApitAnnualReview(reviewPath, page, signal), [reviewPath, page], true, false);
    const review = report.error ? null : report.data;
    const coverageIssue = review && (review.coverage.confirmed_payroll_outside_access
        || review.coverage.unverified_payroll_outside_access || review.coverage.unverified_visible_payments > 0 || review.coverage.external_register_outside_access);

    return <Modal open title="Annual APIT review" onClose={onClose} wide stickyHeader>
        <div ref={reviewBody} className="min-w-0 space-y-4">
            {onBack && !editingRegister && !statementOpen && <Button size="sm" variant="secondary" onClick={onBack}>Back to annual employers</Button>}
            {report.error && <div className="space-y-2">
                <ErrorAlert error={report.error} title="Unable to open annual APIT review" inline showToast={false} />
                <Button size="sm" variant="secondary" onClick={report.reload}>Try again</Button>
            </div>}
            {report.loading && <p role="status" className="text-sm text-slate-700">Loading annual payroll evidence…</p>}
            {review && <>
                <div className="space-y-1 text-sm text-slate-700">
                    <h2 className="break-words font-semibold text-slate-900">{review.employer_name} · TIN ending {review.employer_tin_ending}</h2>
                    <p>{formatBusinessDate(review.assessment_start)} to {formatBusinessDate(review.assessment_end)}</p>
                    {!editingRegister && !statementOpen && <p>Reconcile this employer’s posted payroll and external registers before preparing Schedules 01 and 03.</p>}
                </div>
                {statementOpen ? <ApitStatementTotals reviewPath={reviewPath} canDownload={canDownload} fromEmployerReview={fromEmployerReview} onBack={() => {
                    returnToStatementButton.current = true;
                    setStatementOpen(false);
                }} /> : editingRegister ? <ApitAnnualExternalRegister reviewPath={reviewPath} initialEmployee={editingRegister.employee} onBack={() => {
                    setEditingRegister(undefined);
                    report.reload();
                }} /> : <>
                <div className="flex flex-wrap gap-2">
                    <Button ref={statementButton} size="sm" variant="secondary" onClick={() => setStatementOpen(true)}>Statement totals</Button>
                    {canManageExternal && <Button ref={registerButton} size="sm" variant="secondary" onClick={() => {
                        registerReturnFocus.current = {};
                        setEditingRegister({});
                    }}>Review external payroll</Button>}
                </div>
                {coverageIssue && <section aria-label="Payroll coverage" className="space-y-1 rounded-lg bg-amber-50 p-3 text-sm text-amber-950">
                    {review.coverage.confirmed_payroll_outside_access && <p>This employer has paid payroll in a workspace outside your access.</p>}
                    {review.coverage.unverified_payroll_outside_access && <p>Some paid payroll outside your access still needs an employer review.</p>}
                    {review.coverage.unverified_visible_payments > 0 && <p>Paid payslips still need an employer review in your accessible workspaces. Their amounts are excluded.</p>}
                    {review.coverage.external_register_outside_access && <p>This employer has an external payroll register in a workspace outside your access.</p>}
                </section>}
                <section aria-label="Reconciled paid payroll totals" className="space-y-2">
                    <h3 className="text-sm font-semibold text-slate-900">Reconciled paid payroll totals</h3>
                    <dl className="grid gap-3 rounded-lg border border-slate-200 p-3 sm:grid-cols-2">
                        <Amount label="Taxable remuneration" value={review.totals.gross_taxable_remuneration} />
                        <Amount label="Primary employment APIT" value={review.totals.primary} />
                        <Amount label="Secondary employment APIT" value={review.totals.secondary} />
                        <Amount label="APIT awaiting employment classification" value={review.totals.unclassified} />
                    </dl>
                    {review.unreconciled_employees > 0 && <p className="text-sm text-amber-950">Some employee amounts are excluded until their payment evidence reconciles.</p>}
                    <p className="text-sm text-slate-700">{review.schedule_counts.schedule_01} with APIT · {review.schedule_counts.schedule_03_candidate} threshold {review.schedule_counts.schedule_03_candidate === 1 ? 'candidate' : 'candidates'} · {review.schedule_counts.review} need schedule review</p>
                </section>
                {canDownload && review.worksheets_supported && !coverageIssue && <AnnualWorksheets reviewPath={reviewPath}
                    hasSchedule01={review.schedule_counts.schedule_01 > 0} hasSchedule03={review.schedule_counts.schedule_03_candidate > 0} />}
                {review.employees.data.length > 0
                    ? <ul aria-label="Employees in annual review" className="divide-y divide-slate-200 rounded-lg border border-slate-200 px-3">
                        {review.employees.data.map((employee) => {
                            const id = employee.workspace_register_employee_id;
                            return <AnnualEmployee key={employee.employee_number} employee={employee}
                                prepareCertificate={id !== undefined && onPrepareCertificate ? () => onPrepareCertificate({ id, name: employee.employee_name }) : undefined}
                                openRegister={canManageExternal && id !== undefined ? () => {
                                    registerReturnFocus.current = { employeeId: id };
                                    setEditingRegister({ employee: { id, display_name: employee.employee_name, employee_number: employee.employee_number } });
                                } : undefined} />;
                        })}
                    </ul>
                    : <p className="text-sm text-slate-700">No reviewed payroll was found for this employer and assessment year.</p>}
                <Pagination meta={review.employees} disabled={report.loading} onPageChange={setPage} />
                </>}
            </>}
        </div>
    </Modal>;
}

function AnnualWorksheets({ reviewPath, hasSchedule01, hasSchedule03 }: { reviewPath: string; hasSchedule01: boolean; hasSchedule03: boolean }) {
    const [confirmed, setConfirmed] = useState(false);
    const [pending, setPending] = useState<'01' | '03' | null>(null);
    const [error, setError] = useState<ApiError>();

    async function download(schedule: '01' | '03') {
        if (!confirmed || pending) return;
        setPending(schedule);
        setError(undefined);
        try {
            await exportReportBlob({
                url: reviewPath + '/worksheet',
                params: { schedule, reconciled: 1 },
                format: 'csv',
            });
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setPending(null);
        }
    }

    return <section aria-label="Annual APIT worksheets" className="space-y-2 rounded-lg border border-slate-200 p-3 text-sm">
        <h3 className="font-semibold text-slate-900">Download worksheets</h3>
        <p className="text-slate-700">These CSV files contain private employee data. Import the data into the current IRD workbook with serials and tax identifiers as text, then validate the filing file with the IRD verifier.</p>
        <label className="flex min-h-6 items-start gap-2">
            <input type="checkbox" className="mt-0.5 size-4 shrink-0" checked={confirmed} disabled={pending !== null}
                onChange={(event) => setConfirmed(event.target.checked)} />
            I reconciled the worksheet population and amounts with all branches and payroll outside AutoERP for this employer.
        </label>
        <div className="flex flex-wrap gap-2">
            <Button size="sm" variant="secondary" loading={pending === '01'}
                disabled={!confirmed || !hasSchedule01 || pending !== null} onClick={() => void download('01')}>Download Schedule 01</Button>
            <Button size="sm" variant="secondary" loading={pending === '03'}
                disabled={!confirmed || !hasSchedule03 || pending !== null} onClick={() => void download('03')}>Download Schedule 03</Button>
        </div>
        {error && <ErrorAlert error={error} title="Unable to download the APIT worksheet" inline showToast={false} />}
    </section>;
}

function AnnualEmployee({ employee, openRegister, prepareCertificate }: {
    employee: ApitAnnualEmployee; openRegister?: () => void; prepareCertificate?: () => void;
}) {
    const { amounts, tax } = employee;
    return <li className="space-y-2 py-3 text-sm">
        <div className="space-y-1 break-words">
            <h3 className="font-medium text-slate-900">{employee.employee_name} · {employee.employee_number}</h3>
            <p className="text-slate-700">{scheduleLabels[employee.schedule]} · {employee.payment_count} {employee.payment_count === 1 ? 'paid payslip' : 'paid payslips'}</p>
            {!!employee.external_payment_count && <p className="text-slate-700">{employee.external_payment_count} reconciled earlier {employee.external_payment_count === 1 ? 'payout' : 'payouts'}</p>}
            {employee.workspaces.length > 0 && <p className="text-slate-700">{employee.workspaces.join(' · ')}</p>}
        </div>
        {amounts && tax && <dl className="grid gap-2 sm:grid-cols-3">
            <Amount label="Taxable cash" value={amounts.taxable_cash} />
            <Amount label="Taxable non-cash benefits" value={amounts.taxable_non_cash} />
            <Amount label="Exempt or excluded income" value={amounts.excluded_benefits} />
            <Amount label="Primary employment APIT" value={tax.primary} />
            <Amount label="Secondary employment APIT" value={tax.secondary} />
            <Amount label="Unclassified APIT" value={tax.unclassified} />
            {amounts.tax_on_tax !== '0.000000' && <Amount label="APIT paid by employer" value={amounts.tax_on_tax} />}
        </dl>}
        {employee.checks.length > 0 && <ul aria-label="Checks to resolve" className="list-disc space-y-1 pl-5 text-amber-950">
            {employee.checks.map((check) => <li key={check}>{checkLabels[check]}</li>)}
        </ul>}
        {employee.schedule_03_context && employee.checks.includes('filing_threshold_basis') && <dl className="grid gap-2 sm:grid-cols-3">
            <div><dt>This employer’s annual gross</dt><dd className="font-medium">{formatMoney(employee.schedule_03_context.employer_gross, 'LKR', 6)}</dd></div>
            {employee.schedule_03_context.basis === 'combined_monthly' && <div>
                <dt>This employer’s highest monthly gross</dt><dd className="font-medium">{formatMoney(employee.schedule_03_context.employer_peak, 'LKR', 6)}</dd>
            </div>}
            <div><dt>Last employer payout</dt><dd className="font-medium">{formatBusinessDate(employee.schedule_03_context.payout_through)}</dd></div>
        </dl>}
        {(openRegister || prepareCertificate) && <div className="flex flex-wrap gap-2">
            {openRegister && <Button size="sm" variant="secondary" onClick={openRegister} data-register-employee-id={employee.workspace_register_employee_id}
                aria-label={`Review external payroll for ${employee.employee_name}`}>Review register</Button>}
            {prepareCertificate && <Button size="sm" variant="secondary" onClick={prepareCertificate}
                aria-label={`Prepare T-10 for ${employee.employee_name}`}>Prepare T-10</Button>}
        </div>}
    </li>;
}

function Amount({ label, value }: { label: string; value: string }) {
    return <div className="min-w-0 text-sm">
        <dt className="text-slate-700">{label}</dt>
        <dd className="break-words font-medium tabular-nums text-slate-900">{formatMoney(value, 'LKR')}</dd>
    </div>;
}

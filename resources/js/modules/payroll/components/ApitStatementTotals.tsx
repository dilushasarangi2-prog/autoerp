import { useEffect, useRef, useState } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { formatMoney } from '@/shared/utils/formatMoney';
import { exportReportBlob } from '@/shared/utils/reportExport';
import { getApitStatement } from '../payrollApi';
import type { ApitStatementAnnualRow } from '../payrollTypes';
import { ApitPaymentReconciliation } from './ApitPaymentReconciliation';

const annualLabels = [
    { code: 'A', label: 'No APIT deducted' },
    { code: 'B', label: 'Primary employment' },
    { code: 'C', label: 'Secondary employment' },
    { code: 'D', label: 'Regular payroll total' },
    { code: 'E', label: 'Terminal benefits' },
    { code: 'F', label: 'Statement total' },
] as const;

const monthLabel = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' });

export function ApitStatementTotals({ reviewPath, canDownload, fromEmployerReview, onBack }: {
    reviewPath: string; canDownload: boolean; fromEmployerReview: boolean; onBack: () => void;
}) {
    const report = useApi((signal) => getApitStatement(reviewPath, signal), [reviewPath], true, false);
    const [month, setMonth] = useState('');
    const [verified, setVerified] = useState(false);
    const [downloading, setDownloading] = useState(false);
    const [downloadError, setDownloadError] = useState<ApiError>();
    const back = useRef<HTMLButtonElement>(null);
    useEffect(() => { back.current?.focus(); }, []);

    const statement = report.error ? null : report.data;
    const monthly = statement?.months.find((entry) => entry.month === month) ?? statement?.monthly_total;
    const terminal = statement?.terminal;
    const terminalMonth = terminal?.months.find((entry) => entry.month === month) ?? terminal?.monthly_total;
    const payment = statement?.payment_reviews?.[month];
    const reviewedMonths = Object.values(statement?.payment_reviews ?? {}).filter((entry) => entry.status === 'verified').length;
    const terminalReview = terminal && (terminal.award_coverage_issue || terminal.unresolved_awards > 0 || terminal.awards_without_one_cash_month > 0);
    const payrollReview = statement && (statement.payroll_coverage_issue || statement.unresolved_employees > 0 || statement.mixed_employment_employees > 0);
    const ready = statement?.worksheets_supported && !payrollReview && !terminalReview;

    async function download() {
        if (!ready || !verified || downloading) return;
        setDownloading(true);
        setDownloadError(undefined);
        try {
            await exportReportBlob({
                url: reviewPath + '/statement/worksheet',
                params: { reconciled: 1 },
                format: 'csv',
            });
        } catch (failure: unknown) {
            setDownloadError(toApiError(failure));
        } finally {
            setDownloading(false);
        }
    }

    return <section className="min-w-0 space-y-4 text-sm" aria-label="APIT statement totals">
        <Button ref={back} size="sm" variant="secondary" onClick={onBack}>Back to annual payroll</Button>
        {report.loading && <p role="status">Loading statement totals…</p>}
        {report.error && <div className="space-y-2">
            <ErrorAlert error={report.error} title="Unable to load statement totals" inline showToast={false} />
            <Button size="sm" variant="secondary" onClick={report.reload}>Try again</Button>
        </div>}
        {statement && monthly && <>
            {(payrollReview || terminalReview) &&
                <div className="space-y-1 rounded-lg bg-amber-50 p-3 text-amber-950">
                    <p className="font-medium">These statement totals are incomplete.</p>
                    {statement.payroll_coverage_issue && <p>Resolve the payroll coverage notices in the annual review.</p>}
                    {statement.unresolved_employees > 0 && <p>Employees with unresolved annual checks excluded from the totals · {statement.unresolved_employees}</p>}
                    {statement.mixed_employment_employees > 0 && <p>Employees with mixed employment categories awaiting filing review · {statement.mixed_employment_employees}</p>}
                    {terminalReview && <p>Open <strong>Annual review</strong> in Terminal benefits to reconcile Schedule 02 evidence for this employer.</p>}
                    {terminal?.award_coverage_issue && <p>Some awards have an unverified employer or are in workspaces outside your access.</p>}
                    {!!terminal?.unresolved_awards && <p>Terminal awards with outstanding Schedule 02 checks · {terminal.unresolved_awards}</p>}
                    {!!terminal?.awards_without_one_cash_month && <p>Terminal cash awards needing payment-month review · {terminal.awards_without_one_cash_month}</p>}
                </div>}
            <section className="space-y-2" aria-labelledby="apit-period-totals">
                <h3 className="font-semibold text-slate-900" id="apit-period-totals">Monthly totals · Part II</h3>
                <Select label="Month to review" value={month} onChange={(event) => setMonth(event.target.value)}
                    options={[{ value: '', label: 'Assessment year total' }, ...statement.months.map((entry) => ({
                        value: entry.month, label: monthLabel.format(new Date(`${entry.month}-01T00:00:00Z`)),
                    }))]} />
                <div className={terminalMonth ? 'grid gap-3 md:grid-cols-2' : undefined}>
                    <section className="space-y-2 rounded-lg border border-slate-200 p-3" aria-label="Regular payroll">
                        {terminalMonth && <h4 className="font-medium">Regular payroll</h4>}
                        <dl className="grid gap-3 sm:grid-cols-2">
                            <Amount label="A · Excluded remuneration" value={monthly.excluded} />
                            <Amount label="B · Gross taxable remuneration" value={monthly.gross} />
                            <Amount label="C · APIT deducted" value={monthly.tax_deducted} />
                            <Amount label="D · Matched remittances" value={statement.remittance_coverage_issue ? null : monthly.recorded_remittance} />
                        </dl>
                    </section>
                    {terminalMonth && <section className="space-y-2 rounded-lg border border-slate-200 p-3" aria-label="Terminal benefits">
                        <h4 className="font-medium">Terminal benefits</h4>
                        <dl className="grid gap-3 sm:grid-cols-2">
                            <Amount label="E · Gross benefits" value={terminalMonth.gross} />
                            <Amount label="F · APIT deducted" value={terminalMonth.tax_deducted} />
                            <Amount label="G · Matched remittances" value={terminal?.remittance_coverage_issue ? null : terminalMonth.recorded_remittance} />
                        </dl>
                    </section>}
                </div>
                {(statement.remittance_coverage_issue || terminal?.remittance_coverage_issue) && <p className="rounded-lg bg-amber-50 p-3 text-amber-950">
                    Review remittances with an unverified payer or a paying workspace outside your access before using the matched amounts.
                </p>}
                <p className="text-slate-700">For {terminal ? 'columns D and G' : 'column D'}, reconcile actual payments by remittance month against the IRD records, including payments outside AutoERP.</p>
                {payment ? <ApitPaymentReconciliation key={month} reviewPath={reviewPath} month={month} comparison={payment}
                    fromEmployerReview={fromEmployerReview} canManage={canDownload} refreshing={report.loading} onReload={report.reload} />
                    : statement.verified_payments_total ? <dl aria-label="Verified IRD payments for the assessment year" className="grid gap-2 rounded-lg border border-slate-200 p-3 sm:grid-cols-2">
                        <Amount label="D · Verified regular payments" value={statement.verified_payments_total.regular} />
                        <Amount label="G · Verified terminal payments" value={statement.verified_payments_total.terminal} />
                    </dl> : statement.payment_reviews && <p className="text-slate-700">IRD payments verified for {reviewedMonths} of {statement.months.length} months. Select a month to review its payments.</p>}
            </section>
            <section className="space-y-2" aria-labelledby="apit-year-totals">
                <h3 className="font-semibold text-slate-900" id="apit-year-totals">{terminal ? 'Annual totals' : 'Regular payroll totals'} · Part I</h3>
                <ul className="divide-y divide-slate-200 rounded-lg border border-slate-200 px-3">
                    {annualLabels.map(({ code, label }) => {
                        const row = statement.annual[code];
                        return row && <li key={code} className="space-y-2 py-3">
                            <h4 className="font-medium">{code} · {label}</h4>
                            <AnnualAmounts row={row} grossLabel={code === 'E' || code === 'F' ? 'Gross remuneration' : undefined} />
                        </li>;
                    })}
                </ul>
                {statement.primary_bands ? <details className="rounded-lg border border-slate-200 p-3">
                    <summary className="cursor-pointer font-medium">Primary employment bands</summary>
                    <ol className="mt-2 divide-y divide-slate-200">
                        {statement.primary_bands.map((band, index, bands) => {
                            const lower = bands[index - 1]?.upper_limit;
                            const upper = band.upper_limit ? formatMoney(band.upper_limit, 'LKR') : null;
                            return <li key={band.upper_limit ?? 'open'} className="space-y-2 py-3">
                                <p className="font-medium">{lower ? `Over ${formatMoney(lower, 'LKR')}${upper ? ` through ${upper}` : ''}` : `Up to ${upper}`}</p>
                                <AnnualAmounts row={band} />
                            </li>;
                        })}
                    </ol>
                </details> : <p className="text-slate-700">Check the published primary employment bands for this assessment year.</p>}
            </section>
            {canDownload && ready && <div className="space-y-2">
                <label className="flex min-h-6 items-start gap-2">
                    <input type="checkbox" className="mt-0.5 size-4 shrink-0" checked={verified} disabled={downloading}
                        onChange={(event) => setVerified(event.target.checked)} />
                    I reconciled {terminal ? 'regular payroll and terminal benefits' : 'regular payroll'} for all branches of this employer, including external records.
                </label>
                <Button size="sm" variant="secondary" disabled={!verified} loading={downloading} onClick={() => void download()}>Download reconciliation CSV</Button>
                {downloadError && <ErrorAlert error={downloadError} title="Unable to download payroll totals" inline showToast={false} />}
            </div>}
        </>}
    </section>;
}

function Amount({ label, value }: { label: string; value: string | null }) {
    return <div className="min-w-0">
        <dt className="text-slate-700">{label}</dt>
        <dd className="break-words font-medium tabular-nums">{value === null ? 'Needs review' : formatMoney(value, 'LKR')}</dd>
    </div>;
}

function AnnualAmounts({ row, grossLabel = 'Gross taxable remuneration' }: { row: ApitStatementAnnualRow; grossLabel?: string }) {
    return <dl className="grid gap-2 sm:grid-cols-3">
        {row.employee_count !== null && <div><dt className="text-slate-700">Employees</dt><dd className="font-medium tabular-nums">{row.employee_count}</dd></div>}
        <Amount label={grossLabel} value={row.gross} />
        <Amount label="APIT deducted" value={row.tax_deducted} />
    </dl>;
}

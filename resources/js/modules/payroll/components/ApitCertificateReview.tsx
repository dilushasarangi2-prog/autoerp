/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useRef, useState } from 'react';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { apitCertificateReviewPath, getApitCertificateReview } from '../payrollApi';
import { APIT_CERTIFICATE_AMOUNT_LABELS, APIT_EMPLOYMENT_LABELS, ApitEmployerScope, type ApitCertificateAmounts } from '../payrollTypes';
import { ApitCertificateEmployerEvidence } from './ApitCertificateEmployerEvidence';
import { ApitCertificateEmploymentEvidence } from './ApitCertificateEmploymentEvidence';
import { ApitCertificateIssuance } from './ApitCertificateIssuance';

const money = (amount: string) => formatMoney(amount, 'LKR');

export function ApitCertificateReview({ payslipId, canManageEvidence, canConfirmEmployer, canIssue, onClose }: {
    payslipId: number;
    canManageEvidence: boolean;
    canConfirmEmployer: boolean;
    canIssue: boolean;
    onClose: () => void;
}) {
    const [page, setPage] = useState(1);
    const [activeId, setActiveId] = useState(payslipId);
    const focusedId = useRef(payslipId);
    const paymentHeading = useRef<HTMLParagraphElement>(null);
    const report = useApi((signal) => getApitCertificateReview(activeId, page, signal), [activeId, page], true, false);
    const review = report.data?.payslip_id === activeId ? report.data : null;
    const totals = review?.totals;
    const visibleId = review?.payslip_id;

    useEffect(() => {
        if (visibleId !== undefined && visibleId !== focusedId.current) {
            focusedId.current = visibleId;
            paymentHeading.current?.focus();
        }
    }, [visibleId]);

    function openPayslip(id: number | null) {
        if (id === null) return;
        setActiveId(id);
        setPage(1);
    }

    return (
        <Modal open title="APIT certificate review" onClose={onClose} wide stickyHeader>
            <div className="space-y-5">
                {activeId !== payslipId && <Button variant="secondary" size="sm" onClick={() => openPayslip(payslipId)}>Back to selected payslip</Button>}
                {report.error && <div className="space-y-2">
                    <ErrorAlert error={report.error} title="Unable to load the certificate review" inline showToast={false} />
                    <Button variant="secondary" size="sm" onClick={report.reload}>Try again</Button>
                </div>}
                {report.loading && <p role="status" className="text-sm text-slate-700">Loading payroll evidence…</p>}
                {review && <>
                    <div className="space-y-1 text-sm text-slate-700">
                        <p className="break-words font-semibold text-slate-900">{review.employee.display_name} · {review.employee.employee_number}</p>
                        <p ref={paymentHeading} tabIndex={-1} className="break-words">Payslip {review.payslip_number} · {formatBusinessDate(review.payout_date)}</p>
                        <p>Assessment year {formatBusinessDate(review.assessment_start)} to {formatBusinessDate(review.assessment_end)}</p>
                        <p>Payroll records through {formatBusinessDate(review.reviewed_through)}</p>
                    </div>
                    <ApitCertificateEmployerEvidence key={activeId} payslipId={activeId} review={review} canConfirm={canConfirmEmployer}
                        refreshing={report.loading} onRefresh={report.reload} />
                    <dl className="grid gap-2 rounded-lg border border-slate-200 p-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="text-slate-700">Employee TIN</dt>
                            <dd className="font-medium">{review.employee_tin_ending ? `Ending ${review.employee_tin_ending}`
                                : review.employee_tin_not_required_year === Number(review.assessment_start.slice(0, 4))
                                    ? 'TIN exception reviewed for this assessment year' : 'Review needed'}</dd>
                        </div>
                        <div>
                            <dt className="text-slate-700">Recorded service span</dt>
                            <dd className="font-medium">{review.recorded_service_from && review.recorded_service_through
                                ? `${formatBusinessDate(review.recorded_service_from)} to ${formatBusinessDate(review.recorded_service_through)}`
                                : 'Verify service dates'}</dd>
                        </div>
                    </dl>
                    {review.review.length > 0 && <section aria-label="Evidence to review" className="space-y-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-950">
                        <h3 className="font-semibold">Evidence to review</h3>
                        <ul className="list-disc space-y-1 pl-5">
                            {review.review.map((message) => <li key={message}>{message}</li>)}
                        </ul>
                    </section>}
                    <ApitCertificateEmploymentEvidence key={activeId} evidencePath={apitCertificateReviewPath(activeId) + '/evidence'} review={review} canManage={canManageEvidence}
                        refreshing={report.loading} onRefresh={report.reload} />
                    {totals && <section aria-label="Assessment totals" className="space-y-2">
                        <h3 className="text-sm font-semibold">{review.employer_confirmed ? 'Verified employer totals' : 'Provisional workspace totals'}</h3>
                        {review.includes_other_workspaces && <p className="text-sm text-slate-700">Includes verified payroll from other workspaces you can access.</p>}
                        <dl className="grid gap-x-5 gap-y-2 text-sm sm:grid-cols-2">
                            {(Object.keys(APIT_CERTIFICATE_AMOUNT_LABELS) as (keyof ApitCertificateAmounts)[]).map((field) => (
                                <div key={field} className="flex flex-wrap justify-between gap-x-2 border-b border-slate-200 py-1">
                                    <dt>{APIT_CERTIFICATE_AMOUNT_LABELS[field]}</dt>
                                    <dd className="break-words font-medium tabular-nums">{money(totals[field])}</dd>
                                </div>
                            ))}
                        </dl>
                    </section>}
                    <details className="rounded-lg border border-slate-200 p-3 text-sm">
                        <summary className="cursor-pointer font-semibold">Source payslips ({review.payslips.total})</summary>
                        <ul className="mt-2 divide-y divide-slate-200">
                            {review.payslips.data.map((slip) => <li key={slip.payslip_number} className="space-y-1 break-words py-2">
                                <p className="font-medium">{slip.payslip_number} · {formatBusinessDate(slip.payout_date)}
                                    {slip.employment_classification && ` · ${APIT_EMPLOYMENT_LABELS[slip.employment_classification]} employment`}</p>
                                {slip.other_workspace && <p className="text-slate-700">Other paying workspace</p>}
                                {slip.employer_scope !== ApitEmployerScope.Confirmed && <p className="text-amber-950">
                                    {slip.employer_scope === ApitEmployerScope.Different ? 'Different verified employer' : 'Employer needs verification'}
                                    {!slip.included_in_totals && ' · Excluded from totals'}
                                </p>}
                                {slip.opening_needs_review && <p className="text-amber-950">Earlier withholding balance needs review.</p>}
                                {slip.amounts
                                    ? <p className="text-slate-700">Taxable remuneration {money(slip.amounts.gross_taxable_remuneration)} · Remitted {money(slip.amounts.remitted)}</p>
                                    : <p className="text-amber-950">Payroll or Finance evidence needs review.</p>}
                                {slip.payslip_id !== null && slip.payslip_id !== activeId && <Button size="sm" variant="secondary"
                                    aria-label={'Review payout ' + slip.payslip_number} onClick={() => openPayslip(slip.payslip_id)}>
                                    Review payout
                                </Button>}
                            </li>)}
                        </ul>
                        <Pagination meta={review.payslips} disabled={report.loading} onPageChange={setPage} />
                    </details>
                    {canIssue && (review.requires_external_payroll
                        ? <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">
                            Resolve the earlier withholding balance before signing. Verify a different employer’s T-10 on the payout that used it.
                            For earlier payroll from this employer, open <strong>T-10 from external payroll</strong> on Employee payslips.
                        </p>
                        : <ApitCertificateIssuance key={activeId} review={review} />)}
                </>}
            </div>
        </Modal>
    );
}

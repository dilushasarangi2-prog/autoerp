/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState } from 'react';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import type { PaginationMeta } from '@/shared/types/pagination';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { TerminalBenefitAssessmentForm } from './components/TerminalBenefitAssessmentForm';
import { TerminalBenefitDetail } from './components/TerminalBenefitDetail';
import { TerminalBenefitAnnualReview } from './components/TerminalBenefitAnnualReview';
import { getTerminalBenefit, getTerminalBenefitPage } from './payrollApi';
import { terminalBenefitStatusLabels, type TerminalBenefitRecord } from './payrollTypes';

function recordStatus(record: TerminalBenefitRecord): string {
    if (record.status === 'posted' && record.assessment.gross_cash === '0.00' && !record.direction_deadline) return 'Finalized';
    if (record.status !== 'posted' || !record.direction_deadline) return terminalBenefitStatusLabels[record.status];
    return record.direction_deadline < businessDateInputValue() ? 'Direction overdue' : 'Held';
}

export default function PayrollTerminalBenefitsPage() {
    const auth = useAuth();
    return <TerminalBenefitsWorkspace key={`${auth.tenant?.id}:${auth.organizationUnit?.id}`} />;
}

function TerminalBenefitsWorkspace() {
    const auth = useAuth();
    const canPrepare = hasPermission(auth, 'payroll.pay-runs.calculate');
    const canReview = hasPermission(auth, 'payroll.view');
    const [reviewOpen, setReviewOpen] = useState(false);
    const [creating, setCreating] = useState(false);
    const [page, setPage] = useState(1);
    const [reload, setReload] = useState(0);
    const [entries, setEntries] = useState<{ data: TerminalBenefitRecord[]; meta: PaginationMeta } | null>(null);
    const [listError, setListError] = useState<ApiError | null>(null);
    const [selected, setSelected] = useState<number | null>(null);
    const [detail, setDetail] = useState<TerminalBenefitRecord | null>(null);
    const [detailError, setDetailError] = useState<ApiError | null>(null);
    const [actionBusy, setActionBusy] = useState(false);
    const detailId = detail?.id;

    useEffect(() => {
        const request = new AbortController();
        getTerminalBenefitPage(page, request.signal)
            .then((response) => { if (!request.signal.aborted) setEntries(response); })
            .catch((failure: unknown) => { if (!request.signal.aborted) setListError(toApiError(failure)); });
        return () => request.abort();
    }, [page, reload]);

    useEffect(() => {
        if (selected === null || selected === detailId) return;
        const request = new AbortController();
        getTerminalBenefit(selected, request.signal)
            .then((response) => { if (!request.signal.aborted) setDetail(response); })
            .catch((failure: unknown) => { if (!request.signal.aborted) setDetailError(toApiError(failure)); });
        return () => request.abort();
    }, [detailId, selected]);

    function refresh() {
        setListError(null);
        setEntries(null);
        setReload((current) => current + 1);
    }

    function open(id: number) {
        setDetailError(null);
        setDetail(null);
        setSelected(id);
    }

    function close() {
        setSelected(null);
        setDetail(null);
    }

    function saved(record: TerminalBenefitRecord) {
        setCreating(false);
        setPage(1);
        refresh();
        setSelected(record.id);
        setDetail(record);
    }

    const currentDetail = detail?.id === selected ? detail : null;

    return (
        <div className="min-w-0 space-y-4 p-4 sm:p-6">
            <header className="flex flex-wrap items-start justify-between gap-3">
                <div className="space-y-1">
                    <h1 className="text-2xl font-semibold text-slate-900">Terminal benefits</h1>
                    <p className="text-sm text-slate-600">Review employer-paid benefits and record Sri Lanka APIT Table 03 retention in LKR.</p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {canReview && !creating && <Button variant="secondary" onClick={() => setReviewOpen(true)}>Annual review</Button>}
                    {canPrepare && <Button variant={creating ? 'secondary' : 'primary'} onClick={() => setCreating(!creating)}>
                        {creating ? 'Back to assessments' : 'New assessment'}
                    </Button>}
                </div>
            </header>
            {creating ? <TerminalBenefitAssessmentForm onSaved={saved} /> : (
                <section aria-label="Terminal benefit assessments" className="rounded-xl border border-slate-200 bg-white p-4 shadow-2xs sm:p-5">
                    <ErrorAlert error={listError} title="Unable to load assessments" inline showToast={false} />
                    {listError ? <Button variant="secondary" className="mt-2" onClick={refresh}>Try again</Button> : !entries ? (
                        <p role="status" className="text-sm text-slate-600">Loading assessments…</p>
                    ) : entries.data.length === 0 ? (
                        <p className="text-sm text-slate-600">There are no terminal benefit assessments in this workspace.</p>
                    ) : (
                        <>
                            <ul className="divide-y divide-slate-100">
                                {entries.data.map((row) => (
                                    <li key={row.id} className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0">
                                        <div className="min-w-0">
                                            <p className="break-words font-medium text-slate-900">{row.employee_name}</p>
                                            <p className="break-words text-sm text-slate-600">{row.employee_number} · {row.assessment_reference}</p>
                                        </div>
                                        <div className="min-w-0 text-sm">
                                            <p className="break-words font-medium text-slate-900">{recordStatus(row)} · {formatMoney(row.assessment.retention_total, 'LKR')}</p>
                                            <p className="text-slate-600">{row.direction_deadline ? 'Retention date' : 'Benefit date'} {formatBusinessDate(row.retention_date)}</p>
                                        </div>
                                        <Button variant="secondary" size="sm" onClick={() => open(row.id)} aria-label={`View assessment ${row.assessment_reference}`}>View assessment</Button>
                                    </li>
                                ))}
                            </ul>
                            <Pagination meta={entries.meta} onPageChange={(next) => { setEntries(null); setPage(next); }} />
                        </>
                    )}
                </section>
            )}
            <Modal open={selected !== null} title="Terminal benefit assessment" onClose={close} closeDisabled={actionBusy} wide>
                {currentDetail ? (
                    <TerminalBenefitDetail key={`${currentDetail.id}:${currentDetail.row_version}`}
                        record={currentDetail} onBusy={setActionBusy} onRefresh={() => open(currentDetail.id)}
                        onChanged={(record) => { setDetail(record); refresh(); }} />
                ) : (
                    <div className="p-4 sm:p-6">
                        <ErrorAlert error={detailError} title="Unable to load the assessment" inline showToast={false} />
                        {!detailError && <p role="status" className="text-sm text-slate-600">Loading assessment…</p>}
                    </div>
                )}
            </Modal>
            {reviewOpen && <TerminalBenefitAnnualReview onClose={() => setReviewOpen(false)} canDownload={hasPermission(auth, 'payroll.pay-runs.pay')} />}
        </div>
    );
}

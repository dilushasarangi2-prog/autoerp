/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useCallback, useEffect, useState } from 'react';
import { parseEnabledTenantModules, TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { financePermissions } from '@/modules/finance/financePermissions';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { fieldError, firstFieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import type { PaginationMeta } from '@/shared/types/pagination';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { ApitRemittanceDialog } from './components/ApitRemittanceDialog';
import { OffCyclePayRunForm } from './components/OffCyclePayRunForm';
import { PayPeriodLifecycleModal } from './components/PayPeriodLifecycleModal';
import { PayPeriodSelect } from './components/PayPeriodSelect';
import { PayrollEmployeeSelect } from './components/PayrollEmployeeSelect';
import {
    approvePayRun,
    calculatePayRun,
    calculateRetroArrears,
    cancelPayRun,
    createPayPeriod,
    createPayRun,
    getPayRunPage,
    payPayRun,
    replacePayRun,
    reversePayRun,
} from './payrollApi';
import { isPayPeriodClosed, PAYROLL_CYCLE_LABELS, PAYROLL_CYCLE_OPTIONS, type PayPeriod, type PayRun, type PayrollCycleType } from './payrollTypes';

function payRunValidationMessage(failure: unknown): string {
    const error = toApiError(failure);
    return firstFieldError(error, [
        'employment_dates', 'salary_assignments', 'salary_structure_id', 'payroll_coverage', 'attendance',
        'payroll_setup', 'payroll_currency', 'salary_structure', 'tax_table', 'withholding_assignment', 'withholding_history', 'pay_period_id', 'pay_run',
    ]) ?? error.message;
}

export default function PayRunManagementPage() {
    const auth = useAuth();
    const canCalculate = hasPermission(auth, 'payroll.pay-runs.calculate');
    const canApprove = hasPermission(auth, 'payroll.pay-runs.approve');
    const canPay = hasPermission(auth, 'payroll.pay-runs.pay');
    const canReverse = hasPermission(auth, 'payroll.pay-runs.reverse');
    const modules = parseEnabledTenantModules(auth.enabledModules ?? null);
    const canViewRemittances = auth.enabledModulesLoaded && (modules === null || modules.has(TENANT_MODULE_CODE.FINANCE))
        && hasPermission(auth, financePermissions.journalsView);
    const canManagePeriods = hasPermission(auth, 'payroll.periods.manage');
    const canManageAdjustments = hasPermission(auth, 'payroll.adjustments.manage');
    const { confirm, confirmDialog } = useConfirmDialog();
    const [payRuns, setPayRuns] = useState<PayRun[]>([]);
    const [meta, setMeta] = useState<PaginationMeta>();
    const [selectedPeriod, setSelectedPeriod] = useState<PayPeriod | null>(null);
    const [page, setPage] = useState(1);
    const [refreshKey, setRefreshKey] = useState(0);
    const [loading, setLoading] = useState(true);
    const [actionLoading, setActionLoading] = useState(false);
    const [errorMsg, setErrorMsg] = useState<string | null>(null);
    const [formError, setFormError] = useState<ApiError | null>(null);

    // Create Pay Period Modal
    const [showPeriodModal, setShowPeriodModal] = useState(false);
    const [showPeriodLifecycle, setShowPeriodLifecycle] = useState(false);
    const [periodName, setPeriodName] = useState('');
    const [periodCycle, setPeriodCycle] = useState<PayrollCycleType>('monthly');
    const [periodStart, setPeriodStart] = useState('');
    const [periodEnd, setPeriodEnd] = useState('');
    const [payoutDate, setPayoutDate] = useState('');
    const [workingDays, setWorkingDays] = useState(22);

    // Create Pay Run Modal
    const [showRunModal, setShowRunModal] = useState(false);
    const [showOffCycle, setShowOffCycle] = useState(false);
    const [assessment, setAssessment] = useState<PayRun | null>(null);
    const [remittanceRun, setRemittanceRun] = useState<PayRun | null>(null);
    const [targetPeriod, setTargetPeriod] = useState<PayPeriod | null>(null);
    const [runNotes, setRunNotes] = useState('');

    // Reversal Modal
    const [reversalTarget, setReversalTarget] = useState<PayRun | null>(null);
    const [reversalReason, setReversalReason] = useState('');
    const [cancellationTarget, setCancellationTarget] = useState<PayRun | null>(null);
    const [cancellationReason, setCancellationReason] = useState('');

    // Retro Arrears Modal
    const [showRetroModal, setShowRetroModal] = useState(false);
    const [retroEmployee, setRetroEmployee] = useState<EmployeeIdentity | null>(null);
    const [retroEffectiveDate, setRetroEffectiveDate] = useState('');
    const [retroTargetPeriod, setRetroTargetPeriod] = useState<PayPeriod | null>(null);
    const [notice, setNotice] = useState<string | null>(null);

    const refreshList = useCallback(() => {
        setErrorMsg(null);
        setLoading(true);
        setRefreshKey((key) => key + 1);
    }, []);

    const periodId = selectedPeriod?.id;
    useEffect(() => {
        const request = new AbortController();
        getPayRunPage({ page, pay_period_id: periodId }, request.signal)
            .then(({ data, meta }) => {
                if (request.signal.aborted) return;
                setPayRuns(data);
                setMeta(meta);
            })
            .catch((error: unknown) => {
                if (request.signal.aborted) return;
                setPayRuns([]);
                setMeta(undefined);
                setErrorMsg(toApiError(error).message);
            })
            .finally(() => {
                if (!request.signal.aborted) setLoading(false);
            });
        return () => request.abort();
    }, [page, periodId, refreshKey]);

    function changePeriod(period: PayPeriod | null) {
        if (period?.id !== periodId) {
            setErrorMsg(null);
            setLoading(true);
            setPage(1);
        }
        setSelectedPeriod(period);
    }

    const handleCreatePeriod = async (e: React.FormEvent) => {
        e.preventDefault();
        setActionLoading(true);
        setFormError(null);
        try {
            const period = await createPayPeriod({
                name: periodName,
                cycle_type: periodCycle,
                period_start: periodStart,
                period_end: periodEnd,
                payout_date: payoutDate,
                total_working_days: workingDays,
            });
            setShowPeriodModal(false);
            setPeriodName('');
            setPeriodCycle('monthly');
            setPeriodStart('');
            setPeriodEnd('');
            setPayoutDate('');
            setWorkingDays(22);
            changePeriod(period);
        } catch (err: unknown) {
            setFormError(toApiError(err));
        } finally {
            setActionLoading(false);
        }
    };

    const handleCreateRun = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!targetPeriod) return;
        setActionLoading(true);
        setFormError(null);
        try {
            await createPayRun({
                pay_period_id: targetPeriod.id,
                notes: runNotes,
            });
            setShowRunModal(false);
            setRunNotes('');
            changePeriod(targetPeriod);
            setPage(1);
            refreshList();
        } catch (err: unknown) {
            setFormError(toApiError(err));
        } finally {
            setActionLoading(false);
        }
    };

    const handleCalculate = async (run: PayRun) => {
        setActionLoading(true);
        setErrorMsg(null);
        try {
            await calculatePayRun(run.id, run.row_version);
            refreshList();
        } catch (err: unknown) {
            setErrorMsg(payRunValidationMessage(err));
        } finally {
            setActionLoading(false);
        }
    };

    const handleApprove = async (run: PayRun) => {
        const question = `Approve ${run.pay_run_number}? The calculated figures will be locked.`;
        const assessment = run.lump_sum_withholding;
        const employerApit = run.total_employer_paid_apit;
        const arrears = run.arrears_credit;
        const summary = assessment ? [
            ['Tax table', assessment.tax_table_code],
            ['Estimated annual taxable pay', formatMoney(assessment.estimated_annual_pay, '')],
            ['Tax on estimated annual pay', formatMoney(assessment.estimated_annual_tax, '')],
            ['Regular tax already credited', formatMoney(assessment.paid_regular_tax, '')],
            ['Projected regular withholding', formatMoney(assessment.projected_regular_tax, '')],
            ['Earlier lump-sum withholding', formatMoney(assessment.paid_lump_sum_tax, '')],
            ...(assessment.prior_arrears_credits == null ? [] : [
                ['Earlier salary arrears credits', formatMoney(assessment.prior_arrears_credits, '')],
            ]),
            ...(arrears ? [
                ['Entitlement and worksheet reference', arrears.worksheet_reference],
                ['Qualifying salary arrears', formatMoney(arrears.arrears_amount, 'LKR')],
                ['Current-year tax on arrears', formatMoney(arrears.current_year_tax, 'LKR')],
                ['Recomputed prior-year tax after deductions', formatMoney(arrears.prior_year_tax, 'LKR')],
                ['Withholding before this credit', formatMoney(arrears.withholding_before_credit, 'LKR')],
                ['Salary arrears credit', formatMoney(arrears.credit, 'LKR')],
            ] : []),
            [employerApit === null || employerApit === undefined ? 'Withholding on this payment' : 'APIT paid by employer', formatMoney(employerApit ?? run.total_tax, '')],
        ] : [];
        if (!assessment && employerApit != null) summary.push(['APIT paid by employer', formatMoney(employerApit, '')]);
        if (run.total_non_cash_benefits != null || run.total_excluded_reimbursements != null) {
            summary.push(['Gross cash pay', formatMoney(run.total_gross_pay, '')]);
            if (run.total_non_cash_benefits != null) summary.push(['Non-cash benefit value', formatMoney(run.total_non_cash_benefits, '')]);
            if (run.total_excluded_reimbursements != null) {
                summary.push(['APIT-excluded reimbursements in cash pay', formatMoney(run.total_excluded_reimbursements, '')]);
            }
            summary.push(['Net pay', formatMoney(run.total_net_pay, '')]);
        }
        const message = summary.length ? <>
            <p>{question}</p>
            <dl className="mt-3 space-y-2">
                {summary.map(([label, value]) => <div className="flex flex-wrap justify-between gap-x-3" key={label}>
                    <dt>{label}</dt><dd className="wrap-anywhere font-medium tabular-nums">{value}</dd>
                </div>)}
            </dl>
        </> : question;
        if (!await confirm({ title: 'Approve pay run', message, confirmLabel: 'Approve' })) return;
        setActionLoading(true);
        setErrorMsg(null);
        try {
            await approvePayRun(run.id, run.row_version);
            refreshList();
        } catch (err: unknown) {
            setErrorMsg(payRunValidationMessage(err));
        } finally {
            setActionLoading(false);
        }
    };

    const handlePay = async (run: PayRun) => {
        const date = formatBusinessDate(run.period?.payout_date, '');
        const postingDate = date ? ` with a journal date of ${date}` : '';
        if (!await confirm({
            title: 'Post payroll payment',
            message: `Finalize ${run.pay_run_number} and post its payroll journal to the general ledger${postingDate}?`,
            confirmLabel: 'Post payroll',
        })) return;
        setActionLoading(true);
        setErrorMsg(null);
        setNotice(null);
        try {
            await payPayRun(run.id, run.row_version);
            setNotice(`Pay run ${run.pay_run_number} was posted.`);
            refreshList();
        } catch (err: unknown) {
            setErrorMsg(payRunValidationMessage(err));
        } finally {
            setActionLoading(false);
        }
    };

    const handleReverse = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!reversalTarget || !reversalReason.trim()) return;
        setActionLoading(true);
        setFormError(null);
        setNotice(null);
        try {
            await reversePayRun(reversalTarget.id, reversalReason.trim(), reversalTarget.row_version);
            setNotice(`Pay run ${reversalTarget.pay_run_number} was reversed.`);
            setReversalTarget(null);
            setReversalReason('');
            refreshList();
        } catch (err: unknown) {
            const error = toApiError(err);
            if (error.status === 409) {
                setReversalTarget(null);
                setReversalReason('');
                setErrorMsg(error.message);
            } else {
                setFormError(error);
            }
        } finally {
            setActionLoading(false);
        }
    };

    const handleReplace = async (run: PayRun) => {
        setActionLoading(true);
        setErrorMsg(null);
        setNotice(null);
        try {
            const replacement = await replacePayRun(run.id, run.row_version);
            setNotice(`Replacement ${replacement.pay_run_number} is available for ${run.pay_run_number}.`);
            setPage(1);
            refreshList();
        } catch (failure: unknown) {
            setErrorMsg(toApiError(failure).message);
        } finally {
            setActionLoading(false);
        }
    };

    const handleCancelRun = async (event: React.FormEvent) => {
        event.preventDefault();
        if (!cancellationTarget || !cancellationReason.trim()) return;
        setActionLoading(true);
        setFormError(null);
        try {
            await cancelPayRun(cancellationTarget.id, cancellationTarget.row_version, cancellationReason.trim());
            setNotice(`Pay run ${cancellationTarget.pay_run_number} was cancelled.`);
            setCancellationTarget(null);
            refreshList();
        } catch (failure: unknown) {
            setFormError(toApiError(failure));
        } finally {
            setActionLoading(false);
        }
    };

    const handleCalculateRetro = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!retroEmployee || !retroEffectiveDate || !retroTargetPeriod) return;
        setActionLoading(true);
        setFormError(null);
        setNotice(null);
        try {
            const adjustment = await calculateRetroArrears({
                employee_id: retroEmployee.id,
                effective_from_date: retroEffectiveDate,
                target_pay_period_id: retroTargetPeriod.id,
            });
            setShowRetroModal(false);
            setNotice(adjustment
                ? `Retroactive arrears of ${formatMoney(adjustment.amount, '')} were queued as a payroll adjustment.`
                : 'No additional salary arrears are due for this date.');
            setRetroEmployee(null);
            setRetroEffectiveDate('');
            setRetroTargetPeriod(null);
        } catch (err: unknown) {
            setFormError(toApiError(err));
        } finally {
            setActionLoading(false);
        }
    };

    const getStatusBadge = (status: string) => {
        switch (status) {
            case 'paid':
                return 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-300';
            case 'approved':
                return 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-300';
            case 'calculated':
                return 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300';
            case 'reversed':
            case 'cancelled':
                return 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-300';
            default:
                return 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300';
        }
    };

    return (
        <div className="min-w-0 space-y-6 p-4 sm:p-6">
            {confirmDialog}
            <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-gray-900 dark:text-gray-100">
                        Pay runs
                    </h1>
                </div>
                <div className="flex flex-wrap gap-2">
                    {canManageAdjustments && <Button variant="secondary" disabled={actionLoading} onClick={() => {
                        setFormError(null);
                        setNotice(null);
                        setShowRetroModal(true);
                    }}>Retroactive arrears</Button>}
                    {canManagePeriods && <Button variant="secondary" disabled={actionLoading} onClick={() => {
                        setFormError(null);
                        setShowPeriodModal(true);
                    }}>New pay period</Button>}
                    {canManagePeriods && <Button variant="secondary" disabled={actionLoading} onClick={() => setShowPeriodLifecycle(true)}>
                        Manage pay period
                    </Button>}
                    {canCalculate && <Button disabled={actionLoading} onClick={() => {
                        setFormError(null);
                        setTargetPeriod(isPayPeriodClosed(selectedPeriod) ? null : selectedPeriod);
                        setShowRunModal(true);
                    }}>Start pay run</Button>}
                    {canCalculate && <Button variant="secondary" disabled={actionLoading} onClick={() => setShowOffCycle(true)}>Start off-cycle run</Button>}
                </div>
            </div>

            {errorMsg && (
                <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-md bg-red-50 p-4 text-sm text-red-700 dark:bg-red-950 dark:text-red-300">
                    <p>{errorMsg}</p>
                    <Button variant="secondary" size="sm" onClick={refreshList}>Refresh list</Button>
                </div>
            )}

            {notice && <p role="status" className="rounded-md bg-slate-100 p-4 text-sm text-slate-800">{notice}</p>}

            {/* Period Filter & Pay Runs Table */}
            <div className="rounded-lg border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div className="flex items-center justify-between border-b border-gray-200 p-4 dark:border-gray-700">
                    <div className="w-full min-w-0 max-w-md">
                        <PayPeriodSelect label="Pay period" value={selectedPeriod} onChange={changePeriod} hint="Leave blank to show all periods." />
                    </div>
                </div>

                {loading ? (
                    <div role="status" className="py-12 text-center text-sm text-gray-500">Loading pay runs...</div>
                ) : payRuns.length === 0 ? (
                    !errorMsg && <div className="px-4 py-12 text-center text-sm text-gray-500">No pay runs found.</div>
                ) : (
                    <div className="sm:overflow-x-auto">
                        <table role="table" aria-label="Pay run results" className="block w-full text-left text-sm sm:table">
                            <thead role="rowgroup" className="sr-only border-b border-gray-200 bg-gray-50 text-xs font-semibold uppercase text-gray-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-400 sm:not-sr-only sm:table-header-group">
                                <tr role="row">
                                    <th scope="col" role="columnheader" className="px-4 py-3">Pay run</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3">Period</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3">Status</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3">Employees</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3">Gross cash pay</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3">Net pay</th>
                                    <th scope="col" role="columnheader" className="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody role="rowgroup" className="block divide-y divide-gray-200 dark:divide-gray-700 sm:table-row-group">
                                {payRuns.map((run) => {
                                    const offCycle = run.pay_run_type === 'supplementary' || run.pay_run_type === 'bonus';
                                    const workspaceRun = run.organization_unit_id !== null;
                                    const periodClosed = isPayPeriodClosed(run.period);
                                    const canProcessRun = workspaceRun && !periodClosed;
                                    const awaitingReview = run.status === 'calculated' || run.status === 'verified';
                                    return (
                                    <tr key={run.id} role="row" className="grid grid-cols-2 gap-3 p-4 hover:bg-gray-50 dark:hover:bg-gray-700/50 sm:table-row sm:p-0">
                                        <th role="rowheader" scope="row" className="col-span-2 break-words text-left font-mono text-xs font-medium text-indigo-600 dark:text-indigo-400 sm:px-4 sm:py-3">
                                            {run.pay_run_number}
                                            {run.replacement_source?.original && <span className="block font-sans font-normal text-slate-600">
                                                Replaces {run.replacement_source.original.pay_run_number}
                                            </span>}
                                            {offCycle && <span className="block font-sans font-normal capitalize text-slate-600">{run.pay_run_type}</span>}
                                            {run.cancellation && <span className="block font-sans font-normal text-slate-600">{run.cancellation.reason}</span>}
                                        </th>
                                        <td role="cell" className="col-span-2 break-words text-xs text-gray-700 dark:text-gray-300 sm:px-4 sm:py-3">
                                            {run.period?.name || '—'}
                                            {run.period && <span className="block text-slate-600">{PAYROLL_CYCLE_LABELS[run.period.cycle_type]}</span>}
                                            {run.finance_journal && <div className="mt-1 space-y-0.5">
                                                <p>Journal {run.finance_journal.journal_number}</p>
                                                {run.finance_journal.reversals?.map((journal) => <p key={journal.id}>Reversal {journal.journal_number}</p>)}
                                            </div>}
                                        </td>
                                        <td role="cell" className="sm:px-4 sm:py-3">
                                            <span className={`rounded px-2 py-0.5 text-xs font-medium uppercase ${getStatusBadge(run.status)}`}>
                                                {run.status}
                                            </span>
                                        </td>
                                        <td role="cell" className="text-xs text-gray-700 dark:text-gray-300 sm:px-4 sm:py-3">
                                            <span aria-hidden="true" className="block font-medium text-slate-600 sm:hidden">Employees</span>
                                            {run.total_employees}
                                        </td>
                                        <td role="cell" className="break-words text-xs font-medium tabular-nums text-gray-900 dark:text-gray-100 sm:px-4 sm:py-3">
                                            <span aria-hidden="true" className="block text-slate-600 sm:hidden">Gross cash pay</span>
                                            {formatMoney(run.total_gross_pay, '')}
                                        </td>
                                        <td role="cell" className="break-words text-xs font-bold tabular-nums text-gray-900 dark:text-gray-100 sm:px-4 sm:py-3">
                                            <span aria-hidden="true" className="block font-medium text-slate-600 sm:hidden">Net pay</span>
                                            {formatMoney(run.total_net_pay, '')}
                                        </td>
                                        <td role="cell" className="col-span-2 text-right sm:px-4 sm:py-3">
                                            {canProcessRun && (awaitingReview || run.status === 'approved') && run.posting_blocker && (
                                                <p className="mb-2 max-w-xs break-words text-left text-xs text-gray-700 dark:text-gray-300 sm:ml-auto">{run.posting_blocker}</p>
                                            )}
                                            <div className="flex flex-wrap items-center gap-2 sm:justify-end">
                                                {canProcessRun && canCalculate && !offCycle && run.status === 'draft' && (
                                                    <Button size="sm"
                                                        onClick={() => handleCalculate(run)}
                                                        disabled={actionLoading}
                                                    >
                                                        Calculate
                                                    </Button>
                                                )}
                                                {canProcessRun && awaitingReview && (
                                                    <>
                                                        {canCalculate && !offCycle && <Button size="sm" variant="secondary"
                                                            onClick={() => handleCalculate(run)}
                                                            disabled={actionLoading}
                                                        >
                                                            Recalculate
                                                        </Button>}
                                                        {canApprove && !run.posting_blocker && <Button size="sm"
                                                            onClick={() => handleApprove(run)}
                                                            disabled={actionLoading}
                                                        >
                                                            Approve
                                                        </Button>}
                                                    </>
                                                )}
                                                {canProcessRun && canPay && run.status === 'approved' && !run.posting_blocker && (
                                                    <Button size="sm"
                                                        onClick={() => handlePay(run)}
                                                        disabled={actionLoading}
                                                    >
                                                        Post payroll
                                                    </Button>
                                                )}
                                                {canViewRemittances && workspaceRun && (run.status === 'paid' || run.status === 'reversed')
                                                    && (Number(run.total_tax) > 0 || Number(run.total_employer_paid_apit) > 0) && (
                                                        <Button size="sm" variant="secondary" disabled={actionLoading} onClick={() => setRemittanceRun(run)}>
                                                            APIT remittances
                                                        </Button>
                                                )}
                                                {canProcessRun && canReverse && (run.status === 'approved' || run.status === 'paid') && (
                                                    <Button size="sm" variant="secondary" disabled={actionLoading}
                                                        onClick={() => {
                                                            setFormError(null);
                                                            setReversalReason('');
                                                            setReversalTarget(run);
                                                        }}
                                                    >
                                                        Reverse
                                                    </Button>
                                                )}
                                                {canProcessRun && canCalculate && run.status === 'reversed' && run.payslips_exists !== false && (run.pay_run_type === 'standard' || run.pay_run_type === 'correction') && (
                                                    <Button size="sm" variant="secondary" disabled={actionLoading} onClick={() => handleReplace(run)}>
                                                        Start replacement
                                                    </Button>
                                                )}
                                                {offCycle && (
                                                    <Button size="sm" variant="secondary" onClick={() => setAssessment(run)}>Review assessment</Button>
                                                )}
                                                {workspaceRun && canCalculate && ['draft', 'calculated', 'verified'].includes(run.status) && (
                                                    <Button size="sm" variant="secondary" disabled={actionLoading} onClick={() => {
                                                        setFormError(null);
                                                        setCancellationReason('');
                                                        setCancellationTarget(run);
                                                    }}>Cancel run</Button>
                                                )}
                                                {periodClosed && <span className="text-xs text-slate-600">Closed pay period</span>}
                                                {!workspaceRun && <span className="text-xs text-slate-600">Tenant-wide history</span>}
                                            </div>
                                        </td>
                                    </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                {meta && meta.last_page > 1 && (
                    <div className="px-4 pb-4">
                        <Pagination meta={meta} disabled={loading || actionLoading} onPageChange={(nextPage) => {
                            setErrorMsg(null);
                            setLoading(true);
                            setPage(nextPage);
                        }} />
                    </div>
                )}
            </div>

            {showPeriodLifecycle && <PayPeriodLifecycleModal initialPeriod={selectedPeriod} onClose={() => setShowPeriodLifecycle(false)}
                onChanged={(period) => {
                    if (selectedPeriod?.id === period.id) setSelectedPeriod(period);
                    refreshList();
                }} />}

            {remittanceRun && <ApitRemittanceDialog run={remittanceRun}
                canMatch={canPay && remittanceRun.status === 'paid'} canRemove={canReverse && remittanceRun.status === 'paid'}
                onClose={() => setRemittanceRun(null)}
                onChanged={(row_version) => setPayRuns((runs) => runs.map((run) =>
                    run.id === remittanceRun.id ? { ...run, row_version } : run))} />}

            {showOffCycle && <OffCyclePayRunForm initialPeriod={selectedPeriod} onClose={() => setShowOffCycle(false)} onSaved={(run) => {
                setShowOffCycle(false);
                setNotice(`${run.pay_run_number} is ready for approval.`);
                changePeriod(run.period ?? null);
                setPage(1);
                refreshList();
            }} />}
            {assessment && <Modal open title={'Assessment for ' + assessment.pay_run_number} onClose={() => setAssessment(null)}>
                <dl className="space-y-3 text-sm text-slate-800">
                    <div><dt className="font-semibold">Assessment reference</dt><dd className="break-words">{assessment.notes || 'No reference recorded'}</dd></div>
                    <div className="flex justify-between gap-2"><dt>Withholding tax</dt><dd>{formatMoney(assessment.total_tax, '')}</dd></div>
                    {assessment.total_employer_paid_apit != null && <div className="flex justify-between gap-2"><dt>APIT paid by employer</dt><dd>{formatMoney(assessment.total_employer_paid_apit, '')}</dd></div>}
                    <div className="flex justify-between gap-2"><dt>Employee contributions</dt><dd>{formatMoney(assessment.total_employee_statutory, '')}</dd></div>
                    <div className="flex justify-between gap-2"><dt>Employer contributions</dt><dd>{formatMoney(assessment.total_employer_statutory, '')}</dd></div>
                    <div className="flex justify-between gap-2"><dt>Net pay</dt><dd>{formatMoney(assessment.total_net_pay, '')}</dd></div>
                </dl>
            </Modal>}

            <Modal open={showPeriodModal} title="New pay period" onClose={() => setShowPeriodModal(false)} closeDisabled={actionLoading}>
                <form onSubmit={handleCreatePeriod} className="space-y-4">
                    {formError && <p role="alert" className="text-sm text-rose-700">{formError.message}</p>}
                    <Input label="Period name" required maxLength={100}
                        value={periodName} onChange={(event) => setPeriodName(event.target.value)} error={fieldError(formError, 'name')} />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Select label="Pay cycle" required placeholder={null} value={periodCycle} options={PAYROLL_CYCLE_OPTIONS}
                            onChange={(event) => {
                                setPeriodCycle(event.target.value as PayrollCycleType);
                                setWorkingDays(0);
                            }} error={fieldError(formError, 'cycle_type')} />
                        <Input label="Working days" type="number" required min={1} max={31}
                            value={workingDays || ''} onChange={(event) => setWorkingDays(Number(event.target.value))} error={fieldError(formError, 'total_working_days')} />
                        <Input label="Start date" type="date" required
                            value={periodStart} onChange={(event) => setPeriodStart(event.target.value)} error={fieldError(formError, 'period_start')} />
                        <Input label="End date" type="date" required min={periodStart || undefined}
                            value={periodEnd} onChange={(event) => setPeriodEnd(event.target.value)} error={fieldError(formError, 'period_end')} />
                        <Input label="Payout date" type="date" required min={periodStart || undefined}
                            value={payoutDate} onChange={(event) => setPayoutDate(event.target.value)} error={fieldError(formError, 'payout_date')} />
                    </div>
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={actionLoading} onClick={() => setShowPeriodModal(false)}>Cancel</Button>
                        <Button type="submit" loading={actionLoading}>Save period</Button>
                    </div>
                </form>
            </Modal>

            <Modal open={showRunModal} title="Start pay run" onClose={() => setShowRunModal(false)} closeDisabled={actionLoading}>
                <form onSubmit={handleCreateRun} className="space-y-4">
                    {formError && <p role="alert" className="text-sm text-rose-700">{formError.message}</p>}
                    <PayPeriodSelect label="Target pay period" value={targetPeriod} onChange={setTargetPeriod} required openOnly
                        disabled={actionLoading} error={fieldError(formError, 'pay_period_id')} />
                    <Textarea label="Notes" value={runNotes} onChange={(event) => setRunNotes(event.target.value)}
                        rows={2} error={fieldError(formError, 'notes')} />
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={actionLoading} onClick={() => setShowRunModal(false)}>Cancel</Button>
                        <Button type="submit" loading={actionLoading} disabled={!targetPeriod}>Create draft run</Button>
                    </div>
                </form>
            </Modal>

            {cancellationTarget && <Modal open title={`Cancel pay run ${cancellationTarget.pay_run_number}`}
                onClose={() => setCancellationTarget(null)} closeDisabled={actionLoading}>
                <form onSubmit={handleCancelRun} className="space-y-4">
                    {formError && <p role="alert" className="text-sm text-rose-700">{formError.message}</p>}
                    <p className="text-sm text-slate-700">Cancelling releases pending adjustments for another run.</p>
                    <Textarea label="Cancellation reason" value={cancellationReason} required maxLength={500}
                        onChange={(event) => setCancellationReason(event.target.value)} error={fieldError(formError, 'reason')} />
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button type="button" variant="secondary" disabled={actionLoading} onClick={() => setCancellationTarget(null)}>Back</Button>
                        <Button type="submit" variant="danger" loading={actionLoading} disabled={!cancellationReason.trim()}>Confirm cancellation</Button>
                    </div>
                </form>
            </Modal>}

            {reversalTarget && (
                <Modal open title={'Reverse pay run ' + reversalTarget.pay_run_number}
                    onClose={() => setReversalTarget(null)} closeDisabled={actionLoading}>
                    <form onSubmit={handleReverse} className="space-y-4">
                        <p className="text-sm text-slate-600">
                            Reversal voids the payslips, reverses any posted journal and releases applied adjustments.
                        </p>
                        {formError && <p role="alert" className="text-sm text-rose-700">{formError.message}</p>}
                        <Textarea label="Reversal reason" required maxLength={500} rows={3}
                            value={reversalReason} onChange={(event) => setReversalReason(event.target.value)} error={fieldError(formError, 'reason')} />
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button variant="secondary" disabled={actionLoading} onClick={() => setReversalTarget(null)}>Cancel</Button>
                            <Button variant="danger" type="submit" loading={actionLoading} disabled={!reversalReason.trim()}>Reverse pay run</Button>
                        </div>
                    </form>
                </Modal>
            )}

            <Modal open={showRetroModal} title="Calculate retroactive arrears" onClose={() => setShowRetroModal(false)} closeDisabled={actionLoading}>
                <form onSubmit={handleCalculateRetro} className="space-y-4">
                    {formError && <p role="alert" className="text-sm text-rose-700">{fieldError(formError, 'historical_payslips') ?? formError.message}</p>}
                    <PayrollEmployeeSelect forRetroactivePay value={retroEmployee} onChange={setRetroEmployee} error={fieldError(formError, 'employee_id')} />
                    <Input label="Backdated effective date" type="date" required max={retroTargetPeriod?.period_start}
                        value={retroEffectiveDate} onChange={(event) => setRetroEffectiveDate(event.target.value)}
                        error={fieldError(formError, 'effective_from_date')} />
                    <PayPeriodSelect label="Target pay period" value={retroTargetPeriod} onChange={setRetroTargetPeriod}
                        required openOnly disabled={actionLoading} error={fieldError(formError, 'target_pay_period_id')} />
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={actionLoading} onClick={() => setShowRetroModal(false)}>Cancel</Button>
                        <Button type="submit" loading={actionLoading} disabled={!retroEmployee || !retroEffectiveDate || !retroTargetPeriod}>Calculate arrears</Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}

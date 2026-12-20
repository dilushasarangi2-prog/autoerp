/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState, type FormEvent } from 'react';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { formatMoney } from '@/shared/utils/formatMoney';
import type { NamedResource } from '@/shared/types/common';
import {
    listAgreementAdjustments,
    voidAgreementAdjustment,
    type AgreementAdjustmentItem,
} from './agreementApi';
import { listRentalExpenses, type RentalExpense } from './rentalExpenseApi';
import { listRentalIncidents } from './incidentEvidenceApi';
import type { RentalIncident } from './incidentEvidence';
import { RunningChartEntryType, RunningChartStatus } from './runningCharts';
import { RecordTripFinancialModal } from './RecordTripFinancialModal';

interface Props {
    chartId: number;
    chartReference: string;
    chartStatus: RunningChartStatus;
    entryType: RunningChartEntryType;
    vehicleUseId?: number | null;
    vehicleId?: number | null;
    driverEmployeeId?: number | null;
    customerAgreementId?: number | null;
    customerAgreementReference?: string | null;
    ownerAgreementId?: number | null;
    ownerAgreementReference?: string | null;
    defaultCurrency?: NamedResource | null;
    startsAt?: string | null;
    canRecord?: boolean;
    defaultExpanded?: boolean;
}

export function TripAdjustmentsAndExpensesPanel({
    chartId,
    chartReference,
    chartStatus,
    entryType,
    vehicleUseId,
    vehicleId,
    driverEmployeeId,
    customerAgreementId,
    customerAgreementReference,
    ownerAgreementId,
    ownerAgreementReference,
    defaultCurrency,
    startsAt,
    canRecord = true,
    defaultExpanded = false,
}: Props) {
    const [expanded, setExpanded] = useState(defaultExpanded);
    const [revision, setRevision] = useState(0);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [adjustments, setAdjustments] = useState<AgreementAdjustmentItem[]>([]);
    const [expenses, setExpenses] = useState<RentalExpense[]>([]);
    const [incidents, setIncidents] = useState<RentalIncident[]>([]);
    const [modalOpen, setModalOpen] = useState(false);
    const [voiding, setVoiding] = useState<AgreementAdjustmentItem | null>(null);
    const [voidReason, setVoidReason] = useState('');
    const [voidSubmitting, setVoidSubmitting] = useState(false);

    useEffect(() => {
        if (!expanded) return;
        const controller = new AbortController();
        queueMicrotask(() => {
            if (!controller.signal.aborted) {
                setLoading(true);
                setError(null);
            }
        });

        Promise.all([
            listAgreementAdjustments({ running_chart_id: chartId, per_page: 50 }).catch(() => ({ data: [] as AgreementAdjustmentItem[] })),
            listRentalExpenses(1, controller.signal, { running_chart_id: chartId }).catch(() => ({ data: [] as RentalExpense[] })),
            listRentalIncidents(1, controller.signal, chartReference).catch(() => ({ data: [] as RentalIncident[] })),
        ])
            .then(([adjRes, expRes, incRes]) => {
                if (controller.signal.aborted) return;
                setAdjustments(adjRes.data ?? []);
                setExpenses(expRes.data ?? []);
                setIncidents((incRes.data ?? []).filter(inc => inc.running_chart_id === chartId || inc.running_chart === chartReference));
            })
            .catch(err => {
                if (!controller.signal.aborted) setError(toApiError(err));
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });

        return () => controller.abort();
    }, [expanded, chartId, chartReference, revision]);

    async function handleVoidSubmit(e: FormEvent) {
        e.preventDefault();
        if (!voiding || voidReason.trim().length < 3 || voidSubmitting) return;
        setVoidSubmitting(true);
        setError(null);
        try {
            await voidAgreementAdjustment(voiding.id, voiding.row_version, voidReason.trim());
            setVoiding(null);
            setVoidReason('');
            setRevision(v => v + 1);
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setVoidSubmitting(false);
        }
    }

    const isBlocked = chartStatus === RunningChartStatus.Reversed || chartStatus === RunningChartStatus.Discarded;
    const hasAgreements = Boolean(customerAgreementId || ownerAgreementId);

    return (
        <div className="rounded-lg border border-slate-200 bg-slate-50/70 p-3 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Button
                    type="button"
                    variant="secondary"
                    aria-expanded={expanded}
                    onClick={() => setExpanded(prev => !prev)}
                >
                    {expanded ? 'Hide Trip Adjustments & Expenses' : 'Trip Adjustments & Expenses'}
                </Button>
                {canRecord && !isBlocked && hasAgreements && (
                    <Button
                        type="button"
                        onClick={() => {
                            setExpanded(true);
                            setModalOpen(true);
                        }}
                    >
                        Record Trip Adjustment / Expense
                    </Button>
                )}
            </div>

            {expanded && (
                <div className="space-y-3">
                    <ErrorAlert error={error} inline />
                    {loading && <p className="text-xs text-slate-500">Loading linked adjustments, expenses, and incidents...</p>}

                    {!loading && adjustments.length === 0 && expenses.length === 0 && incidents.length === 0 && (
                        <p className="text-xs text-slate-500">No linked adjustments, expenses, or incidents recorded for {chartReference}.</p>
                    )}

                    {adjustments.length > 0 && (
                        <div className="space-y-1.5">
                            <div className="text-xs font-semibold text-slate-700">Linked Adjustments ({adjustments.length})</div>
                            {adjustments.map(adj => (
                                <div key={adj.id} className="flex flex-wrap items-center justify-between gap-2 rounded border border-slate-200 bg-white px-2.5 py-1.5 text-xs">
                                    <div className="space-y-0.5">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="font-semibold text-slate-900">{adj.reference}</span>
                                            <span className={`rounded px-1.5 py-0.5 text-[10px] font-medium ${
                                                adj.party_scope === 'both'
                                                    ? 'bg-indigo-100 text-indigo-800'
                                                    : adj.owner_agreement_id
                                                        ? 'bg-purple-100 text-purple-800'
                                                        : 'bg-blue-100 text-blue-800'
                                            }`}>
                                                {adj.party_scope_label ?? (adj.owner_agreement_id ? 'Owner Only' : 'Customer Only')}
                                                {adj.party_scope === 'both' ? (adj.owner_agreement_id ? ' · Owner Side' : ' · Customer Side') : ''}
                                            </span>
                                            <span className={`rounded px-1.5 py-0.5 text-[10px] font-medium ${
                                                adj.adjustment_type === 'debit_note' ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'
                                            }`}>
                                                {adj.adjustment_type === 'debit_note' ? 'Addition (+)' : 'Deduction (-)'} · {adj.category_label}
                                            </span>
                                            <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-700">{adj.status}</span>
                                        </div>
                                        <div className="text-slate-600">{adj.reason}</div>
                                        {adj.business_date && <div className="text-[11px] text-slate-400">Business date: {adj.business_date}</div>}
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <span className="font-semibold text-slate-900">{formatMoney(adj.amount)}</span>
                                        {adj.status === 'authorized' && canRecord && (
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                onClick={() => {
                                                    setVoiding(adj);
                                                    setVoidReason('');
                                                    setError(null);
                                                }}
                                            >
                                                Void
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            ))}

                            {voiding && (
                                <form onSubmit={handleVoidSubmit} className="rounded-lg border border-rose-200 bg-rose-50/70 p-3 space-y-2">
                                    <Input
                                        label={`Reason to void adjustment ${voiding.reference}`}
                                        value={voidReason}
                                        onChange={e => setVoidReason(e.target.value)}
                                        placeholder="Enter cancellation / void reason (min 3 characters)"
                                        minLength={3}
                                        required
                                    />
                                    <div className="flex justify-end gap-2">
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            size="sm"
                                            disabled={voidSubmitting}
                                            onClick={() => {
                                                setVoiding(null);
                                                setVoidReason('');
                                            }}
                                        >
                                            Cancel Void
                                        </Button>
                                        <Button type="submit" variant="danger" size="sm" loading={voidSubmitting} disabled={voidReason.trim().length < 3}>
                                            Confirm Void
                                        </Button>
                                    </div>
                                </form>
                            )}
                        </div>
                    )}

                    {expenses.length > 0 && (
                        <div className="space-y-1.5">
                            <div className="text-xs font-semibold text-slate-700">Linked Expenses ({expenses.length})</div>
                            {expenses.map(exp => (
                                <div key={exp.id} className="rounded border border-slate-200 bg-white px-2.5 py-1.5 text-xs space-y-1">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="font-semibold text-slate-900">{exp.expense_number}</span>
                                            <span className="rounded bg-amber-50 px-1.5 py-0.5 text-[10px] text-amber-800">{exp.expense_type_label}</span>
                                            <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-700">Paid by: {exp.paid_by_label ?? exp.paid_by ?? 'Company'}</span>
                                            <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-700">{exp.status}</span>
                                        </div>
                                        <span className="font-semibold text-slate-900">{exp.currency.code} {formatMoney(exp.gross_amount)}</span>
                                    </div>
                                    {exp.allocations && exp.allocations.length > 0 && (
                                        <div className="flex flex-wrap gap-1.5 text-[11px] text-slate-600">
                                            {exp.allocations.map(alloc => (
                                                <span key={alloc.id} className="rounded bg-slate-50 border border-slate-200 px-1.5 py-0.5">
                                                    {alloc.allocation_type_label}: {formatMoney(alloc.total_amount)} ({alloc.status ?? 'confirmed'})
                                                </span>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}

                    {incidents.length > 0 && (
                        <div className="space-y-1">
                            <div className="text-xs font-semibold text-slate-700">Linked Incidents ({incidents.length})</div>
                            {incidents.map(inc => (
                                <div key={inc.id} className="flex items-center justify-between rounded border border-slate-200 bg-white px-2.5 py-1.5 text-xs">
                                    <span>#{inc.id} · {inc.incident_type} · {inc.occurred_on}</span>
                                    <span className="rounded bg-slate-100 px-1.5 py-0.5 text-[10px] text-slate-700">{inc.status}</span>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}

            {modalOpen && (
                <RecordTripFinancialModal
                    open={modalOpen}
                    onClose={() => setModalOpen(false)}
                    onSaved={() => setRevision(v => v + 1)}
                    chartId={chartId}
                    chartReference={chartReference}
                    entryType={entryType}
                    vehicleUseId={vehicleUseId}
                    vehicleId={vehicleId}
                    driverEmployeeId={driverEmployeeId}
                    customerAgreementId={customerAgreementId}
                    customerAgreementReference={customerAgreementReference}
                    ownerAgreementId={ownerAgreementId}
                    ownerAgreementReference={ownerAgreementReference}
                    defaultCurrency={defaultCurrency}
                    defaultDate={startsAt}
                />
            )}
        </div>
    );
}

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState } from 'react';
import { Modal } from '@/shared/components/Modal';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { exportDocument } from '@/shared/utils/reportExport';
import { openSameOriginPreview } from '@/shared/utils/safeNavigation';
import { useOptionalAuth } from '@/modules/auth/AuthProvider';
import { approveInvoice, getInvoice, getInvoiceSignedPrintLink } from '@/modules/invoice/invoiceApi';
import { hasInvoicePermission, invoicePermissions } from '@/modules/invoice/invoicePermissions';
import { ADJUSTMENT_CATEGORIES, AgreementKind, type Agreement } from './agreements';
import * as agreementApi from './agreementApi';
import { type AgreementAdjustmentItem } from './agreementApi';
import { RentalBillingDocumentDetailModal } from './RentalBillingDocumentDetailModal';

export type WizardStepNumber = 1 | 2 | 3 | 4;

export interface WizardStepDefinition {
    step: WizardStepNumber;
    title: string;
    subtitle: string;
    reachable: boolean;
    completed?: boolean;
}

interface WizardShellProps {
    open: boolean;
    onClose: () => void;
    title: string;
    tone: 'customer' | 'owner';
    activeStep: WizardStepNumber;
    steps: WizardStepDefinition[];
    onSelectStep: (step: WizardStepNumber) => void;
    error: ApiError | null;
    feedback?: string | null;
    onDismissFeedback?: () => void;
    closeDisabled?: boolean;
    hideStepper?: boolean;
    children: React.ReactNode;
}

export function RentalBillingWizardShell({
    open,
    onClose,
    title,
    tone,
    activeStep,
    steps,
    onSelectStep,
    error,
    feedback,
    onDismissFeedback,
    closeDisabled = false,
    hideStepper = false,
    children,
}: WizardShellProps) {
    const isCustomer = tone === 'customer';

    return (
        <Modal open={open} title={title} onClose={onClose} closeDisabled={closeDisabled} wide>
            <div className="space-y-5">
                {!hideStepper && (
                    <nav aria-label="Billing workflow steps" role="tablist" className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        {steps.map(item => {
                            const isActive = item.step === activeStep;
                            const activeClasses = isCustomer
                                ? 'border-blue-600 bg-blue-50 text-blue-950 ring-1 ring-blue-600/30'
                                : 'border-purple-600 bg-purple-50 text-purple-950 ring-1 ring-purple-600/30';
                            const badgeActive = isCustomer
                                ? 'bg-blue-600 text-white'
                                : 'bg-purple-600 text-white';

                            return (
                                <button
                                    key={item.step}
                                    type="button"
                                    role="tab"
                                    disabled={!item.reachable}
                                    onClick={() => item.reachable && onSelectStep(item.step)}
                                    aria-selected={isActive}
                                    aria-current={isActive ? 'step' : undefined}
                                    className={`flex items-start gap-2.5 rounded-xl border p-2.5 text-left transition-all ${
                                        isActive
                                            ? activeClasses
                                            : item.reachable
                                                ? 'border-slate-200 bg-white text-slate-800 hover:border-slate-300 hover:bg-slate-50'
                                                : 'cursor-not-allowed border-slate-100 bg-slate-50/70 text-slate-400'
                                    }`}
                                >
                                    <span
                                        className={`mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-full text-[11px] font-bold ${
                                            isActive
                                                ? badgeActive
                                                : item.completed
                                                    ? 'bg-emerald-600 text-white'
                                                    : 'bg-slate-200 text-slate-700'
                                        }`}
                                    >
                                        {item.completed && !isActive ? '✓' : item.step}
                                    </span>
                                    <span className="min-w-0">
                                        <span className="block truncate text-xs font-bold">{item.title}</span>
                                        <span className="block truncate text-[11px] opacity-75">{item.subtitle}</span>
                                    </span>
                                </button>
                            );
                        })}
                    </nav>
                )}

                <ErrorAlert error={error} inline />

                {feedback && (
                    <div className="flex items-center justify-between rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-900">
                        <span>{feedback}</span>
                        {onDismissFeedback && (
                            <Button type="button" variant="ghost" size="sm" onClick={onDismissFeedback}>
                                Dismiss
                            </Button>
                        )}
                    </div>
                )}

                {children}
            </div>
        </Modal>
    );
}

export function WizardAgreementSummaryCard({ agreement, tone }: { agreement: Agreement; tone: 'customer' | 'owner' }) {
    const isCustomer = tone === 'customer';
    return (
        <div
            className={`rounded-xl border p-3.5 text-xs ${
                isCustomer ? 'border-blue-200 bg-blue-50/50 text-blue-950' : 'border-purple-200 bg-purple-50/50 text-purple-950'
            }`}
        >
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div>
                    <span className="block text-[11px] font-medium opacity-70">Agreement</span>
                    <span className="font-bold">{agreement.reference}</span>
                </div>
                <div>
                    <span className="block text-[11px] font-medium opacity-70">{isCustomer ? 'Customer' : 'Vehicle Owner'}</span>
                    <span className="font-semibold">{agreement.party.name}</span>
                </div>
                <div>
                    <span className="block text-[11px] font-medium opacity-70">Basis &amp; Currency</span>
                    <span className="font-semibold capitalize">{agreement.basis} · {agreement.currency.code}</span>
                </div>
                <div>
                    <span className="block text-[11px] font-medium opacity-70">Contract Term</span>
                    <span className="font-semibold">
                        {agreement.starts_on ? formatBusinessDate(agreement.starts_on) : '—'} – {agreement.ends_on ? formatBusinessDate(agreement.ends_on) : 'Open-ended'}
                    </span>
                </div>
            </div>
        </div>
    );
}

export interface IssuedDocumentSummary {
    id: number;
    invoice_number: string;
    status?: string;
    grand_total?: string;
    row_version?: number;
}

interface SuccessPanelProps {
    tone: 'customer' | 'owner';
    heading: string;
    description: string;
    document: IssuedDocumentSummary | null;
    currencyCode?: string;
    cycleStatementId?: number | null;
    onDocumentChanged?: () => void;
    onDone: () => void;
}

export function WizardIssuedDocumentPanel({
    tone,
    heading,
    description,
    document,
    currencyCode,
    cycleStatementId,
    onDocumentChanged,
    onDone,
}: SuccessPanelProps) {
    const auth = useOptionalAuth();
    const canApprove = auth ? hasInvoicePermission(auth, invoicePermissions.approve) : false;
    const canViewInvoice = auth ? hasInvoicePermission(auth, invoicePermissions.view) : true;

    const [detailOpen, setDetailOpen] = useState(false);
    const [printing, setPrinting] = useState(false);
    const [approving, setApproving] = useState(false);
    const [statusOverride, setStatusOverride] = useState<{ id: number; status: string } | null>(null);
    const [actionError, setActionError] = useState<ApiError | null>(null);

    const docStatus = (document && statusOverride?.id === document.id ? statusOverride.status : document?.status) ?? 'draft';

    const isCustomer = tone === 'customer';
    const statementUrl = cycleStatementId
        ? agreementApi.getBillingCycleExportUrl(cycleStatementId, 'pdf')
        : document
            ? `/api/v1/vehicle-rental/billing/documents/${document.id}/statement?format=pdf`
            : null;
    const statementPrintUrl = cycleStatementId
        ? agreementApi.getBillingCycleExportUrl(cycleStatementId, 'print')
        : document
            ? `/api/v1/vehicle-rental/billing/documents/${document.id}/statement?format=print`
            : null;

    async function handlePrint() {
        if (!document) return;
        setPrinting(true);
        setActionError(null);
        try {
            await openSameOriginPreview(async () => {
                const { print_url } = await getInvoiceSignedPrintLink(document.id);
                return print_url;
            });
        } catch (err) {
            setActionError(toApiError(err));
        } finally {
            setPrinting(false);
        }
    }

    async function handleApproveDraft() {
        if (!document) return;
        setApproving(true);
        setActionError(null);
        try {
            let version = document.row_version;
            if (!version) {
                const fresh = await getInvoice(document.id);
                version = fresh.row_version;
            }
            const approved = await approveInvoice(document.id, version);
            setStatusOverride({ id: document.id, status: approved.status ?? 'approved' });
            onDocumentChanged?.();
        } catch (err) {
            setActionError(toApiError(err));
        } finally {
            setApproving(false);
        }
    }

    return (
        <div className="space-y-4">
            <ErrorAlert error={actionError} inline />
            <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-5 text-emerald-950 space-y-3">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h4 className="text-sm font-bold text-emerald-900">{heading}</h4>
                        <p className="mt-1 text-xs text-emerald-800">{description}</p>
                        {document && (
                            <div className="mt-2 flex flex-wrap items-center gap-2 text-xs">
                                <span className="font-mono font-bold text-slate-900">{document.invoice_number}</span>
                                <StatusBadge status={docStatus} />
                                {document.grand_total && currencyCode && (
                                    <span className="font-semibold text-slate-800">
                                        (<MoneyDisplay value={document.grand_total} currency={currencyCode} preservePrecision />)
                                    </span>
                                )}
                            </div>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2 border-t border-emerald-200/80 pt-3">
                    {document && (
                        <>
                            <Button type="button" variant="secondary" size="sm" onClick={() => setDetailOpen(true)}>
                                View Document
                            </Button>
                            {canViewInvoice && (
                                <Button type="button" variant="secondary" size="sm" onClick={() => void handlePrint()} loading={printing}>
                                    Print / PDF
                                </Button>
                            )}
                            {canApprove && docStatus === 'draft' && (
                                <Button type="button" variant="primary" size="sm" onClick={() => void handleApproveDraft()} loading={approving}>
                                    Approve Draft
                                </Button>
                            )}
                        </>
                    )}
                    {statementUrl && (
                        <Button type="button" variant="secondary" size="sm" onClick={() => exportDocument(statementUrl, 'pdf')}>
                            Statement (PDF)
                        </Button>
                    )}
                    {statementPrintUrl && (
                        <Button type="button" variant="ghost" size="sm" onClick={() => exportDocument(statementPrintUrl, 'print')}>
                            Print Statement
                        </Button>
                    )}
                </div>
            </div>

            <div className="flex justify-end">
                <Button type="button" variant="primary" onClick={onDone}>
                    Done
                </Button>
            </div>

            {detailOpen && document && (
                <RentalBillingDocumentDetailModal
                    open={detailOpen}
                    documentId={document.id}
                    onClose={() => setDetailOpen(false)}
                    onDocumentUpdated={updated => {
                        if (updated?.status) {
                            setStatusOverride({ id: document.id, status: updated.status });
                        }
                        onDocumentChanged?.();
                    }}
                />
            )}
            <span className="sr-only">{isCustomer ? 'Customer Invoice' : 'Vehicle Owner Bill'}</span>
        </div>
    );
}

interface QueuedAdjustmentsPanelProps {
    kind: AgreementKind;
    agreementId: number;
    currencyCode: string;
    adjustments: AgreementAdjustmentItem[];
    disabled?: boolean;
    attachedCharts?: Array<{ id: number; reference: string; entry_type?: string | null; customer_agreement_id?: number | null; owner_agreement_id?: number | null }>;
    pairedAgreementId?: number | null;
    pairedAgreements?: agreementApi.PairedAgreementSummary[];
    onAdjustmentsChanged: () => void;
}

export function WizardQueuedAdjustmentsSection({
    kind,
    agreementId,
    currencyCode,
    adjustments,
    disabled = false,
    attachedCharts = [],
    pairedAgreementId = null,
    pairedAgreements = [],
    onAdjustmentsChanged,
}: QueuedAdjustmentsPanelProps) {
    const isCustomer = kind === AgreementKind.Customer;
    const [showForm, setShowForm] = useState(false);
    const [partyScope, setPartyScope] = useState<'single' | 'both'>('single');
    const [selectedChartId, setSelectedChartId] = useState('');
    const [selectedPairedAgreementId, setSelectedPairedAgreementId] = useState('');
    const [businessDate, setBusinessDate] = useState('');
    const [adjType, setAdjType] = useState<'credit_note' | 'debit_note'>('credit_note');
    const [adjCategory, setAdjCategory] = useState('downtime_compensation');
    const [adjAmount, setAdjAmount] = useState('');
    const [adjReason, setAdjReason] = useState('');
    const [pairedType, setPairedType] = useState<'credit_note' | 'debit_note'>('credit_note');
    const [pairedCategory, setPairedCategory] = useState('downtime_compensation');
    const [pairedAmount, setPairedAmount] = useState('');
    const [pairedReason, setPairedReason] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [voiding, setVoiding] = useState<AgreementAdjustmentItem | null>(null);
    const [voidReason, setVoidReason] = useState('');
    const [error, setError] = useState<ApiError | null>(null);

    const selectedChart = attachedCharts.find(c => String(c.id) === selectedChartId);
    const chartPairedId = (chart?: { customer_agreement_id?: number | null; owner_agreement_id?: number | null }) =>
        chart ? (isCustomer ? chart.owner_agreement_id : chart.customer_agreement_id) ?? null : null;
    const fallbackPairedOptions = pairedAgreements.length > 0
        ? pairedAgreements
        : (pairedAgreementId ? [{ id: pairedAgreementId, reference: `Agreement #${pairedAgreementId}`, party_name: isCustomer ? 'Owner' : 'Customer' }] : []);
    const validSelectedPaired = fallbackPairedOptions.some(pa => String(pa.id) === selectedPairedAgreementId);
    const chosenManualPairedId = validSelectedPaired
        ? Number(selectedPairedAgreementId)
        : (fallbackPairedOptions[0]?.id ?? null);
    const effectivePairedAgreementId = selectedChart
        ? chartPairedId(selectedChart)
        : (chosenManualPairedId ?? chartPairedId(attachedCharts.find(c => (!c.entry_type || c.entry_type === 'combined') && chartPairedId(c))));
    const selectedChartSupportsBoth = selectedChart
        ? (!selectedChart.entry_type || selectedChart.entry_type === 'combined') && Boolean(chartPairedId(selectedChart))
        : (fallbackPairedOptions.length > 0
            || attachedCharts.some(c => (!c.entry_type || c.entry_type === 'combined') && Boolean(chartPairedId(c))));
    const hasCombinedOption = Boolean(effectivePairedAgreementId) && selectedChartSupportsBoth;
    const effectivePartyScope = partyScope === 'both' && hasCombinedOption ? 'both' : 'single';

    async function handleQueue(e: React.FormEvent) {
        e.preventDefault();
        if (!isPositiveDecimal(adjAmount) || !adjReason.trim() || submitting) return;
        if (effectivePartyScope === 'both' && (!isPositiveDecimal(pairedAmount) || !effectivePairedAgreementId)) return;
        setSubmitting(true);
        setError(null);
        try {
            if (effectivePartyScope === 'both' && effectivePairedAgreementId) {
                const customerPayload = {
                    adjustment_type: isCustomer ? adjType : pairedType,
                    category: isCustomer ? adjCategory : pairedCategory,
                    amount: isCustomer ? adjAmount : pairedAmount,
                    reason: (isCustomer ? adjReason : (pairedReason.trim() || adjReason)).trim(),
                };
                const ownerPayload = {
                    adjustment_type: isCustomer ? pairedType : adjType,
                    category: isCustomer ? pairedCategory : adjCategory,
                    amount: isCustomer ? pairedAmount : adjAmount,
                    reason: (isCustomer ? (pairedReason.trim() || adjReason) : adjReason).trim(),
                };
                await agreementApi.createAgreementAdjustment({
                    party_scope: 'both',
                    customer_agreement_id: isCustomer ? agreementId : effectivePairedAgreementId,
                    owner_agreement_id: isCustomer ? effectivePairedAgreementId : agreementId,
                    ...(selectedChartId ? { running_chart_id: Number(selectedChartId) } : {}),
                    ...(businessDate ? { business_date: businessDate } : {}),
                    customer: customerPayload,
                    owner: ownerPayload,
                });
            } else {
                await agreementApi.createAgreementAdjustment({
                    ...(isCustomer ? { customer_agreement_id: agreementId } : { owner_agreement_id: agreementId }),
                    ...(selectedChartId ? { running_chart_id: Number(selectedChartId) } : {}),
                    ...(businessDate ? { business_date: businessDate } : {}),
                    adjustment_type: adjType,
                    category: adjCategory,
                    amount: adjAmount,
                    reason: adjReason.trim(),
                });
            }
            setShowForm(false);
            setPartyScope('single');
            setSelectedChartId('');
            setSelectedPairedAgreementId('');
            setBusinessDate('');
            setAdjAmount('');
            setAdjReason('');
            setPairedAmount('');
            setPairedReason('');
            onAdjustmentsChanged();
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleVoid(e: React.FormEvent) {
        e.preventDefault();
        if (!voiding || !voidReason.trim() || submitting) return;
        setSubmitting(true);
        setError(null);
        try {
            await agreementApi.voidAgreementAdjustment(voiding.id, voiding.row_version, voidReason.trim());
            setVoiding(null);
            setVoidReason('');
            onAdjustmentsChanged();
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    return (
        <div className="rounded-xl border border-emerald-200 bg-emerald-50/40 p-4 space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h4 className="text-xs font-bold uppercase tracking-wider text-emerald-950">
                        Queued Agreement Adjustments ({adjustments.length} pending)
                    </h4>
                    <p className="text-xs text-emerald-800">
                        Authorized additions and deductions consolidate automatically into this {isCustomer ? 'invoice' : 'owner bill'}.
                    </p>
                </div>
                {!disabled && Object.hasOwn(agreementApi, 'createAgreementAdjustment') && typeof agreementApi.createAgreementAdjustment === 'function' && (
                    <Button type="button" variant="secondary" size="sm" onClick={() => setShowForm(v => !v)}>
                        {showForm ? 'Close Form' : '+ Queue Addition / Deduction'}
                    </Button>
                )}
            </div>

            <ErrorAlert error={error} inline />

            {showForm && (
                <form onSubmit={handleQueue} className="rounded-lg border border-emerald-200 bg-white p-3 space-y-3">
                    {(hasCombinedOption || attachedCharts.length > 0) && (
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            {hasCombinedOption && (
                                <Select
                                    label="Applies To"
                                    value={effectivePartyScope}
                                    onChange={e => setPartyScope(e.target.value as 'single' | 'both')}
                                    options={[
                                        { value: 'single', label: isCustomer ? 'Customer Only' : 'Owner Only' },
                                        { value: 'both', label: 'Both Customer & Owner' },
                                    ]}
                                />
                            )}
                            {effectivePartyScope === 'both' && !selectedChart && fallbackPairedOptions.length > 1 && (
                                <Select
                                    label={isCustomer ? 'Paired Owner Agreement' : 'Paired Customer Agreement'}
                                    value={String(effectivePairedAgreementId ?? '')}
                                    onChange={e => setSelectedPairedAgreementId(e.target.value)}
                                    options={fallbackPairedOptions.map(pa => ({
                                        value: String(pa.id),
                                        label: `${pa.reference} · ${pa.party_name}${pa.vehicle_numbers?.length ? ` (${pa.vehicle_numbers.join(', ')})` : ''}`,
                                    }))}
                                />
                            )}
                            {attachedCharts.length > 0 && (
                                <Select
                                    label="Linked Running Chart (Optional)"
                                    value={selectedChartId}
                                    onChange={e => setSelectedChartId(e.target.value)}
                                    options={[
                                        { value: '', label: 'Agreement-level (period scoped)' },
                                        ...attachedCharts.map(c => ({ value: String(c.id), label: c.reference })),
                                    ]}
                                />
                            )}
                            <Input
                                label="Business Date (Optional)"
                                type="date"
                                value={businessDate}
                                onChange={e => setBusinessDate(e.target.value)}
                            />
                        </div>
                    )}
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <Select
                            label="Adjustment Effect"
                            value={adjType}
                            onChange={e => setAdjType(e.target.value as 'credit_note' | 'debit_note')}
                            options={[
                                { value: 'credit_note', label: isCustomer ? 'Deduction / Credit Rebate' : 'Deduction from Owner Payout' },
                                { value: 'debit_note', label: isCustomer ? 'Addition / Extra Charge' : 'Addition / Extra Allowance' },
                            ]}
                            required
                        />
                        <Select
                            label="Category"
                            value={adjCategory}
                            onChange={e => setAdjCategory(e.target.value)}
                            options={ADJUSTMENT_CATEGORIES}
                            required
                        />
                        <Input
                            label={`Amount (${currencyCode})`}
                            type="number"
                            step="0.000001"
                            min="0.000001"
                            value={adjAmount}
                            onChange={e => setAdjAmount(e.target.value)}
                            required
                        />
                    </div>
                    <Textarea
                        label="Justification / Description"
                        rows={2}
                        value={adjReason}
                        onChange={e => setAdjReason(e.target.value)}
                        placeholder="Reason to appear on the consolidated document..."
                        required
                    />
                    {effectivePartyScope === 'both' && (
                        <div className="rounded-lg border border-indigo-200 bg-indigo-50/40 p-3 space-y-2">
                            <div className="text-xs font-semibold text-indigo-900">
                                Correlated {isCustomer ? 'Owner' : 'Customer'} Side Adjustment
                            </div>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <Select
                                    label="Paired Effect"
                                    value={pairedType}
                                    onChange={e => setPairedType(e.target.value as 'credit_note' | 'debit_note')}
                                    options={[
                                        { value: 'credit_note', label: 'Deduction / Credit Note' },
                                        { value: 'debit_note', label: 'Addition / Debit Note' },
                                    ]}
                                />
                                <Select
                                    label="Paired Category"
                                    value={pairedCategory}
                                    onChange={e => setPairedCategory(e.target.value)}
                                    options={ADJUSTMENT_CATEGORIES}
                                />
                                <Input
                                    label={`Paired Amount (${currencyCode})`}
                                    type="number"
                                    step="0.000001"
                                    min="0.000001"
                                    value={pairedAmount}
                                    onChange={e => setPairedAmount(e.target.value)}
                                    required
                                />
                            </div>
                            <Textarea
                                label="Paired Reason (Optional, defaults to above)"
                                rows={2}
                                value={pairedReason}
                                onChange={e => setPairedReason(e.target.value)}
                            />
                        </div>
                    )}
                    <div className="flex justify-end gap-2">
                        <Button type="button" variant="secondary" size="sm" onClick={() => setShowForm(false)} disabled={submitting}>
                            Cancel
                        </Button>
                        <Button type="submit" variant="primary" size="sm" loading={submitting} disabled={!isPositiveDecimal(adjAmount) || !adjReason.trim() || (effectivePartyScope === 'both' && !isPositiveDecimal(pairedAmount))}>
                            Save Queued Adjustment
                        </Button>
                    </div>
                </form>
            )}

            {adjustments.length > 0 ? (
                <ul className="divide-y divide-emerald-100 rounded-lg border border-emerald-200 bg-white text-xs">
                    {adjustments.map(adj => (
                        <li key={adj.id} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2">
                            <div className="space-y-0.5">
                                <div>
                                    <span className="font-mono font-bold text-slate-900">{adj.reference}</span>{' '}
                                    <span className={adj.adjustment_type === 'debit_note' ? 'font-semibold text-emerald-700' : 'font-semibold text-rose-700'}>
                                        {adj.adjustment_type === 'debit_note' ? '+' : '-'}
                                        <MoneyDisplay value={adj.amount} currency={currencyCode} preservePrecision />
                                    </span>{' '}
                                    <span className="text-slate-600">· {adj.category_label || adj.category} · {adj.reason}</span>
                                </div>
                                <div className="flex flex-wrap gap-1.5 text-[10px]">
                                    {adj.party_scope && (
                                        <span className={`rounded px-1.5 py-0.5 font-medium ${adj.party_scope === 'both' ? 'bg-indigo-100 text-indigo-800' : 'bg-slate-100 text-slate-700'}`}>
                                            {adj.party_scope_label ?? adj.party_scope}
                                        </span>
                                    )}
                                    {adj.running_chart && (
                                        <span className="rounded bg-blue-50 px-1.5 py-0.5 font-medium text-blue-800">
                                            Chart: {adj.running_chart.reference}
                                        </span>
                                    )}
                                    {adj.vehicle && (
                                        <span className="rounded bg-slate-100 px-1.5 py-0.5 text-slate-700">
                                            {adj.vehicle.label ?? adj.vehicle.registration_number}
                                        </span>
                                    )}
                                    {adj.driver_employee && (
                                        <span className="rounded bg-purple-50 px-1.5 py-0.5 text-purple-800">
                                            Driver: {adj.driver_employee.name}
                                        </span>
                                    )}
                                    {adj.business_date && (
                                        <span className="rounded bg-slate-50 px-1.5 py-0.5 text-slate-500">
                                            Date: {formatBusinessDate(adj.business_date)}
                                        </span>
                                    )}
                                </div>
                            </div>
                            {!disabled && Object.hasOwn(agreementApi, 'voidAgreementAdjustment') && typeof agreementApi.voidAgreementAdjustment === 'function' && (adj.status === 'authorized' || adj.status === 'draft') && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="text-rose-600 hover:text-rose-800"
                                    onClick={() => {
                                        setVoiding(adj);
                                        setVoidReason('');
                                    }}
                                >
                                    Void
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
            ) : (
                <p className="text-xs text-slate-500">No pending queued adjustments on this agreement.</p>
            )}

            {voiding && (
                <form onSubmit={handleVoid} className="flex flex-wrap items-end gap-2 rounded-lg border border-rose-200 bg-rose-50/70 p-3">
                    <div className="min-w-[200px] flex-1">
                        <Input
                            label={`Void Reason for ${voiding.reference}`}
                            value={voidReason}
                            onChange={e => setVoidReason(e.target.value)}
                            placeholder="Specify why this queued adjustment is voided..."
                            required
                        />
                    </div>
                    <div className="flex gap-2">
                        <Button type="button" variant="secondary" size="sm" onClick={() => setVoiding(null)} disabled={submitting}>
                            Cancel
                        </Button>
                        <Button type="submit" variant="danger" size="sm" loading={submitting} disabled={!voidReason.trim()}>
                            Confirm Void
                        </Button>
                    </div>
                </form>
            )}
        </div>
    );
}

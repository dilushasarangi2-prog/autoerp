/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { exportDocument } from '@/shared/utils/reportExport';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Modal } from '@/shared/components/Modal';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { formatBusinessDate, businessDateInputValue } from '@/shared/utils/businessDate';
import { useApi } from '@/shared/hooks/useApi';
import { compareDecimalStrings, isPositiveDecimal } from '@/shared/utils/decimal';
import { formatMoney } from '@/shared/utils/formatMoney';
import { listUsableRefundPaymentMethods } from '@/modules/payment/paymentApi';
import { lineIsValid, linePayload, paymentMethodKind } from '@/modules/payment/paymentLineInput';
import { PaymentMethodFields } from '@/modules/payment/components/PaymentMethodFields';
import {
    ADJUSTMENT_CATEGORIES,
    AgreementKind,
    AgreementStatus,
    type Agreement,
} from './agreements';
import * as agreementApi from './agreementApi';
import {
    getAgreementFinancialSummary,
    createAgreementFinancialAdjustment,
    createAgreementAdjustment,
    voidAgreementAdjustment,
    listBillingCycles,
    getBillingCycleExportUrl,
    reverseAgreementPayment,
    refundAgreementPayment,
    getPaymentReceiptPrintUrl,
    type AgreementAdjustmentItem,
    type AgreementFinancialSummary,
    type BillingCycle,
    type AgreementPayment,
} from './agreementApi';
import { BillingCycleWizardModal } from './BillingCycleWizardModal';
import { OwnerSettlementModal } from './OwnerSettlementModal';
import { computeSafeBillingPeriod, formatBillingModeLabel } from './billingPresentation';
import { ReassignmentHistoryPanel } from './ReassignmentHistoryPanel';
import { AgreementPaymentModal } from './AgreementPaymentModal';
import { RentalBillingDocumentDetailModal } from './RentalBillingDocumentDetailModal';
import { RentalDocumentStatusBadge } from './RentalDocumentStatusBadge';
import { allocateDeposit } from './depositApi';

interface Props {
    kind: AgreementKind;
    agreement: Agreement;
    canManageAdjustments: boolean;
}

function smallerAmount(first: string, second: string): string {
    return compareDecimalStrings(first, second) <= 0 ? first : second;
}

export function AgreementFinancialSummaryPanel({ kind, agreement, canManageAdjustments }: Props) {
    const [summary, setSummary] = useState<AgreementFinancialSummary | null>(null);
    const [revision, setRevision] = useState(0);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);
    const [showAdjustmentDialog, setShowAdjustmentDialog] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [feedback, setFeedback] = useState<string | null>(null);
    const [selectedDocumentId, setSelectedDocumentId] = useState<number | null>(null);

    // Adjustment Form state
    const [adjustmentType, setAdjustmentType] = useState<'credit_note' | 'debit_note'>('credit_note');
    const [amount, setAmount] = useState('');
    const [reason, setReason] = useState('');
    const [invoiceDate, setInvoiceDate] = useState(businessDateInputValue);
    const [dueDate, setDueDate] = useState('');
    const [exchangeRate, setExchangeRate] = useState('1.000000');
    const [targetInvoiceId, setTargetInvoiceId] = useState<number | null>(null);
    const adjustmentRequestKeys = useRef(new Map<string, string>());

    // Deposit Allocation Dialog state
    const [showDepositAllocateDialog, setShowDepositAllocateDialog] = useState(false);
    const [selectedDepositPaymentId, setSelectedDepositPaymentId] = useState<number | null>(null);
    const [selectedTargetInvoiceId, setSelectedTargetInvoiceId] = useState<number | null>(null);
    const [depositAllocateAmount, setDepositAllocateAmount] = useState('');
    const [depositSubmitting, setDepositSubmitting] = useState(false);

    // Billing Cycle state
    const [billingCycles, setBillingCycles] = useState<BillingCycle[]>([]);
    const [selectedCycle, setSelectedCycle] = useState<BillingCycle | 'new' | null>(null);
    const [showCycleModal, setShowCycleModal] = useState(false);
    const [showOwnerSettlementModal, setShowOwnerSettlementModal] = useState(false);

    // Queued Agreement Adjustments (consolidates into next Customer Invoice / Owner Bill)
    const [queuedAdjustments, setQueuedAdjustments] = useState<AgreementAdjustmentItem[]>([]);
    const [showQueueAdjustmentDialog, setShowQueueAdjustmentDialog] = useState(false);
    const [queueType, setQueueType] = useState<'credit_note' | 'debit_note'>('credit_note');
    const [queueCategory, setQueueCategory] = useState('downtime_compensation');
    const [queueAmount, setQueueAmount] = useState('');
    const [queueReason, setQueueReason] = useState('');
    const [queueSubmitting, setQueueSubmitting] = useState(false);
    const [voidingAdjustment, setVoidingAdjustment] = useState<AgreementAdjustmentItem | null>(null);
    const [voidAdjReason, setVoidAdjReason] = useState('');
    const [voidAdjSubmitting, setVoidAdjSubmitting] = useState(false);

    // Payment Modal state
    const [showPaymentModal, setShowPaymentModal] = useState(false);
    const [selectedPaymentForAllocation, setSelectedPaymentForAllocation] = useState<AgreementPayment | null>(null);
    const [initialPaymentInvoiceId, setInitialPaymentInvoiceId] = useState<number | null>(null);
    const [reversalTarget, setReversalTarget] = useState<AgreementPayment | null>(null);
    const [reversalReason, setReversalReason] = useState('');
    const [reversalSubmitting, setReversalSubmitting] = useState(false);
    const [reversalError, setReversalError] = useState<ApiError | null>(null);

    // Refund Modal state
    const [refundTarget, setRefundTarget] = useState<AgreementPayment | null>(null);
    const [showRefundModal, setShowRefundModal] = useState(false);
    const [refundAmount, setRefundAmount] = useState('');
    const [refundMethodId, setRefundMethodId] = useState('');
    const [refundDate, setRefundDate] = useState(businessDateInputValue);
    const [refundReference, setRefundReference] = useState('');
    const [refundRate, setRefundRate] = useState('');
    const [refundMetadata, setRefundMetadata] = useState<Record<string, string>>({});
    const [refundReason, setRefundReason] = useState('');
    const [refundSubmitting, setRefundSubmitting] = useState(false);
    const [refundError, setRefundError] = useState<ApiError | null>(null);
    const today = businessDateInputValue();

    const refundDirection = kind === AgreementKind.Customer ? 'outbound' : 'inbound';
    const methodsApi = useApi(
        signal => listUsableRefundPaymentMethods({ per_page: 100, direction: refundDirection }, signal),
        [refundDirection],
        showRefundModal,
    );
    const paymentMethods = useMemo(() => methodsApi.data?.data ?? [], [methodsApi.data?.data]);
    const refundMethod = paymentMethods.find(method => String(method.id) === refundMethodId);
    const refundLine = { key: 1, paymentMethodId: refundMethodId, amount: refundAmount, reference: refundReference, metadata: refundMetadata };
    const validRefundDate = !!refundTarget && refundDate >= refundTarget.payment_date && refundDate <= today;
    const canRefund = !!refundTarget && validRefundDate && !refundSubmitting
        && isPositiveDecimal(refundAmount) && compareDecimalStrings(refundAmount, refundTarget.unapplied_amount) <= 0
        && isPositiveDecimal(refundRate) && refundReason.trim() !== ''
        && lineIsValid(refundLine, refundMethod, '', refundDirection);

    useEffect(() => {
        if (showRefundModal && !refundMethodId && paymentMethods.length > 0) {
            queueMicrotask(() => setRefundMethodId(String(paymentMethods[0].id)));
        }
    }, [showRefundModal, refundMethodId, paymentMethods]);

    useEffect(() => {
        const controller = new AbortController();
        getAgreementFinancialSummary(kind, agreement.id, controller.signal)
            .then(data => {
                if (!controller.signal.aborted) {
                    setSummary(data);
                    setError(null);
                }
            })
            .catch(failure => {
                if (!controller.signal.aborted) {
                    setSummary(null);
                    setError(toApiError(failure));
                }
            })
            .finally(() => {
                if (!controller.signal.aborted) {
                    setLoading(false);
                }
            });

        listBillingCycles(agreement.id, kind)
            .then(res => {
                if (!controller.signal.aborted) {
                    setBillingCycles(res.data);
                }
            })
            .catch(() => {});

        if (Object.hasOwn(agreementApi, 'listAgreementAdjustments') && typeof agreementApi.listAgreementAdjustments === 'function') {
            agreementApi.listAgreementAdjustments({
                agreement_id: agreement.id,
                kind: kind === AgreementKind.Customer ? 'customer' : 'owner',
                per_page: 50,
            })
                .then(res => {
                    if (!controller.signal.aborted) {
                        setQueuedAdjustments(res.data ?? []);
                    }
                })
                .catch(() => {});
        }

        return () => controller.abort();
    }, [kind, agreement.id, agreement.row_version, revision]);

    async function handleQueueAdjustment(e: React.FormEvent) {
        e.preventDefault();
        if (!isPositiveDecimal(queueAmount) || !queueReason.trim() || queueSubmitting) return;
        setQueueSubmitting(true);
        setError(null);
        setFeedback(null);
        try {
            const created = await createAgreementAdjustment({
                ...(kind === AgreementKind.Customer
                    ? { customer_agreement_id: agreement.id }
                    : { owner_agreement_id: agreement.id }),
                adjustment_type: queueType,
                category: queueCategory,
                amount: queueAmount,
                reason: queueReason.trim(),
            });
            setFeedback(`Queued ${created.reference} for next consolidated ${kind === AgreementKind.Customer ? 'invoice' : 'owner bill'}.`);
            setShowQueueAdjustmentDialog(false);
            setQueueAmount('');
            setQueueReason('');
            reloadSummary();
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setQueueSubmitting(false);
        }
    }

    async function handleVoidQueuedAdjustment(e: React.FormEvent) {
        e.preventDefault();
        if (!voidingAdjustment || !voidAdjReason.trim() || voidAdjSubmitting) return;
        setVoidAdjSubmitting(true);
        setError(null);
        setFeedback(null);
        try {
            await voidAgreementAdjustment(voidingAdjustment.id, voidingAdjustment.row_version, voidAdjReason.trim());
            setFeedback(`Voided queued adjustment ${voidingAdjustment.reference}.`);
            setVoidingAdjustment(null);
            setVoidAdjReason('');
            reloadSummary();
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setVoidAdjSubmitting(false);
        }
    }

    function reloadSummary() {
        setLoading(true);
        setRevision(r => r + 1);
    }

    async function handleIssueAdjustment(e: React.FormEvent) {
        e.preventDefault();
        if (!isPositiveDecimal(amount) || !reason.trim() || (targetInvoiceId !== null && !adjustmentTarget)) return;

        setSubmitting(true);
        setError(null);
        setFeedback(null);

        try {
            const payload = {
                expected_version: agreement.row_version,
                adjustment_type: adjustmentType,
                amount,
                reason: reason.trim(),
                invoice_date: invoiceDate,
                due_date: dueDate || null,
                exchange_rate: exchangeRate || '1.000000',
                target_invoice_id: adjustmentType === 'credit_note' && summary?.can_apply_credit ? targetInvoiceId : null,
            };
            const signature = JSON.stringify([kind, agreement.id, payload]);
            const key = adjustmentRequestKeys.current.get(signature) ?? globalThis.crypto.randomUUID();
            adjustmentRequestKeys.current.set(signature, key);
            const result = await createAgreementFinancialAdjustment(kind, agreement.id, { ...payload, idempotency_key: key });
            adjustmentRequestKeys.current.delete(signature);

            setFeedback(
                result.status === 'draft' ? `Created draft ${result.invoice_number}. It will affect balances after posting.`
                    : ['posted', 'partially_paid', 'paid'].includes(result.status)
                        ? `Posted ${result.invoice_number}.`
                        : `Document ${result.invoice_number} is ${result.status}.`,
            );
            setShowAdjustmentDialog(false);
            setAmount('');
            setReason('');
            setDueDate('');
            setTargetInvoiceId(null);
            reloadSummary();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleAllocateDeposit(e: React.FormEvent) {
        e.preventDefault();
        if (!selectedDeposit || !depositInvoice || !canAllocateDeposit) return;

        setDepositSubmitting(true);
        setError(null);
        setFeedback(null);

        try {
            await allocateDeposit(agreement.id, {
                payment_id: selectedDeposit.id,
                expected_version: selectedDeposit.row_version,
                invoice_id: depositInvoice.id,
                amount: depositAllocateAmount,
            });

            setFeedback('Successfully allocated security deposit against invoice.');
            setShowDepositAllocateDialog(false);
            setSelectedDepositPaymentId(null);
            setSelectedTargetInvoiceId(null);
            setDepositAllocateAmount('');
            reloadSummary();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setDepositSubmitting(false);
        }
    }

    async function handleExecuteRefund(e: React.FormEvent) {
        e.preventDefault();
        if (!refundTarget || !refundMethod || !canRefund) return;

        const methodPayload = linePayload(refundLine, refundMethod, refundDirection);
        setRefundSubmitting(true);
        setRefundError(null);
        try {
            await refundAgreementPayment(kind, agreement.id, refundTarget.id, {
                amount: refundAmount,
                payment_method_id: refundMethod.id,
                refund_date: refundDate,
                exchange_rate: refundRate,
                reason: refundReason.trim(),
                reference_number: methodPayload.reference_number,
                external_bank_name: methodPayload.external_bank_name,
                external_bank_branch: methodPayload.external_bank_branch,
                instrument_number: methodPayload.instrument_number,
                instrument_date: methodPayload.instrument_date,
                expected_version: refundTarget.row_version,
            });
            setFeedback(`Refund for ${refundTarget.payment_number} processed successfully.`);
            setShowRefundModal(false);
            setRefundTarget(null);
            setRefundAmount('');
            setRefundReason('');
            setRefundReference('');
            reloadSummary();
        } catch (err) {
            setRefundError(toApiError(err));
        } finally {
            setRefundSubmitting(false);
        }
    }

    if (loading && !summary) {
        return <LoadingState label="Loading agreement financial position..." />;
    }

    const cur = summary?.agreement.currency.code ?? agreement.currency.code;
    const isCustomer = kind === AgreementKind.Customer;
    const permissions = summary?.payment_capabilities;
    const canRecordPayment = permissions?.record;
    const netAccountBalance = summary?.summary.net_account_balance;
    const netBalance = netAccountBalance ?? summary?.summary.net_document_balance;
    const settleableDocuments = (summary?.documents ?? []).filter(document => document.can_settle);
    const openDocuments = settleableDocuments.filter(document => document.currency_id === agreement.currency.id);
    const openDocumentIds = new Set(openDocuments.map(document => document.id));
    const openDeposits = (summary?.deposit?.payments ?? []).filter(payment => isPositiveDecimal(payment.unapplied_amount)
        && (payment.posting_status === 'posted' || (permissions?.post_deposit
            && ['draft', 'submitted', 'approved'].includes(payment.document_status)
            && ['not_posted', 'failed'].includes(payment.posting_status))));
    const selectedDeposit = openDeposits.find(payment => payment.id === selectedDepositPaymentId);
    const depositInvoice = openDocuments.find(document => document.id === selectedTargetInvoiceId);
    const depositLimit = selectedDeposit && depositInvoice
        ? smallerAmount(selectedDeposit.unapplied_amount, depositInvoice.balance_due) : '';
    const canAllocateDeposit = isPositiveDecimal(depositAllocateAmount) && depositLimit !== ''
        && compareDecimalStrings(depositAllocateAmount, depositLimit) <= 0;
    const adjustmentTarget = openDocuments.find(document => document.id === targetInvoiceId);
    const documentOptions = openDocuments.map(document => ({
        value: String(document.id),
        label: `${document.invoice_number} (${formatBusinessDate(document.invoice_date)}) · ${cur} ${formatMoney(document.balance_due, '', 6)} due`,
    }));

    return (
        <div className="space-y-6" aria-label="Agreement financial summary">
            <ErrorAlert error={error} inline />
            {loading && <LoadingState label="Refreshing agreement financial position..." />}
            {!summary && error && <Button variant="secondary" onClick={reloadSummary}>Retry</Button>}

            {feedback && (
                <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-900 flex items-center justify-between">
                    <span role="status">{feedback}</span>
                    <Button variant="ghost" onClick={() => setFeedback(null)}>Dismiss</Button>
                </div>
            )}

            {summary && !loading && (
                <>
                    {/* Key Metrics Cards */}
                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-7">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold text-slate-500 uppercase tracking-wider">{isCustomer ? 'Total invoiced' : 'Total billed'}</span>
                            <div className="mt-1 text-lg font-bold text-slate-900">
                                <MoneyDisplay value={summary.summary.total_invoiced} currency={cur} preservePrecision />
                            </div>
                            <span className="text-[11px] text-slate-400">Posted charges including debit notes</span>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold text-slate-500 uppercase tracking-wider">{isCustomer ? 'Receipts applied' : 'Disbursements applied'}</span>
                            <div className="mt-1 text-lg font-bold text-emerald-600">
                                <MoneyDisplay value={summary.summary.total_paid} currency={cur} preservePrecision />
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold text-slate-500 uppercase tracking-wider">Credit Notes</span>
                            <div className="mt-1 text-lg font-bold text-amber-600">
                                <MoneyDisplay value={summary.summary.total_credit_notes} currency={cur} preservePrecision />
                            </div>
                            <span className="text-[11px] text-slate-400">Posted allowances and rebates</span>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold text-slate-500 uppercase tracking-wider">Debit Notes</span>
                            <div className="mt-1 text-lg font-bold text-indigo-600">
                                <MoneyDisplay value={summary.summary.total_debit_notes} currency={cur} preservePrecision />
                            </div>
                            <span className="text-[11px] text-slate-400">Posted additional charges</span>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold text-slate-500 uppercase tracking-wider">Balance Due</span>
                            <div className="mt-1 text-lg font-bold text-rose-600">
                                <MoneyDisplay value={summary.summary.total_remaining_balance} currency={cur} preservePrecision />
                            </div>
                            <span className="text-[11px] text-slate-400">{isCustomer ? 'Open receivables' : 'Open payables'}</span>
                            {isPositiveDecimal(summary.summary.total_overpayments) && (
                                <div className="text-xs text-slate-600">
                                    Overpayments <MoneyDisplay value={summary.summary.total_overpayments} currency={cur} preservePrecision />
                                </div>
                            )}
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold text-slate-500 uppercase tracking-wider">Unallocated Credit</span>
                            <div className="mt-1 text-lg font-bold text-slate-700">
                                <MoneyDisplay value={summary.summary.total_unallocated_credit} currency={cur} preservePrecision />
                            </div>
                            <span className="text-[11px] text-slate-400">Available credit balance</span>
                        </div>

                        {netBalance != null && <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold text-slate-500 uppercase tracking-wider">{netAccountBalance != null ? 'Net Account Standing' : 'Net Document Balance'}</span>
                            <div className={`mt-1 text-lg font-bold ${Number(netBalance) > 0 ? 'text-rose-600' : Number(netBalance) < 0 ? 'text-emerald-600' : 'text-slate-700'}`}>
                                <MoneyDisplay value={netBalance} currency={cur} preservePrecision />
                            </div>
                            <span className="text-[11px] text-slate-400">{netAccountBalance != null ? 'Open balance less credits, overpayments and agreement advances' : 'Open balance less credits and overpayments'}</span>
                        </div>}
                    </div>

                    {(isPositiveDecimal(summary.summary.total_unposted_charges) || isPositiveDecimal(summary.summary.total_unposted_credits)) && (
                        <p className="text-sm text-slate-600">
                            Awaiting posting · Charges <MoneyDisplay value={summary.summary.total_unposted_charges} currency={cur} preservePrecision />
                            {' · Credit notes '}<MoneyDisplay value={summary.summary.total_unposted_credits} currency={cur} preservePrecision />
                        </p>
                    )}

                    {/* Security Deposit Summary (Customer Agreements) */}
                    {summary.deposit && (
                        <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 flex flex-wrap items-center justify-between gap-4">
                            <div>
                                <h4 className="text-xs font-bold text-slate-700 uppercase tracking-wider">Security Deposit Status</h4>
                                <div className="mt-1 flex items-center gap-3 text-sm">
                                    <span>Required: <span className="font-semibold">{summary.deposit.requirement ? <MoneyDisplay value={summary.deposit.requirement} currency={cur} preservePrecision /> : 'None'}</span></span>
                                    <span>·</span>
                                    <span>Collected: <span className="font-semibold text-emerald-700"><MoneyDisplay value={summary.deposit.net_receipts} currency={cur} preservePrecision /></span> ({summary.deposit.receipts_count} receipt{summary.deposit.receipts_count === 1 ? '' : 's'})</span>
                                    {summary.deposit.unapplied_receipts != null && (
                                        <span>Unapplied <MoneyDisplay value={summary.deposit.unapplied_receipts} currency={cur} preservePrecision /></span>
                                    )}
                                    {isPositiveDecimal(summary.deposit.pending_receipts) && (
                                        <span>Unposted reservations <MoneyDisplay value={summary.deposit.pending_receipts} currency={cur} preservePrecision /></span>
                                    )}
                                    {summary.deposit.remaining && isPositiveDecimal(summary.deposit.remaining) && (
                                        <>
                                            <span>·</span>
                                            <span>Remaining Requirement: <span className="font-semibold text-amber-700"><MoneyDisplay value={summary.deposit.remaining} currency={cur} preservePrecision /></span></span>
                                        </>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Actions Bar */}
                    <div className="flex items-center justify-between">
                        <h3 className="text-base font-semibold text-slate-900">Linked Financial Documents</h3>
                        <div className="flex items-center gap-2">
                            {isCustomer && permissions?.allocate && openDeposits.length > 0 && openDocuments.length > 0 && (
                                <Button
                                    variant="secondary"
                                    onClick={() => {
                                        const [deposit] = openDeposits;
                                        const [invoice] = openDocuments;
                                        setSelectedDepositPaymentId(deposit.id);
                                        setSelectedTargetInvoiceId(invoice.id);
                                        setDepositAllocateAmount(smallerAmount(deposit.unapplied_amount, invoice.balance_due));
                                        setShowDepositAllocateDialog(true);
                                    }}
                                >
                                    Allocate Security Deposit
                                </Button>
                            )}
                            {!isCustomer && canManageAdjustments && agreement.status === AgreementStatus.Active && (
                                <Button
                                    variant="secondary"
                                    onClick={() => setShowOwnerSettlementModal(true)}
                                >
                                    Generate Owner Settlement Bill
                                </Button>
                            )}
                            {canRecordPayment && agreement.status === AgreementStatus.Active && (
                                <Button
                                    variant="primary"
                                    onClick={() => {
                                        setSelectedPaymentForAllocation(null);
                                        setInitialPaymentInvoiceId(null);
                                        setShowPaymentModal(true);
                                    }}
                                >
                                    {isCustomer ? '+ Receive Payment / Advance' : '+ Disburse Payment'}
                                </Button>
                            )}
                            {canManageAdjustments && agreement.status !== AgreementStatus.Draft && (
                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        variant="secondary"
                                        onClick={() => setShowQueueAdjustmentDialog(v => !v)}
                                    >
                                        + Queue Addition / Deduction
                                    </Button>
                                    <details className="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1">
                                        <summary className="cursor-pointer text-xs font-medium text-slate-600 hover:text-slate-900">
                                            Advanced / Post-Invoice Correction
                                        </summary>
                                        <div className="mt-1.5">
                                            <Button
                                                variant="secondary"
                                                onClick={() => setShowAdjustmentDialog(true)}
                                            >
                                                + Issue Credit / Debit Note
                                            </Button>
                                        </div>
                                    </details>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Security Deposit Allocation Dialog */}
                    {showDepositAllocateDialog && (
                        <form onSubmit={handleAllocateDeposit} className="rounded-xl border border-emerald-200 bg-emerald-50/40 p-5 space-y-4 shadow-sm">
                            <div className="flex items-center justify-between border-b border-emerald-100 pb-2">
                                <h4 className="text-sm font-semibold text-slate-900">
                                    Allocate Security Deposit Against Rental Invoice
                                </h4>
                                <Button type="button" variant="ghost" onClick={() => setShowDepositAllocateDialog(false)}>
                                    Cancel
                                </Button>
                            </div>

                            <p className="text-xs text-slate-600">
                                Allocate held security deposit funds to legally reduce or settle outstanding rental invoice balances.
                            </p>

                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <Select
                                    label="Deposit Payment Receipt"
                                    value={selectedDepositPaymentId ? String(selectedDepositPaymentId) : ''}
                                    onChange={e => {
                                        const payment = openDeposits.find(p => String(p.id) === e.target.value);
                                        setSelectedDepositPaymentId(payment?.id ?? null);
                                        setDepositAllocateAmount(payment && depositInvoice
                                            ? smallerAmount(payment.unapplied_amount, depositInvoice.balance_due) : '');
                                    }}
                                    options={[
                                        { value: '', label: 'Select Deposit Payment...' },
                                        ...(openDeposits.map(p => ({
                                            value: String(p.id),
                                            label: `${p.payment_number} · Available ${cur} ${formatMoney(p.unapplied_amount, '', 6)}`,
                                        }))),
                                    ]}
                                    required
                                />

                                <Select
                                    label="Target Outstanding Invoice"
                                    value={selectedTargetInvoiceId ? String(selectedTargetInvoiceId) : ''}
                                    onChange={e => {
                                        const invoice = openDocuments.find(document => String(document.id) === e.target.value);
                                        setSelectedTargetInvoiceId(invoice?.id ?? null);
                                        setDepositAllocateAmount(invoice && selectedDeposit
                                            ? smallerAmount(selectedDeposit.unapplied_amount, invoice.balance_due) : '');
                                    }}
                                    options={[
                                        { value: '', label: 'Select Outstanding Invoice...' },
                                        ...documentOptions,
                                    ]}
                                    required
                                />

                                <Input
                                    label={`Amount to Allocate (${cur})`}
                                    type="number"
                                    step="0.000001"
                                    min="0.000001"
                                    max={depositLimit || undefined}
                                    value={depositAllocateAmount}
                                    onChange={e => setDepositAllocateAmount(e.target.value)}
                                    placeholder="0.000000"
                                    required
                                />
                            </div>

                            <div className="flex justify-end gap-2 pt-2">
                                <Button type="button" variant="secondary" onClick={() => setShowDepositAllocateDialog(false)} disabled={depositSubmitting}>
                                    Cancel
                                </Button>
                                <Button type="submit" variant="primary" loading={depositSubmitting} disabled={!canAllocateDeposit}>
                                    Confirm Deposit Allocation
                                </Button>
                            </div>
                        </form>
                    )}

                    {/* Queued Adjustment Form (consolidates into next Customer Invoice / Owner Bill) */}
                    {showQueueAdjustmentDialog && (
                        <form onSubmit={handleQueueAdjustment} className="rounded-xl border border-emerald-200 bg-emerald-50/40 p-5 space-y-4 shadow-sm">
                            <div className="flex items-center justify-between border-b border-emerald-100 pb-2">
                                <div>
                                    <h4 className="text-sm font-semibold text-slate-900">
                                        Queue Addition or Deduction for {agreement.reference}
                                    </h4>
                                    <p className="text-xs text-slate-600">
                                        Automatically consolidates as an itemized line in the next {isCustomer ? 'Consolidated Billing Cycle Invoice' : 'Owner Settlement Bill'} instead of creating a separate note.
                                    </p>
                                </div>
                                <Button type="button" variant="ghost" onClick={() => setShowQueueAdjustmentDialog(false)}>
                                    Cancel
                                </Button>
                            </div>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <Select
                                    label="Queue Adjustment Effect"
                                    value={queueType}
                                    onChange={e => setQueueType(e.target.value as 'credit_note' | 'debit_note')}
                                    options={[
                                        { value: 'credit_note', label: isCustomer ? 'Deduction / Credit Rebate' : 'Deduction from Owner Payout' },
                                        { value: 'debit_note', label: isCustomer ? 'Addition / Extra Charge' : 'Addition / Extra Allowance' },
                                    ]}
                                    required
                                />
                                <Select
                                    label="Adjustment Category"
                                    value={queueCategory}
                                    onChange={e => setQueueCategory(e.target.value)}
                                    options={ADJUSTMENT_CATEGORIES}
                                    required
                                />
                                <Input
                                    label={`Queued Amount (${cur})`}
                                    type="number"
                                    step="0.000001"
                                    min="0.000001"
                                    value={queueAmount}
                                    onChange={e => setQueueAmount(e.target.value)}
                                    placeholder="0.000000"
                                    required
                                />
                            </div>
                            <Textarea
                                label="Justification / Line Description"
                                value={queueReason}
                                onChange={e => setQueueReason(e.target.value)}
                                placeholder="Describe the addition or deduction to display on the consolidated invoice/bill..."
                                required
                            />
                            <div className="flex justify-end gap-2 pt-2">
                                <Button type="button" variant="secondary" onClick={() => setShowQueueAdjustmentDialog(false)} disabled={queueSubmitting}>
                                    Cancel
                                </Button>
                                <Button type="submit" variant="primary" loading={queueSubmitting} disabled={!isPositiveDecimal(queueAmount) || !queueReason.trim()}>
                                    Queue for Next Consolidated {isCustomer ? 'Invoice' : 'Bill'}
                                </Button>
                            </div>
                        </form>
                    )}

                    {/* Adjustment Dialog */}
                    {showAdjustmentDialog && (
                        <form onSubmit={handleIssueAdjustment} className="rounded-xl border border-blue-200 bg-blue-50/40 p-5 space-y-4 shadow-sm">
                            <div className="flex items-center justify-between border-b border-blue-100 pb-2">
                                <div>
                                    <h4 className="text-sm font-semibold text-slate-900">
                                        Issue Financial Adjustment for {agreement.reference}
                                    </h4>
                                    <p className="text-xs text-slate-600">
                                        For post-posting corrections to already issued invoices/bills. To include an addition or deduction inside the next consolidated invoice/bill, use &quot;+ Queue Addition / Deduction&quot;.
                                    </p>
                                </div>
                                <Button type="button" variant="ghost" onClick={() => setShowAdjustmentDialog(false)}>
                                    Cancel
                                </Button>
                            </div>

                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                <Select
                                    label="Adjustment Type"
                                    value={adjustmentType}
                                    onChange={e => {
                                        setAdjustmentType(e.target.value as 'credit_note' | 'debit_note');
                                        setTargetInvoiceId(null);
                                    }}
                                    options={[
                                        { value: 'credit_note', label: isCustomer ? 'Credit Note (Reduce Receivable)' : 'Credit Note (Reduce Payable)' },
                                        { value: 'debit_note', label: isCustomer ? 'Debit Note (Increase Receivable)' : 'Debit Note (Increase Payable)' },
                                    ]}
                                    required
                                />

                                <Input
                                    label={`Amount (${cur})`}
                                    type="number"
                                    step="0.000001"
                                    min="0.000001"
                                    value={amount}
                                    onChange={e => setAmount(e.target.value)}
                                    placeholder="0.000000"
                                    required
                                />

                                <Input
                                    label="Invoice Date"
                                    type="date"
                                    value={invoiceDate}
                                    min={adjustmentTarget?.invoice_date}
                                    max={today}
                                    onChange={e => setInvoiceDate(e.target.value)}
                                    required
                                />
                            </div>

                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                {adjustmentType === 'credit_note' && summary.can_apply_credit && documentOptions.length > 0 && (
                                    <Select
                                        label="Apply Credit to Document (Optional)"
                                        value={targetInvoiceId ? String(targetInvoiceId) : ''}
                                        onChange={e => {
                                            const document = openDocuments.find(item => String(item.id) === e.target.value);
                                            setTargetInvoiceId(document?.id ?? null);
                                            if (document?.exchange_rate) setExchangeRate(document.exchange_rate);
                                        }}
                                        options={[
                                            { value: '', label: 'Create an Unapplied Credit Note Draft' },
                                            ...documentOptions,
                                        ]}
                                    />
                                )}

                                <Input
                                    label="Due Date (Optional)"
                                    type="date"
                                    value={dueDate}
                                    min={invoiceDate}
                                    onChange={e => setDueDate(e.target.value)}
                                />

                                <Input
                                    label="Exchange Rate"
                                    type="text"
                                    value={exchangeRate}
                                    onChange={e => setExchangeRate(e.target.value)}
                                    required
                                />
                            </div>

                            <Textarea
                                label="Reason / Commercial Justification"
                                value={reason}
                                onChange={e => setReason(e.target.value)}
                                placeholder="Explain reason for adjustment (e.g. breakdown downtime rebate, toll/damage chargeback)..."
                                required
                            />

                            <div className="flex justify-end gap-2 pt-2">
                                <Button type="button" variant="secondary" onClick={() => setShowAdjustmentDialog(false)} disabled={submitting}>
                                    Cancel
                                </Button>
                                <Button type="submit" variant="primary" loading={submitting} disabled={targetInvoiceId !== null && !adjustmentTarget}>
                                    Confirm & Issue {adjustmentType === 'credit_note' ? 'Credit Note' : 'Debit Note'}
                                </Button>
                            </div>
                        </form>
                    )}

                    {/* Documents Table */}
                    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                        <table className="w-full text-left text-xs">
                            <thead>
                                <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                    <th className="px-4 py-3">Document #</th>
                                    <th className="px-4 py-3">Type</th>
                                    <th className="px-4 py-3">Date</th>
                                    <th className="px-4 py-3">Due Date</th>
                                    <th className="px-4 py-3">Status</th>
                                    <th className="px-4 py-3">Currency</th>
                                    <th className="px-4 py-3 text-right">Grand Total</th>
                                    <th className="px-4 py-3 text-right">Paid</th>
                                    <th className="px-4 py-3 text-right">Credit Applied</th>
                                    <th className="px-4 py-3 text-right">Open Balance / Credit</th>
                                    <th className="px-4 py-3 text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {summary.documents.map(doc => (
                                    <tr key={doc.id} className="transition-colors hover:bg-blue-50/30">
                                        <td className="px-4 py-3 font-medium text-slate-900">
                                            <button
                                                type="button"
                                                onClick={() => setSelectedDocumentId(doc.id)}
                                                className="font-semibold text-blue-600 hover:text-blue-800 hover:underline"
                                            >
                                                {doc.invoice_number}
                                            </button>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className={`inline-flex items-center px-2 py-0.5 rounded text-[11px] font-semibold ${
                                                doc.invoice_type === 'credit'
                                                    ? 'bg-amber-100 text-amber-800'
                                                    : doc.invoice_type === 'debit'
                                                        ? 'bg-indigo-100 text-indigo-800'
                                                        : 'bg-blue-100 text-blue-800'
                                            }`}>
                                                {doc.document_title}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-slate-600">{formatBusinessDate(doc.invoice_date)}</td>
                                        <td className="px-4 py-3 text-slate-600">{doc.due_date ? formatBusinessDate(doc.due_date) : '—'}</td>
                                        <td className="px-4 py-3"><RentalDocumentStatusBadge {...doc} /></td>
                                        <td className="px-4 py-3 text-slate-600">{doc.currency_code ?? '—'}</td>
                                        <td className="px-4 py-3 text-right font-semibold text-slate-900">
                                            <MoneyDisplay value={doc.grand_total} currency={doc.currency_code ?? ''} preservePrecision />
                                        </td>
                                        <td className="px-4 py-3 text-right text-emerald-700">
                                            <MoneyDisplay value={doc.paid_total} currency={doc.currency_code ?? ''} preservePrecision />
                                        </td>
                                        <td className="px-4 py-3 text-right text-emerald-700">
                                            <MoneyDisplay value={doc.credit_total} currency={doc.currency_code ?? ''} preservePrecision />
                                        </td>
                                        <td className={`px-4 py-3 text-right font-semibold ${doc.invoice_type === 'credit' ? 'text-emerald-700' : 'text-rose-700'}`}>
                                            {doc.balance_status !== 'unposted' && doc.balance_status !== 'cancelled'
                                                ? <MoneyDisplay value={doc.balance_due} currency={doc.currency_code ?? ''} preservePrecision />
                                                : '—'}
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            {canRecordPayment && permissions?.allocate && agreement.status !== AgreementStatus.Draft
                                                && openDocumentIds.has(doc.id) && (
                                                <Button
                                                    variant="secondary"
                                                    onClick={() => {
                                                        setSelectedPaymentForAllocation(null);
                                                        setInitialPaymentInvoiceId(doc.id);
                                                        setShowPaymentModal(true);
                                                    }}
                                                    className="text-xs py-1 px-2.5"
                                                >
                                                    {isCustomer ? 'Receive Payment' : 'Pay Bill'}
                                                </Button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                                {summary.documents.length === 0 && (
                                    <tr>
                                        <td colSpan={11} className="px-4 py-6 text-center text-slate-500">
                                            No financial documents have been issued for this agreement.
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    {/* Recorded Payments & Receipts Section */}
                    {permissions?.view && <div className="space-y-3">
                        <div className="flex items-center justify-between">
                            <div>
                                <h3 className="text-base font-semibold text-slate-900">
                                    {isCustomer ? 'Customer payment history' : 'Owner payment history'}
                                </h3>
                                <p className="text-xs text-slate-500">
                                    {isCustomer ? 'Receipts, advances and refunds linked to this agreement.' : 'Disbursements and refunds linked to this agreement.'}
                                </p>
                            </div>
                            {canRecordPayment && agreement.status === AgreementStatus.Active && (
                                <Button
                                    variant="secondary"
                                    onClick={() => {
                                        setSelectedPaymentForAllocation(null);
                                        setInitialPaymentInvoiceId(null);
                                        setShowPaymentModal(true);
                                    }}
                                >
                                    {isCustomer ? '+ Record Payment / Advance' : '+ Record Disbursement'}
                                </Button>
                            )}
                        </div>

                        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-xs">
                            <table className="w-full text-left text-xs">
                                <thead>
                                    <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                        <th className="px-4 py-3">Payment #</th>
                                        <th className="px-4 py-3">Date</th>
                                        <th className="px-4 py-3">Type</th>
                                        <th className="px-4 py-3">Method & Reference</th>
                                        <th className="px-4 py-3">Status</th>
                                        <th className="px-4 py-3 text-right">Total</th>
                                        <th className="px-4 py-3 text-right">Allocated</th>
                                        <th className="px-4 py-3 text-right">Advance / Unapplied</th>
                                        <th className="px-4 py-3 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {(summary.payments || []).map(p => (
                                        <tr key={p.id} className="transition-colors hover:bg-blue-50/30">
                                            <td className="px-4 py-3 font-semibold text-slate-900">
                                                <Link to={`/payments/${p.id}`} className="font-semibold text-blue-600 hover:underline">
                                                    {p.payment_number}
                                                </Link>
                                            </td>
                                            <td className="px-4 py-3 text-slate-600">{formatBusinessDate(p.payment_date)}</td>
                                            <td className="px-4 py-3">
                                                <span className="capitalize font-medium text-slate-700">
                                                    {p.payment_type.replaceAll('_', ' ')}
                                                </span>
                                            </td>
                                            <td className="px-4 py-3 text-slate-600">
                                                <div className="space-y-0.5">
                                                    {p.methods.map((m, idx) => (
                                                        <div key={idx} className="flex items-center gap-1">
                                                            <span className="font-medium text-slate-700">{m.method_name}</span>
                                                            {m.reference && <span className="text-slate-400">({m.reference})</span>}
                                                            <span className="text-slate-500">· <MoneyDisplay value={m.amount} currency={p.currency_code ?? ''} preservePrecision /></span>
                                                        </div>
                                                    ))}
                                                    {p.methods.length === 0 && <span className="text-slate-400 italic">—</span>}
                                                </div>
                                            </td>
                                            <td className="px-4 py-3">
                                                <StatusBadge status={p.posting_status === 'not_posted' ? p.document_status : p.posting_status} />
                                            </td>
                                            <td className="px-4 py-3 text-right font-bold text-slate-900">
                                                <MoneyDisplay value={p.total_amount} currency={p.currency_code ?? ''} preservePrecision />
                                            </td>
                                            <td className="px-4 py-3 text-right text-emerald-700 font-medium">
                                                <MoneyDisplay value={p.allocated_amount} currency={p.currency_code ?? ''} preservePrecision />
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                {isPositiveDecimal(p.unapplied_amount) ? (
                                                    <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-bold bg-emerald-100 text-emerald-800">
                                                        <MoneyDisplay value={p.unapplied_amount} currency={p.currency_code ?? ''} preservePrecision />
                                                    </span>
                                                ) : (
                                                    <span className="text-slate-400">—</span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                <div className="flex justify-end gap-1.5">
                                                    {p.can_manage_from_agreement !== false && isPositiveDecimal(p.unapplied_amount)
                                                        && p.posting_status === 'posted' && p.payment_type !== 'refund' && (
                                                        <>
                                                            {permissions.allocate && (
                                                                <Button
                                                                    variant="secondary"
                                                                    onClick={() => {
                                                                        setSelectedPaymentForAllocation(p);
                                                                        setShowPaymentModal(true);
                                                                    }}
                                                                    className="text-xs py-1 px-2"
                                                                >
                                                                    Allocate
                                                                </Button>
                                                            )}
                                                            {permissions.refund && (
                                                                <Button
                                                                    variant="secondary"
                                                                    onClick={() => {
                                                                        setRefundTarget(p);
                                                                        setRefundAmount(p.unapplied_amount);
                                                                        setRefundReason('');
                                                                        setRefundReference('');
                                                                        setRefundRate(p.exchange_rate ?? '1.000000');
                                                                        setRefundDate(businessDateInputValue());
                                                                        setRefundMetadata({});
                                                                        setRefundError(null);
                                                                        setRefundMethodId(paymentMethods[0]?.id ? String(paymentMethods[0].id) : '');
                                                                        setShowRefundModal(true);
                                                                    }}
                                                                    className="text-xs py-1 px-2 text-amber-700 hover:text-amber-900 border-amber-300"
                                                                >
                                                                    Refund
                                                                </Button>
                                                            )}
                                                        </>
                                                    )}
                                                    <Button
                                                        variant="ghost"
                                                        onClick={() => exportDocument(getPaymentReceiptPrintUrl(p.id), 'print')}
                                                        className="text-xs py-1 px-2"
                                                    >
                                                        {p.document_status === 'reversed' ? (p.direction === 'inbound' ? 'Reversed receipt' : 'Reversed voucher')
                                                            : p.posting_status === 'posted' ? (p.direction === 'inbound' ? 'Receipt' : 'Voucher') : 'Payment record'}
                                                    </Button>
                                                    {p.can_manage_from_agreement !== false && p.posting_status === 'posted' && permissions.reverse && (
                                                        <Button
                                                            variant="ghost"
                                                            onClick={() => {
                                                                setReversalTarget(p);
                                                                setReversalReason('');
                                                                setReversalError(null);
                                                            }}
                                                            className="text-xs py-1 px-2 text-rose-600 hover:text-rose-800"
                                                        >
                                                            Reverse
                                                        </Button>
                                                    )}
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                    {(summary.payments || []).length === 0 && (
                                        <tr>
                                            <td colSpan={9} className="px-4 py-6 text-center text-slate-400">
                                                No payments or disbursements recorded yet for this agreement.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>}

                    {/* Expense Allocations Section */}
                    {summary.allocations.length > 0 && (
                        <div className="space-y-3">
                            <h3 className="text-base font-semibold text-slate-900">
                                Allocated Expenses & Recoveries
                            </h3>
                            <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                                <table className="w-full text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                            <th className="px-4 py-3">Expense #</th>
                                            <th className="px-4 py-3">Type</th>
                                            <th className="px-4 py-3">Expense Date</th>
                                            <th className="px-4 py-3">Allocation</th>
                                            <th className="px-4 py-3 text-right">Amount</th>
                                            <th className="px-4 py-3">Linked Invoice</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {summary.allocations.map(({ invoice, ...alloc }) => (
                                            <tr key={alloc.id} className="transition-colors hover:bg-blue-50/30">
                                                <td className="px-4 py-3 font-medium text-slate-900">{alloc.expense.expense_number}</td>
                                                <td className="px-4 py-3 text-slate-600">{alloc.expense.expense_type}</td>
                                                <td className="px-4 py-3 text-slate-600">{formatBusinessDate(alloc.expense.expense_date)}</td>
                                                <td className="px-4 py-3 font-medium text-slate-700">
                                                    <span className={`inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold ${
                                                        alloc.allocation_type === 'owner_reimbursement'
                                                            ? 'bg-emerald-100 text-emerald-800'
                                                            : alloc.allocation_type === 'owner_deduction'
                                                                ? 'bg-rose-100 text-rose-800'
                                                                : 'bg-slate-100 text-slate-700'
                                                    }`}>
                                                        {alloc.allocation_type_label}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-3 text-right font-semibold text-slate-900">
                                                    <MoneyDisplay value={alloc.total_amount} currency={alloc.expense.currency_code ?? ''} preservePrecision />
                                                </td>
                                                <td className="px-4 py-3">
                                                    {invoice ? (
                                                        <div className="flex items-center gap-2">
                                                            <button type="button" aria-label={`Open allocation document ${invoice.invoice_number}`}
                                                                onClick={() => setSelectedDocumentId(invoice.id)}
                                                                className="font-semibold text-blue-700 hover:underline">
                                                                {invoice.invoice_number}
                                                            </button>
                                                            <RentalDocumentStatusBadge status={invoice.status} balance_status={invoice.balance_status} />
                                                        </div>
                                                    ) : (
                                                        <span className="text-slate-400 italic">Not billed yet</span>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}
                    {/* Queued Agreement Adjustments Section */}
                    {(queuedAdjustments.length > 0 || canManageAdjustments) && (
                        <div className="space-y-3">
                            <div className="flex items-center justify-between">
                                <div>
                                    <h3 className="text-base font-semibold text-slate-900">
                                        Queued Additions &amp; Deductions
                                    </h3>
                                    <p className="text-xs text-slate-500">
                                        Pending adjustments automatically consolidate into the next {isCustomer ? 'Customer Billing Cycle Invoice' : 'Owner Settlement Bill'} as itemized lines.
                                    </p>
                                </div>
                            </div>
                            {queuedAdjustments.length > 0 && (
                                <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-xs">
                                    <table className="w-full text-left text-xs">
                                        <thead>
                                            <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                                <th className="px-4 py-3">Ref #</th>
                                                <th className="px-4 py-3">Effect</th>
                                                <th className="px-4 py-3">Category</th>
                                                <th className="px-4 py-3">Reason</th>
                                                <th className="px-4 py-3">Status</th>
                                                <th className="px-4 py-3 text-right">Amount</th>
                                                <th className="px-4 py-3 text-right">Action</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {queuedAdjustments.map(adj => (
                                                <tr key={adj.id}>
                                                    <td className="px-4 py-3 font-semibold text-slate-900">{adj.reference}</td>
                                                    <td className="px-4 py-3">
                                                        <span className={`inline-flex px-2 py-0.5 rounded text-[11px] font-semibold ${
                                                            adj.adjustment_type === 'debit_note'
                                                                ? 'bg-emerald-100 text-emerald-800'
                                                                : 'bg-rose-100 text-rose-800'
                                                        }`}>
                                                            {adj.adjustment_type === 'debit_note' ? '+ Addition' : '- Deduction'}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-3 text-slate-700">{adj.category_label || adj.category}</td>
                                                    <td className="px-4 py-3 text-slate-700">
                                                        <div>{adj.reason}</div>
                                                        <div className="mt-0.5 flex flex-wrap gap-1 text-[10px]">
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
                                                            {adj.business_date && (
                                                                <span className="rounded bg-slate-50 px-1.5 py-0.5 text-slate-500">
                                                                    Date: {formatBusinessDate(adj.business_date)}
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3"><StatusBadge status={adj.status} /></td>
                                                    <td className="px-4 py-3 text-right font-semibold text-slate-900">
                                                        <MoneyDisplay value={adj.amount} currency={cur} preservePrecision />
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        {canManageAdjustments && (adj.status === 'authorized' || adj.status === 'draft') && (
                                                            <Button
                                                                variant="ghost"
                                                                className="text-xs py-1 px-2 text-rose-600 hover:text-rose-800"
                                                                onClick={() => {
                                                                    setVoidingAdjustment(adj);
                                                                    setVoidAdjReason('');
                                                                }}
                                                            >
                                                                Void
                                                            </Button>
                                                        )}
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                            {voidingAdjustment && (
                                <form onSubmit={handleVoidQueuedAdjustment} className="rounded-lg border border-rose-200 bg-rose-50/40 p-4 flex flex-wrap items-end gap-3">
                                    <div className="flex-1 min-w-[220px]">
                                        <Input
                                            label={`Void Reason for ${voidingAdjustment.reference}`}
                                            value={voidAdjReason}
                                            onChange={e => setVoidAdjReason(e.target.value)}
                                            placeholder="Specify why this queued adjustment is cancelled..."
                                            required
                                        />
                                    </div>
                                    <div className="flex gap-2">
                                        <Button type="button" variant="secondary" onClick={() => setVoidingAdjustment(null)} disabled={voidAdjSubmitting}>
                                            Cancel
                                        </Button>
                                        <Button type="submit" variant="danger" loading={voidAdjSubmitting} disabled={!voidAdjReason.trim()}>
                                            Confirm Void
                                        </Button>
                                    </div>
                                </form>
                            )}
                        </div>
                    )}

                    {/* Billing Cycles Section */}
                    <div className="space-y-3">
                        <div className="flex items-center justify-between">
                            <div>
                                <h3 className="text-base font-semibold text-slate-900">
                                    Consolidated Billing Cycles
                                </h3>
                                <p className="text-xs text-slate-500">
                                    Generate one consolidated itemized invoice per period combining base rent, running charts, expense recoveries, queued adjustments, and taxes (two-stage billing optional).
                                </p>
                            </div>
                            {isCustomer && canManageAdjustments && agreement.status === AgreementStatus.Active && (
                                <Button
                                    variant="secondary"
                                    onClick={() => {
                                        setSelectedCycle('new');
                                        setShowCycleModal(true);
                                    }}
                                >
                                    + New Billing Cycle
                                </Button>
                            )}
                        </div>

                        <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-xs">
                            <table className="w-full text-left text-xs">
                                <thead>
                                    <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                        <th className="px-4 py-3">Cycle #</th>
                                        <th className="px-4 py-3">Period</th>
                                        <th className="px-4 py-3">Mode</th>
                                        <th className="px-4 py-3">Status</th>
                                        <th className="px-4 py-3">Initial Invoice</th>
                                        <th className="px-4 py-3">Final Invoice</th>
                                        <th className="px-4 py-3 text-right">Net Total</th>
                                        <th className="px-4 py-3 text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {billingCycles.map(cycle => (
                                        <tr key={cycle.id} className="transition-colors hover:bg-blue-50/30">
                                            <td className="px-4 py-3 font-semibold text-slate-900">{cycle.cycle_number}</td>
                                            <td className="px-4 py-3 text-slate-600">
                                                {formatBusinessDate(cycle.period_from)} – {formatBusinessDate(cycle.period_until)}
                                            </td>
                                            <td className="px-4 py-3 text-slate-700">{formatBillingModeLabel(cycle.billing_mode)}</td>
                                            <td className="px-4 py-3"><StatusBadge status={cycle.status} /></td>
                                            <td className="px-4 py-3">
                                                {cycle.initial_invoice ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => setSelectedDocumentId(cycle.initial_invoice!.id)}
                                                        className="font-semibold text-blue-700 hover:underline"
                                                    >
                                                        {cycle.initial_invoice.invoice_number}
                                                    </button>
                                                ) : (
                                                    <span className="text-slate-400 italic">—</span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3">
                                                {cycle.final_invoice ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => setSelectedDocumentId(cycle.final_invoice!.id)}
                                                        className="font-semibold text-emerald-700 hover:underline"
                                                    >
                                                        {cycle.final_invoice.invoice_number}
                                                    </button>
                                                ) : cycle.supplementary_invoice ? (
                                                    <button
                                                        type="button"
                                                        onClick={() => setSelectedDocumentId(cycle.supplementary_invoice!.id)}
                                                        className="font-semibold text-indigo-700 hover:underline"
                                                    >
                                                        {cycle.supplementary_invoice.invoice_number}
                                                    </button>
                                                ) : (
                                                    <span className="text-slate-400 italic">Pending</span>
                                                )}
                                            </td>
                                            <td className="px-4 py-3 text-right font-bold text-slate-900">
                                                <MoneyDisplay value={cycle.total_billed_amount || cycle.base_rent_amount} currency={cur} preservePrecision />
                                            </td>
                                            <td className="px-4 py-3 text-right">
                                                <div className="flex justify-end gap-1.5">
                                                    <Button
                                                        variant="ghost"
                                                        onClick={() => exportDocument(getBillingCycleExportUrl(cycle.id, 'pdf'), 'pdf')}
                                                    >
                                                        Statement
                                                    </Button>
                                                    <Button
                                                        variant="secondary"
                                                        onClick={() => {
                                                            setSelectedCycle(cycle);
                                                            setShowCycleModal(true);
                                                        }}
                                                    >
                                                        Manage
                                                    </Button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                    {billingCycles.length === 0 && (
                                        <tr>
                                            <td colSpan={8} className="px-4 py-6 text-center text-slate-400">
                                                No billing cycles created yet for this agreement.
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>

                    {/* Reassignments History (Customer Agreements) */}
                    {isCustomer && (
                        <div className="space-y-3">
                            <div>
                                <h3 className="text-base font-semibold text-slate-900">
                                    Vehicle Replacements & Driver Reassignments
                                </h3>
                                <p className="text-xs text-slate-500">
                                    Timeline of fleet substitutions, cutover timestamps, driver handovers, and lessor pro-rata financial adjustments.
                                </p>
                            </div>
                            <ReassignmentHistoryPanel customerAgreementId={agreement.id} currencyCode={cur} />
                        </div>
                    )}
                </>
            )}

            {selectedDocumentId !== null && (
                <RentalBillingDocumentDetailModal
                    key={selectedDocumentId}
                    open
                    documentId={selectedDocumentId}
                    onClose={() => setSelectedDocumentId(null)}
                    onDocumentUpdated={reloadSummary}
                />
            )}

            {showCycleModal && (
                <BillingCycleWizardModal
                    open={showCycleModal}
                    onClose={() => {
                        setShowCycleModal(false);
                        setSelectedCycle(null);
                    }}
                    kind={kind}
                    agreement={agreement}
                    cycle={selectedCycle === 'new' ? null : selectedCycle}
                    startWithCompleteInvoice={isCustomer && selectedCycle === 'new'}
                    onCycleUpdated={() => reloadSummary()}
                />
            )}

            {showOwnerSettlementModal && (() => {
                const safeSettlementPeriod = computeSafeBillingPeriod({
                    startsOn: agreement.starts_on,
                    endsOn: agreement.ends_on,
                    today,
                });
                return (
                    <OwnerSettlementModal
                        open={showOwnerSettlementModal}
                        onClose={() => setShowOwnerSettlementModal(false)}
                        ownerAgreementId={agreement.id}
                        ownerAgreementReference={agreement.reference}
                        defaultStartDate={safeSettlementPeriod.from}
                        defaultEndDate={safeSettlementPeriod.until}
                        onBillGenerated={() => {
                            reloadSummary();
                        }}
                    />
                );
            })()}

            {showPaymentModal && summary && (
                <AgreementPaymentModal
                    open={showPaymentModal}
                    onClose={() => {
                        setShowPaymentModal(false);
                        setSelectedPaymentForAllocation(null);
                        setInitialPaymentInvoiceId(null);
                    }}
                    kind={kind}
                    agreement={agreement}
                    openInvoices={settleableDocuments}
                    initialInvoiceId={initialPaymentInvoiceId}
                    initialPayment={selectedPaymentForAllocation}
                    canAllocate={permissions?.allocate ?? false}
                    canViewReceipts={permissions?.view ?? false}
                    onPaymentSuccess={() => {
                        reloadSummary();
                        setFeedback(selectedPaymentForAllocation
                            ? 'Payment allocation recorded.'
                            : isCustomer ? 'Payment receipt recorded.' : 'Payment disbursement recorded.');
                    }}
                />
            )}

            {reversalTarget && (
                <Modal
                    open={Boolean(reversalTarget)}
                    title={`Reverse Payment · ${reversalTarget.payment_number}`}
                    onClose={() => setReversalTarget(null)}
                    closeDisabled={reversalSubmitting}
                >
                    <form
                        onSubmit={async e => {
                            e.preventDefault();
                            if (!reversalReason.trim() || reversalSubmitting) return;
                            setReversalSubmitting(true);
                            setReversalError(null);
                            try {
                                await reverseAgreementPayment(kind, agreement.id, reversalTarget.id, {
                                    expected_version: reversalTarget.row_version,
                                    reason: reversalReason.trim(),
                                });
                                setFeedback(`Payment ${reversalTarget.payment_number} reversed successfully.`);
                                setReversalTarget(null);
                                setReversalReason('');
                                reloadSummary();
                            } catch (err) {
                                setReversalError(toApiError(err));
                            } finally {
                                setReversalSubmitting(false);
                            }
                        }}
                        className="space-y-4 p-1"
                    >
                        <ErrorAlert error={reversalError} inline />
                        <p className="text-sm text-slate-600">
                            Reversing this payment restores balances on linked documents and records the reversal in the general ledger.
                        </p>
                        <Textarea
                            label="Reason for Reversal"
                            value={reversalReason}
                            onChange={e => setReversalReason(e.target.value)}
                            placeholder="Specify the reason for reversing this payment..."
                            maxLength={500}
                            rows={3}
                            required
                        />
                        <div className="flex justify-end gap-2 pt-2">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => setReversalTarget(null)}
                                disabled={reversalSubmitting}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="danger"
                                loading={reversalSubmitting}
                                disabled={!reversalReason.trim()}
                            >
                                Confirm Reversal
                            </Button>
                        </div>
                    </form>
                </Modal>
            )}

            {showRefundModal && refundTarget && (
                <Modal
                    open={showRefundModal}
                    title={`Process Refund · ${refundTarget.payment_number}`}
                    onClose={() => {
                        setShowRefundModal(false);
                        setRefundTarget(null);
                    }}
                    closeDisabled={refundSubmitting}
                >
                    <form onSubmit={handleExecuteRefund} className="space-y-4 p-1">
                        <ErrorAlert error={refundError ?? methodsApi.error} inline />
                        <p className="text-sm text-slate-600">
                            {isCustomer ? 'Return unapplied funds to the customer.' : 'Record unapplied funds returned by the owner.'}
                        </p>

                        <div className="rounded-lg bg-slate-50 p-3 text-xs text-slate-700 space-y-1">
                            <div><span className="font-semibold">Original Total:</span> <MoneyDisplay value={refundTarget.total_amount} currency={refundTarget.currency_code ?? undefined} preservePrecision /></div>
                            <div><span className="font-semibold">Available Unapplied Credit:</span> <MoneyDisplay value={refundTarget.unapplied_amount} currency={refundTarget.currency_code ?? undefined} preservePrecision /></div>
                        </div>

                        <Input
                            label="Refund Amount"
                            type="number"
                            step="0.000001"
                            min="0.000001"
                            max={refundTarget.unapplied_amount}
                            value={refundAmount}
                            error={compareDecimalStrings(refundAmount, refundTarget.unapplied_amount) > 0 ? 'Refund amount exceeds the unapplied balance.' : undefined}
                            onChange={e => setRefundAmount(e.target.value)}
                            required
                        />

                        {methodsApi.loading && (
                            <div className="text-xs text-slate-500 italic py-1">
                                Loading refund methods…
                            </div>
                        )}

                        {!methodsApi.loading && paymentMethods.length > 0 && (
                            <Select
                                label={isCustomer ? 'Refund payment method' : 'Refund receipt method'}
                                value={refundMethodId || String(paymentMethods[0]?.id ?? '')}
                                onChange={e => {
                                    setRefundMethodId(e.target.value);
                                    setRefundMetadata({});
                                }}
                                options={paymentMethods.map(m => ({ value: String(m.id), label: `${m.name} (${m.method_type})` }))}
                            />
                        )}

                        {methodsApi.error ? (
                            <Button type="button" variant="secondary" onClick={methodsApi.reload}>Retry loading refund methods</Button>
                        ) : !methodsApi.loading && paymentMethods.length === 0 && (
                            <div className="rounded-lg bg-amber-50 border border-amber-200 p-2 text-xs text-amber-800">
                                No active refund methods are available for this transaction direction.
                            </div>
                        )}

                        <Input
                            label="Refund Date"
                            type="date"
                            min={refundTarget.payment_date}
                            max={today}
                            value={refundDate}
                            onChange={e => setRefundDate(e.target.value)}
                            error={refundDate && !validRefundDate ? 'Enter a date from the original payment date through today.' : undefined}
                            required
                        />

                        <Input label="Refund exchange rate to base currency" type="number" step="0.000001" min="0.000001"
                            value={refundRate} onChange={event => setRefundRate(event.target.value)} required
                        />
                        <p className="text-xs text-slate-600">Starts with the original payment rate. Enter the rate applicable on the refund date.</p>

                        <Input
                            label="Reference / Check # (optional)"
                            value={refundReference}
                            onChange={e => setRefundReference(e.target.value)}
                            placeholder="e.g. Bank Transfer Ref, Check number"
                            maxLength={100}
                        />
                        <PaymentMethodFields
                            kind={paymentMethodKind(refundMethod)}
                            metadata={refundMetadata}
                            disabled={refundSubmitting}
                            onChange={(field, value) => setRefundMetadata(current => ({ ...current, [field]: value }))}
                        />

                        <Textarea
                            label="Reason for Refund"
                            value={refundReason}
                            onChange={e => setRefundReason(e.target.value)}
                            placeholder="Provide reason for refunding the unapplied advance/deposit..."
                            maxLength={500}
                            rows={3}
                            required
                        />

                        <div className="flex justify-end gap-2 pt-2">
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => {
                                    setShowRefundModal(false);
                                    setRefundTarget(null);
                                }}
                                disabled={refundSubmitting}
                            >
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                variant="primary"
                                loading={refundSubmitting}
                                disabled={!canRefund}
                            >
                                Confirm Refund
                            </Button>
                        </div>
                    </form>
                </Modal>
            )}
        </div>
    );
}

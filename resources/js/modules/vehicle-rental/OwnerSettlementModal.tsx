/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Textarea } from '@/shared/components/Textarea';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { LoadingState } from '@/shared/components/LoadingState';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import type { NamedResource } from '@/shared/types/common';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { compareDecimalStrings, isPositiveDecimal, subtractDecimal } from '@/shared/utils/decimal';
import { AgreementKind, AgreementStatus, DriverMode, RentalBasis, TERM_LABELS, type Agreement, type TermKey } from './agreements';
import * as agreementApi from './agreementApi';
import { generateOwnerSettlementBill, searchOwnerAgreements, type AgreementAdjustmentItem } from './agreementApi';
import { computeSafeBillingPeriod, trimDecimalTrailingZeros } from './billingPresentation';
import { RentalCycleDocumentPreview } from './RentalCycleDocumentPreview';
import { RentalLineReview, rentalLineChanges } from './RentalLineReview';
import {
    RentalBillingWizardShell,
    WizardAgreementSummaryCard,
    WizardIssuedDocumentPanel,
    WizardQueuedAdjustmentsSection,
    type IssuedDocumentSummary,
    type WizardStepDefinition,
    type WizardStepNumber,
} from './RentalBillingWizardShell';
import { previewRentalOwnerBill, type RentalLineChoice, type RentalOwnerBillPreview } from './rentalBillingApi';

function hasAgreementApiFn(name: keyof typeof agreementApi): boolean {
    return Object.hasOwn(agreementApi, name) && typeof agreementApi[name] === 'function';
}

interface Props {
    open: boolean;
    onClose: () => void;
    ownerAgreementId?: number;
    ownerAgreementReference?: string;
    defaultStartDate?: string;
    defaultEndDate?: string;
    defaultWhtRate?: string;
    onBillGenerated?: (bill: { id: number; invoice_number: string }) => void;
}

export function OwnerSettlementModal({
    open,
    onClose,
    ownerAgreementId,
    ownerAgreementReference,
    defaultStartDate,
    defaultEndDate,
    defaultWhtRate,
    onBillGenerated,
}: Props) {
    const today = businessDateInputValue();

    const [selectedAgreement, setSelectedAgreement] = useState<NamedResource | null>(
        ownerAgreementId
            ? { id: ownerAgreementId, name: ownerAgreementReference || 'Selected owner agreement' }
            : null,
    );
    const [loadedAgreement, setLoadedAgreement] = useState<Agreement | null>(null);
    const [loadingAgreement, setLoadingAgreement] = useState(false);

    const initialDates = computeSafeBillingPeriod({
        initialFrom: defaultStartDate,
        initialUntil: defaultEndDate,
        today,
    });
    const [startDate, setStartDate] = useState(initialDates.from);
    const [endDate, setEndDate] = useState(initialDates.until);
    const [whtRate, setWhtRate] = useState(defaultWhtRate ?? '0');
    const [exchangeRate, setExchangeRate] = useState('1');
    const [invoiceDate, setInvoiceDate] = useState(today);
    const [dueDate, setDueDate] = useState('');
    const [notes, setNotes] = useState('');

    const [activeStep, setActiveStep] = useState<WizardStepNumber>(1);
    const [submitting, setSubmitting] = useState(false);
    const [previewLoading, setPreviewLoading] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [feedback, setFeedback] = useState<string | null>(null);
    const [generatedBill, setGeneratedBill] = useState<IssuedDocumentSummary | null>(null);
    const [review, setReview] = useState<RentalOwnerBillPreview | null>(null);
    const [lineChoices, setLineChoices] = useState<Record<string, RentalLineChoice>>({});
    const [reviewIsCurrent, setReviewIsCurrent] = useState(false);
    const [queuedAdjustments, setQueuedAdjustments] = useState<AgreementAdjustmentItem[]>([]);
    const [adjustmentsTick, setAdjustmentsTick] = useState(0);

    const activeAgreementId = ownerAgreementId ?? selectedAgreement?.id;
    const activeAgreementRef = ownerAgreementReference ?? loadedAgreement?.reference ?? selectedAgreement?.name;
    const hasUnappliedDeductions = isPositiveDecimal(review?.financial_breakdown.unapplied_deductions ?? '0');
    const hasWhtProfileConflict = Boolean(
        error?.fields?.wht_rate?.length ||
        (error?.message && /supplier tax profile already calculates withholding/i.test(error.message)),
    );

    const wasOpenRef = useRef(open);
    useEffect(() => {
        const openedNow = open && !wasOpenRef.current;
        const closedNow = !open && wasOpenRef.current;
        wasOpenRef.current = open;
        if (!openedNow && !closedNow) return;

        queueMicrotask(() => {
            setReview(null);
            setLineChoices({});
            setReviewIsCurrent(false);
            setExchangeRate('1');
            setActiveStep(1);
            setFeedback(null);
            if (!open) {
                setGeneratedBill(null);
                setError(null);
                setSubmitting(false);
                setPreviewLoading(false);
                setLoadedAgreement(null);
                setQueuedAdjustments([]);
                if (!ownerAgreementId) setSelectedAgreement(null);
                setNotes('');
                return;
            }

            if (ownerAgreementId) {
                setSelectedAgreement({
                    id: ownerAgreementId,
                    name: ownerAgreementReference || 'Selected owner agreement',
                });
            } else {
                setSelectedAgreement(null);
            }

            const safe = computeSafeBillingPeriod({
                initialFrom: defaultStartDate,
                initialUntil: defaultEndDate,
                today,
            });
            setStartDate(safe.from);
            setEndDate(safe.until);
            setInvoiceDate(today);
            setDueDate('');
            setWhtRate(defaultWhtRate ?? '0');
            setNotes('');
            setError(null);
            setGeneratedBill(null);
        });
    }, [open, ownerAgreementId, ownerAgreementReference, defaultStartDate, defaultEndDate, defaultWhtRate, today]);

    // Load full owner agreement metadata when available
    useEffect(() => {
        if (!open || !activeAgreementId) {
            queueMicrotask(() => setLoadedAgreement(null));
            return;
        }
        if (!hasAgreementApiFn('getAgreement')) {
            return;
        }
        let active = true;
        queueMicrotask(() => {
            if (active) setLoadingAgreement(true);
        });
        Promise.resolve(agreementApi.getAgreement(AgreementKind.Owner, activeAgreementId))
            .then(ag => {
                if (!active || !ag) return;
                setLoadedAgreement(ag);
                setSelectedAgreement({ id: ag.id, name: `${ag.reference} — ${ag.party.name}` });
                const safe = computeSafeBillingPeriod({
                    startsOn: ag.starts_on,
                    endsOn: ag.ends_on,
                    initialFrom: defaultStartDate,
                    initialUntil: defaultEndDate,
                    today,
                });
                setStartDate(safe.from);
                setEndDate(safe.until);
            })
            .catch(() => {
                // Non-fatal fallback; preview endpoint still returns agreement & currency metadata
            })
            .finally(() => {
                if (active) setLoadingAgreement(false);
            });
        return () => { active = false; };
    }, [open, activeAgreementId, defaultStartDate, defaultEndDate, today]);

    // Load pending authorized queued adjustments
    useEffect(() => {
        if (!open || !activeAgreementId || !hasAgreementApiFn('listAgreementAdjustments')) {
            queueMicrotask(() => setQueuedAdjustments([]));
            return;
        }
        let cancelled = false;
        agreementApi.listAgreementAdjustments({
            agreement_id: activeAgreementId,
            kind: 'owner',
            status: 'authorized',
            per_page: 50,
        })
            .then(res => {
                if (!cancelled) setQueuedAdjustments(res.data ?? []);
            })
            .catch(() => {
                if (!cancelled) setQueuedAdjustments([]);
            });
        return () => { cancelled = true; };
    }, [open, activeAgreementId, adjustmentsTick]);

    function resetReview() {
        setReview(null);
        setLineChoices({});
        setReviewIsCurrent(false);
    }

    async function fetchPreview(choicesOverride?: RentalLineChoice[], whtOverride?: string): Promise<RentalOwnerBillPreview | null> {
        if (!activeAgreementId) {
            setError(toApiError(new Error('Please select an owner agreement to generate a settlement bill.')));
            return null;
        }

        const effectiveChoices = choicesOverride ?? rentalLineChanges(review?.review_lines ?? [], lineChoices);
        const effectiveWht = whtOverride ?? whtRate;

        setPreviewLoading(true);
        setError(null);
        try {
            const nextReview = await previewRentalOwnerBill({
                owner_agreement_id: activeAgreementId,
                start_date: startDate,
                end_date: endDate,
                wht_rate: effectiveWht,
                invoice_date: invoiceDate,
                ...(dueDate ? { due_date: dueDate } : {}),
                ...(notes.trim() ? { notes: notes.trim() } : {}),
                ...(effectiveChoices.length ? { line_choices: effectiveChoices } : {}),
            });
            setReview(nextReview);
            setReviewIsCurrent(true);
            return nextReview;
        } catch (err) {
            const failure = toApiError(err);
            if (failure.status === 409) resetReview();
            setError(failure);
            return null;
        } finally {
            setPreviewLoading(false);
        }
    }

    async function handleDeferExcessDeductions() {
        if (!review?.review_lines || !activeAgreementId) return;

        let remainingExcess = review.financial_breakdown.unapplied_deductions || '0';
        if (!isPositiveDecimal(remainingExcess)) return;

        const nextChoices: Record<string, RentalLineChoice> = { ...lineChoices };
        const deductionLines = [...review.review_lines]
            .filter(line => line.deduction && line.can_exclude && nextChoices[line.key]?.amount !== null)
            .reverse();

        for (const line of deductionLines) {
            if (!isPositiveDecimal(remainingExcess)) break;
            const lineAmount = nextChoices[line.key]?.amount ?? line.amount ?? line.generated_amount ?? '0';
            if (!isPositiveDecimal(lineAmount)) continue;
            nextChoices[line.key] = {
                key: line.key,
                amount: null,
                reason: 'Deferred to future owner bill due to insufficient earnings',
            };
            remainingExcess = compareDecimalStrings(remainingExcess, lineAmount) > 0
                ? subtractDecimal(remainingExcess, lineAmount)
                : '0.000000';
        }

        setLineChoices(nextChoices);
        setReviewIsCurrent(false);
        setSubmitting(true);
        try {
            await fetchPreview(rentalLineChanges(review.review_lines ?? [], nextChoices));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleStepChange(targetStep: WizardStepNumber) {
        if (targetStep > 1 && !activeAgreementId) {
            setError(toApiError(new Error('Please select an owner agreement first.')));
            return;
        }
        if (targetStep > 1 && (!review || !reviewIsCurrent)) {
            const nextReview = await fetchPreview();
            if (!nextReview) return;
        }
        setActiveStep(targetStep);
    }

    async function handleSubmit(e: React.FormEvent) {
        e.preventDefault();
        setError(null);
        setGeneratedBill(null);

        if (!activeAgreementId) {
            setError(toApiError(new Error('Please select an owner agreement to generate a settlement bill.')));
            return;
        }

        setSubmitting(true);
        try {
            const choices = rentalLineChanges(review?.review_lines ?? [], lineChoices);
            if (!review || !reviewIsCurrent) {
                const next = await fetchPreview(choices);
                if (next) {
                    setActiveStep(4);
                }
                return;
            }
            if (hasUnappliedDeductions) return;

            const bill = await generateOwnerSettlementBill({
                owner_agreement_id: activeAgreementId,
                start_date: startDate,
                end_date: endDate,
                wht_rate: whtRate,
                invoice_date: invoiceDate,
                due_date: dueDate || null,
                exchange_rate: exchangeRate,
                notes: notes.trim() || null,
                expected_version: review.agreement.version,
                preview_token: review.preview_token,
                ...(choices.length ? { line_choices: choices } : {}),
            });

            setGeneratedBill(bill);
            onBillGenerated?.(bill);
        } catch (err) {
            const failure = toApiError(err);
            if (failure.status === 409) resetReview();
            setError(failure);
        } finally {
            setSubmitting(false);
        }
    }

    const previewAgreementFallback: Agreement | null = useMemo(() => {
        if (loadedAgreement) return loadedAgreement;
        if (!review) return null;
        return {
            id: review.agreement.id,
            reference: review.agreement.reference,
            row_version: review.agreement.version,
            status: AgreementStatus.Active,
            basis: RentalBasis.Monthly,
            driver_mode: DriverMode.WithDriver,
            party: { id: review.supplier?.id ?? 0, name: review.supplier?.name ?? 'Vehicle Owner' },
            currency: { id: 0, code: review.currency_code ?? 'LKR', name: review.currency_code ?? 'LKR' },
            agreed_on: review.agreement.starts_on ?? startDate,
            executing_on: null,
            starts_on: review.agreement.starts_on ?? startDate,
            ends_on: review.agreement.ends_on ?? null,
            notes: null,
            terms: Object.fromEntries(Object.keys(TERM_LABELS).map(k => [k, null])) as Record<TermKey, string | null>,
        };
    }, [loadedAgreement, review, startDate]);

    const currencyCode = review?.currency_code ?? loadedAgreement?.currency.code ?? 'LKR';
    const title = activeAgreementRef
        ? `Generate Vehicle Owner Bill · ${activeAgreementRef}`
        : 'Generate Vehicle Owner Bill';

    const steps: WizardStepDefinition[] = [
        {
            step: 1,
            title: 'Setup & Period',
            subtitle: activeAgreementId ? 'Dates, WHT & notes' : 'Select agreement',
            reachable: true,
            completed: Boolean(activeAgreementId && activeStep > 1),
        },
        {
            step: 2,
            title: 'Running Charts',
            subtitle: review?.charts ? `${review.charts.length} chart(s)` : 'Telematics summary',
            reachable: Boolean(activeAgreementId),
            completed: Boolean(review && activeStep > 2),
        },
        {
            step: 3,
            title: 'Additions & Deductions',
            subtitle: 'Recoveries & adjustments',
            reachable: Boolean(activeAgreementId),
            completed: Boolean(review && activeStep > 3),
        },
        {
            step: 4,
            title: 'Review & Finalize',
            subtitle: generatedBill ? 'Issued' : 'Preview & issue',
            reachable: Boolean(activeAgreementId),
            completed: Boolean(generatedBill),
        },
    ];

    return (
        <RentalBillingWizardShell
            open={open}
            onClose={onClose}
            title={title}
            tone="owner"
            activeStep={activeStep}
            steps={steps}
            onSelectStep={step => void handleStepChange(step)}
            error={error}
            feedback={feedback}
            onDismissFeedback={() => setFeedback(null)}
            closeDisabled={submitting || previewLoading || loadingAgreement}
            hideStepper={Boolean(generatedBill)}
        >
            {hasWhtProfileConflict && !generatedBill && (
                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                    <span>
                        The supplier tax profile calculates withholding automatically. Reset the manual WHT rate to 0% to use the configured profile.
                    </span>
                    <Button
                        type="button"
                        variant="secondary"
                        size="sm"
                        onClick={() => {
                            setWhtRate('0');
                            setReviewIsCurrent(false);
                            void fetchPreview(undefined, '0');
                        }}
                    >
                        Use Supplier Tax Profile (Set WHT 0%)
                    </Button>
                </div>
            )}

            {generatedBill ? (
                <WizardIssuedDocumentPanel
                    tone="owner"
                    heading="Vehicle Owner Bill Created"
                    description={`Official Accounts Payable Vehicle Owner Bill (Owner Payable Voucher) has been created with gross lease earnings${Number(whtRate) > 0 ? `, ${whtRate}% Withholding Tax deduction` : ''}, and confirmed deductions.`}
                    document={generatedBill}
                    currencyCode={currencyCode}
                    onDocumentChanged={() => {
                        onBillGenerated?.({ id: generatedBill.id, invoice_number: generatedBill.invoice_number });
                    }}
                    onDone={() => {
                        setGeneratedBill(null);
                        onClose();
                    }}
                />
            ) : (
                <div className="space-y-4">
                    {/* STEP 1: Setup & Period */}
                    {activeStep === 1 && (
                        <form onSubmit={handleSubmit} className="space-y-4">
                            <p className="text-xs text-slate-600">
                                Configure the settlement period, withholding tax rate, and bill notes before reviewing running charts, expense deductions, and queued adjustments.
                            </p>

                            {!ownerAgreementId && (
                                <LookupSelect
                                    label="Vehicle Owner Agreement"
                                    value={selectedAgreement}
                                    onChange={value => { setSelectedAgreement(value); resetReview(); }}
                                    disabled={submitting}
                                    search={searchOwnerAgreements}
                                    placeholder="Select active owner agreement..."
                                    loadOnOpen
                                    minSearchLength={0}
                                    required
                                />
                            )}

                            {loadingAgreement && <LoadingState label="Loading agreement details..." />}
                            {loadedAgreement && <WizardAgreementSummaryCard agreement={loadedAgreement} tone="owner" />}

                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <Input
                                    label="Settlement Period Start"
                                    type="date"
                                    value={startDate}
                                    max={endDate || undefined}
                                    onChange={e => {
                                        const next = e.target.value;
                                        setStartDate(next);
                                        if (endDate && next && next > endDate) setEndDate(next);
                                        resetReview();
                                    }}
                                    disabled={submitting}
                                    hint="Start of calculation cycle"
                                    required
                                />
                                <Input
                                    label="Settlement Period End"
                                    type="date"
                                    value={endDate}
                                    min={startDate || undefined}
                                    onChange={e => { setEndDate(e.target.value); resetReview(); }}
                                    disabled={submitting}
                                    hint="End of calculation cycle"
                                    required
                                />
                            </div>

                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-4">
                                <Input
                                    label="WHT Rate (%)"
                                    type="number"
                                    step="0.000001"
                                    min="0"
                                    max="100"
                                    value={whtRate}
                                    onChange={e => { setWhtRate(e.target.value); setReviewIsCurrent(false); }}
                                    hint={review?.uses_configured_withholding
                                        ? 'Calculated from supplier tax profile.'
                                        : 'Leave at 0 to use supplier tax profile.'}
                                    disabled={submitting || Boolean(review?.uses_configured_withholding)}
                                    required
                                />
                                <Input
                                    label="Bill Invoice Date"
                                    type="date"
                                    value={invoiceDate}
                                    onChange={e => {
                                        const next = e.target.value;
                                        setInvoiceDate(next);
                                        if (dueDate && next && dueDate < next) setDueDate(next);
                                        resetReview();
                                    }}
                                    disabled={submitting}
                                    hint="AP ledger posting date"
                                    required
                                />
                                <Input
                                    label="Payment Due Date"
                                    type="date"
                                    value={dueDate}
                                    onChange={e => { setDueDate(e.target.value); setReviewIsCurrent(false); }}
                                    min={invoiceDate || undefined}
                                    disabled={submitting}
                                    hint="Contractual due date"
                                />
                                <Input
                                    label="Exchange rate"
                                    type="number"
                                    step="0.000001"
                                    min="0.000001"
                                    value={exchangeRate}
                                    onChange={e => setExchangeRate(e.target.value)}
                                    hint="Use 1 when currencies match"
                                    disabled={submitting}
                                    required
                                />
                            </div>

                            <Textarea
                                label="Bill Notes / Instructions"
                                rows={2}
                                value={notes}
                                onChange={e => setNotes(e.target.value)}
                                placeholder="Optional settlement remarks or payment instructions..."
                                maxLength={1000}
                                disabled={submitting}
                            />

                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3">
                                <Button type="button" variant="secondary" onClick={onClose} disabled={submitting}>
                                    Cancel
                                </Button>
                                <div className="flex gap-2">
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        onClick={() => void handleStepChange(2)}
                                        disabled={!activeAgreementId || submitting || previewLoading}
                                    >
                                        Continue to Running Charts &rarr;
                                    </Button>
                                    <Button type="submit" variant="primary" loading={submitting || previewLoading} disabled={!activeAgreementId}>
                                        Review owner bill
                                    </Button>
                                </div>
                            </div>
                        </form>
                    )}

                    {/* STEP 2: Running Charts */}
                    {activeStep === 2 && (
                        <div className="space-y-4">
                            <div className="flex items-center justify-between">
                                <h4 className="text-sm font-bold text-slate-900">
                                    Finalized Running Charts in Settlement Period
                                </h4>
                                <span className="text-xs text-slate-500">
                                    {startDate} to {endDate}
                                </span>
                            </div>

                            {previewLoading ? (
                                <LoadingState label="Loading period running charts and telematics..." />
                            ) : (
                                <>
                                    {review?.telematics && (
                                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-5">
                                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                                                <span className="block text-slate-500">Trips</span>
                                                <span className="text-sm font-bold text-slate-900">{review.telematics.trips_count}</span>
                                            </div>
                                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                                                <span className="block text-slate-500">Commercial KM</span>
                                                <span className="text-sm font-bold text-slate-900">{trimDecimalTrailingZeros(review.telematics.commercial_km)} km</span>
                                            </div>
                                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                                                <span className="block text-slate-500">Normal OT</span>
                                                <span className="text-sm font-bold text-slate-900">{trimDecimalTrailingZeros(review.telematics.normal_ot_hours)} hrs</span>
                                            </div>
                                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                                                <span className="block text-slate-500">Double / Triple OT</span>
                                                <span className="text-sm font-bold text-slate-900">
                                                    {trimDecimalTrailingZeros(review.telematics.double_ot_hours)} / {trimDecimalTrailingZeros(review.telematics.triple_ot_hours)} hrs
                                                </span>
                                            </div>
                                            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs">
                                                <span className="block text-slate-500">Night-Outs</span>
                                                <span className="text-sm font-bold text-slate-900">{review.telematics.night_outs}</span>
                                            </div>
                                        </div>
                                    )}

                                    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                                        <table className="w-full text-left text-xs">
                                            <thead>
                                                <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                                    <th className="px-3 py-2">Chart #</th>
                                                    <th className="px-3 py-2">Period</th>
                                                    <th className="px-3 py-2">Vehicle</th>
                                                    <th className="px-3 py-2">Driver</th>
                                                    <th className="px-3 py-2 text-right">Commercial KM</th>
                                                    <th className="px-3 py-2 text-right">OT (min)</th>
                                                    <th className="px-3 py-2 text-right">Night Outs</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-100">
                                                {review?.charts && review.charts.length > 0 ? (
                                                    review.charts.map(chart => (
                                                        <tr key={chart.id}>
                                                            <td className="px-3 py-2 font-semibold text-slate-900">
                                                                <div>{chart.reference}</div>
                                                                {((chart.pending_adjustments_count ?? 0) > 0 || (chart.pending_expenses_count ?? 0) > 0) && (
                                                                    <div className="mt-0.5 flex flex-wrap gap-1">
                                                                        {(chart.pending_adjustments_count ?? 0) > 0 && (
                                                                            <span className="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800">
                                                                                {chart.pending_adjustments_count} adj
                                                                            </span>
                                                                        )}
                                                                        {(chart.pending_expenses_count ?? 0) > 0 && (
                                                                            <span className="rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-800">
                                                                                {chart.pending_expenses_count} exp
                                                                            </span>
                                                                        )}
                                                                    </div>
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-slate-600">{chart.starts_at ?? '—'}</td>
                                                            <td className="px-3 py-2 text-slate-800">{chart.vehicle_number}</td>
                                                            <td className="px-3 py-2 text-slate-700">{chart.driver_name}</td>
                                                            <td className="px-3 py-2 text-right font-medium">{trimDecimalTrailingZeros(chart.commercial_km)} km</td>
                                                            <td className="px-3 py-2 text-right">
                                                                {chart.normal_ot_minutes + chart.double_ot_minutes + chart.triple_ot_minutes} m
                                                            </td>
                                                            <td className="px-3 py-2 text-right">{chart.night_outs}</td>
                                                        </tr>
                                                    ))
                                                ) : (
                                                    <tr>
                                                        <td colSpan={7} className="px-3 py-4 text-center text-slate-400">
                                                            No finalized running charts in this settlement period. Base lease rent and agreed driver charges still apply.
                                                        </td>
                                                    </tr>
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </>
                            )}

                            <div className="flex items-center justify-between border-t border-slate-200 pt-3">
                                <Button type="button" variant="secondary" onClick={() => setActiveStep(1)}>
                                    &larr; Back
                                </Button>
                                <Button type="button" variant="primary" onClick={() => void handleStepChange(3)}>
                                    Continue to Additions &amp; Deductions &rarr;
                                </Button>
                            </div>
                        </div>
                    )}

                    {/* STEP 3: Additions & Deductions (Confirmed Owner Expense Deductions + Queued Adjustments) */}
                    {activeStep === 3 && (
                        <div className="space-y-4">
                            {activeAgreementId && (
                                <WizardQueuedAdjustmentsSection
                                    kind={AgreementKind.Owner}
                                    agreementId={activeAgreementId}
                                    currencyCode={currencyCode}
                                    adjustments={queuedAdjustments}
                                    attachedCharts={(review?.charts ?? []).map(c => ({
                                        id: c.id,
                                        reference: c.reference,
                                        entry_type: c.entry_type ?? null,
                                        customer_agreement_id: c.customer_agreement_id ?? null,
                                        owner_agreement_id: activeAgreementId,
                                    }))}
                                    pairedAgreements={review?.paired_agreements ?? []}
                                    pairedAgreementId={
                                        review?.paired_agreements?.[0]?.id
                                        ?? (review?.charts ?? [])
                                            .map(c => c.customer_agreement_id)
                                            .find((id): id is number => Boolean(id))
                                        ?? null
                                    }
                                    disabled={submitting}
                                    onAdjustmentsChanged={() => {
                                        setAdjustmentsTick(t => t + 1);
                                        setReviewIsCurrent(false);
                                        void fetchPreview();
                                    }}
                                />
                            )}

                            <div className="rounded-xl border border-amber-200 bg-amber-50/40 p-4 space-y-3">
                                <div>
                                    <h4 className="text-xs font-bold uppercase tracking-wider text-amber-950">
                                        Confirmed Owner Expense Deductions &amp; Reimbursements ({review?.expense_allocations?.length ?? 0})
                                    </h4>
                                    <p className="text-xs text-amber-800">
                                        Confirmed owner deductions reduce net payout and owner-paid pass-through reimbursements increase net payout (excluded from supplier tax and WHT).
                                    </p>
                                </div>

                                {previewLoading ? (
                                    <LoadingState label="Loading expense allocations..." />
                                ) : review?.expense_allocations && review.expense_allocations.length > 0 ? (
                                    <div className="overflow-x-auto rounded-lg border border-amber-200 bg-white">
                                        <table className="w-full text-left text-xs">
                                            <thead className="border-b border-amber-100 bg-amber-50 font-semibold uppercase tracking-wider text-amber-900">
                                                <tr>
                                                    <th className="px-3 py-2">Expense #</th>
                                                    <th className="px-3 py-2">Category</th>
                                                    <th className="px-3 py-2">Treatment</th>
                                                    <th className="px-3 py-2">Expense Date</th>
                                                    <th className="px-3 py-2 text-right">Amount</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-amber-50">
                                                {review.expense_allocations.map(alloc => {
                                                    const isReimb = alloc.allocation_type === 'owner_reimbursement';
                                                    return (
                                                        <tr key={alloc.id}>
                                                            <td className="px-3 py-2 font-semibold text-slate-900">{alloc.expense_number}</td>
                                                            <td className="px-3 py-2 text-slate-700">{alloc.expense_type}</td>
                                                            <td className="px-3 py-2">
                                                                <span className={`inline-flex rounded px-1.5 py-0.5 text-[10px] font-semibold ${
                                                                    isReimb ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'
                                                                }`}>
                                                                    {alloc.allocation_type_label ?? (isReimb ? 'Owner Reimbursement' : 'Owner Deduction')}
                                                                </span>
                                                            </td>
                                                            <td className="px-3 py-2 text-slate-600">{alloc.expense_date ? formatBusinessDate(alloc.expense_date) : '—'}</td>
                                                            <td className={`px-3 py-2 text-right font-semibold ${isReimb ? 'text-emerald-700' : 'text-rose-700'}`}>
                                                                {isReimb ? '+' : '-'}<MoneyDisplay value={alloc.total_amount} currency={currencyCode} preservePrecision />
                                                            </td>
                                                        </tr>
                                                    );
                                                })}
                                            </tbody>
                                        </table>
                                    </div>
                                ) : (
                                    <p className="text-xs text-slate-500">No pending confirmed owner expense allocations for this period.</p>
                                )}
                            </div>

                            <div className="flex items-center justify-between border-t border-slate-200 pt-3">
                                <Button type="button" variant="secondary" onClick={() => void handleStepChange(2)}>
                                    &larr; Back to Running Charts
                                </Button>
                                <Button type="button" variant="primary" onClick={() => void handleStepChange(4)}>
                                    Continue to Review &amp; Finalize &rarr;
                                </Button>
                            </div>
                        </div>
                    )}

                    {/* STEP 4: Review & Finalize */}
                    {activeStep === 4 && (
                        <form onSubmit={handleSubmit} className="space-y-4">
                            {previewLoading && <LoadingState label="Calculating owner bill breakdown..." />}

                            <div className="grid grid-cols-1 gap-4 rounded-xl border border-slate-200 bg-slate-50 p-3 sm:grid-cols-3">
                                <Input
                                    label="WHT Rate (%)"
                                    type="number"
                                    step="0.000001"
                                    min="0"
                                    max="100"
                                    value={whtRate}
                                    onChange={e => { setWhtRate(e.target.value); setReviewIsCurrent(false); }}
                                    disabled={submitting || Boolean(review?.uses_configured_withholding)}
                                    required
                                />
                                <Input
                                    label="Bill Invoice Date"
                                    type="date"
                                    value={invoiceDate}
                                    onChange={e => {
                                        const next = e.target.value;
                                        setInvoiceDate(next);
                                        if (dueDate && next && dueDate < next) setDueDate(next);
                                        setReviewIsCurrent(false);
                                    }}
                                    disabled={submitting}
                                    required
                                />
                                <Input
                                    label="Payment Due Date"
                                    type="date"
                                    value={dueDate}
                                    onChange={e => { setDueDate(e.target.value); setReviewIsCurrent(false); }}
                                    min={invoiceDate || undefined}
                                    disabled={submitting}
                                />
                            </div>

                            <Textarea
                                label="Bill Notes (Optional)"
                                rows={2}
                                value={notes}
                                onChange={e => { setNotes(e.target.value); setReviewIsCurrent(false); }}
                                placeholder="Optional settlement remarks or payment instructions..."
                                maxLength={1000}
                                disabled={submitting || previewLoading}
                            />

                            {review && (
                                <section className="space-y-3 rounded-xl border border-slate-200 p-4" aria-label="Bill breakdown">
                                    <RentalLineReview
                                        lines={review.review_lines ?? []}
                                        choices={lineChoices}
                                        onChange={choices => { setLineChoices(choices); setReviewIsCurrent(false); }}
                                        currency={review.currency_code}
                                        disabled={submitting}
                                    />
                                    {review.adjustments.filter(adjustment => adjustment.type === 'withholding').map(adjustment => (
                                        <div key={adjustment.name} className="flex justify-between gap-3 text-sm">
                                            <span>{adjustment.name}</span>
                                            <MoneyDisplay value={'-' + adjustment.amount} currency={review.currency_code} />
                                        </div>
                                    ))}
                                    <div className="flex justify-between gap-3 border-t border-slate-200 pt-2 font-semibold">
                                        <span>{reviewIsCurrent ? 'Net payable' : 'Net payable from last review'}</span>
                                        <MoneyDisplay value={review.financial_breakdown.net_payable} currency={review.currency_code} />
                                    </div>
                                    {isPositiveDecimal(review.financial_breakdown.reimbursement_amount ?? '0') && (
                                        <div className="flex justify-between gap-3 text-xs text-emerald-700">
                                            <span>Includes pass-through owner reimbursements (non-taxable, excluded from WHT):</span>
                                            <MoneyDisplay value={review.financial_breakdown.reimbursement_amount ?? '0'} currency={review.currency_code} />
                                        </div>
                                    )}
                                    {isPositiveDecimal(review.financial_breakdown.tax_amount ?? '0') && (
                                        <p className="text-xs text-slate-600">
                                            Includes <MoneyDisplay value={review.financial_breakdown.tax_amount ?? '0'} currency={review.currency_code} /> in supplier tax.
                                        </p>
                                    )}
                                    {hasUnappliedDeductions && (
                                        <div role="alert" className="space-y-2 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                                            <p>
                                                Confirmed deductions exceed the available amount by{' '}
                                                <MoneyDisplay value={review.financial_breakdown.unapplied_deductions} currency={review.currency_code} />.
                                                Review or defer excess deductions to issue a consolidated bill cleanly.
                                            </p>
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                onClick={() => void handleDeferExcessDeductions()}
                                                disabled={submitting}
                                            >
                                                Defer Excess Deductions to Future Bill
                                            </Button>
                                        </div>
                                    )}
                                </section>
                            )}

                            {reviewIsCurrent && review?.document_preview && previewAgreementFallback && (
                                <RentalCycleDocumentPreview
                                    document={review.document_preview}
                                    agreement={previewAgreementFallback}
                                    kind={AgreementKind.Owner}
                                />
                            )}

                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3">
                                <Button type="button" variant="secondary" onClick={() => void handleStepChange(3)} disabled={submitting}>
                                    &larr; Back
                                </Button>
                                <div className="flex gap-2">
                                    <Button type="button" variant="secondary" onClick={onClose} disabled={submitting}>
                                        Cancel
                                    </Button>
                                    <Button
                                        type="submit"
                                        variant="primary"
                                        loading={submitting || previewLoading}
                                        disabled={reviewIsCurrent && hasUnappliedDeductions}
                                    >
                                        {reviewIsCurrent ? 'Create owner bill draft' : 'Review owner bill'}
                                    </Button>
                                </div>
                            </div>
                        </form>
                    )}
                </div>
            )}
        </RentalBillingWizardShell>
    );
}

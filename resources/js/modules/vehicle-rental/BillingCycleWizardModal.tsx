/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useEffect, useMemo, useRef, useState } from 'react';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import type { NamedResource } from '@/shared/types/common';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import { LoadingState } from '@/shared/components/LoadingState';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { exportDocument } from '@/shared/utils/reportExport';
import { compareDecimalStrings, isPositiveDecimal, subtractDecimal } from '@/shared/utils/decimal';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import { AgreementKind, type Agreement } from './agreements';
import * as agreementApi from './agreementApi';
import {
    createBillingCycle,
    getBillingCycle,
    attachCycleCharts,
    addCycleItem,
    removeCycleItem,
    previewCycleFinal,
    finalizeBillingCycle,
    getEligibleCycleCharts,
    getBillingCycleExportUrl,
    type AgreementAdjustmentItem,
    type BillingCycle,
    type BillingCycleItem,
    type BillingCyclePreview,
    type EligibleRunningChart,
} from './agreementApi';
import { billBaseRent } from './baseRentBillingApi';
import { computeSafeBillingPeriod, formatBillingModeLabel } from './billingPresentation';
import { RentalLineReview, rentalLineChanges } from './RentalLineReview';
import { RentalCycleDocumentPreview } from './RentalCycleDocumentPreview';
import { RentalBillingDocumentDetailModal } from './RentalBillingDocumentDetailModal';
import {
    RentalBillingWizardShell,
    WizardAgreementSummaryCard,
    WizardIssuedDocumentPanel,
    WizardQueuedAdjustmentsSection,
    type IssuedDocumentSummary,
    type WizardStepDefinition,
    type WizardStepNumber,
} from './RentalBillingWizardShell';
import type { RentalLineChoice } from './rentalBillingApi';

interface Props {
    open: boolean;
    onClose: () => void;
    kind: AgreementKind;
    agreement?: Agreement | null;
    initialAgreementId?: number;
    cycle?: BillingCycle | null;
    initialPeriodFrom?: string;
    initialPeriodUntil?: string;
    initialMode?: 'cycle' | 'base';
    allowModeToggle?: boolean;
    startWithCompleteInvoice?: boolean;
    onCycleUpdated?: (cycle: BillingCycle) => void;
    onInvoiceCreated?: () => void;
}

function hasAgreementApiFn(name: keyof typeof agreementApi): boolean {
    return Object.hasOwn(agreementApi, name) && typeof agreementApi[name] === 'function';
}

export function BillingCycleWizardModal({
    open,
    onClose,
    kind,
    agreement: agreementProp = null,
    initialAgreementId,
    cycle: initialCycle = null,
    initialPeriodFrom,
    initialPeriodUntil,
    initialMode = 'cycle',
    allowModeToggle = false,
    startWithCompleteInvoice = false,
    onCycleUpdated,
    onInvoiceCreated,
}: Props) {
    const today = businessDateInputValue();
    const isCustomer = kind === AgreementKind.Customer;

    // Agreement resolution when launched from list pages without preselected Agreement object
    const [selectedLookup, setSelectedLookup] = useState<NamedResource | null>(null);
    const [loadedAgreement, setLoadedAgreement] = useState<Agreement | null>(agreementProp);
    const [loadingAgreement, setLoadingAgreement] = useState(false);
    const agreement = agreementProp ?? loadedAgreement;

    // Optional Advance Base Rent mode (when launched from list pages without existing cycle)
    const [entryMode, setEntryMode] = useState<'cycle' | 'base'>(initialMode);
    const [createdBaseInvoice, setCreatedBaseInvoice] = useState<IssuedDocumentSummary | null>(null);

    const [currentCycle, setCurrentCycle] = useState<BillingCycle | null>(initialCycle ?? null);
    const [activeStep, setActiveStep] = useState<WizardStepNumber>(1);
    const [loading, setLoading] = useState(false);
    const [hydratingCycle, setHydratingCycle] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [feedback, setFeedback] = useState<string | null>(null);
    const [queuedAdjustments, setQueuedAdjustments] = useState<AgreementAdjustmentItem[]>([]);
    const [adjustmentsTick, setAdjustmentsTick] = useState(0);
    const [detailDocumentId, setDetailDocumentId] = useState<number | null>(null);

    // Draft Cycle Cancellation Prompt
    const [showCancelDraft, setShowCancelDraft] = useState(false);
    const [cancelDraftReason, setCancelDraftReason] = useState('');

    // Create Cycle / Base Rent Form State
    const initialDates = computeSafeBillingPeriod({
        startsOn: agreement?.starts_on,
        endsOn: agreement?.ends_on,
        initialFrom: initialPeriodFrom,
        initialUntil: initialPeriodUntil,
        today,
    });
    const [periodFrom, setPeriodFrom] = useState(initialDates.from);
    const [periodUntil, setPeriodUntil] = useState(initialDates.until);
    const [billingMode, setBillingMode] = useState('without_running_chart');
    const [finalizationMode, setFinalizationMode] = useState(startWithCompleteInvoice ? 'consolidated_revision' : 'supplementary_invoice');
    const [issueInitialInvoice, setIssueInitialInvoice] = useState(!startWithCompleteInvoice);
    const [useExistingBase, setUseExistingBase] = useState(false);
    const [exchangeRate, setExchangeRate] = useState('1');
    const [invoiceDate, setInvoiceDate] = useState(today);
    const [dueDate, setDueDate] = useState('');
    const [notes, setNotes] = useState('');

    // Attach Charts State
    const [candidateCharts, setCandidateCharts] = useState<EligibleRunningChart[]>([]);
    const [candidateLoading, setCandidateLoading] = useState(false);
    const [selectedChartIds, setSelectedChartIds] = useState<Set<number>>(
        () => new Set(initialCycle?.charts?.map(c => c.running_chart_id) ?? []),
    );
    const [chartsDirty, setChartsDirty] = useState(false);
    const candidatesLoadedCycleIdRef = useRef<number | null>(null);
    const createdInSessionRef = useRef<number | null>(null);

    // Add Item State
    const [itemType, setItemType] = useState<'addition' | 'deduction'>('addition');
    const [category, setCategory] = useState('driver_salary');
    const [description, setDescription] = useState('');
    const [quantity, setQuantity] = useState('1.000');
    const [unitRate, setUnitRate] = useState('');
    const [itemVehicleId, setItemVehicleId] = useState('');
    const [itemDriverId, setItemDriverId] = useState('');

    // Finalize / Preview State
    const [preview, setPreview] = useState<BillingCyclePreview | null>(null);
    const [lineChoices, setLineChoices] = useState<Record<string, RentalLineChoice>>({});
    const [reviewIsCurrent, setReviewIsCurrent] = useState(false);
    const [previewLoading, setPreviewLoading] = useState(false);
    const previewInFlightRef = useRef(false);
    const [finalizeMode, setFinalizeMode] = useState<'supplementary' | 'consolidated'>(
        () => initialCycle?.finalization_mode.startsWith('consolidated') ? 'consolidated' : 'supplementary',
    );
    const [finalInvoiceDate, setFinalInvoiceDate] = useState(today);
    const [finalDueDate, setFinalDueDate] = useState('');

    const provisionalInvoice = preview?.initial_invoice;
    const documentErrors = Object.values(preview?.document_preview_errors ?? {}).flat();
    const documentOptions = {
        finalization_mode: finalizeMode,
        invoice_date: finalInvoiceDate,
        due_date: finalDueDate || null,
        ...(notes.trim() ? { notes: notes.trim() } : {}),
    };

    // Properly reset state across open/close transitions AND initialCycle changes (fixes stale-cycle bug)
    const wasOpenRef = useRef(open);
    const prevCycleIdRef = useRef(initialCycle?.id);
    useEffect(() => {
        const openedNow = open && !wasOpenRef.current;
        const closedNow = !open && wasOpenRef.current;
        const cycleChanged = prevCycleIdRef.current !== initialCycle?.id;
        wasOpenRef.current = open;
        prevCycleIdRef.current = initialCycle?.id;

        if (!openedNow && !closedNow && !cycleChanged) return;

        queueMicrotask(() => {
            if (!open) {
                setCurrentCycle(null);
                setLoadedAgreement(agreementProp);
                setSelectedLookup(null);
                setCreatedBaseInvoice(null);
                setQueuedAdjustments([]);
                setActiveStep(1);
                setPreview(null);
                setLineChoices({});
                setReviewIsCurrent(false);
                previewInFlightRef.current = false;
                setCandidateCharts([]);
                setSelectedChartIds(new Set());
                setChartsDirty(false);
                candidatesLoadedCycleIdRef.current = null;
                createdInSessionRef.current = null;
                setError(null);
                setFeedback(null);
                setShowCancelDraft(false);
                setCancelDraftReason('');
                setSubmitting(false);
                setLoading(false);
                return;
            }

            setEntryMode(initialMode);
            setCreatedBaseInvoice(null);
            setCurrentCycle(initialCycle ?? null);
            setLoadedAgreement(agreementProp);
            setSelectedLookup(
                !agreementProp && initialAgreementId
                    ? { id: initialAgreementId, name: 'Loading selected agreement...' }
                    : null,
            );
            setActiveStep(1);
            setPreview(null);
            setLineChoices({});
            setReviewIsCurrent(false);
            previewInFlightRef.current = false;
            setCandidateCharts([]);
            setChartsDirty(false);
            candidatesLoadedCycleIdRef.current = null;
            createdInSessionRef.current = null;
            setError(null);
            setFeedback(null);
            setShowCancelDraft(false);
            setCancelDraftReason('');
            setExchangeRate('1');
            setInvoiceDate(today);
            setDueDate('');
            setNotes(initialCycle?.notes ?? '');
            setFinalInvoiceDate(today);
            setFinalDueDate('');

            if (initialCycle) {
                setFinalizeMode(initialCycle.finalization_mode.startsWith('consolidated') ? 'consolidated' : 'supplementary');
                setSelectedChartIds(new Set(initialCycle.charts?.map(c => c.running_chart_id) ?? []));
            } else {
                const safe = computeSafeBillingPeriod({
                    startsOn: agreementProp?.starts_on,
                    endsOn: agreementProp?.ends_on,
                    initialFrom: initialPeriodFrom,
                    initialUntil: initialPeriodUntil,
                    today,
                });
                setPeriodFrom(safe.from);
                setPeriodUntil(safe.until);
                setBillingMode('without_running_chart');
                setFinalizationMode(startWithCompleteInvoice ? 'consolidated_revision' : 'supplementary_invoice');
                setIssueInitialInvoice(!startWithCompleteInvoice);
                setUseExistingBase(false);
                setSelectedChartIds(new Set());
            }
        });
    }, [open, initialCycle, agreementProp, initialAgreementId, initialPeriodFrom, initialPeriodUntil, initialMode, startWithCompleteInvoice, today]);

    // Hydrate full existing cycle details (charts, items, notes) on open when passed a summary row
    useEffect(() => {
        if (!open || !initialCycle?.id || !hasAgreementApiFn('getBillingCycle')) return;
        const result = getBillingCycle(initialCycle.id);
        if (!result || typeof (result as Promise<unknown>).then !== 'function') return;
        let active = true;
        queueMicrotask(() => {
            if (active) setHydratingCycle(true);
        });
        Promise.resolve(result)
            .then(hydrated => {
                if (!active || !hydrated) return;
                setCurrentCycle(hydrated);
                setSelectedChartIds(new Set(hydrated.charts?.map(c => c.running_chart_id) ?? []));
                setFinalizeMode(hydrated.finalization_mode.startsWith('consolidated') ? 'consolidated' : 'supplementary');
                if (hydrated.notes) {
                    setNotes(hydrated.notes);
                }
            })
            .catch(() => {
                // Keep initialCycle summary if hydration fails cleanly
            })
            .finally(() => {
                if (active) setHydratingCycle(false);
            });
        return () => { active = false; };
    }, [open, initialCycle?.id]);

    // Load full agreement when chosen via LookupSelect or initialAgreementId
    useEffect(() => {
        if (!open || agreementProp) return;
        const targetId = initialAgreementId ?? selectedLookup?.id;
        if (!targetId) {
            queueMicrotask(() => setLoadedAgreement(null));
            return;
        }
        let active = true;
        queueMicrotask(() => {
            if (!active) return;
            setLoadingAgreement(true);
            setError(null);
        });
        Promise.resolve(agreementApi.getAgreement(kind, targetId))
            .then(ag => {
                if (!active || !ag) return;
                setLoadedAgreement(ag);
                setSelectedLookup({ id: ag.id, name: `${ag.reference} — ${ag.party.name}` });
                const safe = computeSafeBillingPeriod({
                    startsOn: ag.starts_on,
                    endsOn: ag.ends_on,
                    initialFrom: initialPeriodFrom,
                    initialUntil: initialPeriodUntil,
                    today,
                });
                setPeriodFrom(safe.from);
                setPeriodUntil(safe.until);
            })
            .catch(err => {
                if (active) setError(toApiError(err));
            })
            .finally(() => {
                if (active) setLoadingAgreement(false);
            });
        return () => { active = false; };
    }, [open, agreementProp, kind, initialAgreementId, selectedLookup?.id, initialPeriodFrom, initialPeriodUntil, today]);

    // Load pending authorized queued adjustments
    useEffect(() => {
        if (!open || !agreement?.id || !hasAgreementApiFn('listAgreementAdjustments')) {
            queueMicrotask(() => setQueuedAdjustments([]));
            return;
        }
        let cancelled = false;
        agreementApi.listAgreementAdjustments({
            agreement_id: agreement.id,
            kind: isCustomer ? 'customer' : 'owner',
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
    }, [open, agreement?.id, isCustomer, currentCycle?.id, adjustmentsTick]);

    const cur = agreement?.currency.code ?? 'LKR';

    const availableVehicles = useMemo(() => {
        const map = new Map<number, string>();
        for (const c of candidateCharts) {
            if (c.vehicle_id) map.set(c.vehicle_id, c.vehicle_label || c.vehicle_number);
        }
        if (currentCycle?.charts) {
            for (const c of currentCycle.charts) {
                if (c.vehicle_id) {
                    const label = c.vehicle?.registration_number || c.vehicle?.vehicle_number || `Vehicle #${c.vehicle_id}`;
                    map.set(c.vehicle_id, label);
                }
            }
        }
        if (preview?.vehicle_attributions) {
            for (const va of preview.vehicle_attributions) {
                map.set(va.vehicle_id, va.vehicle_label || va.vehicle_number);
            }
        }
        return Array.from(map.entries()).map(([id, label]) => ({ id, label }));
    }, [candidateCharts, currentCycle, preview]);

    const availableDrivers = useMemo(() => {
        const map = new Map<number, string>();
        if (preview?.driver_attributions) {
            for (const da of preview.driver_attributions) {
                if (da.driver_employee_id) {
                    map.set(da.driver_employee_id, `${da.driver_name}${da.driver_reference ? ` (${da.driver_reference})` : ''}`);
                }
            }
        }
        return Array.from(map.entries()).map(([id, label]) => ({ id, label }));
    }, [preview]);

    async function loadCandidates(cycleId: number, preselect = false, cycleOverride?: BillingCycle) {
        const targetCycle = cycleOverride ?? currentCycle;
        setCandidateLoading(true);
        try {
            const list = await getEligibleCycleCharts(cycleId);
            const safeList = Array.isArray(list) ? list : [];
            setCandidateCharts(safeList);
            candidatesLoadedCycleIdRef.current = cycleId;
            const nextIds = new Set(safeList.filter(c => !c.billing_blocker && (preselect || c.is_attached)).map(c => c.id));
            setSelectedChartIds(nextIds);
            // Mark dirty when selected charts differ from attached charts OR a 0-chart cycle needs converting out of with_running_chart
            const attachedIds = new Set(safeList.filter(c => c.is_attached).map(c => c.id));
            const differs = nextIds.size !== attachedIds.size
                || Array.from(nextIds).some(id => !attachedIds.has(id))
                || (nextIds.size === 0 && targetCycle?.billing_mode === 'with_running_chart');
            setChartsDirty(differs);
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setCandidateLoading(false);
        }
    }

    async function reloadCycle(cycleId: number): Promise<BillingCycle | null> {
        setLoading(true);
        try {
            const updated = await getBillingCycle(cycleId);
            if (updated) {
                setCurrentCycle(updated);
                onCycleUpdated?.(updated);
            }
            return updated ?? null;
        } catch (err) {
            setError(toApiError(err));
            return null;
        } finally {
            setLoading(false);
        }
    }

    async function handleCreateCycle(e: React.FormEvent) {
        e.preventDefault();
        if (!agreement) {
            setError(toApiError(new Error('Select an active customer agreement first.')));
            return;
        }
        setSubmitting(true);
        setError(null);
        setFeedback(null);

        try {
            if (entryMode === 'base' && !currentCycle) {
                const invoice = await billBaseRent(
                    kind,
                    agreement,
                    { from: periodFrom, until: periodUntil },
                    { invoice_date: invoiceDate, due_date: dueDate || null, exchange_rate: exchangeRate },
                );
                setCreatedBaseInvoice(invoice);
                onInvoiceCreated?.();
                return;
            }

            const created = await createBillingCycle(kind, agreement.id, {
                period_from: periodFrom,
                period_until: periodUntil,
                billing_mode: billingMode,
                finalization_mode: finalizationMode,
                issue_initial_invoice: issueInitialInvoice && !useExistingBase,
                use_existing_base_invoice: useExistingBase || undefined,
                exchange_rate: useExistingBase ? undefined : exchangeRate,
                invoice_date: issueInitialInvoice && !useExistingBase ? invoiceDate : undefined,
                due_date: issueInitialInvoice && !useExistingBase && dueDate ? dueDate : null,
                notes: notes.trim() || undefined,
            });
            createdInSessionRef.current = created.id;
            setCurrentCycle(created);
            setFinalizeMode(created.finalization_mode.startsWith('consolidated') ? 'consolidated' : 'supplementary');
            setFeedback(`Billing Cycle ${created.cycle_number} created successfully.`);
            onCycleUpdated?.(created);
            onInvoiceCreated?.();
            if (startWithCompleteInvoice) {
                setActiveStep(2);
                await loadCandidates(created.id, true, created);
            }
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function syncChartsIfNeeded(): Promise<boolean> {
        if (!currentCycle || currentCycle.status === 'finalized' || !chartsDirty) return true;

        const ids = Array.from(selectedChartIds);
        setPreview(null);
        setLineChoices({});
        setReviewIsCurrent(false);
        setSubmitting(true);
        setError(null);
        try {
            const updated = await attachCycleCharts(currentCycle.id, ids, currentCycle.row_version);
            setCurrentCycle(updated);
            setChartsDirty(false);
            onCycleUpdated?.(updated);
            return true;
        } catch (err) {
            setError(toApiError(err));
            return false;
        } finally {
            setSubmitting(false);
        }
    }

    async function handleCloseWizard() {
        const draftCycle = currentCycle;
        const canAutoCancelNewEmptyDraft = Boolean(
            draftCycle
            && createdInSessionRef.current === draftCycle.id
            && (draftCycle.status === 'draft' || draftCycle.status === 'stage2_attached')
            && !draftCycle.initial_invoice
            && !submitting
            && hasAgreementApiFn('cancelBillingCycle'),
        );
        if (canAutoCancelNewEmptyDraft && draftCycle) {
            setSubmitting(true);
            try {
                const cancelled = await agreementApi.cancelBillingCycle(
                    draftCycle.id,
                    draftCycle.row_version,
                    'Cancelled when closing wizard before finalization',
                );
                createdInSessionRef.current = null;
                onCycleUpdated?.(cancelled);
                onInvoiceCreated?.();
            } catch {
                // Close without trapping user even if draft was already handled
            } finally {
                setSubmitting(false);
            }
        }
        onClose();
    }

    async function handleAttachCharts(e?: React.FormEvent) {
        if (e) e.preventDefault();
        if (!currentCycle) return;

        const ids = Array.from(selectedChartIds);
        setPreview(null);
        setLineChoices({});
        setReviewIsCurrent(false);
        setSubmitting(true);
        setError(null);
        try {
            const updated = await attachCycleCharts(currentCycle.id, ids, currentCycle.row_version);
            setCurrentCycle(updated);
            setChartsDirty(false);
            setFeedback(ids.length === 0 ? 'Running charts removed from the cycle.' : 'Running chart selection saved.');
            onCycleUpdated?.(updated);
            await loadCandidates(currentCycle.id);
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleCancelDraftCycle(e: React.FormEvent) {
        e.preventDefault();
        if (!currentCycle || submitting) return;
        setSubmitting(true);
        setError(null);
        try {
            const cancelled = await agreementApi.cancelBillingCycle(
                currentCycle.id,
                currentCycle.row_version,
                cancelDraftReason.trim() || 'Cancelled in billing wizard',
            );
            createdInSessionRef.current = null;
            setCurrentCycle(null);
            setShowCancelDraft(false);
            setCancelDraftReason('');
            setActiveStep(1);
            setPreview(null);
            setCandidateCharts([]);
            setSelectedChartIds(new Set());
            setFeedback(`Draft cycle ${cancelled.cycle_number} cancelled. You can adjust the setup and start again.`);
            onCycleUpdated?.(cancelled);
            onInvoiceCreated?.();
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleAddItem(e: React.FormEvent) {
        e.preventDefault();
        if (!currentCycle || !description.trim() || !unitRate) return;

        setSubmitting(true);
        setError(null);
        setPreview(null);
        try {
            await addCycleItem(currentCycle.id, {
                item_type: itemType,
                category,
                description: description.trim(),
                quantity: quantity || '1.000',
                unit_rate: unitRate,
                vehicle_id: itemVehicleId ? Number(itemVehicleId) : undefined,
                driver_employee_id: itemDriverId ? Number(itemDriverId) : undefined,
            }, currentCycle.row_version);

            setDescription('');
            setUnitRate('');
            setQuantity('1.000');
            setItemVehicleId('');
            setItemDriverId('');
            setFeedback('Item added successfully.');
            const reloaded = await reloadCycle(currentCycle.id);
            const nextCycle = reloaded ?? currentCycle;
            if (nextCycle.status !== 'finalized') {
                void loadFinalPreview(rentalLineChanges(preview?.review_lines ?? [], lineChoices), nextCycle);
            }
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function handleRemoveItem(item: BillingCycleItem) {
        if (!currentCycle) return;
        setSubmitting(true);
        setError(null);
        setPreview(null);
        try {
            await removeCycleItem(currentCycle.id, item.id, currentCycle.row_version);
            setFeedback('Item removed.');
            const reloaded = await reloadCycle(currentCycle.id);
            const nextCycle = reloaded ?? currentCycle;
            if (nextCycle.status !== 'finalized') {
                void loadFinalPreview(rentalLineChanges(preview?.review_lines ?? [], lineChoices), nextCycle);
            }
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSubmitting(false);
        }
    }

    async function loadFinalPreview(choices: RentalLineChoice[] = [], cycleOverride?: BillingCycle) {
        const targetCycle = cycleOverride ?? currentCycle;
        if (!targetCycle) return;
        previewInFlightRef.current = true;
        setPreviewLoading(true);
        setError(null);
        try {
            let data = await previewCycleFinal(targetCycle.id, choices, documentOptions);
            if (data?.initial_invoice?.invoice_date && finalInvoiceDate < data.initial_invoice.invoice_date) {
                const bumped = data.initial_invoice.invoice_date;
                const bumpedDue = finalDueDate && finalDueDate < bumped ? bumped : finalDueDate;
                setFinalInvoiceDate(bumped);
                if (bumpedDue !== finalDueDate) {
                    setFinalDueDate(bumpedDue);
                }
                data = await previewCycleFinal(targetCycle.id, choices, {
                    finalization_mode: finalizeMode,
                    invoice_date: bumped,
                    due_date: bumpedDue || null,
                    ...(notes.trim() ? { notes: notes.trim() } : {}),
                });
            }
            setPreview(data ?? null);
            setReviewIsCurrent(Boolean(data));
        } catch (err) {
            const failure = toApiError(err);
            if (failure.status === 409) {
                setPreview(null);
                setLineChoices({});
                setReviewIsCurrent(false);
                await reloadCycle(targetCycle.id);
            }
            setError(failure);
        } finally {
            previewInFlightRef.current = false;
            setPreviewLoading(false);
        }
    }

    async function handleDeferExcessDeductions() {
        if (!currentCycle || !preview?.review_lines) return;
        const nextChoices: Record<string, RentalLineChoice> = { ...lineChoices };
        const deductionLines = [...preview.review_lines]
            .filter(line => line.deduction && line.can_exclude && nextChoices[line.key]?.amount !== null);
        if (deductionLines.length === 0) return;

        let excess = compareDecimalStrings(preview.net_subtotal, '0') < 0
            ? subtractDecimal('0', preview.net_subtotal)
            : '0';
        const candidates = [...deductionLines].reverse();
        if (!isPositiveDecimal(excess) && candidates.length > 0) {
            const last = candidates[0];
            nextChoices[last.key] = {
                key: last.key,
                amount: null,
                reason: 'Deferred to future billing cycle',
            };
        } else {
            for (const line of candidates) {
                if (!isPositiveDecimal(excess)) break;
                const lineAmt = nextChoices[line.key]?.amount ?? line.amount ?? line.generated_amount ?? '0';
                if (!isPositiveDecimal(lineAmt)) continue;
                nextChoices[line.key] = {
                    key: line.key,
                    amount: null,
                    reason: 'Deferred to future billing cycle due to insufficient billable charges',
                };
                excess = compareDecimalStrings(excess, lineAmt) > 0
                    ? subtractDecimal(excess, lineAmt)
                    : '0.000000';
            }
        }
        setLineChoices(nextChoices);
        setReviewIsCurrent(false);
        await loadFinalPreview(rentalLineChanges(preview.review_lines ?? [], nextChoices));
    }

    async function handleStepChange(targetStep: WizardStepNumber) {
        if (!currentCycle || hydratingCycle) return;
        if (chartsDirty && targetStep > 2) {
            const ok = await syncChartsIfNeeded();
            if (!ok) return;
        }

        setActiveStep(targetStep);
        if (targetStep === 2) {
            void loadCandidates(currentCycle.id);
            return;
        }

        const shouldAutoDetect = targetStep > 2
            && !chartsDirty
            && (currentCycle.status === 'draft' || currentCycle.status === 'stage1_generated')
            && candidatesLoadedCycleIdRef.current !== currentCycle.id
            && (currentCycle.charts?.length ?? 0) === 0
            && hasAgreementApiFn('getEligibleCycleCharts');

        if (shouldAutoDetect) {
            candidatesLoadedCycleIdRef.current = currentCycle.id;
            const cycleId = currentCycle.id;
            const cycleVersion = currentCycle.row_version;
            const currentBillingMode = currentCycle.billing_mode;
            previewInFlightRef.current = true;
            setPreviewLoading(true);
            try {
                const detected = await Promise.resolve(getEligibleCycleCharts(cycleId));
                let targetCycle = currentCycle;
                if (Array.isArray(detected)) {
                    setCandidateCharts(detected);
                    const unblockedIds = detected.filter(c => !c.billing_blocker).map(c => c.id);
                    setSelectedChartIds(new Set(unblockedIds));
                    if (unblockedIds.length > 0 || currentBillingMode === 'with_running_chart') {
                        setSubmitting(true);
                        try {
                            const updated = await attachCycleCharts(cycleId, unblockedIds, cycleVersion);
                            if (updated) {
                                targetCycle = updated;
                                setCurrentCycle(updated);
                                setChartsDirty(false);
                                setPreview(null);
                                setReviewIsCurrent(false);
                                onCycleUpdated?.(updated);
                            }
                        } finally {
                            setSubmitting(false);
                        }
                    }
                }
                if (targetCycle.status !== 'finalized') {
                    await loadFinalPreview([], targetCycle);
                }
            } catch (err) {
                previewInFlightRef.current = false;
                setPreviewLoading(false);
                setError(toApiError(err));
            }
            return;
        }

        if ((targetStep === 3 || targetStep === 4) && !preview && !previewInFlightRef.current && currentCycle.status !== 'finalized') {
            setLineChoices({});
            setReviewIsCurrent(false);
            void loadFinalPreview();
        }
    }

    async function handleFinalize(e: React.FormEvent) {
        e.preventDefault();
        if (!currentCycle || !preview || (reviewIsCurrent && documentErrors.length > 0)) return;
        const choices = rentalLineChanges(preview.review_lines ?? [], lineChoices);
        if (!reviewIsCurrent) {
            await loadFinalPreview(choices);
            return;
        }

        setSubmitting(true);
        setError(null);
        try {
            const updated = await finalizeBillingCycle(currentCycle.id, {
                ...documentOptions,
                preview_token: preview.preview_token,
                document_preview_token: preview.document_preview_token,
                ...(choices.length ? { line_choices: choices } : {}),
            }, currentCycle.row_version);

            createdInSessionRef.current = null;
            setCurrentCycle(updated);
            setFeedback(`Cycle finalized successfully in ${finalizeMode === 'supplementary' ? 'Supplementary' : 'Consolidated Revision'} mode.`);
            onCycleUpdated?.(updated);
            onInvoiceCreated?.();
        } catch (err) {
            const failure = toApiError(err);
            if (failure.status === 409) {
                setPreview(null);
                setLineChoices({});
                setReviewIsCurrent(false);
                await reloadCycle(currentCycle.id);
            }
            setError(failure);
        } finally {
            setSubmitting(false);
        }
    }

    const isFinalized = currentCycle?.status === 'finalized';
    const canCancelDraft = Boolean(currentCycle && !isFinalized && currentCycle.status !== 'cancelled');
    const finalIssuedDoc: IssuedDocumentSummary | null = currentCycle
        ? (currentCycle.final_invoice ?? currentCycle.supplementary_invoice ?? currentCycle.initial_invoice ?? null)
        : null;

    const title = currentCycle
        ? `Billing Cycle ${currentCycle.cycle_number} (${formatBusinessDate(currentCycle.period_from)} – ${formatBusinessDate(currentCycle.period_until)})`
        : agreement
            ? `New Billing Cycle for ${agreement.reference}`
            : entryMode === 'base'
                ? 'Issue Advance Base Rent Invoice'
                : 'Generate Consolidated Billing Cycle Invoice';

    const steps: WizardStepDefinition[] = [
        {
            step: 1,
            title: 'Setup & Period',
            subtitle: currentCycle ? 'Overview & cycle' : 'Agreement & dates',
            reachable: true,
            completed: Boolean(currentCycle),
        },
        {
            step: 2,
            title: 'Running Charts',
            subtitle: currentCycle ? `${currentCycle.charts?.length ?? 0} attached` : 'After cycle setup',
            reachable: Boolean(currentCycle),
            completed: Boolean(currentCycle && ((currentCycle.charts?.length ?? 0) > 0 || currentCycle.billing_mode === 'without_running_chart')),
        },
        {
            step: 3,
            title: 'Additions & Deductions',
            subtitle: 'Recoveries & adjustments',
            reachable: Boolean(currentCycle),
            completed: Boolean(currentCycle && activeStep > 3),
        },
        {
            step: 4,
            title: 'Review & Finalize',
            subtitle: isFinalized ? 'Issued' : 'Preview & issue',
            reachable: Boolean(currentCycle),
            completed: isFinalized,
        },
    ];

    return (
        <>
            <RentalBillingWizardShell
                open={open}
                onClose={() => void handleCloseWizard()}
                title={title}
                tone={isCustomer ? 'customer' : 'owner'}
                activeStep={activeStep}
                steps={steps}
                onSelectStep={step => void handleStepChange(step)}
                error={error}
                feedback={feedback}
                onDismissFeedback={() => setFeedback(null)}
                closeDisabled={submitting || loadingAgreement}
                hideStepper={Boolean(createdBaseInvoice)}
            >
                {createdBaseInvoice && agreement ? (
                    <WizardIssuedDocumentPanel
                        tone={isCustomer ? 'customer' : 'owner'}
                        heading="Customer invoice draft created"
                        description={`Advance base rent draft ${createdBaseInvoice.invoice_number} has been created for ${agreement.reference}.`}
                        document={createdBaseInvoice}
                        currencyCode={cur}
                        onDocumentChanged={onInvoiceCreated}
                        onDone={onClose}
                    />
                ) : (
                    <>
                        {/* Inline Cancel Draft Cycle confirmation */}
                        {showCancelDraft && canCancelDraft && currentCycle && (
                            <form onSubmit={handleCancelDraftCycle} className="rounded-xl border border-rose-200 bg-rose-50/70 p-4 space-y-3">
                                <div className="flex items-center justify-between">
                                    <h4 className="text-xs font-bold uppercase tracking-wider text-rose-900">
                                        Cancel Draft Cycle {currentCycle.cycle_number}
                                    </h4>
                                    <Button type="button" variant="ghost" size="sm" onClick={() => setShowCancelDraft(false)}>
                                        Keep Draft
                                    </Button>
                                </div>
                                <p className="text-xs text-rose-800">
                                    Cancelling restores any attached running charts and provisional draft invoice so you can adjust period dates or billing mode cleanly.
                                </p>
                                <Input
                                    label="Reason for Cancelling Draft Cycle"
                                    value={cancelDraftReason}
                                    onChange={e => setCancelDraftReason(e.target.value)}
                                    placeholder="e.g. Switching to agreement charges without running charts"
                                    maxLength={250}
                                />
                                <div className="flex justify-end gap-2">
                                    <Button type="button" variant="secondary" size="sm" onClick={() => setShowCancelDraft(false)} disabled={submitting}>
                                        Keep Draft
                                    </Button>
                                    <Button type="submit" variant="danger" size="sm" loading={submitting}>
                                        Confirm Cancel Draft Cycle
                                    </Button>
                                </div>
                            </form>
                        )}

                        {loading && <LoadingState label="Refreshing cycle data..." />}

                        {/* STEP 1: Setup & Period (or Existing Cycle Overview) */}
                        {activeStep === 1 && !loading && !currentCycle && (
                            <form onSubmit={handleCreateCycle} className="space-y-4">
                                {allowModeToggle && (
                                    <div className="grid grid-cols-2 gap-2 rounded-lg bg-slate-100 p-1 text-xs font-semibold">
                                        <button
                                            type="button"
                                            onClick={() => setEntryMode('cycle')}
                                            className={`rounded-md px-3 py-2 text-center transition-all ${
                                                entryMode === 'cycle'
                                                    ? 'bg-white font-bold text-slate-900 shadow'
                                                    : 'text-slate-600 hover:text-slate-900'
                                            }`}
                                        >
                                            Consolidated Billing Cycle
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setEntryMode('base')}
                                            className={`rounded-md px-3 py-2 text-center transition-all ${
                                                entryMode === 'base'
                                                    ? 'bg-white font-bold text-slate-900 shadow'
                                                    : 'text-slate-600 hover:text-slate-900'
                                            }`}
                                        >
                                            Advance Base Rent
                                        </button>
                                    </div>
                                )}

                                {!agreementProp && (
                                    <LookupSelect
                                        label={isCustomer ? 'Customer Agreement' : 'Vehicle Owner Agreement'}
                                        value={selectedLookup}
                                        onChange={setSelectedLookup}
                                        search={isCustomer ? agreementApi.searchCustomerAgreements : agreementApi.searchOwnerAgreements}
                                        placeholder="Search active agreement by reference or party name..."
                                        loadOnOpen
                                        minSearchLength={0}
                                        required
                                    />
                                )}

                                {loadingAgreement && <LoadingState label="Loading agreement details..." />}

                                {agreement && <WizardAgreementSummaryCard agreement={agreement} tone={isCustomer ? 'customer' : 'owner'} />}

                                {agreement && entryMode === 'base' ? (
                                    <div className="space-y-4">
                                        <div className="rounded-xl border border-blue-200 bg-blue-50/60 p-3 text-xs text-blue-950">
                                            <p className="font-semibold text-blue-900">Advance Base Rent Scope</p>
                                            <p className="mt-0.5 text-blue-800">
                                                Creates an immediate draft invoice for fixed contract base rent. To bill usage and adjustments later, initialize a billing cycle covering these exact dates.
                                            </p>
                                        </div>
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <Input
                                                label="Coverage Period From"
                                                type="date"
                                                value={periodFrom}
                                                max={periodUntil || undefined}
                                                onChange={e => {
                                                    const next = e.target.value;
                                                    setPeriodFrom(next);
                                                    if (periodUntil && next && next > periodUntil) setPeriodUntil(next);
                                                }}
                                                required
                                            />
                                            <Input
                                                label="Coverage Period Until"
                                                type="date"
                                                value={periodUntil}
                                                min={periodFrom || undefined}
                                                onChange={e => setPeriodUntil(e.target.value)}
                                                required
                                            />
                                        </div>
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                            <Input
                                                label="Invoice Date"
                                                type="date"
                                                value={invoiceDate}
                                                onChange={e => {
                                                    const next = e.target.value;
                                                    setInvoiceDate(next);
                                                    if (dueDate && next && dueDate < next) setDueDate(next);
                                                }}
                                                required
                                            />
                                            <Input
                                                label="Due Date (Optional)"
                                                type="date"
                                                value={dueDate}
                                                min={invoiceDate || undefined}
                                                onChange={e => setDueDate(e.target.value)}
                                            />
                                            <Input
                                                label="Exchange rate to base currency"
                                                value={exchangeRate}
                                                onChange={e => setExchangeRate(e.target.value)}
                                                inputMode="decimal"
                                                required
                                            />
                                        </div>
                                        <div className="flex justify-end gap-2 border-t border-slate-100 pt-3">
                                            <Button type="button" variant="secondary" onClick={onClose} disabled={submitting}>
                                                Cancel
                                            </Button>
                                            <Button type="submit" variant="primary" loading={submitting}>
                                                Issue Base Rent Invoice
                                            </Button>
                                        </div>
                                    </div>
                                ) : agreement ? (
                                    <div className="space-y-4">
                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            <Input
                                                label="Billing Period Start"
                                                type="date"
                                                value={periodFrom}
                                                max={periodUntil || undefined}
                                                onChange={e => {
                                                    const next = e.target.value;
                                                    setPeriodFrom(next);
                                                    if (periodUntil && next && next > periodUntil) setPeriodUntil(next);
                                                }}
                                                required
                                            />
                                            <Input
                                                label="Billing Period End"
                                                type="date"
                                                value={periodUntil}
                                                min={periodFrom || undefined}
                                                onChange={e => setPeriodUntil(e.target.value)}
                                                required
                                            />
                                        </div>

                                        {startWithCompleteInvoice ? (
                                            <div className="space-y-3">
                                                <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 p-4 text-xs text-emerald-950 space-y-1">
                                                    <p className="font-semibold text-emerald-900">Single Consolidated Invoice Workflow</p>
                                                    <p>
                                                        Consolidates base rent, finalized running charts (excess KM, OT, night-outs), expense recoveries, queued adjustments, and taxes into one detailed invoice for this agreement period.
                                                    </p>
                                                    {queuedAdjustments.length > 0 && (
                                                        <p className="pt-1 font-semibold text-emerald-800">
                                                            {queuedAdjustments.length} pending queued adjustment{queuedAdjustments.length === 1 ? '' : 's'} will be included automatically.
                                                        </p>
                                                    )}
                                                </div>
                                                {!useExistingBase && (
                                                    <Input
                                                        label="Exchange rate to base currency"
                                                        inputMode="decimal"
                                                        value={exchangeRate}
                                                        onChange={event => setExchangeRate(event.target.value)}
                                                        required
                                                    />
                                                )}
                                                <details className="rounded-xl border border-slate-200 bg-slate-50/60 p-3">
                                                    <summary className="cursor-pointer text-xs font-semibold text-slate-700">
                                                        Advanced Strategy (Two-Stage Billing or Existing Base Invoice)
                                                    </summary>
                                                    <div className="mt-3 space-y-3">
                                                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                                            <Select
                                                                label="Billing Mode"
                                                                value={billingMode}
                                                                onChange={e => setBillingMode(e.target.value)}
                                                                options={[
                                                                    { value: 'without_running_chart', label: 'Agreement charges without running charts' },
                                                                    { value: 'with_running_chart', label: 'Agreement charges and finalized running charts' },
                                                                ]}
                                                                required
                                                            />
                                                            <Select
                                                                label="Finalization Mode Strategy"
                                                                value={finalizationMode}
                                                                onChange={e => setFinalizationMode(e.target.value)}
                                                                disabled={useExistingBase}
                                                                options={[
                                                                    { value: 'supplementary_invoice', label: 'Mode A: Supplementary Usage Invoice' },
                                                                    { value: 'consolidated_revision', label: 'Mode B: Consolidated Revision & Credit Note' },
                                                                ]}
                                                                required
                                                            />
                                                        </div>
                                                        {isCustomer && (
                                                            <label className="flex items-start gap-2 text-sm text-slate-900">
                                                                <input
                                                                    type="checkbox"
                                                                    checked={useExistingBase}
                                                                    onChange={event => {
                                                                        setUseExistingBase(event.target.checked);
                                                                        if (event.target.checked) setFinalizationMode('supplementary_invoice');
                                                                    }}
                                                                    className="mt-1 rounded border-slate-300"
                                                                />
                                                                <span>
                                                                    <span className="font-semibold">Use an existing base rent invoice</span>
                                                                    <span className="block text-xs text-slate-600">Enter its exact coverage dates to keep the existing invoice and bill the difference separately.</span>
                                                                </span>
                                                            </label>
                                                        )}
                                                        {!useExistingBase && (
                                                            <>
                                                                <label className="flex cursor-pointer items-center gap-2 text-sm font-semibold text-slate-900">
                                                                    <input
                                                                        type="checkbox"
                                                                        checked={issueInitialInvoice}
                                                                        onChange={e => setIssueInitialInvoice(e.target.checked)}
                                                                        className="rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                                                                    />
                                                                    Issue Initial Base Rent Invoice (Stage 1) Immediately
                                                                </label>
                                                                {issueInitialInvoice && (
                                                                    <div className="grid grid-cols-1 gap-4 border-t border-slate-200 pt-2 sm:grid-cols-2">
                                                                        <Input
                                                                            label="Invoice Date"
                                                                            type="date"
                                                                            value={invoiceDate}
                                                                            onChange={e => {
                                                                                const next = e.target.value;
                                                                                setInvoiceDate(next);
                                                                                if (dueDate && next && dueDate < next) setDueDate(next);
                                                                            }}
                                                                            required
                                                                        />
                                                                        <Input
                                                                            label="Due Date (Optional)"
                                                                            type="date"
                                                                            value={dueDate}
                                                                            min={invoiceDate || undefined}
                                                                            onChange={e => setDueDate(e.target.value)}
                                                                        />
                                                                    </div>
                                                                )}
                                                            </>
                                                        )}
                                                    </div>
                                                </details>
                                            </div>
                                        ) : (
                                            <>
                                                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                                    <Select
                                                        label="Billing Mode"
                                                        value={billingMode}
                                                        onChange={e => setBillingMode(e.target.value)}
                                                        options={[
                                                            { value: 'without_running_chart', label: 'Agreement charges without running charts' },
                                                            { value: 'with_running_chart', label: 'Agreement charges and finalized running charts' },
                                                        ]}
                                                        required
                                                    />
                                                    <Select
                                                        label="Finalization Mode Strategy"
                                                        value={finalizationMode}
                                                        onChange={e => setFinalizationMode(e.target.value)}
                                                        disabled={useExistingBase}
                                                        options={[
                                                            { value: 'supplementary_invoice', label: 'Mode A: Supplementary Usage Invoice' },
                                                            { value: 'consolidated_revision', label: 'Mode B: Consolidated Revision & Credit Note' },
                                                        ]}
                                                        required
                                                    />
                                                </div>

                                                <div className="rounded-xl border border-blue-200 bg-blue-50/50 p-4 space-y-3">
                                                    {isCustomer && (
                                                        <label className="flex items-start gap-2 text-sm text-slate-900">
                                                            <input
                                                                type="checkbox"
                                                                checked={useExistingBase}
                                                                onChange={event => {
                                                                    setUseExistingBase(event.target.checked);
                                                                    if (event.target.checked) setFinalizationMode('supplementary_invoice');
                                                                }}
                                                                className="mt-1 rounded border-slate-300"
                                                            />
                                                            <span>
                                                                <span className="font-semibold">Use an existing base rent invoice</span>
                                                                <span className="block text-xs text-slate-600">Enter its exact coverage dates to keep the existing invoice and bill the difference separately.</span>
                                                            </span>
                                                        </label>
                                                    )}
                                                    {!useExistingBase && (
                                                        <>
                                                            <label className="flex cursor-pointer items-center gap-2 text-sm font-semibold text-slate-900">
                                                                <input
                                                                    type="checkbox"
                                                                    checked={issueInitialInvoice}
                                                                    onChange={e => setIssueInitialInvoice(e.target.checked)}
                                                                    className="rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                                                                />
                                                                Issue Initial Base Rent Invoice (Stage 1) Immediately
                                                            </label>
                                                            <p className="text-xs text-slate-600">
                                                                Create a draft for base rent now and review usage, charges, and allowances before finalizing the cycle.
                                                            </p>

                                                            {issueInitialInvoice && (
                                                                <div className="grid grid-cols-1 gap-4 border-t border-blue-100 pt-2 sm:grid-cols-2">
                                                                    <Input
                                                                        label="Invoice Date"
                                                                        type="date"
                                                                        value={invoiceDate}
                                                                        onChange={e => {
                                                                            const next = e.target.value;
                                                                            setInvoiceDate(next);
                                                                            if (dueDate && next && dueDate < next) setDueDate(next);
                                                                        }}
                                                                        required
                                                                    />
                                                                    <Input
                                                                        label="Due Date (Optional)"
                                                                        type="date"
                                                                        value={dueDate}
                                                                        min={invoiceDate || undefined}
                                                                        onChange={e => setDueDate(e.target.value)}
                                                                    />
                                                                </div>
                                                            )}
                                                            <Input
                                                                label="Exchange rate to base currency"
                                                                inputMode="decimal"
                                                                value={exchangeRate}
                                                                onChange={event => setExchangeRate(event.target.value)}
                                                                required
                                                            />
                                                        </>
                                                    )}
                                                </div>
                                            </>
                                        )}

                                        <Textarea
                                            label="Cycle Notes / Instructions"
                                            value={notes}
                                            onChange={e => setNotes(e.target.value)}
                                            placeholder="Optional operational notes..."
                                        />

                                        <div className="flex justify-end gap-2 border-t border-slate-100 pt-3">
                                            <Button type="button" variant="secondary" onClick={() => void handleCloseWizard()} disabled={submitting}>
                                                Cancel
                                            </Button>
                                            <Button type="submit" variant="primary" loading={submitting}>
                                                Initialize Billing Cycle
                                            </Button>
                                        </div>
                                    </div>
                                ) : (
                                    <div className="flex justify-end border-t border-slate-100 pt-3">
                                        <Button type="button" variant="secondary" onClick={onClose}>
                                            Close
                                        </Button>
                                    </div>
                                )}
                            </form>
                        )}

                        {/* STEP 1 (Existing Cycle Overview) */}
                        {activeStep === 1 && !loading && currentCycle && (
                            <div className="space-y-4">
                                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                    <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-xs">
                                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Status</span>
                                        <div className="mt-1"><StatusBadge status={currentCycle.status} /></div>
                                    </div>
                                    <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-xs">
                                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Mode</span>
                                        <div className="mt-1 font-semibold text-slate-800">{formatBillingModeLabel(currentCycle.billing_mode)}</div>
                                    </div>
                                    <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-xs">
                                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Base Rent</span>
                                        <div className="mt-1 font-bold text-slate-900">
                                            <MoneyDisplay value={currentCycle.base_rent_amount} currency={cur} />
                                        </div>
                                    </div>
                                    <div className="rounded-xl border border-slate-200 bg-white p-3 shadow-xs">
                                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Document Total</span>
                                        <div className="mt-1 font-bold text-blue-700">
                                            <MoneyDisplay value={currentCycle.total_billed_amount} currency={cur} />
                                        </div>
                                    </div>
                                </div>

                                <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-xs space-y-3">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <h4 className="text-sm font-bold text-slate-900">Generated Financial Invoices</h4>
                                        <div className="flex gap-2">
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                size="sm"
                                                onClick={() => exportDocument(getBillingCycleExportUrl(currentCycle.id, 'pdf'), 'pdf')}
                                            >
                                                Statement (PDF)
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => exportDocument(getBillingCycleExportUrl(currentCycle.id, 'print'), 'print')}
                                            >
                                                Print
                                            </Button>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                        <div className="rounded-lg border border-slate-100 bg-slate-50 p-3">
                                            <span className="block text-xs font-semibold text-slate-500">Stage 1 Initial Invoice</span>
                                            {currentCycle.initial_invoice ? (
                                                <div className="mt-1">
                                                    <button
                                                        type="button"
                                                        onClick={() => setDetailDocumentId(currentCycle.initial_invoice!.id)}
                                                        className="font-bold text-blue-700 hover:text-blue-900 hover:underline"
                                                    >
                                                        {currentCycle.initial_invoice.invoice_number}
                                                    </button>
                                                    <div className="mt-0.5 text-xs text-slate-600">
                                                        Total: <MoneyDisplay value={currentCycle.initial_invoice.grand_total} currency={cur} />
                                                    </div>
                                                    <div className="mt-1"><StatusBadge status={currentCycle.initial_invoice.status} /></div>
                                                </div>
                                            ) : (
                                                <span className="text-xs italic text-slate-400">No initial invoice issued</span>
                                            )}
                                        </div>

                                        <div className="rounded-lg border border-slate-100 bg-slate-50 p-3">
                                            <span className="block text-xs font-semibold text-slate-500">Stage 2 Supplementary Invoice</span>
                                            {currentCycle.supplementary_invoice ? (
                                                <div className="mt-1">
                                                    <button
                                                        type="button"
                                                        onClick={() => setDetailDocumentId(currentCycle.supplementary_invoice!.id)}
                                                        className="font-bold text-indigo-700 hover:text-indigo-900 hover:underline"
                                                    >
                                                        {currentCycle.supplementary_invoice.invoice_number}
                                                    </button>
                                                    <div className="mt-0.5 text-xs text-slate-600">
                                                        Total: <MoneyDisplay value={currentCycle.supplementary_invoice.grand_total} currency={cur} />
                                                    </div>
                                                    <div className="mt-1"><StatusBadge status={currentCycle.supplementary_invoice.status} /></div>
                                                </div>
                                            ) : (
                                                <span className="text-xs italic text-slate-400">None</span>
                                            )}
                                        </div>

                                        <div className="rounded-lg border border-slate-100 bg-slate-50 p-3">
                                            <span className="block text-xs font-semibold text-slate-500">Stage 2 Final / Revision Invoice</span>
                                            {currentCycle.final_invoice ? (
                                                <div className="mt-1">
                                                    <button
                                                        type="button"
                                                        onClick={() => setDetailDocumentId(currentCycle.final_invoice!.id)}
                                                        className="font-bold text-emerald-700 hover:text-emerald-900 hover:underline"
                                                    >
                                                        {currentCycle.final_invoice.invoice_number}
                                                    </button>
                                                    <div className="mt-0.5 text-xs text-slate-600">
                                                        Total: <MoneyDisplay value={currentCycle.final_invoice.grand_total} currency={cur} />
                                                    </div>
                                                    <div className="mt-1"><StatusBadge status={currentCycle.final_invoice.status} /></div>
                                                </div>
                                            ) : (
                                                <span className="text-xs italic text-slate-400">Pending finalization</span>
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3">
                                    <div>
                                        {canCancelDraft && hasAgreementApiFn('cancelBillingCycle') && (
                                            <Button type="button" variant="danger" size="sm" onClick={() => setShowCancelDraft(true)} disabled={submitting}>
                                                Cancel Draft Cycle
                                            </Button>
                                        )}
                                    </div>
                                    <div className="flex gap-2">
                                        <Button type="button" variant="secondary" onClick={() => void handleCloseWizard()}>
                                            Close
                                        </Button>
                                        <Button type="button" variant="primary" onClick={() => void handleStepChange(2)}>
                                            Continue to Running Charts &rarr;
                                        </Button>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* STEP 2: Running Charts */}
                        {activeStep === 2 && !loading && currentCycle && (
                            <div className="space-y-4">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <h4 className="text-sm font-bold text-slate-900">
                                        Attach Telematics Running Charts
                                    </h4>
                                    {!isFinalized && candidateCharts.length > 0 && (
                                        <div className="flex gap-2">
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => {
                                                    const allAvailable = candidateCharts.filter(c => !c.billing_blocker).map(c => c.id);
                                                    setSelectedChartIds(new Set(allAvailable));
                                                    setChartsDirty(true);
                                                }}
                                            >
                                                Select All Available
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => {
                                                    setSelectedChartIds(new Set());
                                                    setChartsDirty(true);
                                                }}
                                            >
                                                Deselect All
                                            </Button>
                                        </div>
                                    )}
                                </div>

                                {!isFinalized && candidateLoading && (
                                    <LoadingState label="Loading eligible running charts for period..." />
                                )}

                                {!isFinalized && !candidateLoading && (candidateCharts.length === 0 || candidateCharts.every(c => Boolean(c.billing_blocker))) && (
                                    <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700 space-y-2" role="status">
                                        <p className="font-medium text-slate-900">
                                            {candidateCharts.length === 0
                                                ? 'No finalized running charts exist for this billing period.'
                                                : 'All running charts in this period are already billed or blocked.'}
                                        </p>
                                        <p>
                                            Running charts are optional. You can continue directly to Additions &amp; Deductions and finalize this consolidated invoice using agreement charges, queued adjustments, and confirmed expense recoveries.
                                        </p>
                                    </div>
                                )}

                                {!isFinalized && !candidateLoading && candidateCharts.length > 0 && (
                                    <div className="space-y-3 rounded-xl border border-slate-200 bg-slate-50/50 p-4">
                                        <span className="block text-xs font-bold text-slate-700">
                                            Select Candidate Trips to Pool into Cycle ({selectedChartIds.size} selected)
                                        </span>

                                        <div className="max-h-64 overflow-x-auto overflow-y-auto rounded-lg border border-slate-200 bg-white">
                                            <table className="w-full text-left text-xs">
                                                <thead className="sticky top-0 border-b border-slate-200 bg-slate-100 font-semibold text-slate-600">
                                                    <tr>
                                                        <th className="w-8 px-3 py-2"></th>
                                                        <th className="px-3 py-2">Chart #</th>
                                                        <th className="px-3 py-2">Dates</th>
                                                        <th className="px-3 py-2">Vehicle</th>
                                                        <th className="px-3 py-2">Driver</th>
                                                        <th className="px-3 py-2 text-right">KM</th>
                                                        <th className="px-3 py-2 text-right">OT (min)</th>
                                                        <th className="px-3 py-2">Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-slate-100">
                                                    {candidateCharts.map(c => {
                                                        const isChecked = selectedChartIds.has(c.id);
                                                        return (
                                                            <tr key={c.id} className={c.billing_blocker ? 'bg-slate-50' : ''}>
                                                                <td className="px-3 py-2 text-center">
                                                                    <input
                                                                        type="checkbox"
                                                                        aria-label={`Select chart ${c.reference}`}
                                                                        checked={isChecked}
                                                                        disabled={!!c.billing_blocker}
                                                                        onChange={e => {
                                                                            const next = new Set(selectedChartIds);
                                                                            if (e.target.checked) next.add(c.id);
                                                                            else next.delete(c.id);
                                                                            setSelectedChartIds(next);
                                                                            setChartsDirty(true);
                                                                        }}
                                                                        className="rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                                                                    />
                                                                </td>
                                                                <td className="px-3 py-2 font-bold text-slate-900">
                                                                    <div>{c.reference}</div>
                                                                    {((c.pending_adjustments_count ?? 0) > 0 || (c.pending_expenses_count ?? 0) > 0) && (
                                                                        <div className="mt-0.5 flex flex-wrap gap-1">
                                                                            {(c.pending_adjustments_count ?? 0) > 0 && (
                                                                                <span className="rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800">
                                                                                    {c.pending_adjustments_count} adj
                                                                                </span>
                                                                            )}
                                                                            {(c.pending_expenses_count ?? 0) > 0 && (
                                                                                <span className="rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-800">
                                                                                    {c.pending_expenses_count} exp
                                                                                </span>
                                                                            )}
                                                                        </div>
                                                                    )}
                                                                </td>
                                                                <td className="px-3 py-2 text-slate-600">{formatBusinessDate(c.starts_at)}</td>
                                                                <td className="px-3 py-2">
                                                                    <span className="font-medium text-slate-800">{c.vehicle_label}</span>
                                                                    {c.is_replacement && (
                                                                        <span className="ml-1 rounded bg-amber-100 px-1 text-[9px] font-bold text-amber-800">
                                                                            Replacement
                                                                        </span>
                                                                    )}
                                                                </td>
                                                                <td className="px-3 py-2 text-slate-700">{c.driver_name}</td>
                                                                <td className="px-3 py-2 text-right font-medium">{c.commercial_km}</td>
                                                                <td className="px-3 py-2 text-right">{c.normal_ot_minutes + c.double_ot_minutes + (c.triple_ot_minutes ?? 0)}</td>
                                                                <td className="px-3 py-2">
                                                                    {c.billing_blocker ? (
                                                                        <span className="text-[10px] text-slate-600">{c.billing_blocker}</span>
                                                                    ) : c.is_attached ? (
                                                                        <span className="rounded bg-emerald-100 px-1.5 py-0.5 text-[10px] font-bold text-emerald-800">Attached</span>
                                                                    ) : (
                                                                        <span className="rounded bg-blue-100 px-1.5 py-0.5 text-[10px] font-semibold text-blue-800">Available</span>
                                                                    )}
                                                                </td>
                                                            </tr>
                                                        );
                                                    })}
                                                </tbody>
                                            </table>
                                        </div>

                                        <div className="flex items-center justify-end gap-2 pt-2">
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                onClick={() => void handleAttachCharts()}
                                                loading={submitting}
                                            >
                                                Save Chart Selection ({selectedChartIds.size})
                                            </Button>
                                        </div>
                                    </div>
                                )}

                                <div className="space-y-2">
                                    <h5 className="text-xs font-bold uppercase tracking-wider text-slate-700">
                                        Currently Attached Charts ({currentCycle.charts?.length ?? 0})
                                    </h5>
                                    <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                                        <table className="w-full text-left text-xs">
                                            <thead>
                                                <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                                    <th className="px-3 py-2">Chart #</th>
                                                    <th className="px-3 py-2">Vehicle</th>
                                                    <th className="px-3 py-2">Driver</th>
                                                    <th className="px-3 py-2">Commercial KM</th>
                                                    <th className="px-3 py-2">Normal OT</th>
                                                    <th className="px-3 py-2">Double OT</th>
                                                    <th className="px-3 py-2">Triple OT</th>
                                                    <th className="px-3 py-2">Night Outs</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-100">
                                                {currentCycle.charts && currentCycle.charts.length > 0 ? (
                                                    currentCycle.charts.map(chart => (
                                                        <tr key={chart.id}>
                                                            <td className="px-3 py-2 font-medium text-slate-900">{chart.running_chart?.reference ?? 'Chart unavailable'}</td>
                                                            <td className="px-3 py-2">
                                                                {chart.vehicle?.registration_number ?? chart.vehicle?.vehicle_number ?? 'Vehicle unavailable'}
                                                                {chart.is_replacement && (
                                                                    <span className="ml-1 rounded bg-amber-100 px-1 text-[9px] font-bold text-amber-800">
                                                                        [R]
                                                                    </span>
                                                                )}
                                                            </td>
                                                            <td className="px-3 py-2 text-slate-700">{chart.running_chart?.driver_name_snapshot ?? '—'}</td>
                                                            <td className="px-3 py-2 font-medium">{chart.commercial_km} km</td>
                                                            <td className="px-3 py-2">{chart.normal_ot_minutes} m</td>
                                                            <td className="px-3 py-2">{chart.double_ot_minutes} m</td>
                                                            <td className="px-3 py-2">{chart.triple_ot_minutes ?? 0} m</td>
                                                            <td className="px-3 py-2">{chart.night_outs}</td>
                                                        </tr>
                                                    ))
                                                ) : (
                                                    <tr>
                                                        <td colSpan={8} className="px-3 py-4 text-center text-slate-400">
                                                            No running charts attached to this cycle yet.
                                                        </td>
                                                    </tr>
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3">
                                    <div className="flex gap-2">
                                        <Button type="button" variant="secondary" onClick={() => void handleStepChange(1)} disabled={submitting}>
                                            &larr; Back
                                        </Button>
                                        {canCancelDraft && hasAgreementApiFn('cancelBillingCycle') && (
                                            <Button type="button" variant="danger" size="sm" onClick={() => setShowCancelDraft(true)} disabled={submitting}>
                                                Cancel Draft Cycle
                                            </Button>
                                        )}
                                    </div>
                                    <Button type="button" variant="primary" onClick={() => void handleStepChange(3)} loading={submitting}>
                                        {chartsDirty ? 'Save & Continue to Additions & Deductions →' : 'Continue to Additions & Deductions →'}
                                    </Button>
                                </div>
                            </div>
                        )}

                        {/* STEP 3: Additions & Deductions (Recoveries, Queued Adjustments, Cycle Line Items) */}
                        {activeStep === 3 && !loading && currentCycle && (
                            <div className="space-y-4">
                                {agreement && (
                                    <WizardQueuedAdjustmentsSection
                                        kind={kind}
                                        agreementId={agreement.id}
                                        currencyCode={cur}
                                        adjustments={queuedAdjustments}
                                        attachedCharts={(currentCycle.charts ?? [])
                                            .filter(c => Boolean(c.running_chart))
                                            .map(c => ({
                                                id: c.running_chart_id,
                                                reference: c.running_chart!.reference,
                                                entry_type: c.running_chart!.entry_type ?? null,
                                                customer_agreement_id: c.running_chart!.vehicle_use?.customer_agreement_id ?? null,
                                                owner_agreement_id: c.running_chart!.vehicle_use?.owner_agreement_id ?? null,
                                            }))}
                                        pairedAgreements={preview?.paired_agreements ?? []}
                                        pairedAgreementId={
                                            preview?.paired_agreements?.[0]?.id
                                            ?? (currentCycle.charts ?? [])
                                                .map(c => isCustomer
                                                    ? c.running_chart?.vehicle_use?.owner_agreement_id
                                                    : c.running_chart?.vehicle_use?.customer_agreement_id)
                                                .find((id): id is number => Boolean(id))
                                            ?? null
                                        }
                                        disabled={isFinalized}
                                        onAdjustmentsChanged={() => {
                                            setAdjustmentsTick(t => t + 1);
                                            setPreview(null);
                                            setReviewIsCurrent(false);
                                            if (currentCycle.status !== 'finalized') {
                                                void loadFinalPreview(rentalLineChanges(preview?.review_lines ?? [], lineChoices));
                                            }
                                        }}
                                    />
                                )}

                                {isCustomer && !isFinalized && (
                                    <div className="rounded-xl border border-amber-200 bg-amber-50/40 p-4 space-y-3">
                                        <div>
                                            <h4 className="text-xs font-bold uppercase tracking-wider text-amber-950">
                                                Confirmed Customer Expense Recoveries ({preview?.expense_allocations?.length ?? 0})
                                            </h4>
                                            <p className="text-xs text-amber-800">
                                                Approved pass-through expenses allocated for customer recovery (net + markup, with applicable customer invoice tax applied in Step 4).
                                            </p>
                                        </div>

                                        {previewLoading ? (
                                            <LoadingState label="Loading expense recoveries..." />
                                        ) : preview?.expense_allocations && preview.expense_allocations.length > 0 ? (
                                            <div className="overflow-x-auto rounded-lg border border-amber-200 bg-white">
                                                <table className="w-full text-left text-xs">
                                                    <thead className="border-b border-amber-100 bg-amber-50 font-semibold uppercase tracking-wider text-amber-900">
                                                        <tr>
                                                            <th className="px-3 py-2">Expense #</th>
                                                            <th className="px-3 py-2">Category</th>
                                                            <th className="px-3 py-2">Expense Date</th>
                                                            <th className="px-3 py-2 text-right">Net + Markup</th>
                                                            <th className="px-3 py-2 text-right">Receipt Tax</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-amber-50">
                                                        {preview.expense_allocations.map(alloc => (
                                                            <tr key={alloc.id}>
                                                                <td className="px-3 py-2 font-semibold text-slate-900">{alloc.expense_number}</td>
                                                                <td className="px-3 py-2 text-slate-700">{alloc.expense_type}</td>
                                                                <td className="px-3 py-2 text-slate-600">{alloc.expense_date ? formatBusinessDate(alloc.expense_date) : '—'}</td>
                                                                <td className="px-3 py-2 text-right font-semibold text-emerald-700">
                                                                    +<MoneyDisplay value={alloc.recoverable_amount} currency={cur} preservePrecision />
                                                                </td>
                                                                <td className="px-3 py-2 text-right text-slate-600">
                                                                    <MoneyDisplay value={alloc.tax_amount ?? '0'} currency={cur} preservePrecision />
                                                                </td>
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </div>
                                        ) : (
                                            <p className="text-xs text-slate-500">No pending confirmed customer expense recoveries for this period.</p>
                                        )}
                                    </div>
                                )}

                                {!isFinalized && (
                                    <form onSubmit={handleAddItem} className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-3">
                                        <h4 className="text-sm font-bold text-slate-900">Add Line Item Adjustment</h4>
                                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                                    <Select
                                                        label="Item Type"
                                                        value={itemType}
                                                        onChange={e => setItemType(e.target.value as 'addition' | 'deduction')}
                                                        options={[
                                                            { value: 'addition', label: '+ Addition (Charge to Customer / Allowance to Owner)' },
                                                            { value: 'deduction', label: '- Deduction (Rebate to Customer / Deduction from Owner)' },
                                                        ]}
                                                        required
                                                    />
                                                    <Select
                                                        label="Category"
                                                        value={category}
                                                        onChange={e => setCategory(e.target.value)}
                                                        options={[
                                                            { value: 'driver_salary', label: 'Driver Salary' },
                                                            { value: 'driver_allowance', label: 'Driver Allowance' },
                                                            { value: 'overtime', label: 'Overtime' },
                                                            { value: 'excess_km', label: 'Excess Kilometres' },
                                                            { value: 'fuel_charge', label: 'Fuel Expense / Surcharge' },
                                                            { value: 'toll_charge', label: 'Highway Toll Reimbursement' },
                                                            { value: 'parking', label: 'Parking Fee' },
                                                            { value: 'traffic_fine', label: 'Traffic Fine' },
                                                            { value: 'cleaning_fee', label: 'Cleaning Fee' },
                                                            { value: 'night_out', label: 'Night-Out Allowance' },
                                                            { value: 'downtime_rebate', label: 'Vehicle Breakdown Rebate / Downtime' },
                                                            { value: 'damage_recharge', label: 'Damage Recharge' },
                                                            { value: 'goodwill_discount', label: 'Goodwill Discount' },
                                                            { value: 'other', label: 'Other Operational Item' },
                                                        ]}
                                                        required
                                                    />
                                                    <Input
                                                        label="Description"
                                                        placeholder="e.g. Breakdown rebate for 2 days"
                                                        value={description}
                                                        onChange={e => setDescription(e.target.value)}
                                                        required
                                                    />
                                                </div>
                                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                    <Input
                                                        label="Quantity"
                                                        type="number"
                                                        step="0.000001"
                                                        min="0.000001"
                                                        value={quantity}
                                                        onChange={e => setQuantity(e.target.value)}
                                                        required
                                                    />
                                                    <Input
                                                        label={`Unit Rate (${cur})`}
                                                        type="number"
                                                        min="0"
                                                        step="0.000001"
                                                        value={unitRate}
                                                        onChange={e => setUnitRate(e.target.value)}
                                                        required
                                                    />
                                                </div>
                                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                                    <Select
                                                        label="Attributed Vehicle (Optional)"
                                                        value={itemVehicleId}
                                                        onChange={e => setItemVehicleId(e.target.value)}
                                                        options={[
                                                            { value: '', label: 'General / No specific vehicle' },
                                                            ...availableVehicles.map(v => ({ value: String(v.id), label: v.label })),
                                                        ]}
                                                    />
                                                    <Select
                                                        label="Attributed Driver (Optional)"
                                                        value={itemDriverId}
                                                        onChange={e => setItemDriverId(e.target.value)}
                                                        options={[
                                                            { value: '', label: 'General / No specific driver' },
                                                            ...availableDrivers.map(d => ({ value: String(d.id), label: d.label })),
                                                        ]}
                                                    />
                                                </div>
                                        <div className="flex justify-end pt-2">
                                            <Button type="submit" variant="primary" size="sm" loading={submitting} disabled={!description.trim() || !unitRate}>
                                                Add Item
                                            </Button>
                                        </div>
                                    </form>
                                )}

                                <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
                                    <table className="w-full text-left text-xs">
                                        <thead>
                                            <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                                <th className="px-3 py-2">Type</th>
                                                <th className="px-3 py-2">Category</th>
                                                <th className="px-3 py-2">Description</th>
                                                <th className="px-3 py-2">Attribution</th>
                                                <th className="px-3 py-2 text-right">Qty</th>
                                                <th className="px-3 py-2 text-right">Unit Rate</th>
                                                <th className="px-3 py-2 text-right">Total Amount</th>
                                                {!isFinalized && <th className="px-3 py-2 text-right">Action</th>}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100">
                                            {(() => {
                                                const step3Items = (currentCycle.items ?? []).filter(item =>
                                                    isFinalized || (!item.description.startsWith('Adjustment [ADJ-') && !item.description.startsWith('Expense recovery [')),
                                                );
                                                if (step3Items.length === 0) {
                                                    return (
                                                        <tr>
                                                            <td colSpan={isFinalized ? 7 : 8} className="px-3 py-4 text-center text-slate-400">
                                                                No manual cycle line items added. Queued adjustments and confirmed expense recoveries automatically consolidate into the final review in Step 4.
                                                            </td>
                                                        </tr>
                                                    );
                                                }
                                                return step3Items.map(item => (
                                                    <tr key={item.id}>
                                                        <td className="px-3 py-2">
                                                            <span className={`inline-flex rounded px-2 py-0.5 text-[11px] font-semibold ${
                                                                item.item_type === 'addition'
                                                                    ? 'bg-emerald-100 text-emerald-800'
                                                                    : 'bg-rose-100 text-rose-800'
                                                            }`}>
                                                                {item.item_type === 'addition' ? '+ Addition' : '- Deduction'}
                                                            </span>
                                                        </td>
                                                        <td className="px-3 py-2 capitalize">{item.category.replace('_', ' ')}</td>
                                                        <td className="px-3 py-2 font-medium text-slate-800">{item.description}</td>
                                                        <td className="px-3 py-2 text-slate-600">
                                                            {item.vehicle?.registration_number || item.vehicle_number ? (
                                                                <span className="mr-1 inline-block rounded bg-blue-50 px-1.5 py-0.5 text-[10px] font-semibold text-blue-800">
                                                                    {item.vehicle?.registration_number || item.vehicle_number}
                                                                </span>
                                                            ) : null}
                                                            {item.driver?.display_name || item.driver_name ? (
                                                                <span className="inline-block rounded bg-purple-50 px-1.5 py-0.5 text-[10px] font-semibold text-purple-800">
                                                                    {item.driver?.display_name || item.driver_name}
                                                                </span>
                                                            ) : null}
                                                            {!item.vehicle_id && !item.driver_employee_id && !item.vehicle_number && !item.driver_name && (
                                                                <span className="text-slate-400">General</span>
                                                            )}
                                                        </td>
                                                        <td className="px-3 py-2 text-right">{item.quantity}</td>
                                                        <td className="px-3 py-2 text-right"><MoneyDisplay value={item.unit_rate} currency={cur} /></td>
                                                        <td className="px-3 py-2 text-right font-bold text-slate-900">
                                                            <MoneyDisplay value={item.amount} currency={cur} />
                                                        </td>
                                                        {!isFinalized && (
                                                            <td className="px-3 py-2 text-right">
                                                                <Button type="button" variant="ghost" size="sm" onClick={() => void handleRemoveItem(item)} disabled={submitting}>
                                                                    Delete
                                                                </Button>
                                                            </td>
                                                        )}
                                                    </tr>
                                                ));
                                            })()}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3">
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
                        {activeStep === 4 && !loading && currentCycle && (
                            <div className="space-y-4">
                                {isFinalized ? (
                                    <WizardIssuedDocumentPanel
                                        tone={isCustomer ? 'customer' : 'owner'}
                                        heading="Billing Cycle Finalized"
                                        description={`This cycle has been finalized. Final document: ${finalIssuedDoc?.invoice_number ?? 'Recorded'}.`}
                                        document={finalIssuedDoc}
                                        currencyCode={cur}
                                        cycleStatementId={currentCycle.id}
                                        onDocumentChanged={() => {
                                            void reloadCycle(currentCycle.id);
                                            onInvoiceCreated?.();
                                        }}
                                        onDone={onClose}
                                    />
                                ) : (
                                    <>
                                        {previewLoading && <LoadingState label="Calculating final invoice amounts..." />}
                                        {!preview && !previewLoading && (
                                            <Button type="button" variant="secondary" onClick={() => void loadFinalPreview()}>
                                                Review billing lines
                                            </Button>
                                        )}
                                        {preview && (
                                            <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-4">
                                                <div className="flex items-center justify-between border-b border-slate-200 pb-2">
                                                    <h4 className="text-sm font-bold text-slate-900">Final Financial Breakdown Preview</h4>
                                                </div>

                                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                                    <div>
                                                        <span className="text-xs font-semibold text-slate-500">
                                                            {reviewIsCurrent ? 'Reviewed charges less allowances at stated rates' : 'Subtotal from last review'}
                                                        </span>
                                                        <div className="text-lg font-bold text-slate-900"><MoneyDisplay value={preview.net_subtotal} currency={cur} /></div>
                                                    </div>
                                                    {preview.initial_invoice && (
                                                        <>
                                                            <div>
                                                                <span className="text-xs font-semibold text-slate-500">Stage 1 Invoiced</span>
                                                                <div className="text-lg font-semibold text-slate-600">
                                                                    <MoneyDisplay value={preview.initial_invoice.grand_total} currency={cur} />
                                                                </div>
                                                                {isPositiveDecimal(preview.initial_invoice.paid_total) && (
                                                                    <div className="text-xs text-slate-600">Payments applied <MoneyDisplay value={preview.initial_invoice.paid_total} currency={cur} /></div>
                                                                )}
                                                                {isPositiveDecimal(preview.initial_invoice.credit_total ?? '0') && (
                                                                    <div className="text-xs text-slate-600">Credits applied <MoneyDisplay value={preview.initial_invoice.credit_total} currency={cur} /></div>
                                                                )}
                                                                <div className="text-xs text-slate-600">Provisional balance <MoneyDisplay value={preview.initial_invoice.balance_due} currency={cur} /></div>
                                                            </div>
                                                            <div>
                                                                <span className="text-xs font-semibold text-slate-500">Delta to Settle</span>
                                                                <div className="text-lg font-bold text-blue-700"><MoneyDisplay value={preview.gross_delta_amount} currency={cur} /></div>
                                                                <span className="block text-[11px] text-blue-600">Reviewed subtotal less previously billed base rent at stated rates</span>
                                                            </div>
                                                        </>
                                                    )}
                                                </div>
                                            </div>
                                        )}

                                        <form onSubmit={handleFinalize} className="space-y-4">
                                            {!!preview?.unattached_chart_count && (
                                                <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">
                                                    {preview.unattached_chart_count} finalized customer {preview.unattached_chart_count === 1 ? 'chart is' : 'charts are'} outside this calculation. Review Step 2 (Running Charts) before issuing the invoice.
                                                </div>
                                            )}
                                            {preview && (
                                                <RentalLineReview
                                                    lines={preview.review_lines ?? []}
                                                    choices={lineChoices}
                                                    onChange={choices => { setLineChoices(choices); setReviewIsCurrent(false); }}
                                                    currency={cur}
                                                    disabled={submitting || previewLoading}
                                                />
                                            )}
                                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                                                <Select
                                                    label="Finalization Strategy"
                                                    disabled={submitting || previewLoading || !!currentCycle.customer_base_charge_id}
                                                    value={finalizeMode}
                                                    onChange={e => { setFinalizeMode(e.target.value as 'supplementary' | 'consolidated'); setReviewIsCurrent(false); }}
                                                    options={[
                                                        { value: 'supplementary', label: 'Mode A: Supplementary Usage Invoice' },
                                                        { value: 'consolidated', label: 'Mode B: Consolidated Revision & Void Stage 1' },
                                                    ]}
                                                    required
                                                />
                                                <Input
                                                    label="Invoice Date"
                                                    type="date"
                                                    disabled={submitting || previewLoading}
                                                    value={finalInvoiceDate}
                                                    onChange={e => {
                                                        const next = e.target.value;
                                                        setFinalInvoiceDate(next);
                                                        if (finalDueDate && next && finalDueDate < next) setFinalDueDate(next);
                                                        setReviewIsCurrent(false);
                                                    }}
                                                    min={isCustomer || finalizeMode === 'consolidated' ? provisionalInvoice?.invoice_date : undefined}
                                                    required
                                                />
                                                <Input
                                                    label="Due Date"
                                                    type="date"
                                                    disabled={submitting || previewLoading}
                                                    value={finalDueDate}
                                                    onChange={e => { setFinalDueDate(e.target.value); setReviewIsCurrent(false); }}
                                                    min={finalInvoiceDate || undefined}
                                                />
                                            </div>

                                            <Textarea
                                                label="Invoice Notes (Optional)"
                                                value={notes}
                                                onChange={e => { setNotes(e.target.value); setReviewIsCurrent(false); }}
                                                disabled={submitting || previewLoading}
                                                placeholder="Optional notes forwarded onto the issued invoice..."
                                            />

                                            <p className="text-xs text-slate-600">
                                                {finalizeMode === 'supplementary'
                                                    ? 'Issue a supplementary invoice or credit for the reviewed difference.'
                                                    : 'Issue one invoice for all reviewed charges and allowances. A draft provisional invoice is voided. A posted provisional invoice is credited and its applied payments are transferred.'}
                                            </p>
                                            {reviewIsCurrent && documentErrors.length > 0 && (
                                                <div className="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900" role="status">
                                                    <ul className="list-disc space-y-1 pl-5">
                                                        {documentErrors.map(message => <li key={message}>{message}</li>)}
                                                    </ul>
                                                    {(documentErrors.some(m => m.toLowerCase().includes('exceed')) || compareDecimalStrings(preview?.net_subtotal ?? '0', '0') < 0) && (
                                                        <Button
                                                            type="button"
                                                            variant="secondary"
                                                            onClick={() => void handleDeferExcessDeductions()}
                                                            disabled={submitting || previewLoading}
                                                        >
                                                            Defer Excess Deductions to Future Bill
                                                        </Button>
                                                    )}
                                                </div>
                                            )}
                                            {reviewIsCurrent && preview?.document_preview && agreement && (
                                                <RentalCycleDocumentPreview document={preview.document_preview} agreement={agreement} kind={kind} />
                                            )}
                                            {reviewIsCurrent && preview?.document_preview === null && (
                                                <p className="text-sm text-slate-600" role="status">This review has no new charges or allowances to document.</p>
                                            )}

                                            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200 pt-3">
                                                <div className="flex gap-2">
                                                    <Button type="button" variant="secondary" onClick={() => void handleStepChange(3)} disabled={submitting}>
                                                        &larr; Back
                                                    </Button>
                                                    {canCancelDraft && hasAgreementApiFn('cancelBillingCycle') && (
                                                        <Button type="button" variant="danger" size="sm" onClick={() => setShowCancelDraft(true)} disabled={submitting}>
                                                            Cancel Draft Cycle
                                                        </Button>
                                                    )}
                                                </div>
                                                <div className="flex gap-2">
                                                    {reviewIsCurrent && documentErrors.length > 0 && (
                                                        <Button type="button" variant="secondary" disabled={previewLoading} onClick={() => void loadFinalPreview(rentalLineChanges(preview?.review_lines ?? [], lineChoices))}>
                                                            Refresh review
                                                        </Button>
                                                    )}
                                                    <Button type="button" variant="secondary" onClick={() => void handleCloseWizard()} disabled={submitting}>
                                                        Cancel
                                                    </Button>
                                                    <Button type="submit" variant="primary" loading={submitting || previewLoading} disabled={!preview || submitting || previewLoading || (reviewIsCurrent && documentErrors.length > 0)}>
                                                        {reviewIsCurrent ? (preview?.document_preview === null ? 'Finalize Cycle' : 'Finalize Cycle & Issue Document') : 'Review selected items'}
                                                    </Button>
                                                </div>
                                            </div>
                                        </form>
                                    </>
                                )}
                            </div>
                        )}
                    </>
                )}
            </RentalBillingWizardShell>

            {detailDocumentId !== null && (
                <RentalBillingDocumentDetailModal
                    open
                    documentId={detailDocumentId}
                    onClose={() => setDetailDocumentId(null)}
                    onDocumentUpdated={() => {
                        if (currentCycle) void reloadCycle(currentCycle.id);
                        onInvoiceCreated?.();
                    }}
                />
            )}
        </>
    );
}

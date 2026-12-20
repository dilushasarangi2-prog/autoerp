/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState, useEffect } from 'react';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { useAbortableRequest } from '@/shared/hooks/useAbortableRequest';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import type { NamedResource } from '@/shared/types/common';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { AgreementKind } from './agreements';
import * as agreementApi from './agreementApi';
import { computeSafeBillingPeriod, formatQuantityWithUnit, trimDecimalTrailingZeros } from './billingPresentation';
import {
    RentalBillingPreviewDocumentCard,
    RentalBillingPreviewShell,
} from './RentalBillingPreviewShell';
import {
    previewRentalQuotation,
    type RentalQuotationPreview,
    type RentalQuotationPreviewRequest,
} from './rentalBillingApi';

interface Props {
    open: boolean;
    onClose: () => void;
    initialAgreementId?: number;
    initialAgreementReference?: string;
    initialCycleId?: number;
    onCreateInvoice?: (agreementId: number, periodFrom: string, periodUntil: string) => void;
    /** @deprecated Use onCreateInvoice instead. */
    onProceedToCreateInvoice?: (agreementId: number) => void;
}

export function RentalQuotationPreviewModal({
    open,
    onClose,
    initialAgreementId,
    initialAgreementReference,
    initialCycleId,
    onCreateInvoice,
    onProceedToCreateInvoice,
}: Props) {
    const today = businessDateInputValue();
    const startOfMonth = today.slice(0, 7) + '-01';

    const [selectedAgreement, setSelectedAgreement] = useState<NamedResource | null>(
        initialAgreementId
            ? { id: initialAgreementId, name: initialAgreementReference || 'Selected customer agreement' }
            : null,
    );
    const [periodFrom, setPeriodFrom] = useState(startOfMonth);
    const [periodUntil, setPeriodUntil] = useState(today);

    // Optional override parameters
    const [showOverrides, setShowOverrides] = useState(false);
    const [custodyDays, setCustodyDays] = useState('');
    const [excessKm, setExcessKm] = useState('');
    const [normalOtHours, setNormalOtHours] = useState('');
    const [doubleOtHours, setDoubleOtHours] = useState('');
    const [tripleOtHours, setTripleOtHours] = useState('');
    const [nightOuts, setNightOuts] = useState('');
    const [tollsAmount, setTollsAmount] = useState('');
    const [taxRate, setTaxRate] = useState('');
    const [additionDesc, setAdditionDesc] = useState('');
    const [additionAmount, setAdditionAmount] = useState('');
    const [discountDesc, setDiscountDesc] = useState('');
    const [discountAmount, setDiscountAmount] = useState('');

    // Quotation Result State
    const [loading, setLoading] = useState(false);
    const [review, setReview] = useState<{ inputs: string; result: RentalQuotationPreview } | null>(null);
    const { nextSignal, abort } = useAbortableRequest();
    const [error, setError] = useState<ApiError | null>(null);

    const activeAgreementId = initialAgreementId ?? selectedAgreement?.id;

    useEffect(() => {
        queueMicrotask(() => {
            if (!open) {
                abort();
                setReview(null);
                setError(null);
                setLoading(false);
                setShowOverrides(false);
                setCustodyDays('');
                setExcessKm('');
                setNormalOtHours('');
                setDoubleOtHours('');
                setTripleOtHours('');
                setNightOuts('');
                setTollsAmount('');
                setTaxRate('');
                setAdditionDesc('');
                setAdditionAmount('');
                setDiscountDesc('');
                setDiscountAmount('');
                if (!initialAgreementId) {
                    setSelectedAgreement(null);
                }
                setPeriodFrom(startOfMonth);
                setPeriodUntil(today);
                return;
            }

            if (initialAgreementId) {
                setSelectedAgreement({
                    id: initialAgreementId,
                    name: initialAgreementReference || 'Selected customer agreement',
                });
            }
        });
    }, [abort, open, initialAgreementId, initialAgreementReference, startOfMonth, today]);

    useEffect(() => {
        if (
            !open
            || initialCycleId
            || !activeAgreementId
            || !Object.hasOwn(agreementApi, 'getAgreement')
            || typeof agreementApi.getAgreement !== 'function'
        ) {
            return;
        }
        let active = true;
        Promise.resolve(agreementApi.getAgreement(AgreementKind.Customer, activeAgreementId))
            .then(ag => {
                if (!active || !ag) return;
                const safe = computeSafeBillingPeriod({
                    startsOn: ag.starts_on,
                    endsOn: ag.ends_on,
                    today,
                });
                setPeriodFrom(safe.from);
                setPeriodUntil(safe.until);
            })
            .catch(() => {
                // Keep default period dates if agreement details cannot be fetched
            });
        return () => { active = false; };
    }, [open, initialCycleId, activeAgreementId, today]);

    const payload: RentalQuotationPreviewRequest = {};

    if (initialCycleId) {
        payload.billing_cycle_id = initialCycleId;
    }
    if (activeAgreementId) {
        payload.agreement_id = activeAgreementId;
        payload.customer_agreement_id = activeAgreementId;
    }
    if (periodFrom) payload.period_from = periodFrom;
    if (periodUntil) payload.period_until = periodUntil;

    if (custodyDays && !isNaN(Number(custodyDays))) payload.custody_days = Number(custodyDays);
    if (excessKm) payload.excess_km = excessKm;
    if (normalOtHours) payload.normal_ot_hours = normalOtHours;
    if (doubleOtHours) payload.double_ot_hours = doubleOtHours;
    if (tripleOtHours) payload.triple_ot_hours = tripleOtHours;
    if (nightOuts && !isNaN(Number(nightOuts))) payload.night_outs = Number(nightOuts);
    if (tollsAmount) payload.tolls_amount = tollsAmount;
    if (taxRate) payload.tax_rate = taxRate;

    if (additionDesc && additionAmount) {
        payload.additions = [{ description: additionDesc, amount: additionAmount }];
    }
    if (discountDesc && discountAmount) {
        payload.deductions = [{ description: discountDesc, amount: discountAmount }];
    }

    const inputs = JSON.stringify({ payload, additionDesc, additionAmount, discountDesc, discountAmount });
    const preview = open && review?.inputs === inputs ? review.result : null;

    async function handleGeneratePreview(e?: React.FormEvent) {
        e?.preventDefault();
        if (!activeAgreementId && !initialCycleId) {
            setError(toApiError(new Error('Select a customer agreement or billing cycle for the quotation.')));
            return;
        }
        if (Boolean(additionDesc) !== Boolean(additionAmount) || Boolean(discountDesc) !== Boolean(discountAmount)) {
            setError(toApiError(new Error('Enter both the description and amount for each adjustment.')));
            return;
        }

        const signal = nextSignal();
        setLoading(true);
        setReview(null);
        setError(null);
        try {
            const data = await previewRentalQuotation(payload, signal);
            if (!signal.aborted) setReview({ inputs, result: data });
        } catch (err) {
            if (!signal.aborted) setError(toApiError(err));
        } finally {
            if (!signal.aborted) setLoading(false);
        }
    }

    const resolvedTaxRate = preview?.financial_breakdown.tax_rate ?? (taxRate || '0');
    const showDiscountColumn = Boolean(preview?.lines.some(line => isPositiveDecimal(line.discount_amount || '0')));
    const showLineTaxColumn = Boolean(preview?.lines.some(line => isPositiveDecimal(line.tax_amount || '0')));

    const controls = (
        <form onSubmit={handleGeneratePreview} className="rounded-xl border border-slate-200 bg-slate-50/70 p-4 space-y-4">
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 md:grid-cols-4">
                <div className="sm:col-span-2">
                    <LookupSelect
                        label="Customer Agreement"
                        value={selectedAgreement}
                        onChange={setSelectedAgreement}
                        search={agreementApi.searchCustomerAgreements}
                        loadOnOpen
                        minSearchLength={0}
                        placeholder="Search customer agreement..."
                        disabled={Boolean(initialAgreementId || initialCycleId)}
                    />
                </div>

                <div>
                    <Input
                        label="Period From"
                        type="date"
                        value={periodFrom}
                        max={periodUntil || undefined}
                        onChange={e => {
                            const next = e.target.value;
                            setPeriodFrom(next);
                            if (periodUntil && next && next > periodUntil) {
                                setPeriodUntil(next);
                            }
                        }}
                        disabled={Boolean(initialCycleId)}
                        required
                    />
                </div>

                <div>
                    <Input
                        label="Period Until"
                        type="date"
                        value={periodUntil}
                        min={periodFrom || undefined}
                        onChange={e => setPeriodUntil(e.target.value)}
                        disabled={Boolean(initialCycleId)}
                        required
                    />
                </div>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-2 border-t border-slate-200/80 pt-3">
                {initialCycleId ? (
                    <p className="text-xs text-slate-600">This estimate uses the saved billing cycle period and amounts.</p>
                ) : (
                    <button
                        type="button"
                        className="text-xs font-medium text-blue-600 hover:text-blue-800"
                        onClick={() => setShowOverrides(!showOverrides)}
                    >
                        {showOverrides ? '▲ Hide Advanced Telematics & Adjustments' : '▼ Customize Overtime, Mileage & Discounts'}
                    </button>
                )}
                <Button
                    type="submit"
                    variant="primary"
                    size="sm"
                    loading={loading}
                    disabled={!activeAgreementId && !initialCycleId}
                >
                    {preview ? 'Update Preview Calculation' : 'Generate Quotation Preview'}
                </Button>
            </div>

            {showOverrides && !initialCycleId && (
                <div className="grid grid-cols-2 gap-3 border-t border-slate-200/80 pt-4 text-xs sm:grid-cols-4">
                    <Input
                        label="Custody Days (Proration)"
                        type="number"
                        min="0"
                        placeholder="e.g. 30"
                        value={custodyDays}
                        onChange={e => setCustodyDays(e.target.value)}
                    />
                    <Input
                        label="Excess KM"
                        type="number"
                        step="0.01"
                        min="0"
                        placeholder="e.g. 50"
                        value={excessKm}
                        onChange={e => setExcessKm(e.target.value)}
                    />
                    <Input
                        label="Normal OT Hours"
                        type="number"
                        step="0.1"
                        min="0"
                        placeholder="Normal OT"
                        value={normalOtHours}
                        onChange={e => setNormalOtHours(e.target.value)}
                    />
                    <Input
                        label="Double OT Hours"
                        type="number"
                        step="0.1"
                        min="0"
                        placeholder="Double OT"
                        value={doubleOtHours}
                        onChange={e => setDoubleOtHours(e.target.value)}
                    />
                    <Input
                        label="Triple OT Hours"
                        type="number"
                        step="0.1"
                        min="0"
                        placeholder="Triple OT"
                        value={tripleOtHours}
                        onChange={e => setTripleOtHours(e.target.value)}
                    />
                    <Input
                        label="Driver Night Outs"
                        type="number"
                        min="0"
                        placeholder="Nights"
                        value={nightOuts}
                        onChange={e => setNightOuts(e.target.value)}
                    />
                    <Input
                        label="Manual Tolls Override"
                        type="number"
                        step="0.01"
                        min="0"
                        placeholder="Tolls amount"
                        value={tollsAmount}
                        onChange={e => setTollsAmount(e.target.value)}
                    />
                    <Input
                        label="Tax Rate (%) Override"
                        type="number"
                        step="0.01"
                        min="0"
                        max="100"
                        placeholder="Use Tax Module rate"
                        value={taxRate}
                        onChange={e => setTaxRate(e.target.value)}
                    />
                    <div className="col-span-2">
                        <label className="mb-1.5 block font-medium text-slate-700">Ad-hoc Addition</label>
                        <div className="flex gap-2">
                            <Input
                                placeholder="Description (e.g. Airport fee)"
                                aria-label="Addition description"
                                value={additionDesc}
                                onChange={e => setAdditionDesc(e.target.value)}
                            />
                            <div className="w-28 shrink-0">
                                <Input
                                    type="number"
                                    placeholder="Amount"
                                    aria-label="Addition amount"
                                    value={additionAmount}
                                    onChange={e => setAdditionAmount(e.target.value)}
                                />
                            </div>
                        </div>
                    </div>
                    <div className="col-span-2">
                        <label className="mb-1.5 block font-medium text-slate-700">Promotional Discount</label>
                        <div className="flex gap-2">
                            <Input
                                placeholder="Description (e.g. 5% rebate)"
                                aria-label="Discount description"
                                value={discountDesc}
                                onChange={e => setDiscountDesc(e.target.value)}
                            />
                            <div className="w-28 shrink-0">
                                <Input
                                    type="number"
                                    placeholder="Amount"
                                    aria-label="Discount amount"
                                    value={discountAmount}
                                    onChange={e => setDiscountAmount(e.target.value)}
                                />
                            </div>
                        </div>
                    </div>
                </div>
            )}
        </form>
    );

    const previewContent = preview ? (
        <RentalBillingPreviewDocumentCard
            tone="customer"
            badgeLabel="Pro-Forma Quotation"
            documentNumber={preview.quotation_number}
            subtitle={`Issue Date: ${preview.quotation_date} · Valid for rental term`}
            amountLabel="Estimated Grand Total"
            amountValue={preview.financial_breakdown.grand_total}
            currencyCode={preview.currency_code}
            partyLabel="Customer"
            partyName={preview.customer?.name || 'Valued Customer'}
            partySubtext={preview.customer?.phone}
            agreementRef={preview.agreement?.reference || '—'}
            agreementMeta={preview.agreement?.billing_basis || 'Monthly'}
            periodFrom={preview.period.from}
            periodUntil={preview.period.until}
            vehiclesText={preview.telematics?.assigned_vehicles?.join(', ') || 'Standard Allocated Fleet'}
            driversText={preview.telematics?.assigned_drivers?.length ? preview.telematics.assigned_drivers.join(', ') : null}
            telematicsMeta={`Commercial KM: ${trimDecimalTrailingZeros(preview.telematics?.commercial_km || '0')} km (${preview.telematics?.trips_count ?? 0} trips)`}
        >
            <div className="overflow-x-auto rounded-lg border border-slate-200">
                <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                    <thead className="bg-slate-50 font-semibold uppercase tracking-wider text-slate-700">
                        <tr>
                            <th scope="col" className="px-4 py-2.5">#</th>
                            <th scope="col" className="px-4 py-2.5">Item Description</th>
                            <th scope="col" className="px-4 py-2.5 text-right">Quantity</th>
                            <th scope="col" className="px-4 py-2.5 text-right">Rate</th>
                            {showDiscountColumn && <th scope="col" className="px-4 py-2.5 text-right">Discount</th>}
                            {showLineTaxColumn && <th scope="col" className="px-4 py-2.5 text-right">Tax</th>}
                            <th scope="col" className="px-4 py-2.5 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 bg-white text-slate-800">
                        {preview.lines && preview.lines.length > 0 ? (
                            preview.lines.map((line, idx) => (
                                <tr key={line.line_number ?? idx} className="hover:bg-slate-50/50">
                                    <td className="px-4 py-2.5 font-mono text-slate-400">{line.line_number || idx + 1}</td>
                                    <td className="px-4 py-2.5 font-medium text-slate-900">{line.description}</td>
                                    <td className="whitespace-nowrap px-4 py-2.5 text-right tabular-nums text-slate-600">
                                        {formatQuantityWithUnit(line.quantity, line.unit)}
                                    </td>
                                    <td className="whitespace-nowrap px-4 py-2.5 text-right text-slate-600">
                                        <MoneyDisplay currency={preview.currency_code ?? undefined} value={line.unit_price} />
                                    </td>
                                    {showDiscountColumn && (
                                        <td className="whitespace-nowrap px-4 py-2.5 text-right text-rose-600">
                                            {isPositiveDecimal(line.discount_amount || '0') ? (
                                                <>-<MoneyDisplay currency={preview.currency_code ?? undefined} value={line.discount_amount} /></>
                                            ) : '—'}
                                        </td>
                                    )}
                                    {showLineTaxColumn && (
                                        <td className="whitespace-nowrap px-4 py-2.5 text-right text-slate-600">
                                            <MoneyDisplay currency={preview.currency_code ?? undefined} value={line.tax_amount ?? '0'} />
                                        </td>
                                    )}
                                    <td className="whitespace-nowrap px-4 py-2.5 text-right font-semibold text-slate-900">
                                        <MoneyDisplay currency={preview.currency_code ?? undefined} value={line.line_total} />
                                    </td>
                                </tr>
                            ))
                        ) : (
                            <tr>
                                <td colSpan={5 + (showDiscountColumn ? 1 : 0) + (showLineTaxColumn ? 1 : 0)} className="px-4 py-4 text-center text-slate-400">
                                    No itemized charges generated for this period.
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>

            <div className="flex flex-col items-start justify-between gap-4 border-t border-slate-200 pt-4 md:flex-row">
                <div className="space-y-1 text-xs text-slate-500">
                    <p className="font-semibold text-slate-700">Quotation Notes &amp; Conditions:</p>
                    <p>• Excess kilometers and overtime tiers are assessed from finalized running charts.</p>
                    <p>• Confirmed expense recoveries and queued authorized adjustments are included automatically.</p>
                    <p>• Applicable taxes are calculated from the tenant Tax Module unless overridden.</p>
                </div>

                <div className="w-full space-y-2 text-xs md:w-72">
                    <div className="flex justify-between py-1 text-slate-600">
                        <span>Gross Subtotal:</span>
                        <MoneyDisplay currency={preview.currency_code ?? undefined} value={preview.financial_breakdown.gross_subtotal} />
                    </div>
                    {isPositiveDecimal(preview.financial_breakdown.discount_total || '0') && (
                        <div className="flex justify-between py-1 font-medium text-rose-600">
                            <span>Deductions / Discount:</span>
                            <span>-<MoneyDisplay currency={preview.currency_code ?? undefined} value={preview.financial_breakdown.discount_total} /></span>
                        </div>
                    )}
                    <div className="flex justify-between border-t border-slate-100 py-1 font-semibold text-slate-800">
                        <span>Net Subtotal:</span>
                        <MoneyDisplay currency={preview.currency_code ?? undefined} value={preview.financial_breakdown.net_subtotal} />
                    </div>
                    {isPositiveDecimal(preview.financial_breakdown.tax_amount || '0') && (
                        <div className="flex justify-between py-1 text-slate-600">
                            <span>Applicable Tax ({resolvedTaxRate}%):</span>
                            <MoneyDisplay currency={preview.currency_code ?? undefined} value={preview.financial_breakdown.tax_amount} />
                        </div>
                    )}
                    <div className="flex justify-between border-t-2 border-blue-500 py-2 text-sm font-bold text-slate-900">
                        <span>Estimated Grand Total:</span>
                        <span className="text-blue-700">
                            <MoneyDisplay currency={preview.currency_code ?? undefined} value={preview.financial_breakdown.grand_total} />
                        </span>
                    </div>
                </div>
            </div>
        </RentalBillingPreviewDocumentCard>
    ) : null;

    const canProceed = Boolean(preview && (onCreateInvoice || onProceedToCreateInvoice) && preview.agreement?.id);

    return (
        <RentalBillingPreviewShell
            open={open}
            onClose={onClose}
            title="Rental Quotation & Pro-Forma Preview"
            tone="customer"
            bannerTitle="Quotation estimate"
            bannerDescription="Estimates prorated base rent, finalized running charts (overtime, excess mileage), confirmed expense recoveries, queued adjustments, and taxes before creating a draft invoice."
            error={error}
            loading={loading}
            loadingLabel="Calculating simulated quotation metrics & telematics breakdown..."
            staleWarning={Boolean(review && !preview)}
            staleMessage="Inputs changed. Generate a new quotation to review the updated amounts."
            controls={controls}
            previewContent={previewContent}
            footerNote="Preview simulation only — zero database records are written."
            canProceed={canProceed}
            proceedLabel="Continue to Invoice Draft"
            onProceed={() => {
                if (!preview?.agreement?.id) return;
                const agrId = preview.agreement.id;
                if (onCreateInvoice) {
                    onCreateInvoice(agrId, preview.period.from, preview.period.until);
                } else if (onProceedToCreateInvoice) {
                    onProceedToCreateInvoice(agrId);
                }
                onClose();
            }}
        />
    );
}

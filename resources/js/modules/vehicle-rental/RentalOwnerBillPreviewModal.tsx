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
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { AgreementKind } from './agreements';
import * as agreementApi from './agreementApi';
import { computeSafeBillingPeriod, formatQuantityWithUnit, trimDecimalTrailingZeros } from './billingPresentation';
import {
    RentalBillingPreviewDocumentCard,
    RentalBillingPreviewShell,
} from './RentalBillingPreviewShell';
import {
    previewRentalOwnerBill,
    type RentalOwnerBillPreview,
} from './rentalBillingApi';

interface Props {
    open: boolean;
    onClose: () => void;
    initialAgreementId?: number;
    initialAgreementReference?: string;
    onProceedToGenerateBill?: (agreementId: number, startDate: string, endDate: string, whtRate: string) => void;
}

export function RentalOwnerBillPreviewModal({
    open,
    onClose,
    initialAgreementId,
    initialAgreementReference,
    onProceedToGenerateBill,
}: Props) {
    const today = businessDateInputValue();
    const startOfMonth = today.slice(0, 7) + '-01';

    const [selectedAgreement, setSelectedAgreement] = useState<NamedResource | null>(() => (
        initialAgreementId
            ? { id: initialAgreementId, name: initialAgreementReference || 'Selected owner agreement' }
            : null
    ));
    const [startDate, setStartDate] = useState(startOfMonth);
    const [endDate, setEndDate] = useState(today);
    const [whtRate, setWhtRate] = useState('0');

    const [review, setReview] = useState<{ inputs: string; result: RentalOwnerBillPreview } | null>(null);
    const { nextSignal, abort } = useAbortableRequest();
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    const activeAgreementId = initialAgreementId ?? selectedAgreement?.id;
    const payload = activeAgreementId ? {
        owner_agreement_id: activeAgreementId,
        start_date: startDate,
        end_date: endDate,
        wht_rate: whtRate,
    } : null;
    const inputs = JSON.stringify(payload);
    const preview = open && review?.inputs === inputs ? review.result : null;

    useEffect(() => {
        queueMicrotask(() => {
            if (!open) {
                abort();
                setReview(null);
                setLoading(false);
                setError(null);
                if (!initialAgreementId) {
                    setSelectedAgreement(null);
                }
                setStartDate(startOfMonth);
                setEndDate(today);
                setWhtRate('0');
            } else if (initialAgreementId) {
                setSelectedAgreement({
                    id: initialAgreementId,
                    name: initialAgreementReference || 'Selected owner agreement',
                });
            }
        });
    }, [abort, open, initialAgreementId, initialAgreementReference, startOfMonth, today]);

    useEffect(() => {
        if (
            !open
            || !activeAgreementId
            || !Object.hasOwn(agreementApi, 'getAgreement')
            || typeof agreementApi.getAgreement !== 'function'
        ) {
            return;
        }
        let active = true;
        Promise.resolve(agreementApi.getAgreement(AgreementKind.Owner, activeAgreementId))
            .then(ag => {
                if (!active || !ag) return;
                const safe = computeSafeBillingPeriod({
                    startsOn: ag.starts_on,
                    endsOn: ag.ends_on,
                    today,
                });
                setStartDate(safe.from);
                setEndDate(safe.until);
            })
            .catch(() => {
                // Keep default dates if agreement details cannot be fetched
            });
        return () => { active = false; };
    }, [open, activeAgreementId, today]);

    async function handleCalculatePreview(e?: React.FormEvent) {
        if (e) e.preventDefault();

        if (!payload) {
            setError(toApiError(new Error('Select a vehicle owner agreement to preview settlement.')));
            return;
        }

        const signal = nextSignal();
        setLoading(true);
        setReview(null);
        setError(null);
        try {
            const data = await previewRentalOwnerBill(payload, signal);
            if (!signal.aborted) setReview({ inputs, result: data });
        } catch (err) {
            if (!signal.aborted) setError(toApiError(err));
        } finally {
            if (!signal.aborted) setLoading(false);
        }
    }

    const vehicleReg = preview?.telematics?.assigned_vehicles?.join(', ')
        || preview?.agreement.vehicle?.registration_number
        || 'Fleet Vehicle';
    const vehicleMakeModel = [preview?.agreement.vehicle?.make, preview?.agreement.vehicle?.model].filter(Boolean).join(' ');
    const showLineTaxColumn = Boolean(preview?.lines.some(line => isPositiveDecimal(line.tax_amount || '0')));

    const controls = (
        <form onSubmit={handleCalculatePreview} className="space-y-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4">
            <div className="grid grid-cols-1 gap-4 md:grid-cols-5">
                <div className="md:col-span-2">
                    <LookupSelect
                        label="Vehicle Owner Agreement"
                        value={selectedAgreement}
                        onChange={setSelectedAgreement}
                        search={agreementApi.searchOwnerAgreements}
                        loadOnOpen
                        minSearchLength={0}
                        placeholder="Search by lessor or agreement ref..."
                        disabled={Boolean(initialAgreementId)}
                    />
                </div>

                <div>
                    <Input
                        label="Start Date"
                        type="date"
                        value={startDate}
                        max={endDate || undefined}
                        onChange={e => {
                            const next = e.target.value;
                            setStartDate(next);
                            if (endDate && next && next > endDate) {
                                setEndDate(next);
                            }
                        }}
                    />
                </div>

                <div>
                    <Input
                        label="End Date"
                        type="date"
                        value={endDate}
                        min={startDate || undefined}
                        onChange={e => setEndDate(e.target.value)}
                    />
                </div>

                <div>
                    <Input
                        label="WHT (%)"
                        type="number"
                        step="0.000001"
                        min="0"
                        max="100"
                        value={whtRate}
                        onChange={e => setWhtRate(e.target.value)}
                    />
                </div>
            </div>

            <div className="flex items-center justify-end border-t border-slate-200/80 pt-3">
                <Button type="submit" variant="primary" size="sm" disabled={loading || !activeAgreementId} loading={loading}>
                    {preview ? 'Update Settlement Preview' : 'Generate Settlement Preview'}
                </Button>
            </div>
        </form>
    );

    const previewContent = preview ? (
        <RentalBillingPreviewDocumentCard
            tone="owner"
            badgeLabel="Vehicle Owner Bill Pro-Forma"
            documentNumber={preview.bill_number}
            subtitle={`Document Date: ${preview.document_date} · Owner Payable Voucher preview`}
            amountLabel="Net Settlement Payable"
            amountValue={preview.financial_breakdown.net_payable}
            currencyCode={preview.currency_code}
            partyLabel="Lessor / Vehicle Owner"
            partyName={preview.supplier?.name ?? 'Vehicle Owner'}
            agreementRef={preview.agreement.reference}
            periodFrom={preview.period.from}
            periodUntil={preview.period.until}
            vehiclesText={vehicleReg}
            driversText={preview.telematics?.assigned_drivers?.length ? preview.telematics.assigned_drivers.join(', ') : null}
            telematicsMeta={
                preview.telematics
                    ? `Commercial KM: ${trimDecimalTrailingZeros(preview.telematics.commercial_km)} km (${preview.telematics.trips_count} trips)`
                    : (vehicleMakeModel || 'Base lease & agreed terms')
            }
        >
            <div>
                <h4 className="mb-3 text-xs font-bold uppercase tracking-wider text-slate-500">
                    Itemized Lessor Payable Charges
                </h4>
                <div className="overflow-x-auto rounded-lg border border-slate-200">
                    <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                        <thead className="bg-slate-50 font-semibold uppercase tracking-wider text-slate-700">
                            <tr>
                                <th scope="col" className="px-4 py-2.5">#</th>
                                <th scope="col" className="px-4 py-2.5">Description</th>
                                <th scope="col" className="px-4 py-2.5 text-right">Quantity</th>
                                <th scope="col" className="px-4 py-2.5 text-right">Rate</th>
                                {showLineTaxColumn && <th scope="col" className="px-4 py-2.5 text-right">Tax</th>}
                                <th scope="col" className="px-4 py-2.5 text-right">Gross Payable</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white text-slate-800">
                            {preview.lines.map(line => (
                                <tr key={line.line_number} className="hover:bg-slate-50/50">
                                    <td className="px-4 py-2.5 font-mono text-slate-400">{line.line_number}</td>
                                    <td className="px-4 py-2.5 font-medium text-slate-900">{line.description}</td>
                                    <td className="whitespace-nowrap px-4 py-2.5 text-right tabular-nums text-slate-600">
                                        {formatQuantityWithUnit(line.quantity, line.unit)}
                                    </td>
                                    <td className="whitespace-nowrap px-4 py-2.5 text-right text-slate-600">
                                        <MoneyDisplay currency={preview.currency_code} value={line.unit_price} />
                                    </td>
                                    {showLineTaxColumn && (
                                        <td className="whitespace-nowrap px-4 py-2.5 text-right text-slate-600">
                                            <MoneyDisplay currency={preview.currency_code} value={line.tax_amount ?? '0'} />
                                        </td>
                                    )}
                                    <td className="whitespace-nowrap px-4 py-2.5 text-right font-mono font-semibold text-slate-900">
                                        <MoneyDisplay currency={preview.currency_code} value={line.line_total} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>

            {preview.adjustments.length > 0 && (
                <div>
                    <h4 className="mb-3 text-xs font-bold uppercase tracking-wider text-slate-500">
                        Statutory Tax &amp; Fleet Chargeback Deductions
                    </h4>
                    <div className="overflow-x-auto rounded-lg border border-amber-200">
                        <table className="min-w-full divide-y divide-amber-100 text-left text-xs">
                            <thead className="bg-amber-50 font-semibold uppercase tracking-wider text-amber-900">
                                <tr>
                                    <th scope="col" className="px-4 py-2">Adjustment / Recovery</th>
                                    <th scope="col" className="px-4 py-2">Type</th>
                                    <th scope="col" className="px-4 py-2 text-right">Deducted Amount</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-amber-50 bg-white">
                                {preview.adjustments.map((adj, idx) => (
                                    <tr key={idx}>
                                        <td className="px-4 py-2.5 font-medium text-slate-800">{adj.name}</td>
                                        <td className="px-4 py-2.5 capitalize text-slate-500">{adj.type}</td>
                                        <td className="px-4 py-2.5 text-right font-mono font-semibold text-rose-600">
                                            -<MoneyDisplay currency={preview.currency_code} value={adj.amount} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}

            <div className="flex flex-col items-start justify-between gap-4 border-t border-slate-200 pt-4 md:flex-row">
                <div className="max-w-sm space-y-1 text-xs text-slate-500">
                    <div className="font-semibold text-slate-700">Statutory &amp; Reconciliation Policy</div>
                    <p>
                        {preview.uses_configured_withholding
                            ? 'Withholding is automatically calculated from the supplier tax profile (leave manual rate at 0).'
                            : `Manual withholding applies ${trimDecimalTrailingZeros(preview.wht_rate)}% to agreed and reviewed charges.`}
                        {' '}Confirmed deductions are bounded by the net amount available after withholding.
                    </p>
                </div>

                <div className="w-full space-y-2 text-xs md:w-80">
                    <div className="flex justify-between py-1 text-slate-600">
                        <span>Charges including tax:</span>
                        <span className="font-mono"><MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.gross_payable} /></span>
                    </div>
                    {isPositiveDecimal(preview.financial_breakdown.tax_amount ?? '0') && (
                        <div className="flex justify-between py-1 text-slate-600">
                            <span>Tax included above:</span>
                            <MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.tax_amount ?? '0'} />
                        </div>
                    )}
                    {isPositiveDecimal(preview.financial_breakdown.reimbursement_amount ?? '0') && (
                        <div className="flex justify-between py-1 text-emerald-700">
                            <span>Pass-Through Expense Reimbursements (Excl. Tax/WHT):</span>
                            <span className="font-mono">+<MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.reimbursement_amount ?? '0'} /></span>
                        </div>
                    )}
                    {isPositiveDecimal(preview.financial_breakdown.wht_amount) && (
                        <div className="flex justify-between py-1 text-rose-600">
                            <span>
                                {preview.uses_configured_withholding
                                    ? 'Withholding from tax profile:'
                                    : `Withholding tax (${trimDecimalTrailingZeros(preview.wht_rate)}%):`}
                            </span>
                            <span className="font-mono">-<MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.wht_amount} /></span>
                        </div>
                    )}
                    {isPositiveDecimal(preview.financial_breakdown.maintenance_deductions) && (
                        <div className="flex justify-between py-1 text-rose-600">
                            <span>Fleet Maintenance Recoveries:</span>
                            <span className="font-mono">-<MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.maintenance_deductions} /></span>
                        </div>
                    )}
                    {isPositiveDecimal(preview.financial_breakdown.adjustment_deductions) && (
                        <div className="flex justify-between py-1 text-rose-600">
                            <span>Agreement Deductions:</span>
                            <span className="font-mono">-<MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.adjustment_deductions} /></span>
                        </div>
                    )}
                    {isPositiveDecimal(preview.financial_breakdown.total_deductions) && (
                        <div className="flex justify-between border-t border-slate-200 pt-1 font-semibold text-slate-700">
                            <span>Total deductions:</span>
                            <span className="font-mono text-rose-600">-<MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.total_deductions} /></span>
                        </div>
                    )}
                    <div className="flex justify-between border-t-2 border-purple-500 pt-2 text-sm font-bold text-purple-700">
                        <span>Net Settlement Payable:</span>
                        <span className="font-mono"><MoneyDisplay currency={preview.currency_code} value={preview.financial_breakdown.net_payable} /></span>
                    </div>
                </div>
            </div>
        </RentalBillingPreviewDocumentCard>
    ) : null;

    return (
        <RentalBillingPreviewShell
            open={open}
            onClose={onClose}
            title="Vehicle Owner Bill & Settlement Preview"
            tone="owner"
            bannerTitle="Settlement estimate"
            bannerDescription="Calculates gross lessor lease rent, finalized running charts, confirmed owner expense deductions, queued adjustments, and withholding tax before creating a draft Vehicle Owner Bill."
            error={error}
            loading={loading}
            loadingLabel="Calculating owner base lease, usage charges, and statutory tax deductions..."
            staleWarning={Boolean(review && !preview)}
            staleMessage="Inputs changed. Generate a new settlement preview to review the updated amounts."
            controls={controls}
            previewContent={previewContent}
            footerNote="Preview simulation only — zero database records are written."
            canProceed={Boolean(preview && onProceedToGenerateBill)}
            proceedLabel="Proceed to Generate Bill"
            onProceed={() => {
                if (!preview) return;
                onProceedToGenerateBill?.(preview.agreement.id, preview.period.from, preview.period.until, preview.wht_rate);
                onClose();
            }}
        />
    );
}

export { RentalOwnerBillPreviewModal as OwnerBillPreviewModal };

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React from 'react';
import { Modal } from '@/shared/components/Modal';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import type { ApiError } from '@/shared/api/apiError';

interface PreviewShellProps {
    open: boolean;
    onClose: () => void;
    title: string;
    tone: 'customer' | 'owner';
    bannerTitle: string;
    bannerDescription: string;
    error: ApiError | null;
    loading: boolean;
    loadingLabel: string;
    staleWarning?: boolean;
    staleMessage?: string;
    controls: React.ReactNode;
    previewContent?: React.ReactNode;
    footerNote: string;
    canProceed?: boolean;
    proceedLabel?: string;
    onProceed?: () => void;
}

export function RentalBillingPreviewShell({
    open,
    onClose,
    title,
    tone,
    bannerTitle,
    bannerDescription,
    error,
    loading,
    loadingLabel,
    staleWarning = false,
    staleMessage = 'Inputs changed. Generate a new preview to review the updated amounts.',
    controls,
    previewContent,
    footerNote,
    canProceed = false,
    proceedLabel = 'Continue to Draft',
    onProceed,
}: PreviewShellProps) {
    const isCustomer = tone === 'customer';

    return (
        <Modal open={open} onClose={onClose} title={title} wide>
            <div className="space-y-6">
                <div
                    className={`rounded-lg border p-4 text-sm ${
                        isCustomer
                            ? 'border-blue-200 bg-blue-50/70 text-blue-900'
                            : 'border-purple-200 bg-purple-50/70 text-purple-900'
                    }`}
                >
                    <div className="flex items-start gap-3">
                        <div
                            className={`mt-0.5 rounded-full p-1 ${
                                isCustomer ? 'bg-blue-100 text-blue-700' : 'bg-purple-100 text-purple-700'
                            }`}
                        >
                            <svg className="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path
                                    strokeLinecap="round"
                                    strokeLinejoin="round"
                                    strokeWidth={2}
                                    d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"
                                />
                            </svg>
                        </div>
                        <div className="flex-1">
                            <p className={`font-semibold ${isCustomer ? 'text-blue-950' : 'text-purple-950'}`}>
                                {bannerTitle}
                            </p>
                            <p className={`mt-1 text-xs ${isCustomer ? 'text-blue-800' : 'text-purple-800'}`}>
                                {bannerDescription}
                            </p>
                        </div>
                    </div>
                </div>

                {error && <ErrorAlert error={error} inline />}

                {controls}

                {loading && <LoadingState label={loadingLabel} />}

                {staleWarning && !loading && (
                    <p role="status" className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900">
                        {staleMessage}
                    </p>
                )}

                {!loading && previewContent}

                <div className="flex w-full flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-4">
                    <span className="text-xs text-slate-500">{footerNote}</span>
                    <div className="flex gap-2">
                        <Button variant="secondary" onClick={onClose}>
                            Close
                        </Button>
                        {canProceed && onProceed && !loading && (
                            <Button variant="primary" onClick={onProceed}>
                                {proceedLabel}
                            </Button>
                        )}
                    </div>
                </div>
            </div>
        </Modal>
    );
}

interface PreviewSummaryCardProps {
    tone: 'customer' | 'owner';
    badgeLabel: string;
    documentNumber: string;
    subtitle: string;
    amountLabel: string;
    amountValue: string;
    currencyCode?: string | null;
    partyLabel: string;
    partyName: string;
    partySubtext?: string | null;
    agreementRef: string;
    agreementMeta?: string | null;
    periodFrom: string;
    periodUntil: string;
    vehiclesText: string;
    driversText?: string | null;
    telematicsMeta?: string | null;
    children: React.ReactNode;
}

export function RentalBillingPreviewDocumentCard({
    tone,
    badgeLabel,
    documentNumber,
    subtitle,
    amountLabel,
    amountValue,
    currencyCode,
    partyLabel,
    partyName,
    partySubtext,
    agreementRef,
    agreementMeta,
    periodFrom,
    periodUntil,
    vehiclesText,
    driversText,
    telematicsMeta,
    children,
}: PreviewSummaryCardProps) {
    const isCustomer = tone === 'customer';

    return (
        <div
            className={`overflow-hidden rounded-xl border bg-white shadow-sm ${
                isCustomer ? 'border-blue-200' : 'border-purple-200'
            }`}
        >
            <div
                className={`flex flex-col justify-between gap-3 border-b px-6 py-4 md:flex-row md:items-center ${
                    isCustomer ? 'border-blue-100 bg-blue-50/70' : 'border-purple-100 bg-purple-50/70'
                }`}
            >
                <div>
                    <span
                        className={`inline-block rounded-full px-2.5 py-0.5 text-xs font-bold uppercase tracking-wider ${
                            isCustomer ? 'bg-blue-100 text-blue-800' : 'bg-purple-100 text-purple-800'
                        }`}
                    >
                        {badgeLabel}
                    </span>
                    <h2 className="mt-1 font-mono text-xl font-bold tracking-tight text-slate-900">
                        {documentNumber}
                    </h2>
                    <p className="mt-0.5 text-xs text-slate-500">{subtitle}</p>
                </div>
                <div className="md:text-right">
                    <span className="block text-xs font-semibold uppercase tracking-wider text-slate-400">
                        {amountLabel}
                    </span>
                    <span className={`text-2xl font-extrabold font-mono ${isCustomer ? 'text-blue-700' : 'text-purple-700'}`}>
                        <MoneyDisplay currency={currencyCode ?? undefined} value={amountValue} />
                    </span>
                </div>
            </div>

            <div className="grid grid-cols-1 gap-4 border-b border-slate-100 bg-slate-50/70 p-4 text-xs sm:grid-cols-3">
                <div>
                    <span className="block font-medium text-slate-400">{partyLabel}</span>
                    <span className="mt-0.5 block text-sm font-semibold text-slate-900">{partyName}</span>
                    {partySubtext && <span className="block text-slate-500">{partySubtext}</span>}
                </div>
                <div>
                    <span className="block font-medium text-slate-400">Agreement &amp; Period</span>
                    <span className="mt-0.5 block font-semibold text-slate-900">
                        {agreementRef}
                        {agreementMeta ? ` (${agreementMeta})` : ''}
                    </span>
                    <span className="block text-slate-500">
                        {periodFrom} to {periodUntil}
                    </span>
                </div>
                <div>
                    <span className="block font-medium text-slate-400">Assigned Fleet &amp; Drivers</span>
                    <span className="mt-0.5 block font-semibold text-slate-900">{vehiclesText}</span>
                    {driversText && <span className="block text-slate-600">Drivers: {driversText}</span>}
                    {telematicsMeta && <span className="block text-slate-500">{telematicsMeta}</span>}
                </div>
            </div>

            <div className="space-y-5 p-6">{children}</div>
        </div>
    );
}

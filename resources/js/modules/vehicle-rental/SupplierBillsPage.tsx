/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState, useEffect, useCallback } from 'react';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { Button } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { AgreementKind } from './agreements';
import { BILLING_PERMISSION } from './baseRentBillingApi';
import {
    getRentalBillingSummary,
    type RentalBillingSummary,
} from './rentalBillingApi';
import { RentalBillingListView } from './RentalBillingListView';
import { RentalBillingDocumentDetailModal } from './RentalBillingDocumentDetailModal';
import { OwnerSettlementModal } from './OwnerSettlementModal';
import { RentalOwnerBillPreviewModal } from './RentalOwnerBillPreviewModal';

export default function SupplierBillsPage() {
    const auth = useAuth();
    const canOwnerBill = hasPermission(auth, BILLING_PERMISSION[AgreementKind.Owner]);

    const [summary, setSummary] = useState<RentalBillingSummary | null>(null);
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [summaryError, setSummaryError] = useState<ApiError | null>(null);
    const [refreshKey, setRefreshKey] = useState(0);

    // Modals
    const [selectedDetailId, setSelectedDetailId] = useState<number | null>(null);
    const [settlementModalOpen, setSettlementModalOpen] = useState(false);
    const [billPreviewOpen, setBillPreviewOpen] = useState(false);
    const [prefilledOwnerAgreementId, setPrefilledOwnerAgreementId] = useState<number | undefined>(undefined);
    const [prefilledDates, setPrefilledDates] = useState<{ start?: string; end?: string; whtRate?: string }>({});

    const loadSummary = useCallback(async (signal?: AbortSignal) => {
        setLoadingSummary(true);
        setSummaryError(null);
        try {
            const data = await getRentalBillingSummary(signal);
            if (!signal?.aborted) setSummary(data);
        } catch (err) {
            if (!signal?.aborted) setSummaryError(toApiError(err));
        } finally {
            if (!signal?.aborted) setLoadingSummary(false);
        }
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        queueMicrotask(() => {
            if (!controller.signal.aborted) void loadSummary(controller.signal);
        });
        return () => controller.abort();
    }, [loadSummary]);

    const handleRefreshAll = () => {
        setRefreshKey(k => k + 1);
        void loadSummary();
    };

    const handleGenerateFromSimulation = (agreementId: number, start: string, end: string, whtRate?: string) => {
        setPrefilledOwnerAgreementId(agreementId);
        setPrefilledDates({ start, end, whtRate });
        setBillPreviewOpen(false);
        setSettlementModalOpen(true);
    };

    return (
        <div className="space-y-6">
            <ContentHeader
                title="Vehicle Owner & Supplier Bills (AP)"
                description="Review owner bills, recorded withholding, and disbursements."
                actions={
                    <>
                        <Button variant="secondary" onClick={() => setBillPreviewOpen(true)}>
                            Preview Pro-Forma Settlement
                        </Button>
                        {canOwnerBill && (
                            <Button
                                variant="primary"
                                onClick={() => {
                                    setPrefilledOwnerAgreementId(undefined);
                                    setPrefilledDates({});
                                    setSettlementModalOpen(true);
                                }}
                            >
                                + Generate Owner Bill
                            </Button>
                        )}
                    </>
                }
            />

            <RentalBillingListView
                direction="inbound"
                summary={summary?.owner_ap}
                loadingSummary={loadingSummary}
                summaryError={summaryError}
                canBill={canOwnerBill}
                refreshKey={refreshKey}
                searchLabel="Search Bills"
                searchPlaceholder="Bill #, vehicle reg, agreement ref..."
                statusLabel="Bill Status"
                onViewDocument={setSelectedDetailId}
                onPreviewClick={() => setBillPreviewOpen(true)}
                previewButtonLabel="Try Settlement Preview"
                onCreateClick={() => {
                    setPrefilledOwnerAgreementId(undefined);
                    setPrefilledDates({});
                    setSettlementModalOpen(true);
                }}
                createButtonLabel="+ New Owner Bill"
                onDocumentsMutated={handleRefreshAll}
            />

            <RentalBillingDocumentDetailModal
                open={Boolean(selectedDetailId)}
                onClose={() => setSelectedDetailId(null)}
                documentId={selectedDetailId}
                onDocumentUpdated={handleRefreshAll}
            />

            <OwnerSettlementModal
                open={settlementModalOpen}
                onClose={() => {
                    setSettlementModalOpen(false);
                    setPrefilledOwnerAgreementId(undefined);
                    setPrefilledDates({});
                }}
                ownerAgreementId={prefilledOwnerAgreementId}
                defaultStartDate={prefilledDates.start}
                defaultEndDate={prefilledDates.end}
                defaultWhtRate={prefilledDates.whtRate}
                onBillGenerated={handleRefreshAll}
            />

            <RentalOwnerBillPreviewModal
                open={billPreviewOpen}
                onClose={() => setBillPreviewOpen(false)}
                initialAgreementId={prefilledOwnerAgreementId}
                onProceedToGenerateBill={(agreementId, start, end, wht) => handleGenerateFromSimulation(agreementId, start, end, wht)}
            />
        </div>
    );
}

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
import { BillingCycleWizardModal } from './BillingCycleWizardModal';
import { RentalQuotationPreviewModal } from './RentalQuotationPreviewModal';

export default function CustomerInvoicesPage() {
    const auth = useAuth();
    const canCustomerBill = hasPermission(auth, BILLING_PERMISSION[AgreementKind.Customer]);

    const [summary, setSummary] = useState<RentalBillingSummary | null>(null);
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [summaryError, setSummaryError] = useState<ApiError | null>(null);
    const [refreshKey, setRefreshKey] = useState(0);

    // Modals
    const [selectedDetailId, setSelectedDetailId] = useState<number | null>(null);
    const [invoiceCreateOpen, setInvoiceCreateOpen] = useState(false);
    const [quotationPreviewOpen, setQuotationPreviewOpen] = useState(false);
    const [prefilledAgreementId, setPrefilledAgreementId] = useState<number | undefined>(undefined);
    const [prefilledPeriod, setPrefilledPeriod] = useState<{ from?: string; until?: string }>({});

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

    const handleCreateFromQuotation = (agreementId: number, periodFrom: string, periodUntil: string) => {
        setPrefilledAgreementId(agreementId);
        setPrefilledPeriod({ from: periodFrom || undefined, until: periodUntil || undefined });
        setQuotationPreviewOpen(false);
        setInvoiceCreateOpen(true);
    };

    return (
        <div className="space-y-6">
            <ContentHeader
                title="Customer Invoices (AR)"
                description={
                    <>
                        <span>Accounts Receivable</span> — Manage rental billing, consolidated cycles, advance base rent, and quotation previews.
                    </>
                }
                actions={
                    <>
                        <Button variant="secondary" onClick={() => setQuotationPreviewOpen(true)}>
                            Preview Quotation / Pro-Forma
                        </Button>
                        {canCustomerBill && (
                            <Button
                                variant="primary"
                                onClick={() => {
                                    setPrefilledAgreementId(undefined);
                                    setPrefilledPeriod({});
                                    setInvoiceCreateOpen(true);
                                }}
                            >
                                + Create Customer Invoice
                            </Button>
                        )}
                    </>
                }
            />

            <RentalBillingListView
                direction="outbound"
                summary={summary?.customer_ar}
                loadingSummary={loadingSummary}
                summaryError={summaryError}
                canBill={canCustomerBill}
                refreshKey={refreshKey}
                searchLabel="Search Invoices"
                searchPlaceholder="Invoice #, vehicle reg, agreement ref..."
                statusLabel="Invoice Status"
                onViewDocument={setSelectedDetailId}
                onPreviewClick={() => setQuotationPreviewOpen(true)}
                previewButtonLabel="Try Quotation Preview"
                onCreateClick={() => {
                    setPrefilledAgreementId(undefined);
                    setPrefilledPeriod({});
                    setInvoiceCreateOpen(true);
                }}
                createButtonLabel="+ Create Invoice"
                onDocumentsMutated={handleRefreshAll}
            />

            <RentalBillingDocumentDetailModal
                open={Boolean(selectedDetailId)}
                onClose={() => setSelectedDetailId(null)}
                documentId={selectedDetailId}
                onDocumentUpdated={handleRefreshAll}
            />

            <BillingCycleWizardModal
                open={invoiceCreateOpen}
                kind={AgreementKind.Customer}
                initialAgreementId={prefilledAgreementId}
                initialPeriodFrom={prefilledPeriod.from}
                initialPeriodUntil={prefilledPeriod.until}
                initialMode="cycle"
                allowModeToggle
                startWithCompleteInvoice
                onClose={() => {
                    setInvoiceCreateOpen(false);
                    setPrefilledAgreementId(undefined);
                    setPrefilledPeriod({});
                }}
                onInvoiceCreated={handleRefreshAll}
            />

            <RentalQuotationPreviewModal
                open={quotationPreviewOpen}
                onClose={() => setQuotationPreviewOpen(false)}
                initialAgreementId={prefilledAgreementId}
                onCreateInvoice={handleCreateFromQuotation}
            />
        </div>
    );
}

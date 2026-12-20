/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState, useEffect, useCallback } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { Button } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { Tabs } from '@/shared/components/Tabs';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { AgreementKind, agreementPermissions } from './agreements';
import { BILLING_PERMISSION } from './baseRentBillingApi';
import {
    getRentalBillingSummary,
    type RentalBillingSummary,
} from './rentalBillingApi';
import { RentalBillingListView } from './RentalBillingListView';
import { RentalBillingDocumentDetailModal } from './RentalBillingDocumentDetailModal';
import { BillingCycleWizardModal } from './BillingCycleWizardModal';
import { OwnerSettlementModal } from './OwnerSettlementModal';
import { RentalQuotationPreviewModal } from './RentalQuotationPreviewModal';
import { RentalOwnerBillPreviewModal } from './RentalOwnerBillPreviewModal';

export default function RentalInvoicesAndBillsPage() {
    const auth = useAuth();
    const canCustomerView = hasPermission(auth, agreementPermissions.customer.view);
    const canOwnerView = hasPermission(auth, agreementPermissions.owner.view);
    const canCustomerBill = hasPermission(auth, BILLING_PERMISSION[AgreementKind.Customer]);
    const canOwnerBill = hasPermission(auth, BILLING_PERMISSION[AgreementKind.Owner]);

    const [tab, setTab] = useState<'ar' | 'ap'>(() => (!canCustomerView && canOwnerView ? 'ap' : 'ar'));

    useEffect(() => {
        if (!canCustomerView && canOwnerView && tab === 'ar') {
            queueMicrotask(() => setTab('ap'));
        } else if (canCustomerView && !canOwnerView && tab === 'ap') {
            queueMicrotask(() => setTab('ar'));
        }
    }, [canCustomerView, canOwnerView, tab]);

    const [summary, setSummary] = useState<RentalBillingSummary | null>(null);
    const [loadingSummary, setLoadingSummary] = useState(false);
    const [summaryError, setSummaryError] = useState<ApiError | null>(null);
    const [refreshKey, setRefreshKey] = useState(0);

    // Modals
    const [selectedDetailId, setSelectedDetailId] = useState<number | null>(null);
    const [invoiceCreateOpen, setInvoiceCreateOpen] = useState(false);
    const [invoiceCreateMode, setInvoiceCreateMode] = useState<'cycle' | 'base'>('cycle');
    const [invoiceCreatePrefill, setInvoiceCreatePrefill] = useState<{ agreementId?: number; periodFrom?: string; periodUntil?: string }>({});
    const [ownerSettlementOpen, setOwnerSettlementOpen] = useState(false);
    const [settlePrefill, setSettlePrefill] = useState<{ agreementId?: number; startDate?: string; endDate?: string; whtRate?: string }>({});
    const [quotationPreviewOpen, setQuotationPreviewOpen] = useState(false);
    const [ownerBillPreviewOpen, setOwnerBillPreviewOpen] = useState(false);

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

    function handleTabSwitch(nextTab: 'ar' | 'ap') {
        if (nextTab === tab) return;
        setTab(nextTab);
    }

    function handleRefreshAll() {
        setRefreshKey(k => k + 1);
        void loadSummary();
    }

    return (
        <div className="space-y-6">
            <ContentHeader
                title="Invoices & Vehicle Owner Bills"
                description="Centralized financial billing cockpit for Customer Invoices (AR) and Vehicle Owner Payables (AP)."
                actions={
                    <>
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={handleRefreshAll}
                            title="Refresh register data"
                        >
                            Refresh
                        </Button>

                        {tab === 'ar' ? (
                            <>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => setQuotationPreviewOpen(true)}
                                    title="Preview Quotation Document"
                                >
                                    Quotation Preview
                                </Button>

                                {canCustomerBill && (
                                    <>
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            onClick={() => {
                                                setInvoiceCreateMode('base');
                                                setInvoiceCreatePrefill({});
                                                setInvoiceCreateOpen(true);
                                            }}
                                        >
                                            + Advance Base Rent
                                        </Button>

                                        <Button
                                            type="button"
                                            variant="primary"
                                            onClick={() => {
                                                setInvoiceCreateMode('cycle');
                                                setInvoiceCreatePrefill({});
                                                setInvoiceCreateOpen(true);
                                            }}
                                        >
                                            + Billing Cycle Invoice
                                        </Button>
                                    </>
                                )}
                            </>
                        ) : (
                            <>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => setOwnerBillPreviewOpen(true)}
                                    title="Preview Pro-Forma Settlement"
                                >
                                    Settlement Preview
                                </Button>

                                {canOwnerBill && (
                                    <Button
                                        type="button"
                                        variant="primary"
                                        onClick={() => {
                                            setSettlePrefill({});
                                            setOwnerSettlementOpen(true);
                                        }}
                                    >
                                        + Owner Settlement Bill
                                    </Button>
                                )}
                            </>
                        )}
                    </>
                }
            />

            {/* Direct Page Switcher */}
            <div className="flex items-center gap-4 border-b border-slate-200 pb-2 text-xs font-semibold text-slate-500">
                <span className="text-slate-400">Dedicated Views:</span>
                <Link
                    to="/vehicle-rental/customer-invoices"
                    className="font-semibold text-blue-600 hover:text-blue-800 hover:underline"
                >
                    Customer Invoices Page (AR) &rarr;
                </Link>
                <span className="text-slate-300">|</span>
                <Link
                    to="/vehicle-rental/owner-bills"
                    className="font-semibold text-blue-600 hover:text-blue-800 hover:underline"
                >
                    Vehicle Owner Bills Page (AP) &rarr;
                </Link>
            </div>

            {/* Navigation Tabs (AR vs AP) */}
            <Tabs
                tabs={[
                    ...(canCustomerView ? [{
                        id: 'ar' as const,
                        label: 'Customer Invoices (AR)',
                        badge: summary?.customer_ar ? (
                            <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${
                                summary.customer_ar.overdue_count > 0 ? 'bg-rose-100 text-rose-800' : 'bg-blue-100 text-blue-800'
                            }`}>
                                {summary.customer_ar.overdue_count > 0 ? `${summary.customer_ar.overdue_count} Overdue` : 'Active'}
                            </span>
                        ) : undefined,
                    }] : []),
                    ...(canOwnerView ? [{
                        id: 'ap' as const,
                        label: 'Vehicle Owner Bills (AP)',
                        badge: summary?.owner_ap ? (
                            <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${
                                summary.owner_ap.overdue_count > 0 ? 'bg-rose-100 text-rose-800' : 'bg-emerald-100 text-emerald-800'
                            }`}>
                                {summary.owner_ap.overdue_count > 0 ? `${summary.owner_ap.overdue_count} Overdue` : 'Active'}
                            </span>
                        ) : undefined,
                    }] : []),
                ]}
                active={tab}
                onChange={handleTabSwitch}
            />

            <RentalBillingListView
                direction={tab === 'ar' ? 'outbound' : 'inbound'}
                summary={tab === 'ar' ? summary?.customer_ar : summary?.owner_ap}
                loadingSummary={loadingSummary}
                summaryError={summaryError}
                canBill={tab === 'ar' ? canCustomerBill : canOwnerBill}
                refreshKey={refreshKey}
                onViewDocument={setSelectedDetailId}
                onPreviewClick={() => (tab === 'ar' ? setQuotationPreviewOpen(true) : setOwnerBillPreviewOpen(true))}
                previewButtonLabel={tab === 'ar' ? 'Try Quotation Preview' : 'Try Settlement Preview'}
                onCreateClick={() => {
                    if (tab === 'ar') {
                        setInvoiceCreateMode('cycle');
                        setInvoiceCreatePrefill({});
                        setInvoiceCreateOpen(true);
                    } else {
                        setSettlePrefill({});
                        setOwnerSettlementOpen(true);
                    }
                }}
                createButtonLabel={tab === 'ar' ? '+ New Cycle Invoice' : '+ New Owner Bill'}
                onDocumentsMutated={handleRefreshAll}
            />

            <RentalBillingDocumentDetailModal
                open={Boolean(selectedDetailId)}
                documentId={selectedDetailId}
                onClose={() => setSelectedDetailId(null)}
                onDocumentUpdated={handleRefreshAll}
            />

            <BillingCycleWizardModal
                open={invoiceCreateOpen}
                onClose={() => {
                    setInvoiceCreateOpen(false);
                    setInvoiceCreatePrefill({});
                }}
                kind={AgreementKind.Customer}
                initialMode={invoiceCreateMode}
                allowModeToggle
                initialAgreementId={invoiceCreatePrefill.agreementId}
                initialPeriodFrom={invoiceCreatePrefill.periodFrom}
                initialPeriodUntil={invoiceCreatePrefill.periodUntil}
                startWithCompleteInvoice
                onInvoiceCreated={handleRefreshAll}
            />

            <OwnerSettlementModal
                open={ownerSettlementOpen}
                onClose={() => {
                    setOwnerSettlementOpen(false);
                    setSettlePrefill({});
                }}
                ownerAgreementId={settlePrefill.agreementId}
                defaultStartDate={settlePrefill.startDate}
                defaultEndDate={settlePrefill.endDate}
                defaultWhtRate={settlePrefill.whtRate}
                onBillGenerated={handleRefreshAll}
            />

            <RentalQuotationPreviewModal
                open={quotationPreviewOpen}
                onClose={() => setQuotationPreviewOpen(false)}
                onCreateInvoice={(agreementId, periodFrom, periodUntil) => {
                    setInvoiceCreatePrefill({ agreementId, periodFrom, periodUntil });
                    setInvoiceCreateMode('cycle');
                    setQuotationPreviewOpen(false);
                    setInvoiceCreateOpen(true);
                }}
            />

            <RentalOwnerBillPreviewModal
                open={ownerBillPreviewOpen}
                onClose={() => setOwnerBillPreviewOpen(false)}
                onProceedToGenerateBill={(agreementId, startDate, endDate, whtRate) => {
                    setSettlePrefill({ agreementId, startDate, endDate, whtRate });
                    setOwnerBillPreviewOpen(false);
                    setOwnerSettlementOpen(true);
                }}
            />
        </div>
    );
}

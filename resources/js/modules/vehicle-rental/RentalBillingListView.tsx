/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useState, useEffect, useCallback, useRef } from 'react';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { LoadingState } from '@/shared/components/LoadingState';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Pagination } from '@/shared/components/Pagination';
import { Modal } from '@/shared/components/Modal';
import { Textarea } from '@/shared/components/Textarea';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { lookupApi } from '@/shared/api/lookupApi';
import type { NamedResource } from '@/shared/types/common';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { isPositiveDecimal } from '@/shared/utils/decimal';
import { RentalDocumentStatusBadge } from './RentalDocumentStatusBadge';
import { RentalBillingSummaryMoney } from './RentalBillingSummaryMoney';
import { rentalBalanceStatusOptions, rentalDocumentStatusOptions } from './rentalDocumentStatuses';
import {
    listRentalBillingDocuments,
    updateRentalBillingDocument,
    cancelRentalBillingDocument,
    type RentalBillingDocument,
    type RentalBillingSummarySide,
    type PaginatedBillingDocuments,
} from './rentalBillingApi';

const STATUS_OPTIONS = [{ value: '', label: 'All Statuses' }, ...rentalDocumentStatusOptions];
const BALANCE_STATUS_OPTIONS = [{ value: '', label: 'All Balances' }, ...rentalBalanceStatusOptions];

export interface RentalBillingListViewProps {
    direction: 'outbound' | 'inbound';
    summary?: RentalBillingSummarySide | null;
    loadingSummary?: boolean;
    summaryError?: ApiError | null;
    canBill: boolean;
    refreshKey?: number;
    searchLabel?: string;
    searchPlaceholder?: string;
    statusLabel?: string;
    emptyTitle?: string;
    emptyDescription?: string;
    onViewDocument: (documentId: number) => void;
    onPreviewClick?: () => void;
    previewButtonLabel?: string;
    onCreateClick?: () => void;
    createButtonLabel?: string;
    onDocumentsMutated?: () => void;
}

export function RentalBillingListView({
    direction,
    summary,
    loadingSummary = false,
    summaryError = null,
    canBill,
    refreshKey = 0,
    searchLabel = 'Search',
    searchPlaceholder,
    statusLabel = 'Document Status',
    emptyTitle,
    emptyDescription,
    onViewDocument,
    onPreviewClick,
    previewButtonLabel,
    onCreateClick,
    createButtonLabel,
    onDocumentsMutated,
}: RentalBillingListViewProps) {
    const isOutbound = direction === 'outbound';
    const summarySide = summary ?? undefined;
    const resolvedPlaceholder = searchPlaceholder ?? (isOutbound
        ? 'Invoice #, vehicle reg, agreement ref...'
        : 'Bill #, vehicle reg, agreement ref...');
    const resolvedEmptyTitle = emptyTitle ?? (isOutbound ? 'No customer invoices found' : 'No owner bills found');
    const resolvedEmptyDescription = emptyDescription ?? (isOutbound
        ? 'No customer invoices matched your filter criteria. Try a quotation preview or create a new customer invoice.'
        : 'No vehicle owner bills matched your filter criteria. Try a settlement preview or generate a new owner bill.');

    // List and Pagination
    const [paginated, setPaginated] = useState<PaginatedBillingDocuments>({
        data: [],
        meta: { current_page: 1, last_page: 1, per_page: 25, total: 0, from: null, to: null },
    });
    const [loadingList, setLoadingList] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);

    // Filters (debounced search + explicit submit without double-fetch)
    const [searchInput, setSearchInput] = useState('');
    const [appliedSearch, setAppliedSearch] = useState('');
    const [partyFilter, setPartyFilter] = useState<{ direction: 'outbound' | 'inbound'; party: NamedResource | null }>({
        direction,
        party: null,
    });
    const selectedParty = partyFilter.direction === direction ? partyFilter.party : null;
    const [statusFilter, setStatusFilter] = useState('');
    const [balanceFilter, setBalanceFilter] = useState('');
    const [dateFrom, setDateFrom] = useState('');
    const [dateTo, setDateTo] = useState('');
    const [pageState, setPageState] = useState<{ direction: 'outbound' | 'inbound'; page: number }>({
        direction,
        page: 1,
    });
    const page = pageState.direction === direction ? pageState.page : 1;
    const setPage = useCallback((nextPage: number) => {
        setPageState({ direction, page: nextPage });
    }, [direction]);
    const [localRefreshTick, setLocalRefreshTick] = useState(0);
    const searchTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);

    // Debounce search input
    useEffect(() => {
        if (searchInput === appliedSearch) return;
        if (searchTimerRef.current) clearTimeout(searchTimerRef.current);
        searchTimerRef.current = setTimeout(() => {
            setAppliedSearch(searchInput);
            setPage(1);
        }, 250);
        return () => {
            if (searchTimerRef.current) clearTimeout(searchTimerRef.current);
        };
    }, [searchInput, appliedSearch, setPage]);

    // Draft Editing
    const [editingDoc, setEditingDoc] = useState<RentalBillingDocument | null>(null);
    const [editDueDate, setEditDueDate] = useState('');
    const [editNotes, setEditNotes] = useState('');
    const [submittingEdit, setSubmittingEdit] = useState(false);
    const [editError, setEditError] = useState<ApiError | null>(null);

    // Draft Cancellation
    const [cancellingDoc, setCancellingDoc] = useState<RentalBillingDocument | null>(null);
    const [cancelReason, setCancelReason] = useState('');
    const [submittingCancel, setSubmittingCancel] = useState(false);
    const [cancelError, setCancelError] = useState<ApiError | null>(null);

    const loadDocuments = useCallback(async (signal?: AbortSignal) => {
        setLoadingList(true);
        setError(null);
        try {
            const data = await listRentalBillingDocuments(
                {
                    direction,
                    search: appliedSearch.trim() || undefined,
                    party_id: selectedParty?.id,
                    status: statusFilter || undefined,
                    balance_status: balanceFilter || undefined,
                    date_from: dateFrom || undefined,
                    date_to: dateTo || undefined,
                    page,
                    per_page: 25,
                },
                signal,
            );
            if (!signal?.aborted) {
                setPaginated(data);
            }
        } catch (err) {
            if (!signal?.aborted) {
                setError(toApiError(err));
            }
        } finally {
            if (!signal?.aborted) {
                setLoadingList(false);
            }
        }
    }, [direction, appliedSearch, selectedParty, statusFilter, balanceFilter, dateFrom, dateTo, page]);

    useEffect(() => {
        const controller = new AbortController();
        queueMicrotask(() => {
            if (!controller.signal.aborted) void loadDocuments(controller.signal);
        });
        return () => controller.abort();
    }, [loadDocuments, refreshKey, localRefreshTick]);

    const handleSearchSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        if (searchTimerRef.current) {
            clearTimeout(searchTimerRef.current);
            searchTimerRef.current = null;
        }
        if (appliedSearch !== searchInput || page !== 1) {
            setAppliedSearch(searchInput);
            setPage(1);
        } else {
            setLocalRefreshTick(t => t + 1);
        }
    };

    const handleResetFilters = () => {
        if (searchTimerRef.current) {
            clearTimeout(searchTimerRef.current);
            searchTimerRef.current = null;
        }
        setSearchInput('');
        setAppliedSearch('');
        setPartyFilter({ direction, party: null });
        setStatusFilter('');
        setBalanceFilter('');
        setDateFrom('');
        setDateTo('');
        setPage(1);
    };

    const handleOpenEdit = (doc: RentalBillingDocument) => {
        setEditingDoc(doc);
        setEditDueDate(doc.due_date || '');
        setEditNotes(doc.notes || '');
        setEditError(null);
    };

    const handleSaveEdit = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!editingDoc) return;
        setSubmittingEdit(true);
        setEditError(null);
        try {
            await updateRentalBillingDocument(editingDoc.id, {
                expected_version: editingDoc.row_version,
                due_date: editDueDate || null,
                notes: editNotes || null,
            });
            setEditingDoc(null);
            setLocalRefreshTick(t => t + 1);
            onDocumentsMutated?.();
        } catch (err) {
            setEditError(toApiError(err));
        } finally {
            setSubmittingEdit(false);
        }
    };

    const handleConfirmCancel = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!cancellingDoc) return;
        setSubmittingCancel(true);
        setCancelError(null);
        try {
            await cancelRentalBillingDocument(cancellingDoc.id, {
                expected_version: cancellingDoc.row_version,
                reason: cancelReason,
            });
            setCancellingDoc(null);
            setCancelReason('');
            setLocalRefreshTick(t => t + 1);
            onDocumentsMutated?.();
        } catch (err) {
            setCancelError(toApiError(err));
        } finally {
            setSubmittingCancel(false);
        }
    };

    const hasActiveFilters = Boolean(searchInput || appliedSearch || selectedParty || statusFilter || balanceFilter || dateFrom || dateTo);

    return (
        <div className="space-y-6">
            {summaryError && <ErrorAlert error={summaryError} inline />}

            {/* Unified 5-Card KPI Strip */}
            {isOutbound ? (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Total Invoiced (AR)</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-slate-900">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="total_invoiced" />}
                        </div>
                        <span className="mt-1 block text-xs text-slate-400">All posted customer charges</span>
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Total Collected</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-emerald-600">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="total_collected" />}
                        </div>
                        <span className="mt-1 block text-xs text-slate-400">Paid customer receipts</span>
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Outstanding Receivables</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-amber-600">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="total_outstanding" />}
                        </div>
                        <span className="mt-1 block text-xs text-slate-400">Receivable balance remaining</span>
                    </div>

                    <div className="rounded-xl border border-rose-200 bg-rose-50/50 p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-rose-700">Overdue Receivables</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-rose-700">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="overdue_amount" />}
                        </div>
                        <span className="mt-1 block text-xs text-rose-600">
                            {summary?.overdue_count ?? 0} invoice(s) past due date
                        </span>
                    </div>

                    <div className="rounded-xl border border-blue-200 bg-blue-50/50 p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-blue-700">Draft Invoices</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-blue-800">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="draft_amount" />}
                        </div>
                        <span className="mt-1 block text-xs text-blue-600">
                            {summary?.draft_count ?? 0} draft(s) pending review
                        </span>
                    </div>
                </div>
            ) : (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-5">
                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Owner Charges at Stated Rates</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-slate-900">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="total_gross_billed" />}
                        </div>
                        <span className="mt-1 block text-xs text-slate-400">Gross lessor lease earnings</span>
                    </div>

                    <div className="rounded-xl border border-amber-200 bg-amber-50/50 p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-amber-800">Withholding Tax</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-amber-700">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="total_wht_withheld" />}
                        </div>
                        <span className="mt-1 block text-xs text-amber-700">Statutory tax retained</span>
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Net Paid to Owners</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-emerald-600">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="total_net_paid" />}
                        </div>
                        <span className="mt-1 block text-xs text-slate-400">Realized lessor disbursements</span>
                    </div>

                    <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Outstanding Payables</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-purple-700">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="total_outstanding" />}
                        </div>
                        <span className="mt-1 block text-xs text-slate-400">
                            {summary?.overdue_count ?? 0} bill(s) overdue
                        </span>
                    </div>

                    <div className="rounded-xl border border-purple-200 bg-purple-50/50 p-4 shadow-sm">
                        <span className="text-xs font-semibold uppercase tracking-wider text-purple-700">Draft Owner Bills</span>
                        <div className="mt-2 text-xl font-extrabold font-mono text-purple-900">
                            {loadingSummary ? '...' : <RentalBillingSummaryMoney summary={summarySide} metric="draft_amount" />}
                        </div>
                        <span className="mt-1 block text-xs text-purple-700">
                            {summary?.draft_count ?? 0} draft(s) awaiting approval
                        </span>
                    </div>
                </div>
            )}

            {/* Unified Filter Bar */}
            <form onSubmit={handleSearchSubmit} className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm space-y-3">
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 md:grid-cols-6">
                    <div className="sm:col-span-2">
                        <Input
                            label={searchLabel}
                            placeholder={resolvedPlaceholder}
                            value={searchInput}
                            onChange={e => setSearchInput(e.target.value)}
                        />
                    </div>

                    <div className="sm:col-span-1">
                        <LookupSelect
                            key={direction}
                            label={isOutbound ? 'Customer' : 'Owner / Supplier'}
                            value={selectedParty}
                            onChange={val => {
                                setPartyFilter({ direction, party: val });
                                setPage(1);
                            }}
                            search={isOutbound ? lookupApi.customers : lookupApi.suppliers}
                            loadOnOpen
                            minSearchLength={0}
                            placeholder={isOutbound ? 'All Customers' : 'All Owners'}
                        />
                    </div>

                    <div>
                        <Select
                            label={statusLabel}
                            value={statusFilter}
                            onChange={e => {
                                setStatusFilter(e.target.value);
                                setPage(1);
                            }}
                            options={STATUS_OPTIONS}
                        />
                    </div>

                    <div>
                        <Select
                            label="Balance Status"
                            value={balanceFilter}
                            onChange={e => {
                                setBalanceFilter(e.target.value);
                                setPage(1);
                            }}
                            options={BALANCE_STATUS_OPTIONS}
                        />
                    </div>

                    <div className="flex items-end gap-2">
                        <Button type="submit" variant="primary" className="w-full">
                            Filter
                        </Button>
                        {hasActiveFilters && (
                            <Button type="button" variant="secondary" onClick={handleResetFilters}>
                                Reset
                            </Button>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-3 border-t border-slate-100 pt-3 text-xs text-slate-600">
                    <span className="font-semibold text-slate-700">Date Range:</span>
                    <div className="w-40">
                        <Input
                            type="date"
                            aria-label="From Date"
                            value={dateFrom}
                            max={dateTo || undefined}
                            onChange={e => {
                                const next = e.target.value;
                                setDateFrom(next);
                                if (dateTo && next && next > dateTo) {
                                    setDateTo(next);
                                }
                                setPage(1);
                            }}
                        />
                    </div>
                    <span className="text-slate-400">to</span>
                    <div className="w-40">
                        <Input
                            type="date"
                            aria-label="To Date"
                            value={dateTo}
                            min={dateFrom || undefined}
                            onChange={e => {
                                setDateTo(e.target.value);
                                setPage(1);
                            }}
                        />
                    </div>
                </div>
            </form>

            {error && <ErrorAlert error={error} inline />}

            {/* Unified Documents Table */}
            {loadingList ? (
                <LoadingState label={isOutbound ? 'Loading customer invoices...' : 'Loading vehicle owner bills...'} />
            ) : paginated.data.length === 0 ? (
                <div className="rounded-xl border border-dashed border-slate-300 bg-white p-12 text-center">
                    <h3 className="text-base font-semibold text-slate-900">{resolvedEmptyTitle}</h3>
                    <p className="mx-auto mt-1 max-w-md text-xs text-slate-500">{resolvedEmptyDescription}</p>
                    <div className="mt-4 flex justify-center gap-2">
                        {onPreviewClick && (
                            <Button variant="secondary" size="sm" onClick={onPreviewClick}>
                                {previewButtonLabel ?? (isOutbound ? 'Try Quotation Preview' : 'Try Settlement Preview')}
                            </Button>
                        )}
                        {canBill && onCreateClick && (
                            <Button variant="primary" size="sm" onClick={onCreateClick}>
                                {createButtonLabel ?? (isOutbound ? '+ Create Invoice' : '+ New Owner Bill')}
                            </Button>
                        )}
                    </div>
                </div>
            ) : (
                <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                    <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                        <thead className="bg-slate-50 font-semibold uppercase tracking-wider text-slate-700">
                            <tr>
                                <th scope="col" className="px-4 py-3">{isOutbound ? 'Invoice # / Date' : 'Bill # / Date'}</th>
                                <th scope="col" className="px-4 py-3">Due Date</th>
                                <th scope="col" className="px-4 py-3">{isOutbound ? 'Customer' : 'Owner / Lessor'}</th>
                                <th scope="col" className="px-4 py-3">Agreement &amp; Vehicle</th>
                                {!isOutbound && <th scope="col" className="px-4 py-3 text-right">Charges at Stated Rates</th>}
                                {!isOutbound && <th scope="col" className="px-4 py-3 text-right">Withholding</th>}
                                {!isOutbound && <th scope="col" className="px-4 py-3 text-right">Deductions</th>}
                                <th scope="col" className="px-4 py-3 text-right">{isOutbound ? 'Grand Total' : 'Net Payable'}</th>
                                <th scope="col" className="px-4 py-3 text-right">Paid</th>
                                <th scope="col" className="px-4 py-3 text-right">Balance Due</th>
                                <th scope="col" className="px-4 py-3">Status</th>
                                <th scope="col" className="px-4 py-3 text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 bg-white text-slate-800">
                            {paginated.data.map(doc => {
                                const isDraft = doc.status === 'draft';
                                const partyName = doc.party?.name || (isOutbound ? 'Customer' : 'Vehicle Owner');
                                const vehicleReg = doc.vehicle?.registration_number || (doc.vehicle ? 'Fleet Vehicle' : null);
                                const deductionsVal = doc.deductions_total ?? doc.discount_total ?? '0';

                                return (
                                    <tr
                                        key={doc.id}
                                        onClick={() => onViewDocument(doc.id)}
                                        className="cursor-pointer transition-colors hover:bg-slate-50/75"
                                    >
                                        <td className="px-4 py-3">
                                            <button
                                                type="button"
                                                onClick={e => {
                                                    e.stopPropagation();
                                                    onViewDocument(doc.id);
                                                }}
                                                className={`block text-left font-mono font-bold hover:underline ${
                                                    isOutbound ? 'text-blue-600 hover:text-blue-800' : 'text-purple-700 hover:text-purple-900'
                                                }`}
                                            >
                                                {doc.invoice_number}
                                            </button>
                                            <span className="block text-xs text-slate-400">
                                                {doc.invoice_date ? formatBusinessDate(doc.invoice_date) : '-'}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 whitespace-nowrap text-slate-600">
                                            {doc.due_date ? formatBusinessDate(doc.due_date) : '-'}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className="block font-semibold text-slate-900">{partyName}</span>
                                            {doc.party?.code && (
                                                <span className="block text-xs text-slate-400">Code: {doc.party.code}</span>
                                            )}
                                            {doc.party?.phone && (
                                                <span className="block text-xs text-slate-400">{doc.party.phone}</span>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className="block font-medium text-slate-700">
                                                {doc.agreement?.reference || '-'}
                                            </span>
                                            {vehicleReg && (
                                                <span className="block font-medium text-slate-600">{vehicleReg}</span>
                                            )}
                                            {doc.vehicle?.make_model && (
                                                <span className="block max-w-xs truncate text-[11px] text-slate-400">
                                                    {doc.vehicle.make_model}
                                                </span>
                                            )}
                                        </td>
                                        {!isOutbound && (
                                            <td className="px-4 py-3 text-right font-mono font-medium text-slate-700">
                                                <MoneyDisplay value={doc.gross_amount} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision />
                                            </td>
                                        )}
                                        {!isOutbound && (
                                            <td className="px-4 py-3 text-right font-mono font-medium text-rose-600">
                                                {isPositiveDecimal(doc.wht_amount || '0') ? (
                                                    <span>-<MoneyDisplay value={doc.wht_amount} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision /></span>
                                                ) : (
                                                    <span className="text-slate-400">0.00</span>
                                                )}
                                            </td>
                                        )}
                                        {!isOutbound && (
                                            <td className="px-4 py-3 text-right font-mono font-medium text-amber-700">
                                                {isPositiveDecimal(deductionsVal) ? (
                                                    <span>-<MoneyDisplay value={deductionsVal} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision /></span>
                                                ) : (
                                                    <span className="text-slate-400">0.00</span>
                                                )}
                                            </td>
                                        )}
                                        <td className={`px-4 py-3 text-right font-mono font-bold ${isOutbound ? 'text-slate-900' : 'text-emerald-700'}`}>
                                            <MoneyDisplay value={doc.grand_total} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision />
                                        </td>
                                        <td className="px-4 py-3 text-right font-mono font-medium text-emerald-600">
                                            <MoneyDisplay value={doc.paid_total} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision />
                                        </td>
                                        <td className="px-4 py-3 text-right font-mono">
                                            <span className={`font-semibold ${isPositiveDecimal(doc.balance_due) ? 'text-rose-600' : 'text-slate-500'}`}>
                                                <MoneyDisplay value={doc.balance_due} currency={doc.currency.code} decimalPlaces={doc.currency.decimal_places ?? undefined} preservePrecision />
                                            </span>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex flex-col items-start gap-1">
                                                <RentalDocumentStatusBadge {...doc} />
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-right" onClick={e => e.stopPropagation()}>
                                            <div className="flex items-center justify-end gap-1.5">
                                                <Button variant="secondary" size="sm" onClick={() => onViewDocument(doc.id)}>
                                                    View
                                                </Button>
                                                {isDraft && canBill && (
                                                    <>
                                                        <Button variant="secondary" size="sm" onClick={() => handleOpenEdit(doc)}>
                                                            Edit
                                                        </Button>
                                                        <Button
                                                            variant="danger"
                                                            size="sm"
                                                            onClick={() => {
                                                                setCancellingDoc(doc);
                                                                setCancelReason('');
                                                                setCancelError(null);
                                                            }}
                                                        >
                                                            Void
                                                        </Button>
                                                    </>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>

                    {paginated.meta.last_page > 1 && (
                        <div className="border-t border-slate-200 p-4">
                            <Pagination meta={paginated.meta} onPageChange={setPage} disabled={loadingList} />
                        </div>
                    )}
                </div>
            )}

            {/* Draft Edit Modal */}
            {editingDoc && (
                <Modal
                    open={Boolean(editingDoc)}
                    onClose={() => setEditingDoc(null)}
                    title={`Edit Draft ${isOutbound ? 'Invoice' : 'Bill'}: ${editingDoc.invoice_number}`}
                >
                    <form onSubmit={handleSaveEdit} className="space-y-4">
                        {editError && <ErrorAlert error={editError} />}
                        <Input
                            label="Due Date"
                            type="date"
                            min={editingDoc.invoice_date ?? undefined}
                            value={editDueDate}
                            onChange={e => setEditDueDate(e.target.value)}
                        />
                        <Textarea
                            label="Notes"
                            rows={3}
                            placeholder={isOutbound ? 'Enter internal or invoice notes...' : 'Enter internal or bill settlement notes...'}
                            value={editNotes}
                            onChange={e => setEditNotes(e.target.value)}
                        />
                        <div className="flex justify-end gap-2 border-t border-slate-100 pt-3">
                            <Button type="button" variant="secondary" onClick={() => setEditingDoc(null)} disabled={submittingEdit}>
                                Cancel
                            </Button>
                            <Button variant="primary" type="submit" loading={submittingEdit}>
                                Save Changes
                            </Button>
                        </div>
                    </form>
                </Modal>
            )}

            {/* Draft Void Modal */}
            {cancellingDoc && (
                <Modal
                    open={Boolean(cancellingDoc)}
                    onClose={() => setCancellingDoc(null)}
                    title={`Void Draft ${isOutbound ? 'Invoice' : 'Bill'}: ${cancellingDoc.invoice_number}`}
                >
                    <form onSubmit={handleConfirmCancel} className="space-y-4">
                        <p className="text-sm text-slate-600">
                            Are you sure you want to void draft {isOutbound ? 'invoice' : 'bill'}{' '}
                            <strong className="text-slate-900">{cancellingDoc.invoice_number}</strong>?{' '}
                            {isOutbound
                                ? 'Any associated billing cycle will be restored safely, allowing subsequent cycles to proceed.'
                                : 'Any associated owner billing cycles and expense allocations will be restored cleanly.'}
                        </p>

                        {cancelError && <ErrorAlert error={cancelError} />}

                        <Textarea
                            label="Audit Reason for Voiding"
                            rows={3}
                            placeholder={isOutbound ? 'Specify why this draft is being voided...' : 'Specify why this draft settlement is being voided...'}
                            value={cancelReason}
                            onChange={e => setCancelReason(e.target.value)}
                            required
                        />

                        <div className="flex justify-end gap-2 border-t border-slate-100 pt-3">
                            <Button type="button" variant="secondary" onClick={() => setCancellingDoc(null)} disabled={submittingCancel}>
                                Cancel
                            </Button>
                            <Button
                                variant="danger"
                                type="submit"
                                loading={submittingCancel}
                                disabled={cancelReason.trim().length < 5}
                            >
                                {isOutbound ? 'Confirm Void Invoice' : 'Confirm Void Bill'}
                            </Button>
                        </div>
                    </form>
                </Modal>
            )}
        </div>
    );
}

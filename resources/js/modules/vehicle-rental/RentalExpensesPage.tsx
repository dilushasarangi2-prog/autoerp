/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState } from 'react';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { Select } from '@/shared/components/Select';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { formatBusinessDate, businessDateInputValue } from '@/shared/utils/businessDate';
import { addDecimal, compareDecimalStrings, isDecimalString, isPositiveDecimal, subtractDecimal } from '@/shared/utils/decimal';
import { requestLookup } from '@/shared/api/lookupRequest';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams } from '@/shared/types/lookup';
import type { PaginationMeta } from '@/shared/types/pagination';
import {
    listRentalExpenses,
    transitionRentalExpense,
    billRentalExpenseAllocation,
    unlinkRentalExpenseAllocationInvoice,
    AllocationType,
    ExpenseStatus,
    EXPENSE_PERMISSION,
    type RentalExpense,
    type ExpenseAllocation,
} from './rentalExpenseApi';
import { searchCustomerAgreements, searchOwnerAgreements, getAgreement } from './agreementApi';
import { AgreementKind } from './agreements';
import { BILLING_PERMISSION } from './baseRentBillingApi';
import { DRIVER_EMPLOYEE_API } from './runningCharts';
import { RentalExpenseEditor } from './RentalExpenseEditor';

interface AllocationDraftRow {
    key: string;
    allocation_type: AllocationType;
    customerAgreement: NamedResource | null;
    ownerAgreement: NamedResource | null;
    employee: NamedResource | null;
    net_amount: string;
    tax_amount: string;
    markup_amount: string;
    withholding_amount: string;
}

const employees = (params: LookupLoadParams) => requestLookup<Record<string, unknown>>(DRIVER_EMPLOYEE_API, params)
    .then(result => ({ ...result, data: result.data.map(row => ({ id: Number(row.id), name: String(row.display_name ?? row.name ?? row.employee_number ?? ''), code: String(row.employee_number ?? row.code ?? '') })) }));

export default function RentalExpensesPage() {
    const auth = useAuth();
    const canManage = hasPermission(auth, EXPENSE_PERMISSION.manage);
    const canBillCustomer = canManage && hasPermission(auth, BILLING_PERMISSION[AgreementKind.Customer]);

    const [rows, setRows] = useState<RentalExpense[]>([]);
    const [meta, setMeta] = useState<PaginationMeta>();
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);

    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<RentalExpense | null>(null);
    const [selected, setSelected] = useState<RentalExpense | null>(null);
    const [actionLoading, setActionLoading] = useState(false);

    const [allocating, setAllocating] = useState(false);
    const [allocRows, setAllocRows] = useState<AllocationDraftRow[]>([]);
    const [search, setSearch] = useState('');
    const [query, setQuery] = useState('');

    const [billingAllocation, setBillingAllocation] = useState<ExpenseAllocation | null>(null);
    const [billingDate, setBillingDate] = useState(businessDateInputValue);
    const [billingDueDate, setBillingDueDate] = useState('');
    const [billingRate, setBillingRate] = useState('1.000000');
    const [isDebitNote, setIsDebitNote] = useState(true);
    const [billingLoading, setBillingLoading] = useState(false);

    useEffect(() => {
        const controller = new AbortController();
        const filters = query ? { search: query } : undefined;
        listRentalExpenses(page, controller.signal, filters)
            .then(result => {
                if (!controller.signal.aborted) {
                    setRows(result.data);
                    setMeta(result.meta);
                    setError(null);
                }
            })
            .catch(failure => {
                if (!controller.signal.aborted) {
                    setRows([]);
                    setMeta(undefined);
                    setError(toApiError(failure));
                }
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });
        return () => controller.abort();
    }, [page, revision, query]);

    function reload() {
        setCreating(false);
        setEditing(null);
        setBillingAllocation(null);
        setSelected(null);
        setAllocating(false);
        setAllocRows([]);
        setLoading(true);
        setRevision(v => v + 1);
    }

    async function handleTransition(expense: RentalExpense, next: ExpenseStatus, allocations?: Array<{
        allocation_type: string;
        net_amount: string;
        tax_amount?: string;
        markup_amount?: string;
        withholding_amount?: string;
        target_customer_agreement_id?: number | null;
        target_owner_agreement_id?: number | null;
        employee_id?: number | null;
    }>) {
        setActionLoading(true);
        setError(null);
        try {
            await transitionRentalExpense(expense.id, expense.row_version, next, allocations);
            reload();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setActionLoading(false);
        }
    }

    async function handleConfirmBilling(e: React.FormEvent) {
        e.preventDefault();
        if (!billingAllocation || !billingAllocation.target_customer_agreement) return;

        setBillingLoading(true);
        setError(null);
        try {
            const customerAg = await getAgreement(AgreementKind.Customer, billingAllocation.target_customer_agreement.id);
            await billRentalExpenseAllocation(billingAllocation.id, {
                expected_allocation_version: billingAllocation.row_version ?? 1,
                expected_agreement_version: customerAg.row_version,
                invoice_date: billingDate,
                due_date: billingDueDate || null,
                exchange_rate: billingRate || '1.000000',
                is_debit_note: isDebitNote,
            });
            setBillingAllocation(null);
            reload();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setBillingLoading(false);
        }
    }

    async function handleUnlinkInvoice(allocation: ExpenseAllocation) {
        setActionLoading(true);
        setError(null);
        try {
            await unlinkRentalExpenseAllocationInvoice(allocation.id, allocation.row_version ?? 1);
            reload();
        } catch (failure) {
            setError(toApiError(failure));
        } finally {
            setActionLoading(false);
        }
    }

    return (
        <div>
            <ContentHeader
                title="Rental Fleet Expenses"
                description="Record operational fleet costs (fuel, highway tolls, traffic fines, maintenance) and allocate them to customers or owner payable deductions."
                actions={
                    <>
                        <Button variant="secondary" onClick={reload} disabled={loading || actionLoading || creating || Boolean(editing)}>
                            Reload
                        </Button>
                        {canManage && (
                            <Button onClick={() => { setCreating(true); setSelected(null); }} disabled={loading || actionLoading || creating || Boolean(editing)}>
                                Record Expense
                            </Button>
                        )}
                    </>
                }
            />

            <ErrorAlert error={error} inline />

            {(creating || editing) && (
                <RentalExpenseEditor
                    key={editing?.id ?? 'new'}
                    expense={editing ?? undefined}
                    onSaved={reload}
                    onCancel={() => { setCreating(false); setEditing(null); }}
                />
            )}

            <form
                onSubmit={event => {
                    event.preventDefault();
                    setPage(1);
                    setQuery(search.trim());
                }}
                className="mt-4 flex flex-wrap items-center gap-2"
            >
                <div className="w-80">
                    <Input
                        name="search"
                        placeholder="Search by expense #, reference, or vehicle…"
                        value={search}
                        onChange={event => setSearch(event.target.value)}
                    />
                </div>
                <Button type="submit" variant="secondary" disabled={loading}>
                    Search
                </Button>
                {query && (
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() => {
                            setSearch('');
                            setQuery('');
                            setPage(1);
                        }}
                    >
                        Clear
                    </Button>
                )}
            </form>

            {loading ? (
                <LoadingState label="Loading rental fleet expenses…" />
            ) : (
                <div className="mt-5 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                    <table className="w-full text-left text-sm">
                        <caption className="sr-only">Rental fleet expenses list</caption>
                        <thead>
                            <tr className="border-b border-slate-200 bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500">
                            {['Expense #', 'Vehicle', 'Type / Paid By', 'Date', 'Gross Amount', 'Trip / Ref', 'Status', 'Actions'].map(label => (
                                    <th className="px-4 py-3" key={label}>{label}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {rows.map(row => (
                                <tr key={row.id} className="transition-colors hover:bg-blue-50/40">
                                    <td className="px-4 py-3 font-medium text-slate-900">{row.expense_number}</td>
                                    <td className="px-4 py-3 text-slate-700">{row.vehicle.label}</td>
                                    <td className="px-4 py-3 text-slate-600">
                                        <div>{row.expense_type_label}</div>
                                        {row.paid_by && row.paid_by !== 'company' && (
                                            <span className="inline-block rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium text-slate-700">
                                                Paid by: {row.paid_by_label ?? row.paid_by}
                                            </span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3 text-slate-600">{formatBusinessDate(row.expense_date)}</td>
                                    <td className="px-4 py-3 text-slate-900 font-medium">
                                        <MoneyDisplay value={row.gross_amount} currency={row.currency.code} />
                                    </td>
                                    <td className="px-4 py-3 text-slate-600">
                                        {row.running_chart && <div className="text-xs font-medium text-indigo-700">{row.running_chart.reference}</div>}
                                        <div>{row.reference_number ?? '—'}</div>
                                    </td>
                                    <td className="px-4 py-3">
                                        <StatusBadge status={row.status} />
                                    </td>
                                    <td className="px-4 py-3">
                                        <Button
                                            variant="secondary"
                                            disabled={actionLoading || creating || Boolean(editing)}
                                            onClick={() => { setSelected(selected?.id === row.id ? null : row); setAllocating(false); setBillingAllocation(null); }}
                                        >
                                            {selected?.id === row.id ? 'Close' : 'Review'}
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {rows.length === 0 && <p className="p-5 text-slate-500">No expenses recorded.</p>}
                </div>
            )}

            <Pagination meta={meta} disabled={loading || actionLoading} onPageChange={value => { setLoading(true); setPage(value); setSelected(null); }} />

            {selected && !editing && (
                <section className="mt-5 space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm" aria-label="Expense review">
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
                        <div>
                            <h2 className="text-xl font-semibold text-slate-900">{selected.expense_number} · {selected.expense_type_label} for {selected.vehicle.label}</h2>
                            <p className="text-xs text-slate-500">
                                Date: {formatBusinessDate(selected.expense_date)} · Paid By: {selected.paid_by_label ?? 'Company'}
                                {selected.running_chart ? ` · Chart: ${selected.running_chart.reference}` : ''}
                                {' · '}Net: <MoneyDisplay value={selected.net_amount} currency={selected.currency.code} /> · Tax: <MoneyDisplay value={selected.tax_amount} currency={selected.currency.code} />
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                            <StatusBadge status={selected.status} />
                            <Button variant="secondary" onClick={() => setSelected(null)}>Close</Button>
                        </div>
                    </div>

                    {selected.description && (
                        <p className="text-sm text-slate-700"><span className="font-semibold text-slate-900">Description:</span> {selected.description}</p>
                    )}

                    {selected.allocations && selected.allocations.length > 0 && (
                        <div className="space-y-2">
                            <h3 className="text-sm font-semibold text-slate-900">Expense Allocations</h3>
                            <p className="text-xs text-slate-600">
                                Confirmed customer recoveries, owner deductions, and owner reimbursements automatically consolidate into the agreement&apos;s next Billing Cycle Invoice or Owner Settlement Bill.
                            </p>
                            <div className="overflow-x-auto rounded-lg border border-slate-200">
                                <table className="w-full text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 bg-slate-50 font-semibold uppercase tracking-wider text-slate-500">
                                            {['#', 'Type', 'Party', 'Amount', 'Billing Status', 'Actions'].map(l => <th className="px-3 py-2" key={l}>{l}</th>)}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100">
                                        {selected.allocations.map(a => (
                                            <tr key={a.id} className="transition-colors hover:bg-blue-50/40">
                                                <td className="px-3 py-2">{a.sequence}</td>
                                                <td className="px-3 py-2 font-medium">{a.allocation_type_label}</td>
                                                <td className="px-3 py-2">
                                                    {a.target_customer_agreement
                                                        ? `${a.customer?.name ?? 'Customer'} (${a.target_customer_agreement.reference})`
                                                        : a.target_owner_agreement
                                                            ? `${a.supplier?.name ?? 'Owner'} (${a.target_owner_agreement.reference})`
                                                            : a.employee
                                                                ? a.employee.name
                                                                : (a.customer?.name ?? a.supplier?.name ?? 'Company Overhead')}
                                                </td>
                                                <td className="px-3 py-2 font-semibold text-slate-900">
                                                    <MoneyDisplay value={a.total_amount} currency={selected.currency.code} />
                                                    {a.markup_amount && isPositiveDecimal(a.markup_amount) && (
                                                        <div className="text-[10px] font-normal text-slate-500">+{a.markup_amount} markup</div>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {a.invoice ? (
                                                        <div className="flex items-center gap-1.5">
                                                            <span className="font-semibold text-blue-700">{a.invoice.invoice_number}</span>
                                                            <StatusBadge status={a.invoice.status} />
                                                        </div>
                                                    ) : a.allocation_type === 'customer_recovery' ? (
                                                        <span className="text-amber-700 font-medium">Queued for cycle invoice</span>
                                                    ) : a.allocation_type === 'owner_reimbursement' ? (
                                                        <span className="text-emerald-700 font-medium">Queued for owner reimbursement</span>
                                                    ) : a.allocation_type === 'owner_deduction' ? (
                                                        <span className="text-slate-600">Queued for settlement deduction</span>
                                                    ) : a.allocation_type === 'employee_reimbursement' ? (
                                                        <span className="text-slate-600">Employee reimbursement</span>
                                                    ) : (
                                                        <span className="text-slate-400">Overhead</span>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2">
                                                    {canBillCustomer && a.allocation_type === 'customer_recovery' && a.status === 'confirmed' && a.target_customer_agreement && !a.invoice && (
                                                        <details className="text-xs">
                                                            <summary className="cursor-pointer font-medium text-slate-600 hover:text-slate-900">
                                                                Advanced: Bill Separately
                                                            </summary>
                                                            <div className="mt-1.5">
                                                                <Button
                                                                    className="min-h-8 px-2.5 py-1 text-xs"
                                                                    variant="secondary"
                                                                    onClick={() => setBillingAllocation(a)}
                                                                    disabled={actionLoading || billingLoading}
                                                                >
                                                                    Bill Customer
                                                                </Button>
                                                            </div>
                                                        </details>
                                                    )}
                                                    {canBillCustomer && a.invoice && ['cancelled', 'void', 'reversed'].includes(a.invoice.status.toLowerCase()) && (
                                                        <Button
                                                            className="min-h-8 px-2.5 py-1 text-xs"
                                                            variant="secondary"
                                                            onClick={() => handleUnlinkInvoice(a)}
                                                            disabled={actionLoading}
                                                        >
                                                            Unlink
                                                        </Button>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    {billingAllocation && (
                        <form onSubmit={handleConfirmBilling} className="rounded-lg border border-indigo-200 bg-indigo-50/50 p-4 space-y-3">
                            <div className="flex items-center justify-between border-b border-indigo-100 pb-2">
                                <h4 className="text-sm font-semibold text-slate-900">
                                    Bill Customer Recovery: <MoneyDisplay value={billingAllocation.total_amount} currency={selected.currency.code} />
                                </h4>
                                <Button type="button" variant="ghost" onClick={() => setBillingAllocation(null)}>
                                    Cancel
                                </Button>
                            </div>
                            <p className="text-xs text-slate-600">
                                Create a draft for agreement {billingAllocation.target_customer_agreement?.reference}. Billing uses the allocated net amount and calculates customer tax using the invoice rules. The draft shows the final amounts before posting.
                            </p>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <Input
                                    label="Invoice Date"
                                    type="date"
                                    value={billingDate}
                                    onChange={e => setBillingDate(e.target.value)}
                                    required
                                />
                                <Input
                                    label="Due Date (Optional)"
                                    type="date"
                                    value={billingDueDate}
                                    onChange={e => setBillingDueDate(e.target.value)}
                                />
                                <Input
                                    label="Exchange Rate"
                                    type="text"
                                    value={billingRate}
                                    onChange={e => setBillingRate(e.target.value)}
                                    required
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <input
                                    type="checkbox"
                                    id="isDebitNote"
                                    checked={isDebitNote}
                                    onChange={e => setIsDebitNote(e.target.checked)}
                                    className="h-4 w-4 rounded border-slate-300 text-blue-600 focus:ring-blue-500"
                                />
                                <label htmlFor="isDebitNote" className="text-xs font-medium text-slate-700">
                                    Create a debit note draft instead of a sales invoice draft
                                </label>
                            </div>
                            <div className="flex justify-end gap-2 pt-2">
                                <Button type="button" variant="secondary" onClick={() => setBillingAllocation(null)} disabled={billingLoading}>
                                    Cancel
                                </Button>
                                <Button type="submit" variant="primary" loading={billingLoading}>
                                    Create Billing Draft
                                </Button>
                            </div>
                        </form>
                    )}

                    {canManage && (
                        <div className="flex flex-wrap gap-2 border-t border-slate-200 pt-4">
                            {selected.status === ExpenseStatus.Draft && (
                                <>
                                    <Button variant="secondary" onClick={() => setEditing(selected)} disabled={actionLoading}>Edit Draft</Button>
                                    <Button onClick={() => handleTransition(selected, ExpenseStatus.Submitted)} loading={actionLoading}>Submit for Approval</Button>
                                    <Button variant="danger" onClick={() => handleTransition(selected, ExpenseStatus.Reversed)} loading={actionLoading}>Cancel / Reverse</Button>
                                </>
                            )}
                            {selected.status === ExpenseStatus.Submitted && (
                                <>
                                    <Button variant="primary" onClick={() => handleTransition(selected, ExpenseStatus.Approved)} loading={actionLoading}>Approve</Button>
                                    <Button variant="secondary" onClick={() => handleTransition(selected, ExpenseStatus.Rejected)} loading={actionLoading}>Reject</Button>
                                    <Button variant="danger" onClick={() => handleTransition(selected, ExpenseStatus.Reversed)} loading={actionLoading}>Reverse</Button>
                                </>
                            )}
                            {selected.status === ExpenseStatus.Approved && !allocating && (
                                <>
                                    <Button
                                        variant="primary"
                                        onClick={() => {
                                            setAllocRows([{
                                                key: 'row-1',
                                                allocation_type: AllocationType.CustomerRecovery,
                                                customerAgreement: selected.customer_agreement
                                                    ? { id: selected.customer_agreement.id, name: selected.customer_agreement.reference }
                                                    : null,
                                                ownerAgreement: null,
                                                employee: selected.employee ?? null,
                                                net_amount: selected.net_amount,
                                                tax_amount: selected.tax_amount,
                                                markup_amount: '',
                                                withholding_amount: '',
                                            }]);
                                            setAllocating(true);
                                        }}
                                        disabled={actionLoading}
                                    >
                                        Allocate to Agreement
                                    </Button>
                                    <Button
                                        variant="secondary"
                                        onClick={() => handleTransition(selected, ExpenseStatus.Allocated, [
                                            { allocation_type: 'company_cost', net_amount: selected.net_amount, tax_amount: selected.tax_amount },
                                        ])}
                                        loading={actionLoading}
                                    >
                                        Absorb as Company Cost
                                    </Button>
                                    <Button variant="danger" onClick={() => handleTransition(selected, ExpenseStatus.Reversed)} loading={actionLoading}>Reverse</Button>
                                </>
                            )}
                            {selected.status === ExpenseStatus.Allocated && (
                                <Button variant="danger" onClick={() => handleTransition(selected, ExpenseStatus.Reversed)} loading={actionLoading}>Reverse Expense</Button>
                            )}
                            {selected.status === ExpenseStatus.Rejected && (
                                <Button variant="secondary" onClick={() => handleTransition(selected, ExpenseStatus.Draft)} loading={actionLoading}>Re-open as Draft</Button>
                            )}
                        </div>
                    )}

                    {allocating && selected.status === ExpenseStatus.Approved && (() => {
                        const isOwnerPaid = selected.paid_by === 'owner';
                        let costBasisSum = '0';
                        let reimbSum = '0';
                        let hasCostRow = false;
                        let hasReimbRow = false;
                        for (const r of allocRows) {
                            const net = isDecimalString(r.net_amount) ? r.net_amount.trim() : '0';
                            const tax = r.tax_amount.trim() && isDecimalString(r.tax_amount) ? r.tax_amount.trim() : '0';
                            const base = addDecimal(net, tax);
                            if (r.allocation_type === AllocationType.OwnerReimbursement || r.allocation_type === AllocationType.EmployeeReimbursement) {
                                hasReimbRow = true;
                                reimbSum = addDecimal(reimbSum, base);
                            } else {
                                hasCostRow = true;
                                costBasisSum = addDecimal(costBasisSum, base);
                            }
                        }
                        const grossMatches = (!hasCostRow || !hasReimbRow || isOwnerPaid || selected.paid_by === 'driver_employee')
                            && (!hasCostRow || compareDecimalStrings(costBasisSum, selected.gross_amount) === 0)
                            && (!hasReimbRow || compareDecimalStrings(reimbSum, selected.gross_amount) === 0);
                        const additiveCompanyMatches = !isOwnerPaid && hasCostRow && hasReimbRow
                            && compareDecimalStrings(addDecimal(costBasisSum, reimbSum), selected.gross_amount) === 0;
                        const allTargetsValid = allocRows.length > 0 && allocRows.every(r => {
                            if (!isPositiveDecimal(r.net_amount)) return false;
                            if (r.allocation_type === AllocationType.CustomerRecovery) return Boolean(r.customerAgreement);
                            if (r.allocation_type === AllocationType.OwnerDeduction || r.allocation_type === AllocationType.OwnerReimbursement) return Boolean(r.ownerAgreement);
                            if (r.allocation_type === AllocationType.EmployeeReimbursement) return Boolean(r.employee);
                            return true;
                        });
                        const canConfirm = allTargetsValid && (grossMatches || additiveCompanyMatches);

                        return (
                            <div className="mt-4 rounded-lg border border-blue-200 bg-blue-50/50 p-4 space-y-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <h3 className="text-sm font-semibold text-slate-900">
                                            Allocate Expense Split: <MoneyDisplay value={selected.gross_amount} currency={selected.currency.code} />
                                        </h3>
                                        <p className="text-xs text-slate-600">
                                            Split across Customer Recovery (bills Net + Markup with customer Tax Module rules; receipt input tax is not added on 0%-tax customer invoices), Owner Deduction, Owner Reimbursement, Company Cost, or Employee Reimbursement.
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap gap-1.5">
                                        {isOwnerPaid && (
                                            <Button
                                                type="button"
                                                variant="secondary"
                                                onClick={() => {
                                                    const linkedOwner = selected.vehicle_use?.owner_agreement
                                                        ? { id: selected.vehicle_use.owner_agreement.id, name: selected.vehicle_use.owner_agreement.reference }
                                                        : null;
                                                    const linkedCustomer = selected.customer_agreement
                                                        ? { id: selected.customer_agreement.id, name: selected.customer_agreement.reference }
                                                        : (selected.vehicle_use?.customer_agreement
                                                            ? { id: selected.vehicle_use.customer_agreement.id, name: selected.vehicle_use.customer_agreement.reference }
                                                            : null);
                                                    setAllocRows([
                                                        {
                                                            key: `row-${Date.now()}-1`,
                                                            allocation_type: AllocationType.OwnerReimbursement,
                                                            customerAgreement: null,
                                                            ownerAgreement: linkedOwner,
                                                            employee: null,
                                                            net_amount: selected.net_amount,
                                                            tax_amount: selected.tax_amount,
                                                            markup_amount: '',
                                                            withholding_amount: '',
                                                        },
                                                        {
                                                            key: `row-${Date.now()}-2`,
                                                            allocation_type: AllocationType.CustomerRecovery,
                                                            customerAgreement: linkedCustomer,
                                                            ownerAgreement: null,
                                                            employee: null,
                                                            net_amount: selected.net_amount,
                                                            tax_amount: selected.tax_amount,
                                                            markup_amount: '',
                                                            withholding_amount: '',
                                                        },
                                                    ]);
                                                }}
                                            >
                                                Pass-Through Preset (Owner + Customer)
                                            </Button>
                                        )}
                                        <Button
                                            type="button"
                                            variant="secondary"
                                            onClick={() => {
                                                const remainingNet = subtractDecimal(selected.net_amount, costBasisSum);
                                                setAllocRows(prev => [
                                                    ...prev,
                                                    {
                                                        key: `row-${Date.now()}-${prev.length + 1}`,
                                                        allocation_type: AllocationType.CompanyCost,
                                                        customerAgreement: null,
                                                        ownerAgreement: null,
                                                        employee: null,
                                                        net_amount: isPositiveDecimal(remainingNet) ? remainingNet : '0.00',
                                                        tax_amount: '0.00',
                                                        markup_amount: '',
                                                        withholding_amount: '',
                                                    },
                                                ]);
                                            }}
                                        >
                                            + Add Split Row
                                        </Button>
                                    </div>
                                </div>

                                <div className="space-y-3">
                                    {allocRows.map((row, idx) => (
                                        <div key={row.key} className="rounded-lg border border-slate-200 bg-white p-3 space-y-3">
                                            <div className="flex items-center justify-between">
                                                <span className="text-xs font-semibold text-slate-700">Split Row #{idx + 1}</span>
                                                {allocRows.length > 1 && (
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        onClick={() => setAllocRows(prev => prev.filter((_, i) => i !== idx))}
                                                    >
                                                        Remove
                                                    </Button>
                                                )}
                                            </div>
                                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                                <Select
                                                    label="Allocation Treatment"
                                                    value={row.allocation_type}
                                                    onChange={e => {
                                                        const nextType = e.target.value as AllocationType;
                                                        setAllocRows(prev => prev.map((item, i) => i === idx ? { ...item, allocation_type: nextType } : item));
                                                    }}
                                                    options={[
                                                        { value: AllocationType.CustomerRecovery, label: 'Customer Recovery (Billable)' },
                                                        { value: AllocationType.OwnerDeduction, label: 'Owner Payable Deduction' },
                                                        ...(isOwnerPaid ? [{ value: AllocationType.OwnerReimbursement, label: 'Owner Reimbursement (Pass-Through)' }] : []),
                                                        { value: AllocationType.CompanyCost, label: 'Company Cost' },
                                                        { value: AllocationType.EmployeeReimbursement, label: 'Employee Reimbursement' },
                                                    ]}
                                                />

                                                {row.allocation_type === AllocationType.CustomerRecovery && (
                                                    <LookupSelect
                                                        label="Target Customer Agreement"
                                                        value={row.customerAgreement}
                                                        onChange={val => setAllocRows(prev => prev.map((item, i) => i === idx ? { ...item, customerAgreement: val } : item))}
                                                        search={searchCustomerAgreements}
                                                        required
                                                        loadOnOpen
                                                        minSearchLength={0}
                                                    />
                                                )}

                                                {(row.allocation_type === AllocationType.OwnerDeduction || row.allocation_type === AllocationType.OwnerReimbursement) && (
                                                    <LookupSelect
                                                        label="Target Owner Agreement"
                                                        value={row.ownerAgreement}
                                                        onChange={val => setAllocRows(prev => prev.map((item, i) => i === idx ? { ...item, ownerAgreement: val } : item))}
                                                        search={searchOwnerAgreements}
                                                        required
                                                        loadOnOpen
                                                        minSearchLength={0}
                                                    />
                                                )}

                                                {row.allocation_type === AllocationType.EmployeeReimbursement && (
                                                    <LookupSelect
                                                        label="Target Employee"
                                                        value={row.employee}
                                                        onChange={val => setAllocRows(prev => prev.map((item, i) => i === idx ? { ...item, employee: val } : item))}
                                                        search={employees}
                                                        required
                                                        loadOnOpen
                                                        minSearchLength={0}
                                                    />
                                                )}

                                                <Input
                                                    label="Net Amount"
                                                    value={row.net_amount}
                                                    onChange={e => setAllocRows(prev => prev.map((item, i) => i === idx ? { ...item, net_amount: e.target.value } : item))}
                                                    inputMode="decimal"
                                                    required
                                                />
                                                <Input
                                                    label="Tax Amount"
                                                    value={row.tax_amount}
                                                    onChange={e => setAllocRows(prev => prev.map((item, i) => i === idx ? { ...item, tax_amount: e.target.value } : item))}
                                                    inputMode="decimal"
                                                />
                                                {row.allocation_type === AllocationType.CustomerRecovery && (
                                                    <Input
                                                        label="Markup Amount (Optional)"
                                                        value={row.markup_amount}
                                                        onChange={e => setAllocRows(prev => prev.map((item, i) => i === idx ? { ...item, markup_amount: e.target.value } : item))}
                                                        placeholder="0.00"
                                                        inputMode="decimal"
                                                    />
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                <div className="text-xs text-slate-700 flex flex-wrap gap-4">
                                    <span>Target Gross: <strong>{selected.currency.code} {selected.gross_amount}</strong></span>
                                    {hasCostRow && <span>Cost / Recovery Pool (Net + Tax): <strong>{costBasisSum}</strong></span>}
                                    {hasReimbRow && <span>Reimbursement Pool (Net + Tax): <strong>{reimbSum}</strong></span>}
                                </div>

                                <div className="flex gap-2 pt-2">
                                    <Button
                                        variant="primary"
                                        loading={actionLoading}
                                        disabled={!canConfirm}
                                        onClick={() => {
                                            const payload = allocRows.map(r => {
                                                const item: {
                                                    allocation_type: string;
                                                    net_amount: string;
                                                    tax_amount?: string;
                                                    markup_amount?: string;
                                                    withholding_amount?: string;
                                                    target_customer_agreement_id?: number | null;
                                                    target_owner_agreement_id?: number | null;
                                                    employee_id?: number | null;
                                                } = {
                                                    allocation_type: r.allocation_type,
                                                    net_amount: r.net_amount.trim(),
                                                    tax_amount: r.tax_amount.trim() || '0.00',
                                                };
                                                if (r.markup_amount.trim()) item.markup_amount = r.markup_amount.trim();
                                                if (r.withholding_amount.trim()) item.withholding_amount = r.withholding_amount.trim();
                                                if (r.allocation_type === AllocationType.CustomerRecovery && r.customerAgreement) {
                                                    item.target_customer_agreement_id = r.customerAgreement.id;
                                                }
                                                if ((r.allocation_type === AllocationType.OwnerDeduction || r.allocation_type === AllocationType.OwnerReimbursement) && r.ownerAgreement) {
                                                    item.target_owner_agreement_id = r.ownerAgreement.id;
                                                }
                                                if (r.allocation_type === AllocationType.EmployeeReimbursement && r.employee) {
                                                    item.employee_id = r.employee.id;
                                                }
                                                return item;
                                            });
                                            void handleTransition(selected, ExpenseStatus.Allocated, payload);
                                        }}
                                    >
                                        Confirm Allocation
                                    </Button>
                                    <Button variant="secondary" disabled={actionLoading} onClick={() => setAllocating(false)}>
                                        Cancel
                                    </Button>
                                </div>
                            </div>
                        );
                    })()}
                </section>
            )}
        </div>
    );
}

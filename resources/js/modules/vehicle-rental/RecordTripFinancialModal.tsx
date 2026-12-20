/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState } from 'react';
import { Modal } from '@/shared/components/Modal';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { endpoints } from '@/shared/api/endpoints';
import { requestLookup } from '@/shared/api/lookupRequest';
import { ApiError, toApiError } from '@/shared/api/apiError';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { addDecimal, isDecimalString, isPositiveDecimal, percentageOfDecimal, roundDecimal, subtractDecimal } from '@/shared/utils/decimal';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { ADJUSTMENT_CATEGORIES, type AdjustmentPartyScope } from './agreements';
import {
    createAgreementAdjustment,
    createAgreementAdjustmentPair,
} from './agreementApi';
import {
    AllocationType,
    createRentalExpense,
    ExpensePaidBy,
    ExpenseStatus,
    ExpenseType,
    transitionRentalExpense,
} from './rentalExpenseApi';
import { DRIVER_EMPLOYEE_API, RunningChartEntryType } from './runningCharts';

interface Props {
    open: boolean;
    onClose: () => void;
    onSaved: () => void;
    chartId: number;
    chartReference: string;
    entryType: RunningChartEntryType;
    vehicleUseId?: number | null;
    vehicleId?: number | null;
    driverEmployeeId?: number | null;
    customerAgreementId?: number | null;
    customerAgreementReference?: string | null;
    ownerAgreementId?: number | null;
    ownerAgreementReference?: string | null;
    defaultCurrency?: NamedResource | null;
    defaultDate?: string | null;
    incidentId?: number | null;
}

type RecordMode = 'adjustment' | 'expense';

const currencies = (params: LookupLoadParams) => requestLookup<NamedResource>(endpoints.currencies, params);
const employees = (params: LookupLoadParams) => requestLookup<Record<string, unknown>>(DRIVER_EMPLOYEE_API, params)
    .then(result => ({
        ...result,
        data: result.data.map(row => ({
            id: Number(row.id),
            name: String(row.display_name ?? row.name ?? row.employee_number ?? ''),
            code: String(row.employee_number ?? row.code ?? ''),
        })),
    }));

export function RecordTripFinancialModal({
    open,
    onClose,
    onSaved,
    chartId,
    chartReference,
    entryType,
    vehicleUseId,
    vehicleId,
    driverEmployeeId,
    customerAgreementId,
    customerAgreementReference,
    ownerAgreementId,
    ownerAgreementReference,
    defaultCurrency,
    defaultDate,
    incidentId,
}: Props) {
    const canCustomer = entryType !== RunningChartEntryType.Owner && Boolean(customerAgreementId);
    const canOwner = entryType !== RunningChartEntryType.Customer && Boolean(ownerAgreementId);
    const canBoth = entryType === RunningChartEntryType.Combined && Boolean(customerAgreementId) && Boolean(ownerAgreementId);

    const initialScope: AdjustmentPartyScope = canCustomer ? 'customer' : canOwner ? 'owner' : 'customer';
    const initialDate = defaultDate ? defaultDate.slice(0, 10) : businessDateInputValue();

    const [mode, setMode] = useState<RecordMode>('adjustment');
    const [partyScope, setPartyScope] = useState<AdjustmentPartyScope>(initialScope);
    const [businessDate, setBusinessDate] = useState(initialDate);

    // Adjustment fields (Customer / Owner / Shared single)
    const [adjustmentType, setAdjustmentType] = useState<'credit_note' | 'debit_note'>('debit_note');
    const [category, setCategory] = useState('toll_pass');
    const [amount, setAmount] = useState('');
    const [reason, setReason] = useState('');

    // Owner side fields when party_scope === 'both'
    const [ownerAdjustmentType, setOwnerAdjustmentType] = useState<'credit_note' | 'debit_note'>('credit_note');
    const [ownerCategory, setOwnerCategory] = useState('toll_pass');
    const [ownerAmount, setOwnerAmount] = useState('');
    const [ownerReason, setOwnerReason] = useState('');

    // Expense fields
    const [expenseType, setExpenseType] = useState<ExpenseType>(ExpenseType.Toll);
    const [paidBy, setPaidBy] = useState<ExpensePaidBy>(canOwner ? ExpensePaidBy.Owner : ExpensePaidBy.Company);
    const [currency, setCurrency] = useState<NamedResource | null>(defaultCurrency ?? null);
    const [netAmount, setNetAmount] = useState('');
    const [taxAmount, setTaxAmount] = useState('0.00');
    const [markupAmount, setMarkupAmount] = useState('0.00');
    const [receiptRef, setReceiptRef] = useState('');
    const [description, setDescription] = useState('');
    const [employee, setEmployee] = useState<NamedResource | null>(null);
    const [allocateImmediately, setAllocateImmediately] = useState(true);
    const [bothExpenseSplitMode, setBothExpenseSplitMode] = useState<'pass_through' | 'recovery_and_deduction'>('pass_through');

    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);

    const activeScope: AdjustmentPartyScope = partyScope === 'both' && !canBoth
        ? (canCustomer ? 'customer' : 'owner')
        : partyScope === 'customer' && !canCustomer
            ? 'owner'
            : partyScope === 'owner' && !canOwner
                ? 'customer'
                : partyScope;

    async function handleSave() {
        setError(null);
        setSaving(true);
        try {
            if (mode === 'adjustment') {
                if (activeScope === 'both') {
                    if (!isPositiveDecimal(amount) || !isPositiveDecimal(ownerAmount)) {
                        throw new ApiError('Enter positive amounts for both Customer and Owner sides.', 422, 'VALIDATION_FAILED', 'validation');
                    }
                    await createAgreementAdjustmentPair({
                        party_scope: 'both',
                        customer_agreement_id: customerAgreementId,
                        owner_agreement_id: ownerAgreementId,
                        running_chart_id: chartId,
                        vehicle_use_id: vehicleUseId ?? undefined,
                        vehicle_id: vehicleId ?? undefined,
                        driver_employee_id: driverEmployeeId ?? undefined,
                        incident_id: incidentId ?? undefined,
                        business_date: businessDate || undefined,
                        customer: {
                            adjustment_type: adjustmentType,
                            category,
                            amount: amount.trim(),
                            reason: reason.trim(),
                        },
                        owner: {
                            adjustment_type: ownerAdjustmentType,
                            category: ownerCategory,
                            amount: ownerAmount.trim(),
                            reason: (ownerReason.trim() || reason.trim()),
                        },
                    });
                } else {
                    if (!isPositiveDecimal(amount)) {
                        throw new ApiError('Enter a positive adjustment amount.', 422, 'VALIDATION_FAILED', 'validation');
                    }
                    await createAgreementAdjustment({
                        party_scope: activeScope,
                        customer_agreement_id: activeScope === 'customer' ? customerAgreementId : undefined,
                        owner_agreement_id: activeScope === 'owner' ? ownerAgreementId : undefined,
                        running_chart_id: chartId,
                        vehicle_use_id: vehicleUseId ?? undefined,
                        vehicle_id: vehicleId ?? undefined,
                        driver_employee_id: driverEmployeeId ?? undefined,
                        incident_id: incidentId ?? undefined,
                        business_date: businessDate || undefined,
                        adjustment_type: adjustmentType,
                        category,
                        amount: amount.trim(),
                        reason: reason.trim(),
                    });
                }
            } else {
                if (!vehicleId || !currency) {
                    throw new ApiError('Vehicle and Currency are required to record a trip expense.', 422, 'VALIDATION_FAILED', 'validation');
                }
                if (!isPositiveDecimal(netAmount) || (taxAmount.trim() && !isDecimalString(taxAmount))) {
                    throw new ApiError('Enter valid expense net and tax amounts.', 422, 'VALIDATION_FAILED', 'validation');
                }
                const gross = addDecimal(netAmount.trim(), taxAmount.trim() || '0');
                const created = await createRentalExpense({
                    vehicle_id: vehicleId,
                    vehicle_use_id: vehicleUseId ?? null,
                    running_chart_id: chartId,
                    customer_agreement_id: canCustomer ? customerAgreementId : null,
                    employee_id: paidBy === ExpensePaidBy.DriverEmployee ? (employee?.id ?? driverEmployeeId ?? null) : null,
                    expense_type: expenseType,
                    paid_by: paidBy,
                    expense_date: businessDate,
                    currency_id: currency.id,
                    net_amount: netAmount.trim(),
                    tax_amount: taxAmount.trim() || '0.00',
                    reference_number: receiptRef.trim() || null,
                    description: description.trim() || null,
                });

                if (allocateImmediately) {
                    const submitted = await transitionRentalExpense(created.id, created.row_version, ExpenseStatus.Submitted);
                    const approved = await transitionRentalExpense(submitted.id, submitted.row_version, ExpenseStatus.Approved);
                    const markup = markupAmount.trim() && isDecimalString(markupAmount) ? markupAmount.trim() : '0.00';

                    const allocations: Parameters<typeof transitionRentalExpense>[3] = [];
                    if (activeScope === 'customer' && customerAgreementId) {
                        allocations.push({
                            allocation_type: AllocationType.CustomerRecovery,
                            target_customer_agreement_id: customerAgreementId,
                            target_vehicle_use_id: vehicleUseId ?? null,
                            net_amount: netAmount.trim(),
                            tax_amount: taxAmount.trim() || '0.00',
                            markup_amount: markup,
                        });
                    } else if (activeScope === 'owner' && ownerAgreementId) {
                        allocations.push({
                            allocation_type: paidBy === ExpensePaidBy.Owner ? AllocationType.OwnerReimbursement : AllocationType.OwnerDeduction,
                            target_owner_agreement_id: ownerAgreementId,
                            target_vehicle_use_id: vehicleUseId ?? null,
                            net_amount: netAmount.trim(),
                            tax_amount: taxAmount.trim() || '0.00',
                        });
                    } else if (activeScope === 'both' && customerAgreementId && ownerAgreementId) {
                        if (bothExpenseSplitMode === 'pass_through' && paidBy === ExpensePaidBy.Owner) {
                            allocations.push(
                                {
                                    allocation_type: AllocationType.OwnerReimbursement,
                                    target_owner_agreement_id: ownerAgreementId,
                                    target_vehicle_use_id: vehicleUseId ?? null,
                                    net_amount: netAmount.trim(),
                                    tax_amount: taxAmount.trim() || '0.00',
                                },
                                {
                                    allocation_type: AllocationType.CustomerRecovery,
                                    target_customer_agreement_id: customerAgreementId,
                                    target_vehicle_use_id: vehicleUseId ?? null,
                                    net_amount: netAmount.trim(),
                                    tax_amount: taxAmount.trim() || '0.00',
                                    markup_amount: markup,
                                },
                            );
                        } else {
                            // 50 / 50 split default if recovery_and_deduction, or Company paid
                            const half = roundDecimal(percentageOfDecimal(gross, '50'), 2);
                            const remainder = roundDecimal(subtractDecimal(gross, half), 6);
                            allocations.push(
                                {
                                    allocation_type: AllocationType.CustomerRecovery,
                                    target_customer_agreement_id: customerAgreementId,
                                    target_vehicle_use_id: vehicleUseId ?? null,
                                    net_amount: half,
                                    tax_amount: '0.00',
                                    markup_amount: markup,
                                },
                                {
                                    allocation_type: AllocationType.OwnerDeduction,
                                    target_owner_agreement_id: ownerAgreementId,
                                    target_vehicle_use_id: vehicleUseId ?? null,
                                    net_amount: remainder,
                                    tax_amount: '0.00',
                                },
                            );
                        }
                    }

                    if (allocations.length > 0) {
                        await transitionRentalExpense(approved.id, approved.row_version, ExpenseStatus.Allocated, allocations);
                    }
                }
            }
            onSaved();
            onClose();
        } catch (err) {
            setError(toApiError(err));
        } finally {
            setSaving(false);
        }
    }

    return (
        <Modal
            open={open}
            onClose={onClose}
            title={`Record Trip Adjustment / Expense · ${chartReference}`}
            wide
        >
            <div className="space-y-4">
                <ErrorAlert error={error} inline />

                <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">
                    <div>
                        <span className="font-semibold">Chart:</span> {chartReference} ({entryType})
                        {customerAgreementReference && <span className="ml-2">· Customer: {customerAgreementReference}</span>}
                        {ownerAgreementReference && <span className="ml-2">· Owner: {ownerAgreementReference}</span>}
                    </div>
                    <div className="flex gap-1.5">
                        <Button
                            type="button"
                            variant={mode === 'adjustment' ? 'primary' : 'secondary'}
                            onClick={() => setMode('adjustment')}
                        >
                            Adjustment (Credit / Debit)
                        </Button>
                        <Button
                            type="button"
                            variant={mode === 'expense' ? 'primary' : 'secondary'}
                            onClick={() => setMode('expense')}
                        >
                            Receipted Expense
                        </Button>
                    </div>
                </div>

                <div>
                    <label className="block text-sm font-medium text-slate-700 mb-1.5">Applies To</label>
                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                        <button
                            type="button"
                            disabled={!canCustomer}
                            onClick={() => setPartyScope('customer')}
                            className={`rounded-lg border px-3 py-2 text-left text-xs transition ${
                                activeScope === 'customer'
                                    ? 'border-blue-600 bg-blue-50 text-blue-900 font-semibold'
                                    : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 disabled:opacity-50 disabled:cursor-not-allowed'
                            }`}
                        >
                            <div>Customer Only</div>
                            <div className="text-[11px] font-normal text-slate-500">Customer cycle invoice</div>
                        </button>
                        <button
                            type="button"
                            disabled={!canOwner}
                            onClick={() => setPartyScope('owner')}
                            className={`rounded-lg border px-3 py-2 text-left text-xs transition ${
                                activeScope === 'owner'
                                    ? 'border-purple-600 bg-purple-50 text-purple-900 font-semibold'
                                    : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 disabled:opacity-50 disabled:cursor-not-allowed'
                            }`}
                        >
                            <div>Owner Only</div>
                            <div className="text-[11px] font-normal text-slate-500">Owner settlement bill</div>
                        </button>
                        <button
                            type="button"
                            disabled={!canBoth}
                            onClick={() => setPartyScope('both')}
                            className={`rounded-lg border px-3 py-2 text-left text-xs transition ${
                                activeScope === 'both'
                                    ? 'border-indigo-600 bg-indigo-50 text-indigo-900 font-semibold'
                                    : 'border-slate-200 bg-white text-slate-700 hover:bg-slate-50 disabled:opacity-50 disabled:cursor-not-allowed'
                            }`}
                        >
                            <div>Both Customer & Owner</div>
                            <div className="text-[11px] font-normal text-slate-500">Combined chart only</div>
                        </button>
                    </div>
                    {!canBoth && (
                        <p className="mt-1 text-xs text-slate-500">
                            {entryType === RunningChartEntryType.Customer && 'Owner side disabled: this chart is Customer-specific.'}
                            {entryType === RunningChartEntryType.Owner && 'Customer side disabled: this chart is Owner-specific.'}
                            {entryType === RunningChartEntryType.Combined && (!customerAgreementId || !ownerAgreementId) && 'Requires both Customer and Owner agreements on the Vehicle Use.'}
                        </p>
                    )}
                </div>

                {mode === 'adjustment' ? (
                    <div className="space-y-4">
                        <Input
                            label="Business Date"
                            type="date"
                            value={businessDate}
                            onChange={e => setBusinessDate(e.target.value)}
                        />

                        {activeScope === 'both' ? (
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div className="space-y-3 rounded-lg border border-blue-200 bg-blue-50/40 p-3">
                                    <div className="text-xs font-semibold text-blue-900 uppercase">Customer Side</div>
                                    <Select
                                        label="Adjustment Type"
                                        value={adjustmentType}
                                        onChange={e => setAdjustmentType(e.target.value as 'credit_note' | 'debit_note')}
                                        options={[
                                            { value: 'debit_note', label: 'Addition / Debit Note (+ Receivable)' },
                                            { value: 'credit_note', label: 'Deduction / Credit Note (- Receivable)' },
                                        ]}
                                    />
                                    <Select
                                        label="Category"
                                        value={category}
                                        onChange={e => setCategory(e.target.value)}
                                        options={ADJUSTMENT_CATEGORIES}
                                    />
                                    <Input label="Customer Amount" value={amount} onChange={e => setAmount(e.target.value)} placeholder="0.00" inputMode="decimal" required />
                                    <Textarea label="Customer Reason" value={reason} onChange={e => setReason(e.target.value)} rows={2} required />
                                </div>
                                <div className="space-y-3 rounded-lg border border-purple-200 bg-purple-50/40 p-3">
                                    <div className="text-xs font-semibold text-purple-900 uppercase">Owner Side</div>
                                    <Select
                                        label="Adjustment Type"
                                        value={ownerAdjustmentType}
                                        onChange={e => setOwnerAdjustmentType(e.target.value as 'credit_note' | 'debit_note')}
                                        options={[
                                            { value: 'debit_note', label: 'Addition / Debit Note (+ Payable)' },
                                            { value: 'credit_note', label: 'Deduction / Credit Note (- Payable)' },
                                        ]}
                                    />
                                    <Select
                                        label="Category"
                                        value={ownerCategory}
                                        onChange={e => setOwnerCategory(e.target.value)}
                                        options={ADJUSTMENT_CATEGORIES}
                                    />
                                    <Input label="Owner Amount" value={ownerAmount} onChange={e => setOwnerAmount(e.target.value)} placeholder="0.00" inputMode="decimal" required />
                                    <Textarea label="Owner Reason (defaults to Customer Reason)" value={ownerReason} onChange={e => setOwnerReason(e.target.value)} rows={2} />
                                </div>
                            </div>
                        ) : (
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <Select
                                    label="Adjustment Type"
                                    value={adjustmentType}
                                    onChange={e => setAdjustmentType(e.target.value as 'credit_note' | 'debit_note')}
                                    options={activeScope === 'owner'
                                        ? [
                                            { value: 'credit_note', label: 'Deduction / Credit Note (- Payable)' },
                                            { value: 'debit_note', label: 'Addition / Debit Note (+ Payable)' },
                                        ]
                                        : [
                                            { value: 'debit_note', label: 'Addition / Debit Note (+ Receivable)' },
                                            { value: 'credit_note', label: 'Deduction / Credit Note (- Receivable)' },
                                        ]}
                                />
                                <Select
                                    label="Category"
                                    value={category}
                                    onChange={e => setCategory(e.target.value)}
                                    options={ADJUSTMENT_CATEGORIES}
                                />
                                <Input label="Amount" value={amount} onChange={e => setAmount(e.target.value)} placeholder="0.00" inputMode="decimal" required />
                                <div className="sm:col-span-2">
                                    <Textarea label="Reason / Justification" value={reason} onChange={e => setReason(e.target.value)} rows={2} required />
                                </div>
                            </div>
                        )}
                    </div>
                ) : (
                    <div className="space-y-3">
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <Select
                                label="Expense Type"
                                value={expenseType}
                                onChange={e => setExpenseType(e.target.value as ExpenseType)}
                                options={[
                                    { value: ExpenseType.Toll, label: 'Toll Fee' },
                                    { value: ExpenseType.Parking, label: 'Parking Fee' },
                                    { value: ExpenseType.Fuel, label: 'Fuel' },
                                    { value: ExpenseType.Cleaning, label: 'Cleaning / Detailing' },
                                    { value: ExpenseType.Maintenance, label: 'Maintenance / Repair' },
                                    { value: ExpenseType.Fine, label: 'Traffic Fine' },
                                    { value: ExpenseType.Other, label: 'Other Expense' },
                                ]}
                            />
                            <Select
                                label="Paid By"
                                value={paidBy}
                                onChange={e => setPaidBy(e.target.value as ExpensePaidBy)}
                                options={[
                                    { value: ExpensePaidBy.Company, label: 'Company' },
                                    { value: ExpensePaidBy.Owner, label: 'Vehicle Owner' },
                                    { value: ExpensePaidBy.DriverEmployee, label: 'Driver / Employee' },
                                ]}
                            />
                            <Input label="Expense Date" type="date" value={businessDate} onChange={e => setBusinessDate(e.target.value)} required />
                            <LookupSelect label="Currency" value={currency} onChange={setCurrency} search={currencies} required loadOnOpen minSearchLength={0} />
                            <Input label="Net Amount" value={netAmount} onChange={e => setNetAmount(e.target.value)} placeholder="0.00" inputMode="decimal" required />
                            <Input label="Receipt Input Tax" value={taxAmount} onChange={e => setTaxAmount(e.target.value)} placeholder="0.00" inputMode="decimal" />
                            {(activeScope === 'customer' || activeScope === 'both') && (
                                <Input label="Customer Recovery Markup (Optional)" value={markupAmount} onChange={e => setMarkupAmount(e.target.value)} placeholder="0.00" inputMode="decimal" />
                            )}
                            <Input label="Receipt / Bill Reference" value={receiptRef} onChange={e => setReceiptRef(e.target.value)} placeholder="e.g. TOLL-991" />
                        </div>
                        {(activeScope === 'customer' || activeScope === 'both') && (
                            <p className="text-[11px] text-slate-600">
                                Customer recoveries bill <strong>Net Amount + Markup</strong> and then apply the customer&apos;s configured Invoice Tax rules; receipt input tax is not added separately on 0%-tax customer invoices.
                            </p>
                        )}

                        {paidBy === ExpensePaidBy.DriverEmployee && (
                            <LookupSelect label="Employee (Optional if linked to chart driver)" value={employee} onChange={setEmployee} search={employees} loadOnOpen minSearchLength={0} />
                        )}

                        {activeScope === 'both' && paidBy === ExpensePaidBy.Owner && (
                            <Select
                                label="Dual Allocation Pattern"
                                value={bothExpenseSplitMode}
                                onChange={e => setBothExpenseSplitMode(e.target.value as 'pass_through' | 'recovery_and_deduction')}
                                options={[
                                    { value: 'pass_through', label: 'Pass-through: Reimburse Owner (100%) & Recover from Customer (100% + markup)' },
                                    { value: 'recovery_and_deduction', label: 'Cost Split (50% Customer Recovery / 50% Owner Deduction)' },
                                ]}
                            />
                        )}

                        <Textarea label="Description" value={description} onChange={e => setDescription(e.target.value)} rows={2} />

                        <label className="flex items-center gap-2 text-xs text-slate-700">
                            <input
                                type="checkbox"
                                checked={allocateImmediately}
                                onChange={e => setAllocateImmediately(e.target.checked)}
                                className="rounded border-slate-300"
                            />
                            Submit, approve, and allocate immediately for cycle/settlement billing
                        </label>
                    </div>
                )}

                <div className="flex justify-end gap-2 border-t border-slate-200 pt-3">
                    <Button type="button" variant="secondary" disabled={saving} onClick={onClose}>
                        Cancel
                    </Button>
                    <Button type="button" loading={saving} onClick={() => void handleSave()}>
                        {mode === 'adjustment' ? 'Save Adjustment' : 'Save Expense'}
                    </Button>
                </div>
            </div>
        </Modal>
    );
}

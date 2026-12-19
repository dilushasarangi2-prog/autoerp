/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useCallback, useState, type FormEvent } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { useDebounce } from '@/shared/hooks/useDebounce';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { formatBusinessDate, formatBusinessDateTime } from '@/shared/utils/businessDate';
import { subtractDecimal, sumDecimals } from '@/shared/utils/decimal';
import { formatMoney } from '@/shared/utils/formatMoney';
import { getApitRemittanceEmployees, getApitRemittanceHistory, matchApitRemittance, removeApitRemittance, searchApitRemittancePayments } from '../payrollApi';
import type { ApitRemittanceEmployee, ApitRemittanceRecord, PayRun, TerminalBenefitFinanceCandidate } from '../payrollTypes';

type Allocation = ApitRemittanceEmployee & { amount: string };
const positive = (amount: string) => !amount.startsWith('-') && subtractDecimal(amount, '0') !== '0.000000';
const money = (amount: string) => formatMoney(amount, 'LKR', Math.max(2, (amount.split('.')[1] ?? '').replace(/0+$/, '').length));
const employeeLabel = ({ employee, payslip_number }: Pick<ApitRemittanceEmployee, 'employee' | 'payslip_number'>) =>
    employee ? `${employee.display_name} (${employee.employee_number})` : payslip_number;

export function ApitRemittanceDialog({ run, canMatch, canRemove, onClose, onChanged }: {
    run: PayRun;
    canMatch: boolean;
    canRemove: boolean;
    onClose: () => void;
    onChanged: (version: number) => void;
}) {
    const [view, setView] = useState<'match' | 'history'>(canMatch ? 'match' : 'history');
    const [search, setSearch] = useState('');
    const query = useDebounce(search.trim(), 250);
    const [employeePage, setEmployeePage] = useState(1);
    const [historyPage, setHistoryPage] = useState(1);
    const [debit, setDebit] = useState<TerminalBenefitFinanceCandidate | null>(null);
    const [creditId, setCreditId] = useState<number | null>(null);
    const [reference, setReference] = useState('');
    const [allocations, setAllocations] = useState<Allocation[]>([]);
    const [removal, setRemoval] = useState<ApitRemittanceRecord | null>(null);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [notice, setNotice] = useState('');

    const employees = useApi((signal) => getApitRemittanceEmployees(run.id, query, employeePage, signal), [run.id, query, employeePage], view === 'match');
    const history = useApi((signal) => getApitRemittanceHistory(run.id, historyPage, signal), [run.id, historyPage], view === 'history');
    const searchPayments = useCallback((params: LookupLoadParams) => searchApitRemittancePayments(run.id, params), [run.id]);
    const credits = debit?.funding_lines.filter(({ available }) => positive(available)) ?? [];
    const credit = credits.find(({ id }) => id === creditId);
    const total = sumDecimals(allocations.map(({ amount }) => amount));
    const overBudget = debit !== null && credit !== undefined
        && [debit.available, credit.available].some((available) => subtractDecimal(available, total).startsWith('-'));
    const validAllocations = allocations.length > 0 && allocations.every(({ amount, outstanding }) =>
        /^[0-9]{1,14}(?:\.[0-9]{1,6})?$/.test(amount) && positive(amount) && !subtractDecimal(outstanding, amount).startsWith('-'));

    function show(next: 'match' | 'history') {
        setView(next);
        setRemoval(null);
        setError(null);
    }

    function refresh() {
        setDebit(null);
        setCreditId(null);
        setAllocations([]);
        setRemoval(null);
        setError(null);
        employees.reload();
        history.reload();
    }

    async function match(event: FormEvent) {
        event.preventDefault();
        if (!employees.data || !debit || !credit || !reference.trim() || !validAllocations || overBudget) return;
        setBusy(true);
        setError(null);
        try {
            const { row_version: version } = await matchApitRemittance(run.id, {
                expected_version: employees.data.row_version,
                liability_line_id: debit.id,
                funding_line_id: credit.id,
                reference: reference.trim(),
                allocations: allocations.map(({ id, amount }) => ({ payslip_id: id, amount })),
            });
            refresh();
            setReference('');
            setHistoryPage(1);
            show('history');
            setNotice('APIT payment matched.');
            onChanged(version);
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    async function remove(event: FormEvent) {
        event.preventDefault();
        if (!history.data || !removal || !reason.trim()) return;
        setBusy(true);
        setError(null);
        try {
            const { row_version: version } = await removeApitRemittance(run.id, removal.id, history.data.row_version, reason.trim());
            refresh();
            setNotice('APIT payment match removed.');
            onChanged(version);
        } catch (failure: unknown) {
            setError(toApiError(failure));
        } finally {
            setBusy(false);
        }
    }

    const load = view === 'match' ? employees : history;
    return (
        <Modal title={`APIT remittances for ${run.pay_run_number}`} open wide onClose={onClose} closeDisabled={busy}>
            <div className="space-y-4">
                {canMatch && <div className="flex flex-wrap gap-2" role="group" aria-label="Remittance view">
                    <Button variant={view === 'match' ? 'primary' : 'secondary'} aria-pressed={view === 'match'} disabled={busy} onClick={() => show('match')}>Match payment</Button>
                    <Button variant={view === 'history' ? 'primary' : 'secondary'} aria-pressed={view === 'history'} disabled={busy} onClick={() => show('history')}>Match history</Button>
                </div>}
                {notice && <p role="status" className="text-sm text-slate-700">{notice}</p>}
                {(error || load.error) && <div className="space-y-2">
                    <ErrorAlert error={error ?? load.error} title="APIT remittance" inline showToast={false} />
                    {(error?.status === 409 || fieldError(error, 'amount') || load.error)
                        && <Button variant="secondary" size="sm" onClick={refresh}>Refresh remittances</Button>}
                </div>}
                {view === 'match' ? (
                    <form aria-label="Match APIT payment" onSubmit={match}>
                        <fieldset disabled={busy} className="min-w-0 space-y-4">
                            <legend className="sr-only">APIT payment evidence</legend>
                            <GenericLookupSelect label="Posted Finance debit" required value={debit} search={searchPayments}
                                placeholder="Search journal number or reference" error={fieldError(error, 'liability_line_id')}
                                formatLabel={(line) => `${line.journal_number} · Debit line ${line.line_number} · ${formatBusinessDate(line.journal_date)} · ${money(line.available)} available`}
                                onChange={(line) => {
                                    if (line && (!positive(line.available) || !line.funding_lines.some(({ available }) => positive(available)))) return false;
                                    const availableCredits = line?.funding_lines.filter(({ available }) => positive(available)) ?? [];
                                    setDebit(line);
                                    setCreditId(availableCredits.length === 1 ? availableCredits[0].id : null);
                                }} />
                            {credits.length > 1 && <Select label="Funding credit" value={creditId ?? ''} placeholder="Choose credit" required
                                options={credits.map((line) => ({ value: line.id, label: `Line ${line.line_number} · ${line.account.name} · ${money(line.available)} available` }))}
                                onChange={(event) => setCreditId(event.target.value ? Number(event.target.value) : null)} error={fieldError(error, 'funding_line_id')} />}
                            {credit && credits.length === 1 && <p className="break-words text-sm text-slate-700">
                                Funding credit line {credit.line_number} · {credit.account.name} · {money(credit.available)} available
                            </p>}
                            <Input label="IRD payment reference" value={reference} maxLength={120} required
                                hint="Use the reference from the receipt for this APIT payment."
                                error={fieldError(error, 'reference')} onChange={(event) => setReference(event.target.value)} />
                            <section aria-label="Employee withholding" className="space-y-2">
                                <Input label="Find a payslip by employee name or number" type="search" value={search}
                                    onChange={(event) => { setSearch(event.target.value); setEmployeePage(1); }} />
                                {employees.loading && <p role="status" className="text-sm text-slate-700">Loading withholding…</p>}
                                {employees.data?.data.length === 0 && <p className="text-sm text-slate-700">No payslips with APIT found.</p>}
                                {employees.data && <ul className="divide-y divide-slate-200">
                                    {employees.data.data.map((slip) => (
                                        <li key={slip.id} className="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                                            <div className="min-w-0 break-words">
                                                <p className="font-medium">{employeeLabel(slip)}</p>
                                                <p className="text-slate-700">{slip.payslip_number} · {money(slip.remitted)} matched · {money(slip.outstanding)} outstanding</p>
                                            </div>
                                            <Button type="button" variant="secondary" size="sm"
                                                aria-label={`Add allocation for ${employeeLabel(slip)}`}
                                                disabled={!positive(slip.outstanding) || allocations.some(({ id }) => id === slip.id) || allocations.length >= 100}
                                                onClick={() => setAllocations([...allocations, { ...slip, amount: slip.outstanding }])}>Add allocation</Button>
                                        </li>
                                    ))}
                                </ul>}
                                <Pagination meta={employees.data?.meta} onPageChange={setEmployeePage} />
                            </section>
                            {allocations.length > 0 && <section aria-label="Selected allocations" className="space-y-2 rounded-lg border border-slate-200 p-3">
                                <h3 className="font-semibold">Selected allocations</h3>
                                {allocations.map((item, index) => <div key={item.id} className="flex flex-wrap items-center gap-2">
                                    <Input label={`Amount for ${employeeLabel(item)} (LKR)`} value={item.amount} inputMode="decimal"
                                        required pattern="[0-9]{1,14}([.][0-9]{1,6})?"
                                        hint={`${money(item.outstanding)} outstanding`} error={fieldError(error, `allocations.${index}.amount`)}
                                        onChange={(event) => setAllocations(allocations.map((entry) =>
                                            entry.id === item.id ? { ...entry, amount: event.target.value } : entry))} />
                                    <Button type="button" variant="secondary" size="sm" aria-label={`Remove allocation for ${employeeLabel(item)}`}
                                        onClick={() => setAllocations(allocations.filter(({ id }) => id !== item.id))}>Remove allocation</Button>
                                </div>)}
                                <p role="status" className="text-sm font-medium">Total {money(total)}</p>
                                {overBudget && <p className="text-sm text-rose-700">Reduce the allocations to the available debit and funding credit.</p>}
                            </section>}
                            <Button type="submit" loading={busy} disabled={!debit || !credit || !validAllocations || overBudget || error?.status === 409}>
                                Save APIT matches
                            </Button>
                        </fieldset>
                    </form>
                ) : (
                    <section aria-label="APIT match history" className="space-y-3">
                        {history.loading && <p role="status" className="text-sm text-slate-700">Loading match history…</p>}
                        {history.data?.data.length === 0 && <p className="text-sm text-slate-700">No APIT matches recorded for this run.</p>}
                        <ul className="divide-y divide-slate-200">
                            {history.data?.data.map((entry) => (
                                <li key={entry.id} className="space-y-1 break-words py-2 text-sm text-slate-700">
                                    <p className="font-medium text-slate-900">{employeeLabel(entry.payslip)} · {money(entry.amount)}</p>
                                    <p>{entry.journal.journal_number} · {entry.reference} · Remitted {formatBusinessDate(entry.remittance_date)}</p>
                                    <p>{entry.removal_of_id ? 'Match removed' : entry.removal_exists ? 'Original match since removed' : 'Matched'}{entry.actor && ` by ${entry.actor.first_name} ${entry.actor.last_name}`} · {formatBusinessDateTime(entry.created_at)}</p>
                                    {entry.removal_reason && <p>{entry.removal_reason}</p>}
                                    {canRemove && !entry.removal_exists && !entry.removal_of_id && (
                                        removal?.id === entry.id
                                            ? <form aria-label="Remove APIT payment match" onSubmit={remove} className="space-y-2 rounded-lg bg-slate-50 p-3">
                                                <Textarea label="Reason for removing this match" required value={reason} maxLength={1000}
                                                    onChange={(event) => setReason(event.target.value)} error={fieldError(error, 'reason')} />
                                                <div className="flex flex-wrap gap-2">
                                                    <Button type="button" variant="secondary" size="sm" disabled={busy} onClick={() => setRemoval(null)}>Cancel</Button>
                                                    <Button type="submit" size="sm" loading={busy} disabled={error?.status === 409}>Confirm removal</Button>
                                                </div>
                                            </form>
                                            : <Button variant="secondary" size="sm" disabled={busy} onClick={() => { setRemoval(entry); setReason(''); setError(null); }}>Remove match</Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                        <Pagination meta={history.data?.meta} onPageChange={setHistoryPage} />
                    </section>
                )}
            </div>
        </Modal>
    );
}

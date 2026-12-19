import type { ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import type { ApitExternalOpeningPayment } from '../payrollTypes';

const fields: Record<Exclude<keyof ApitExternalOpeningPayment, 'payout_date'>, string> = {
    taxable_cash: 'Taxable cash',
    taxable_non_cash: 'Taxable non-cash benefits',
    tax_on_tax: 'APIT paid by employer',
    excluded_benefits: 'Exempt or excluded income',
    employee_withholding: 'APIT deducted from employee',
};

export type ExternalPaymentDraft = ApitExternalOpeningPayment & { key: number };

export const emptyExternalPayment = (key: number): ExternalPaymentDraft => ({
    key, payout_date: '', taxable_cash: '0', taxable_non_cash: '0', tax_on_tax: '0', excluded_benefits: '0', employee_withholding: '0',
});

export function ApitExternalOpeningFields({ payments, reference, start, through, error, onReference, onChange, onAdd, source = 'opening_review' }: {
    payments: ExternalPaymentDraft[];
    reference: string;
    start: string;
    through: string;
    error?: ApiError;
    onReference: (reference: string) => void;
    onChange: (payments: ExternalPaymentDraft[]) => void;
    onAdd: () => void;
    source?: 'opening_review' | 'external_register';
}) {
    const independent = source === 'external_register';
    const payouts = source + '.payments';
    return <div className="space-y-3">
        <p className="text-slate-700">{independent
            ? 'Use this employer’s regular LKR payroll register. Enter one row per external payout date and record the employment classification dates above.'
            : 'Enter one row per payout date from this employer’s earlier LKR payroll register. Add reviewed employment classification dates covering these payouts.'}</p>
        <Input label={independent ? 'External payroll register reference' : 'Earlier payroll register reference'} required maxLength={150} value={reference}
            error={error?.fields[source + '.evidence_reference']?.[0]} onChange={(event) => onReference(event.target.value)} />
        {error?.fields[payouts]?.[0] && <p className="text-rose-700">{error.fields[payouts][0]}</p>}
        {payments.map((payment, index) => {
            const errorPath = payouts + '.' + index;
            const update = (field: keyof ApitExternalOpeningPayment, value: string) =>
                onChange(payments.map((entry) => entry.key === payment.key ? { ...entry, [field]: value } : entry));
            return <fieldset key={payment.key} className="min-w-0 space-y-3 rounded-lg border border-slate-200 p-3">
                <legend className="px-1 font-medium">{independent ? 'External payout' : 'Earlier payout'} {index + 1}</legend>
                <div className="grid min-w-0 gap-2 sm:grid-cols-2">
                    <Input label="Payout date" type="date" min={start} max={through} required value={payment.payout_date}
                        error={error?.fields[errorPath + '.payout_date']?.[0]} onChange={(event) => update('payout_date', event.target.value)} />
                    {(Object.keys(fields) as (keyof typeof fields)[]).map((field) =>
                        <Input key={field} label={fields[field]} required inputMode="decimal" pattern={'[0-9]{1,14}(\\.[0-9]{1,6})?'} value={payment[field]}
                            error={error?.fields[errorPath + '.' + field]?.[0]} onChange={(event) => update(field, event.target.value)} />)}
                </div>
                {payments.length > 1 && <Button size="sm" variant="secondary" type="button" aria-label={'Remove payout ' + (index + 1)}
                    onClick={() => onChange(payments.filter((entry) => entry.key !== payment.key))}>Remove payout</Button>}
            </fieldset>;
        })}
        <Button size="sm" variant="secondary" type="button" disabled={payments.length >= 366} onClick={onAdd}>{independent ? 'Add external payout' : 'Add earlier payout'}</Button>
    </div>;
}

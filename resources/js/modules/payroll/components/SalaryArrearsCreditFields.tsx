/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useId, useRef } from 'react';
import { fieldError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import type { SalaryArrearsPeriodInput } from '../payrollTypes';

export type SalaryArrearsPeriod = SalaryArrearsPeriodInput & { key: number };

const amounts = {
    arrears: 'Arrears amount (LKR)',
    taxable_pay: 'Taxable pay before arrears (LKR)',
    tax_withheld: 'Tax already deducted (LKR)',
    recomputed_tax: 'Recomputed tax including arrears (LKR)',
} as const;

const dates = {
    start_date: 'Period start',
    end_date: 'Period end',
} as const;

const worksheet = 'lump_sum.arrears_credit';

export function SalaryArrearsCreditFields({ reference, periods, error, onReference, onPeriods }: {
    reference: string;
    periods: SalaryArrearsPeriod[];
    error: ApiError | null;
    onReference: (value: string) => void;
    onPeriods: (value: SalaryArrearsPeriod[]) => void;
}) {
    const id = useId();
    const addButton = useRef<HTMLButtonElement>(null);

    function update(key: number, name: keyof SalaryArrearsPeriodInput, value: string) {
        onPeriods(periods.map((period) => period.key === key ? { ...period, [name]: value } : period));
    }

    function addPeriod() {
        const key = (periods.at(-1)?.key ?? 0) + 1;
        onPeriods([...periods, {
            key, start_date: '', end_date: '', arrears: '',
            taxable_pay: '', tax_withheld: '', recomputed_tax: '',
        }]);
        requestAnimationFrame(() => document.getElementById(`${id}-${key}-start_date`)?.focus());
    }

    return (
        <fieldset className="min-w-0 space-y-3 rounded-lg border border-slate-200 p-3 sm:col-span-3">
            <legend className="px-1 text-sm font-semibold text-slate-900">Salary arrears evidence</legend>
            <p className="text-sm text-slate-700">Use the approved entitlement and reviewed IRD worksheet for this employment. Include earlier assessment periods only.</p>
            <Input label="Entitlement and worksheet reference" value={reference} onChange={(event) => onReference(event.target.value)}
                required maxLength={200} error={fieldError(error, `${worksheet}.worksheet_reference`)} />
            {fieldError(error, worksheet) && <p className="text-sm text-rose-700">{fieldError(error, worksheet)}</p>}
            {fieldError(error, `${worksheet}.prior_periods`) && <p className="text-sm text-rose-700">{fieldError(error, `${worksheet}.prior_periods`)}</p>}
            {periods.map((period, index) => (
                <fieldset key={period.key} className="min-w-0 space-y-3 border-t border-slate-200 pt-2">
                    <legend className="pr-2 text-sm font-medium text-slate-900">Prior period {index + 1}</legend>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {(Object.keys(dates) as (keyof typeof dates)[]).map((name) => (
                            <Input key={name} id={`${id}-${period.key}-${name}`} label={dates[name]} type="date" required value={period[name]}
                                min={name === 'end_date' && period.start_date ? period.start_date : undefined}
                                error={fieldError(error, `${worksheet}.prior_periods.${index}.${name}`)}
                                onChange={(event) => update(period.key, name, event.target.value)} />
                        ))}
                        {(Object.keys(amounts) as (keyof typeof amounts)[]).map((name) => (
                            <Input key={name} label={amounts[name]} type="number" required min={name === 'arrears' ? '0.000001' : '0'} step="0.000001" value={period[name]}
                                error={fieldError(error, `${worksheet}.prior_periods.${index}.${name}`)}
                                onChange={(event) => update(period.key, name, event.target.value)} />
                        ))}
                    </div>
                    {periods.length > 1 && <Button type="button" variant="secondary" size="sm"
                        aria-label={`Remove period ${index + 1}`}
                        onClick={() => {
                            onPeriods(periods.filter(({ key }) => key !== period.key));
                            requestAnimationFrame(() => addButton.current?.focus());
                        }}>Remove period</Button>}
                </fieldset>
            ))}
            {periods.length < 50 && <Button ref={addButton} type="button" variant="secondary" size="sm" onClick={addPeriod}>Add prior period</Button>}
        </fieldset>
    );
}

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useMemo } from 'react';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { businessTimeOffsets, businessTimeZone } from '@/shared/utils/businessDate';

export function clockTimeOnly(value: string): string {
    return value.replace(/[+-]\d{2}:\d{2}$/, '');
}

export function AttendanceClockInput({ date, label, value, onChange, required, step }: {
    date: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    required?: boolean;
    step?: number;
}) {
    const clockTime = clockTimeOnly(value);
    const timeZone = businessTimeZone();
    const offsets = useMemo(() => businessTimeOffsets(`${date}T${clockTime}`, timeZone), [date, clockTime, timeZone]);

    return (
        <div className="space-y-2">
            <Input label={label} type="time" value={clockTime} step={step} required={required}
                onChange={(event) => onChange(event.target.value)} />
            {offsets.length > 1 && (
                <Select
                    label={`${label} UTC offset`}
                    hint="This clock time occurs twice. Choose the offset from the source record."
                    placeholder="Choose an occurrence"
                    options={offsets.map((offset) => ({ value: offset, label: `UTC${offset}` }))}
                    required
                    value={value.slice(clockTime.length)}
                    onChange={(event) => onChange(clockTime + event.target.value)}
                />
            )}
        </div>
    );
}

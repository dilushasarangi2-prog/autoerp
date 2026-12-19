/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useCallback, useMemo } from 'react';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { searchEmployees } from '../hrApi';
import type { EmployeeIdentity } from '../hrTypes';
import type { LookupLoader, LookupLoadParams } from '@/shared/types/lookup';

export function EmployeeLookupSelect({ value, onChange, excludeId, error, selfOnly = false, label = 'Employee', loadEmployees, loadOnOpen = selfOnly }: {
    value: EmployeeIdentity | null;
    onChange: (value: EmployeeIdentity | null) => void;
    excludeId?: number | null;
    error?: string;
    selfOnly?: boolean;
    label?: string;
    loadEmployees?: LookupLoader<EmployeeIdentity & { name: string }>;
    loadOnOpen?: boolean;
}) {
    const search = useCallback((params: LookupLoadParams) => searchEmployees(params, selfOnly ? 'self' : 'active'), [selfOnly]);
    const selected = useMemo(() => value ? { ...value, name: value.display_name } : null, [value]);

    return (
        <GenericLookupSelect
            label={label}
            value={selected}
            onChange={onChange}
            search={loadEmployees ?? search}
            excludeId={excludeId}
            loadOnOpen={loadOnOpen}
            minSearchLength={loadOnOpen ? 0 : undefined}
            formatLabel={(employee) => `${employee.employee_number} ${employee.display_name}`}
            error={error}
        />
    );
}

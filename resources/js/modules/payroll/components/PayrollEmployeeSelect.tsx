/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { searchPayrollAssignmentEmployees, searchPayrollEmployees, searchRetroactivePayEmployees } from '../payrollApi';

export function PayrollEmployeeSelect({ value, onChange, error, label = 'Employee', assignmentScope = false, forRetroactivePay = false }: {
    value: EmployeeIdentity | null;
    onChange: (employee: EmployeeIdentity | null) => void;
    error?: string;
    label?: string;
    assignmentScope?: boolean;
    forRetroactivePay?: boolean;
}) {
    const search = forRetroactivePay ? searchRetroactivePayEmployees : (assignmentScope ? searchPayrollAssignmentEmployees : searchPayrollEmployees);
    return <GenericLookupSelect label={label}
        value={value ? { ...value, name: value.display_name } : null}
        onChange={onChange}
        search={search}
        formatLabel={(employee) => `${employee.employee_number} ${employee.display_name}`}
        error={error}
    />;
}

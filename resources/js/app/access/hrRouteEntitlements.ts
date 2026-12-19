/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { MY_TAX_CERTIFICATES_PATH } from '@/app/routePaths';
import { hrPermissions } from '@/modules/hr/hrPermissions';
import { operational, tenant, type EntitlementRule } from './routeEntitlementPolicy';

const HR_MODULES = [TENANT_MODULE_CODE.HR] as const;

export const hrWorkspaceViewPermissions = [
    hrPermissions.employeesView,
    hrPermissions.masterDataView,
    hrPermissions.masterDataManage,
] as const;

export const payrollSetupPermissions = [
    'payroll.view', 'payroll.structures.manage', 'payroll.components.manage', 'payroll.assignments.manage',
    'payroll.tax-tables.manage', 'payroll.statutory-rules.manage',
] as const;

export const payrollRunPermissions = [
    'payroll.view', 'payroll.pay-runs.calculate', 'payroll.pay-runs.approve', 'payroll.pay-runs.pay', 'payroll.pay-runs.reverse',
] as const;

export const hrRouteEntitlements: readonly EntitlementRule[] = [
    tenant(MY_TAX_CERTIFICATES_PATH, HR_MODULES),
    operational('/hr/employees/create', HR_MODULES, [hrPermissions.employeesCreate]),
    operational('/hr/employees/:id/edit', HR_MODULES, [hrPermissions.employeesUpdate]),
    operational('/hr/employees/:id', HR_MODULES, [hrPermissions.employeesView]),
    operational('/hr/employees', HR_MODULES, hrWorkspaceViewPermissions),
    operational('/hr/roster', HR_MODULES, [hrPermissions.shiftsView]),
    operational('/hr/attendance', HR_MODULES, [hrPermissions.attendanceView]),
    operational('/hr/attendance/kiosk', HR_MODULES, [hrPermissions.attendancePunch]),
    operational('/hr/leaves', HR_MODULES, [hrPermissions.leavesView]),
    operational('/hr/biometric-devices', HR_MODULES, [hrPermissions.biometricView]),
    operational('/payroll/structures', HR_MODULES, payrollSetupPermissions),
    operational('/payroll/pay-runs', HR_MODULES, payrollRunPermissions),
    operational('/payroll/loans', HR_MODULES, ['payroll.view', 'payroll.loans.manage']),
    operational('/payroll/adjustments', HR_MODULES, ['payroll.view', 'payroll.adjustments.manage']),
    operational('/payroll/terminal-benefits', HR_MODULES, payrollRunPermissions),
    operational('/payroll/payslips', HR_MODULES, ['payroll.payslips.view', 'payroll.view']),
];

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useState } from 'react';
import { parseEnabledTenantModules, TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { vehiclePermissions } from '@/modules/vehicle/vehiclePermissions';
import { VehicleLookupSelect } from '@/modules/vehicle/components/VehicleLookupSelect';
import type { VehicleSummary } from '@/modules/vehicle/vehicleTypes';
import { Select } from '@/shared/components/Select';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { AgreementKind } from '../agreements';
import { fetchOwnerDisbursementReport, OwnerAccountGrouping, type OwnerDisbursementReportParams } from '../rentalReportsApi';
import { AccountReportFilters } from './AccountReportFilters';
import { FinancialReportPage } from './FinancialReportPage';

const titles = {
    summary: 'Vehicle Owner Disbursement & Payables Ledger',
    balance_review: 'Owner Balance Review',
    owner_copy: 'Owner Statement of Accounts',
};

export default function OwnerDisbursementReportPage({ mode = 'summary' }: { mode?: keyof typeof titles }) {
    const auth = useAuth();
    const modules = auth.enabledModulesLoaded ? parseEnabledTenantModules(auth.enabledModules) : null;
    const canSelectVehicle = modules?.has(TENANT_MODULE_CODE.VEHICLE) && hasPermission(auth, vehiclePermissions.view);
    const copy = mode === 'owner_copy';
    const ledger = mode === 'summary';
    const today = businessDateInputValue();
    const [vehicle, setVehicle] = useState<VehicleSummary | null>(null);
    const initial: OwnerDisbursementReportParams = {
        start_date: today.slice(0, 8) + '01', end_date: today, report_type: mode,
        group_by: ledger ? undefined : OwnerAccountGrouping.Vehicle,
    };

    return <FinancialReportPage endpoint="owner-disbursements" title={titles[mode]}
        filenamePrefix={ledger ? undefined : mode.replace('_', '-')}
        canGenerate={copy ? filters => !!filters.supplier_id : undefined}
        initialFilters={initial} fetchReport={fetchOwnerDisbursementReport} activeTab={ledger ? 'summary' : undefined}
        dateLabels={['Period from', 'Period through']}
        tabs={ledger ? [
            { id: 'summary', label: 'Owner Settlements Summary' },
            { id: 'owner_statement', label: 'Owner Statement' },
            { id: 'vehicle_statement', label: 'Vehicle Statement' },
            { id: 'statement_detail_1', label: 'Payment Allocations' },
            { id: 'statement_detail_2', label: 'Bill Breakdown' },
            { id: 'wht_ledger', label: 'Recorded Withholding' },
        ] : undefined}
        renderFilters={(filters, update) => <>
            {!ledger && <Select label="Group by" placeholder={null} value={filters.group_by}
                options={[
                    { value: OwnerAccountGrouping.Vehicle, label: 'Vehicle (separate balances)' },
                    { value: OwnerAccountGrouping.Owner, label: 'Owner (combined vehicles)' },
                ]}
                onChange={event => {
                    const group_by = event.target.value as OwnerAccountGrouping;
                    update(current => ({ ...current, group_by }));
                }} />}
            <AccountReportFilters kind={AgreementKind.Owner} copy={copy}
                allOwnerAgreements={ledger ? undefined : !!filters.supplier_id && !filters.owner_agreement_id}
                onScopeChange={(supplier_id, owner_agreement_id) => update(current => ({ ...current, supplier_id, owner_agreement_id }))}
                status={filters.balance_status}
                onStatusChange={mode === 'balance_review' ? balance_status => update(current => ({ ...current, balance_status })) : undefined} />
            {canSelectVehicle && <VehicleLookupSelect value={vehicle} onChange={item => {
                setVehicle(item);
                update(current => ({ ...current, vehicle_id: item?.id }));
            }} />}
        </>}
    />;
}

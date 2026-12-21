/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useState } from 'react';
import { parseEnabledTenantModules, TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { supplierPermissions } from '@/modules/supplier/supplierPermissions';
import { vehiclePermissions } from '@/modules/vehicle/vehiclePermissions';
import { Select } from '@/shared/components/Select';
import { lookupApi } from '@/shared/api/lookupApi';
import { LookupSelect } from '@/shared/components/LookupSelect';
import type { NamedResource } from '@/shared/types/common';
import { VehicleLookupSelect } from '@/modules/vehicle/components/VehicleLookupSelect';
import type { VehicleSummary } from '@/modules/vehicle/vehicleTypes';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { agreementPermissions } from '../agreements';
import { searchOwnerAgreements, type OwnerAgreementOption } from '../agreementApi';
import { fetchOwnerDisbursementReport, OwnerBalanceStatus, type OwnerDisbursementReportParams } from '../rentalReportsApi';
import { FinancialReportPage } from './FinancialReportPage';

const titles = {
    summary: 'Vehicle Owner Disbursement & Payables Ledger',
    balance_review: 'Owner Balance Review',
    owner_copy: 'Owner Statement by Vehicle',
};

export default function OwnerDisbursementReportPage({ mode = 'summary' }: { mode?: keyof typeof titles }) {
    const auth = useAuth();
    const modules = auth.enabledModulesLoaded ? parseEnabledTenantModules(auth.enabledModules) : null;
    const canSelectSupplier = modules?.has(TENANT_MODULE_CODE.SUPPLIER) && hasPermission(auth, supplierPermissions.view);
    const canSelectVehicle = modules?.has(TENANT_MODULE_CODE.VEHICLE) && hasPermission(auth, vehiclePermissions.view);
    const copy = mode === 'owner_copy';
    const ledger = mode === 'summary';
    const today = businessDateInputValue();
    const [supplier, setSupplier] = useState<NamedResource | null>(null);
    const [agreement, setAgreement] = useState<OwnerAgreementOption | null>(null);
    const [vehicle, setVehicle] = useState<VehicleSummary | null>(null);
    const initial: OwnerDisbursementReportParams = { start_date: today.slice(0, 8) + '01', end_date: today, report_type: mode };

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
            {canSelectSupplier && <LookupSelect label="Owner / supplier" value={supplier} search={lookupApi.suppliers}
                required={copy} hint={copy ? 'Exports include all matching vehicles for this owner.' : undefined}
                onChange={item => {
                    setSupplier(item);
                    setAgreement(null);
                    update(current => ({ ...current, supplier_id: item?.id, owner_agreement_id: undefined }));
                }} />}
            {hasPermission(auth, agreementPermissions.owner.view) && <LookupSelect label="Owner agreement" value={agreement}
                search={searchOwnerAgreements} required={copy && !canSelectSupplier}
                hint={copy ? 'Selecting an agreement limits the balance to that agreement.' : undefined}
                onChange={item => {
                    setAgreement(item);
                    if (item || !canSelectSupplier) setSupplier(item?.party ?? null);
                    update(current => ({
                        ...current, owner_agreement_id: item?.id,
                        supplier_id: item?.party.id ?? (canSelectSupplier ? current.supplier_id : undefined),
                    }));
                }} />}
            {canSelectVehicle && <VehicleLookupSelect value={vehicle} onChange={item => {
                setVehicle(item);
                update(current => ({ ...current, vehicle_id: item?.id }));
            }} />}
            {mode === 'balance_review' && <Select label="Closing status" value={filters.balance_status ?? ''} placeholder={null}
                options={[{ value: '', label: 'All balances' }, ...Object.values(OwnerBalanceStatus).map(value => ({ value, label: value }))]}
                onChange={event => update(current => ({
                    ...current, balance_status: Object.values(OwnerBalanceStatus).find(value => value === event.target.value),
                }))} />}
        </>}
    />;
}

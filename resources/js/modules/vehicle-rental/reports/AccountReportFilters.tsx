/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useState } from 'react';
import { parseEnabledTenantModules, TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { hasPermission } from '@/modules/auth/accessControl';
import { useAuth } from '@/modules/auth/AuthProvider';
import { customerPermissions } from '@/modules/customer/customerPermissions';
import { supplierPermissions } from '@/modules/supplier/supplierPermissions';
import { lookupApi } from '@/shared/api/lookupApi';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { Select } from '@/shared/components/Select';
import type { NamedResource } from '@/shared/types/common';
import { agreementPermissions, AgreementKind } from '../agreements';
import { searchCustomerAgreements, searchOwnerAgreements, type AgreementOption } from '../agreementApi';
import { RentalBalanceStatus } from '../rentalReportsApi';

interface Props {
    kind: AgreementKind;
    copy: boolean;
    allOwnerAgreements?: boolean;
    onScopeChange: (partyId?: number, agreementId?: number) => void;
    status?: RentalBalanceStatus;
    onStatusChange?: (status?: RentalBalanceStatus) => void;
}

export function AccountReportFilters({ kind, copy, allOwnerAgreements, onScopeChange, status, onStatusChange }: Props) {
    const auth = useAuth();
    const modules = auth.enabledModulesLoaded ? parseEnabledTenantModules(auth.enabledModules) : null;
    const customer = kind === AgreementKind.Customer;
    const canSelectParty = customer
        ? modules?.has(TENANT_MODULE_CODE.CUSTOMER) && hasPermission(auth, customerPermissions.view)
        : modules?.has(TENANT_MODULE_CODE.SUPPLIER) && hasPermission(auth, supplierPermissions.view);
    const [party, setParty] = useState<NamedResource | null>(null);
    const [agreement, setAgreement] = useState<AgreementOption | null>(null);
    const statuses = Object.values(RentalBalanceStatus).filter(value =>
        value !== (customer ? RentalBalanceStatus.Payable : RentalBalanceStatus.Receivable));
    const exportHint = customer
        ? 'Exports include every matching agreement for this customer.'
        : 'Exports include all matching vehicles for this owner.';

    return <>
        {canSelectParty && <LookupSelect label={customer ? 'Customer' : 'Owner / supplier'} value={party}
            search={customer ? lookupApi.customers : lookupApi.suppliers} required={copy} hint={copy ? exportHint : undefined}
            onChange={item => {
                setParty(item);
                setAgreement(null);
                onScopeChange(item?.id);
            }} />}
        {hasPermission(auth, agreementPermissions[kind].view) && <LookupSelect
            label={customer ? 'Customer agreement' : 'Owner agreement'} value={agreement}
            search={customer ? searchCustomerAgreements : searchOwnerAgreements} required={copy && !canSelectParty}
            hint={copy && !allOwnerAgreements ? 'Selecting an agreement limits the balance to that agreement.' : undefined}
            onChange={item => {
                const selected = item?.party ?? (canSelectParty ? party : null);
                setAgreement(item);
                setParty(selected);
                onScopeChange(selected?.id, item?.id);
            }} />}
        {allOwnerAgreements !== undefined && !canSelectParty && agreement?.party && <label className="flex items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" checked={allOwnerAgreements}
                onChange={event => onScopeChange(agreement.party.id, event.target.checked ? undefined : agreement.id)} />
            Include all agreements for {agreement.party.name}
        </label>}
        {onStatusChange && <Select label="Closing status" value={status ?? ''} placeholder={null}
            options={[{ value: '', label: 'All balances' }, ...statuses.map(value => ({ value, label: value }))]}
            onChange={event => onStatusChange(statuses.find(value => value === event.target.value))} />}
    </>;
}

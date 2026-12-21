/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { Select } from '@/shared/components/Select';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { AgreementKind } from '../agreements';
import { CustomerAccountGrouping, fetchCustomerAccountReport, type CustomerAccountReportParams } from '../rentalReportsApi';
import { AccountReportFilters } from './AccountReportFilters';
import { FinancialReportPage } from './FinancialReportPage';

export default function CustomerAccountReportPage({ mode }: { mode: CustomerAccountReportParams['report_type'] }) {
    const copy = mode === 'customer_copy';
    const today = businessDateInputValue();
    const initial: CustomerAccountReportParams = {
        start_date: today.slice(0, 8) + '01', end_date: today, report_type: mode,
        group_by: CustomerAccountGrouping.Agreement,
    };

    return <FinancialReportPage endpoint="customer-accounts"
        title={copy ? 'Customer Statement of Accounts' : 'Customer Balance Review'}
        filenamePrefix={copy ? 'customer-statement' : 'customer-balances'}
        canGenerate={copy ? filters => !!filters.customer_id : undefined}
        dateLabels={['Period from', 'Period through']}
        initialFilters={initial} fetchReport={fetchCustomerAccountReport}
        renderFilters={(filters, update) => <>
            <Select label="Group by" placeholder={null} value={filters.group_by}
                options={[
                    { value: CustomerAccountGrouping.Agreement, label: 'Agreement (separate balances)' },
                    { value: CustomerAccountGrouping.Customer, label: 'Customer (combined agreements)' },
                ]}
                onChange={event => {
                    const group_by = event.target.value as CustomerAccountGrouping;
                    update(current => ({ ...current, group_by }));
                }} />
            <AccountReportFilters kind={AgreementKind.Customer} copy={copy}
                allAgreements={!!filters.customer_id && !filters.agreement_id}
                onScopeChange={(customer_id, agreement_id) => update(current => ({ ...current, customer_id, agreement_id }))}
                status={filters.balance_status}
                onStatusChange={copy ? undefined : balance_status => update(current => ({ ...current, balance_status }))} />
            {!copy && <label className="flex items-center gap-2 text-sm text-slate-700">
                <input type="checkbox" checked={filters.carried_only === 1} onChange={event => {
                    const carried_only = event.target.checked ? 1 : undefined;
                    update(current => ({ ...current, carried_only }));
                }} />
                Only carried balances with no period activity
            </label>}
        </>}
    />;
}

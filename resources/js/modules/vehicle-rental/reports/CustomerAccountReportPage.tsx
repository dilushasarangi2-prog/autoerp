/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { businessDateInputValue } from '@/shared/utils/businessDate';
import { AgreementKind } from '../agreements';
import { fetchCustomerAccountReport, type CustomerAccountReportParams } from '../rentalReportsApi';
import { AccountReportFilters } from './AccountReportFilters';
import { FinancialReportPage } from './FinancialReportPage';

export default function CustomerAccountReportPage({ mode }: { mode: CustomerAccountReportParams['report_type'] }) {
    const copy = mode === 'customer_copy';
    const today = businessDateInputValue();
    const initial: CustomerAccountReportParams = { start_date: today.slice(0, 8) + '01', end_date: today, report_type: mode };

    return <FinancialReportPage endpoint="customer-accounts"
        title={copy ? 'Customer Statement by Agreement' : 'Customer Balance Review'}
        filenamePrefix={copy ? 'customer-statement' : 'customer-balances'}
        canGenerate={copy ? filters => !!filters.customer_id : undefined}
        dateLabels={['Period from', 'Period through']}
        initialFilters={initial} fetchReport={fetchCustomerAccountReport}
        renderFilters={(filters, update) => <AccountReportFilters kind={AgreementKind.Customer} copy={copy}
            onScopeChange={(customer_id, agreement_id) => update(current => ({ ...current, customer_id, agreement_id }))}
            status={filters.balance_status}
            onStatusChange={copy ? undefined : balance_status => update(current => ({ ...current, balance_status }))} />}
    />;
}

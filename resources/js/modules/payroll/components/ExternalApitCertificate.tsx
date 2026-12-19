/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState } from 'react';
import type { EmployeeIdentity } from '@/modules/hr/hrTypes';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { Select } from '@/shared/components/Select';
import { prepareExternalApitCertificate, recordSignedExternalApitCertificate, searchExternalApitEmployees } from '../payrollApi';
import { APIT_EMPLOYMENT_LABELS, type ApitExternalPayrollAmounts, type ApitExternalPayrollEvidence } from '../payrollTypes';
import { ApitCertificateIssuance } from './ApitCertificateIssuance';

const employmentOptions = Object.entries(APIT_EMPLOYMENT_LABELS).map(([value, label]) => ({ value, label }));
const amountLabels: Record<keyof ApitExternalPayrollAmounts, string> = {
    taxable_cash: 'Taxable cash benefits',
    taxable_non_cash: 'Taxable non-cash benefits',
    excluded_benefits: 'Excluded benefits',
    tax_on_tax: 'APIT paid by employer',
    employee_withholding: 'APIT deducted from employee',
    arrears_credit: 'Salary arrears credit',
    remitted: 'IRD remittances through signing',
};
const amountKeys = Object.keys(amountLabels) as (keyof ApitExternalPayrollAmounts)[];

export function ExternalApitCertificate({ onClose }: { onClose: () => void }) {
    const [employee, setEmployee] = useState<EmployeeIdentity | null>(null);
    const [external, setExternal] = useState<ApitExternalPayrollEvidence>({
        employer_tin: '', employment_classification: '', pay_sheet_serial: '', reference: '',
        payout_from: '', payout_through: '', remittance_reference: null, reviewed: false,
        amounts: { taxable_cash: '', taxable_non_cash: '', excluded_benefits: '', tax_on_tax: '', employee_withholding: '', arrears_credit: '', remitted: '' },
    });
    const employeeId = employee?.id ?? 0;
    const hasRemittance = /[1-9]/.test(external.amounts.remitted);

    function update(values: Partial<ApitExternalPayrollEvidence>) {
        setExternal((current) => ({ ...current, ...values, reviewed: false }));
    }

    return <Modal open onClose={onClose} title="T-10 from external payroll" wide stickyHeader>
        <ApitCertificateIssuance external={{
            canPrepare: employeeId > 0 && external.reviewed,
            prepare: (details) => prepareExternalApitCertificate(employeeId, external, details),
            issue: (details, fingerprint, file, replaces) => recordSignedExternalApitCertificate(employeeId, external, details, fingerprint, file, replaces),
            fields: <>
                <p>Use the employer’s original payroll and tax records. Enter only amounts paid outside AutoERP. Eligible AutoERP payouts are added to the worksheet.</p>
                <GenericLookupSelect label="Employee" value={employee ? { ...employee, name: employee.display_name } : null}
                    search={searchExternalApitEmployees} onChange={(value) => { setEmployee(value); update({}); }}
                    formatLabel={(value) => `${value.employee_number} ${value.display_name}`} required loadOnOpen minSearchLength={0} />
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input label="Paying employer TIN" inputMode="numeric" pattern="[0-9]{9}" maxLength={9} required value={external.employer_tin}
                        hint="Use the TIN on the source payroll. It must match this workspace’s legal profile."
                        onChange={(event) => update({ employer_tin: event.target.value })} />
                    <Select label="Employment classification" required value={external.employment_classification} options={employmentOptions}
                        onChange={(event) => update({ employment_classification: event.target.value as ApitExternalPayrollEvidence['employment_classification'] })} />
                    <Input label="Employer pay-sheet serial" required maxLength={60} value={external.pay_sheet_serial}
                        onChange={(event) => update({ pay_sheet_serial: event.target.value })} />
                    <Input label="Payroll evidence reference" required maxLength={200} value={external.reference}
                        hint="Identify the original pay sheet, service dates and employment declaration reviewed."
                        onChange={(event) => update({ reference: event.target.value })} />
                    <Input label="First external payout" type="date" required value={external.payout_from}
                        onChange={(event) => update({ payout_from: event.target.value })} />
                    <Input label="Last external payout" type="date" required min={external.payout_from || undefined} value={external.payout_through}
                        hint="The payout window must be separate from AutoERP payouts for this employer."
                        onChange={(event) => update({ payout_through: event.target.value })} />
                </div>
                <fieldset className="rounded-lg border border-slate-200 p-3">
                    <legend className="px-1 font-medium">Documented external amounts (LKR)</legend>
                    <p className="mb-3 text-slate-600">Enter 0 where the original records show no amount.</p>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {amountKeys.map((field) => <Input key={field} label={amountLabels[field]} value={external.amounts[field]} required
                            inputMode="decimal" pattern="[0-9]{1,14}(\.[0-9]{1,2})?" maxLength={17}
                            onChange={(event) => update({ amounts: { ...external.amounts, [field]: event.target.value } })} />)}
                        {hasRemittance && <Input label="IRD remittance reference" required maxLength={200} value={external.remittance_reference ?? ''}
                            onChange={(event) => update({ remittance_reference: event.target.value || null })} />}
                    </div>
                </fieldset>
                <label className="flex items-start gap-2">
                    <input type="checkbox" required checked={external.reviewed} className="mt-0.5 size-4 shrink-0"
                        onChange={(event) => setExternal((current) => ({ ...current, reviewed: event.target.checked }))} />
                    I verified the payer, employment and amounts against the original records and checked that these payouts are outside AutoERP.
                </label>
            </>,
        }} />
    </Modal>;
}

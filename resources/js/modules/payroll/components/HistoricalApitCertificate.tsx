import { useState } from 'react';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Modal } from '@/shared/components/Modal';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import { getHistoricalApitDraft, prepareHistoricalApitCertificate, recordSignedHistoricalApitCertificate } from '../payrollApi';
import { APIT_CERTIFICATE_AMOUNT_LABELS, APIT_EMPLOYMENT_LABELS, type ApitHistoricalReconciliation } from '../payrollTypes';
import { ApitCertificateIssuance } from './ApitCertificateIssuance';

export function HistoricalApitCertificate({ employerId, employee, onBack }: {
    employerId: number; employee: { id: number; name: string }; onBack: () => void;
}) {
    const draft = useApi((signal) => getHistoricalApitDraft(employerId, employee.id, signal), [employerId, employee.id]);
    const [reconciliation, setReconciliation] = useState<ApitHistoricalReconciliation>({
        remitted: '0', arrears_credit: '0', remittance_reference: null, arrears_credit_reference: null, register_checked: false,
    });
    const evidence = draft.error ? null : draft.data;
    const hasRemittance = /[1-9]/.test(reconciliation.remitted);
    const hasCredit = /[1-9]/.test(reconciliation.arrears_credit);

    function update(values: Partial<ApitHistoricalReconciliation>) {
        setReconciliation((previous) => ({ ...previous, ...values, register_checked: false }));
    }

    const input = {
        ...reconciliation,
        remittance_reference: hasRemittance ? reconciliation.remittance_reference : null,
        arrears_credit_reference: hasCredit ? reconciliation.arrears_credit_reference : null,
    };

    return <Modal open wide stickyHeader title="T-10 from reviewed payroll" onClose={onBack}>
        <div className="min-w-0 space-y-3 text-sm">
            <Button size="sm" variant="secondary" onClick={onBack}>Back to annual APIT review</Button>
            {draft.loading && <p role="status">Loading reviewed payroll…</p>}
            {draft.error && <div className="space-y-2">
                <ErrorAlert error={draft.error} title="Unable to load certificate evidence" inline showToast={false} />
                <Button size="sm" variant="secondary" onClick={draft.reload}>Try again</Button>
            </div>}
            {evidence && <ApitCertificateIssuance external={{
                canPrepare: reconciliation.register_checked,
                serviceFrom: evidence.service_from,
                serviceThrough: evidence.service_through,
                prepare: (details) => prepareHistoricalApitCertificate(employerId, employee.id, input, details),
                issue: (details, fingerprint, file, replaces) => recordSignedHistoricalApitCertificate(employerId, employee.id, input, details, fingerprint, file, replaces),
                fields: <>
                    <section className="space-y-2 rounded-lg border border-slate-200 p-3" aria-label="Reviewed payroll for this certificate">
                        <h4 className="break-words font-semibold">{employee.name}</h4>
                        <p className="break-words">{evidence.employer.legal_name} · TIN ending {evidence.employer.tin_ending}</p>
                        <p className="break-words">{evidence.employer.address}</p>
                        <p className="break-words">{APIT_EMPLOYMENT_LABELS[evidence.employment_classification]} employment · Pay-sheet serial {evidence.pay_sheet_serial}</p>
                        <p>External payouts from {formatBusinessDate(evidence.payout_from)} to {formatBusinessDate(evidence.payout_through)}</p>
                        <dl className="grid gap-2 sm:grid-cols-2">
                            {(Object.keys(evidence.amounts) as Array<keyof typeof evidence.amounts>).map((field) => {
                                const value = evidence.amounts[field];
                                const fraction = (value.split('.')[1] ?? '').replace(/0+$/, '');
                                return <div key={field}>
                                    <dt className="text-slate-700">{APIT_CERTIFICATE_AMOUNT_LABELS[field]}</dt>
                                    <dd className="break-words font-medium">{formatMoney(value, 'LKR', Math.max(2, fraction.length))}</dd>
                                </div>;
                            })}
                        </dl>
                    </section>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Input label="External APIT remitted through signing (LKR)" required inputMode="decimal" pattern="[0-9]{1,14}(\.[0-9]{1,2})?"
                            maxLength={17} value={reconciliation.remitted} onChange={(event) => update({ remitted: event.target.value })} />
                        <Input label="External salary arrears credit (LKR)" required inputMode="decimal" pattern="[0-9]{1,14}(\.[0-9]{1,2})?"
                            maxLength={17} value={reconciliation.arrears_credit} onChange={(event) => update({ arrears_credit: event.target.value })} />
                        {hasRemittance && <Input label="Remittance evidence reference" required maxLength={200}
                            value={reconciliation.remittance_reference ?? ''} onChange={(event) => update({ remittance_reference: event.target.value || null })} />}
                        {hasCredit && <Input label="Arrears credit evidence reference" required maxLength={200}
                            value={reconciliation.arrears_credit_reference ?? ''} onChange={(event) => update({ arrears_credit_reference: event.target.value || null })} />}
                    </div>
                    <label className="flex min-h-6 items-start gap-2">
                        <input type="checkbox" required className="mt-0.5 size-4 shrink-0" checked={reconciliation.register_checked}
                            onChange={(event) => setReconciliation((previous) => ({ ...previous, register_checked: event.target.checked }))} />
                        I checked the reviewed register, remittances and any arrears credit against this employer’s records.
                    </label>
                </>,
            }} />}
        </div>
    </Modal>;
}

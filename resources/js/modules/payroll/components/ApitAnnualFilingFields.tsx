import type { ApiError } from '@/shared/api/apiError';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import type { ApitAnnualFilingParticulars } from '../payrollTypes';

export type ApitFilingDraft = ApitAnnualFilingParticulars & { address: string; removeAddress: boolean };

export function ApitAnnualFilingFields({ values, hasAddress, start, end, error, onChange }: {
    values: ApitFilingDraft;
    hasAddress: boolean;
    start: string;
    end: string;
    error?: ApiError;
    onChange: (values: ApitFilingDraft) => void;
}) {
    const threshold = values.threshold_review;
    const decimalPattern = '[0-9]{1,14}(\\.[0-9]{1,6})?';

    return <fieldset className="min-w-0 space-y-3 rounded-lg border border-slate-200 p-3">
        <legend className="px-1 font-medium">Annual filing particulars</legend>
        <p className="text-slate-700">Use the employee’s service dates for this legal employer within the assessment year. Use the same details in each paying workspace.</p>
        <div className="grid gap-3 sm:grid-cols-2">
            <Input label="Employee name with initials" required maxLength={100} value={values.name_with_initials}
                error={error?.fields['filing.name_with_initials']?.[0]} onChange={(event) => onChange({ ...values, name_with_initials: event.target.value })} />
            <Input label="Designation" required maxLength={100} value={values.designation}
                error={error?.fields['filing.designation']?.[0]} onChange={(event) => onChange({ ...values, designation: event.target.value })} />
            <Input label="Employer service from" type="date" required min={start} max={end} value={values.employment_from}
                error={error?.fields['filing.employment_from']?.[0]} onChange={(event) => onChange({ ...values, employment_from: event.target.value })} />
            <Input label="Employer service through" type="date" required min={values.employment_from || start} max={end} value={values.employment_through}
                error={error?.fields['filing.employment_through']?.[0]} onChange={(event) => onChange({ ...values, employment_through: event.target.value })} />
        </div>
        <Input label="Filing evidence reference" required maxLength={150} value={values.evidence_reference}
            hint="Use the reference for the reviewed employer service and filing records."
            error={error?.fields['filing.evidence_reference']?.[0]} onChange={(event) => onChange({ ...values, evidence_reference: event.target.value })} />
        <Input label="Employee address for Schedule 03" maxLength={300} disabled={values.removeAddress} value={values.address}
            hint={hasAddress ? 'Leave blank to keep the saved address. Re-enter it after an HR tax identity change.' : 'Required for Schedule 03. Use spaces in place of commas, hyphens, or quotation marks.'}
            error={error?.fields['filing.address']?.[0]} onChange={(event) => onChange({ ...values, address: event.target.value })} />
        {hasAddress && <label className="flex min-h-6 items-start gap-2">
            <input type="checkbox" className="mt-0.5 size-4 shrink-0" checked={values.removeAddress}
                onChange={(event) => onChange({ ...values, removeAddress: event.target.checked })} />
            Remove the saved address.
        </label>}
        <label className="flex min-h-6 items-start gap-2">
            <input type="checkbox" className="mt-0.5 size-4 shrink-0" checked={values.below_threshold_confirmed}
                onChange={(event) => onChange({ ...values, below_threshold_confirmed: event.target.checked })} />
            I verified that this employee qualifies for Schedule 03 based on the employer’s full payroll records.
        </label>
        {values.below_threshold_confirmed && <div className="space-y-2">
            <Select label="Schedule 03 threshold basis" value={threshold?.basis ?? 'standard'}
                options={[
                    { value: 'standard', label: 'Standard primary employment' },
                    { value: 'annual', label: 'Annual gross remuneration' },
                    { value: 'combined_monthly', label: 'Combined monthly remuneration for secondary employment' },
                ]}
                onChange={(event) => {
                    const basis = event.target.value;
                    if (basis !== 'annual' && basis !== 'combined_monthly') {
                        onChange({ ...values, threshold_review: null });
                        return;
                    }
                    onChange({ ...values, threshold_review: {
                        basis, evidence_reference: '', reviewed_gross: '', payout_through: threshold?.payout_through ?? '',
                        employer_gross: threshold?.employer_gross ?? '',
                        ...(basis === 'combined_monthly' ? { employer_peak: '' } : {}),
                    } });
                }} />
            {threshold && <div className="grid min-w-0 gap-2 sm:grid-cols-2">
                <Input label="This employer’s annual gross" inputMode="decimal" pattern={decimalPattern} required value={threshold.employer_gross}
                    hint="Use the amount shown in Annual APIT review."
                    error={error?.fields['filing.threshold_review.employer_gross']?.[0]}
                    onChange={(event) => onChange({ ...values, threshold_review: { ...threshold, employer_gross: event.target.value } })} />
                <Input label="Last employer payout reviewed" type="date" min={start} max={end} required value={threshold.payout_through}
                    error={error?.fields['filing.threshold_review.payout_through']?.[0]}
                    onChange={(event) => onChange({ ...values, threshold_review: { ...threshold, payout_through: event.target.value } })} />
                {threshold.basis === 'combined_monthly' && <Input label="This employer’s highest monthly gross" inputMode="decimal" pattern={decimalPattern}
                    required value={threshold.employer_peak ?? ''} hint="Use the amount shown in Annual APIT review."
                    error={error?.fields['filing.threshold_review.employer_peak']?.[0]}
                    onChange={(event) => onChange({ ...values, threshold_review: { ...threshold, employer_peak: event.target.value } })} />}
                <Input label={threshold.basis === 'annual' ? 'Verified gross for the assessment year' : 'Highest verified combined monthly gross'}
                    inputMode="decimal" pattern={decimalPattern} required value={threshold.reviewed_gross}
                    hint={threshold.basis === 'annual' ? 'Include earlier relevant employment.'
                        : 'Check the resident employee’s secondary employment declaration and include primary pay.'}
                    error={error?.fields['filing.threshold_review.reviewed_gross']?.[0]}
                    onChange={(event) => onChange({ ...values, threshold_review: { ...threshold, reviewed_gross: event.target.value } })} />
                <Input label="Threshold review reference" required maxLength={150} value={threshold.evidence_reference}
                    hint="Record the payroll evidence and why the threshold explains the zero withholding."
                    error={error?.fields['filing.threshold_review.evidence_reference']?.[0]}
                    onChange={(event) => onChange({ ...values, threshold_review: { ...threshold, evidence_reference: event.target.value } })} />
            </div>}
        </div>}
    </fieldset>;
}

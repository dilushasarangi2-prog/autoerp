/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useRef, type ReactNode } from 'react';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { TabPanel } from '@/shared/components/Tabs';
import type { EmployeeRelationsPayload, HrCertification, HrLicense, HrSkill } from '../hrTypes';
import { HrCertificationSelect } from './HrCertificationSelect';
import { HrLicenseSelect } from './HrLicenseSelect';
import { HrSkillSelect } from './HrSkillSelect';

export const employeeDetailSections = [
    { id: 'contacts', label: 'Contacts' },
    { id: 'addresses', label: 'Addresses' },
    { id: 'documents', label: 'Documents' },
    { id: 'skills', label: 'Skills' },
    { id: 'certifications', label: 'Certifications' },
    { id: 'licenses', label: 'Licenses' },
    { id: 'rates', label: 'Rates' },
    { id: 'availability', label: 'Availability' },
] as const;

export type NewEmployeeTab = 'basic' | typeof employeeDetailSections[number]['id'] | 'review';

const availabilityStatuses = ['available', 'assigned', 'on_leave', 'unavailable', 'suspended', 'inactive'] as const;
const proficiencyLevels = ['beginner', 'intermediate', 'advanced', 'expert'] as const;

export const toOption = (value: string) => ({ value, label: value.charAt(0).toUpperCase() + value.slice(1).replaceAll('_', ' ') });
export const availabilityOptions = availabilityStatuses.map(toOption);

type Rows<T> = { key: number; value: T }[];
type RelatedDraft = {
    contacts: Rows<EmployeeRelationsPayload['contacts'][number]>;
    addresses: Rows<EmployeeRelationsPayload['addresses'][number]>;
    documents: Rows<EmployeeRelationsPayload['documents'][number]>;
    skills: Rows<EmployeeRelationsPayload['skills'][number] & { master: HrSkill | null }>;
    certifications: Rows<EmployeeRelationsPayload['certifications'][number] & { master: HrCertification | null }>;
    licenses: Rows<EmployeeRelationsPayload['licenses'][number] & { master: HrLicense | null }>;
    rates: Rows<EmployeeRelationsPayload['rates'][number]>;
    availability?: EmployeeRelationsPayload['availability'];
};

export const emptyRelatedDraft: RelatedDraft = { contacts: [], addresses: [], documents: [], skills: [], certifications: [], licenses: [], rates: [] };

export function employeeRelationsPayload(draft: RelatedDraft): EmployeeRelationsPayload {
    return {
        contacts: draft.contacts.map(({ value }) => value),
        addresses: draft.addresses.map(({ value }) => value),
        documents: draft.documents.map(({ value }) => value),
        skills: draft.skills.map(({ value }, index) => ({
            skill_id: value.skill_id, proficiency_level: value.proficiency_level,
            years_of_experience: value.years_of_experience, is_primary: index === 0,
        })),
        certifications: draft.certifications.map(({ value }) => ({
            certification_id: value.certification_id, certificate_number: value.certificate_number, status: value.status,
        })),
        licenses: draft.licenses.map(({ value }) => ({ license_id: value.license_id, license_number: value.license_number, status: value.status })),
        rates: draft.rates.map(({ value }) => value),
        availability: draft.availability,
    };
}

function RelatedRows<T extends object>({ label, path, values, blank, onChange, clearErrors, children }: {
    label: string; path: string; values: Rows<T>; blank: T; onChange: (values: Rows<T>) => void;
    clearErrors: (prefix: string) => void;
    children: (row: T, change: (patch: Partial<T>) => void, index: number) => ReactNode;
}) {
    const sequence = useRef(0);
    const nextFocus = useRef<number>(null);
    const addButton = useRef<HTMLButtonElement>(null);
    return <div className="space-y-3">
        {values.map(({ key, value }, index) => <fieldset key={key} className="min-w-0 space-y-3 rounded-lg border border-slate-200 p-3" ref={(field) => {
            if (field && nextFocus.current === key) {
                nextFocus.current = null;
                field.querySelector<HTMLElement>('input,select,button')?.focus();
            }
        }}>
            <legend className="px-1 text-sm font-medium text-slate-900">{label} {index + 1}</legend>
            <div className="grid gap-3 md:grid-cols-3">
                {children(value, (patch) => {
                    Object.keys(patch).forEach((field) => clearErrors(path + '.' + index + '.' + field));
                    onChange(values.map((entry) => entry.key === key ? { key, value: { ...value, ...patch } } : entry));
                }, index)}
            </div>
            <Button size="sm" variant="secondary" aria-label={`Remove ${label.toLowerCase()} ${index + 1}`} onClick={() => {
                clearErrors(path);
                onChange(values.filter((entry) => entry.key !== key));
                addButton.current?.focus();
            }}>Remove</Button>
        </fieldset>)}
        <Button ref={addButton} variant="secondary" onClick={() => {
            const key = ++sequence.current;
            nextFocus.current = key;
            onChange([...values, { key, value: blank }]);
        }}>Add {label.toLowerCase()}</Button>
    </div>;
}

export function EmployeeCreationDetails({ tabsId, active, draft, update, errorFor, clearErrors }: {
    tabsId: string; active: NewEmployeeTab; draft: RelatedDraft; update: (patch: Partial<RelatedDraft>) => void;
    errorFor: (field: string) => string | undefined; clearErrors: (prefix: string) => void;
}) {
    const availability = draft.availability;
    return <>
        <TabPanel tabsId={tabsId} tabId="contacts" active={active} keepMounted>
            <RelatedRows label="Contact" path="contacts" clearErrors={clearErrors} values={draft.contacts} onChange={(contacts) => update({ contacts })}
                blank={{ contact_name: '', is_emergency_contact: false, is_primary: false, is_active: true }}>
                {(row, change, index) => <>
                    <Input label="Contact name" required value={row.contact_name} onChange={(e) => change({ contact_name: e.target.value })} error={errorFor(`contacts.${index}.contact_name`)} />
                    <Input label="Relationship" value={row.relationship ?? ''} onChange={(e) => change({ relationship: e.target.value })} error={errorFor(`contacts.${index}.relationship`)} />
                    <Input label="Mobile" type="tel" value={row.mobile ?? ''} onChange={(e) => change({ mobile: e.target.value })} error={errorFor(`contacts.${index}.mobile`)} />
                </>}
            </RelatedRows>
        </TabPanel>
        <TabPanel tabsId={tabsId} tabId="addresses" active={active} keepMounted>
            <RelatedRows label="Address" path="addresses" clearErrors={clearErrors} values={draft.addresses} onChange={(addresses) => update({ addresses })}
                blank={{ address_type: 'current', address_line_1: '', is_primary: false, is_active: true }}>
                {(row, change, index) => <>
                    <Select label="Address type" value={row.address_type} options={['current', 'permanent', 'work', 'other'].map(toOption)} onChange={(e) => change({ address_type: e.target.value })} error={errorFor(`addresses.${index}.address_type`)} />
                    <Input label="Address" required value={row.address_line_1} onChange={(e) => change({ address_line_1: e.target.value })} error={errorFor(`addresses.${index}.address_line_1`)} />
                    <Input label="City" value={row.city ?? ''} onChange={(e) => change({ city: e.target.value })} error={errorFor(`addresses.${index}.city`)} />
                </>}
            </RelatedRows>
        </TabPanel>
        <TabPanel tabsId={tabsId} tabId="documents" active={active} keepMounted>
            <RelatedRows label="Document" path="documents" clearErrors={clearErrors} values={draft.documents} onChange={(documents) => update({ documents })} blank={{ document_type: 'id_document', status: 'pending' }}>
                {(row, change, index) => <>
                    <Select label="Document type" value={row.document_type} options={['id_document', 'contract', 'certification', 'license', 'medical', 'employment_letter', 'other'].map(toOption)} onChange={(e) => change({ document_type: e.target.value })} error={errorFor(`documents.${index}.document_type`)} />
                    <Input label="Document number" value={row.document_number ?? ''} onChange={(e) => change({ document_number: e.target.value })} error={errorFor(`documents.${index}.document_number`)} />
                    <Input label="Expiry date" type="date" value={row.expiry_date ?? ''} onChange={(e) => change({ expiry_date: e.target.value })} error={errorFor(`documents.${index}.expiry_date`)} />
                </>}
            </RelatedRows>
        </TabPanel>
        <TabPanel tabsId={tabsId} tabId="skills" active={active} keepMounted>
            <RelatedRows label="Skill" path="skills" clearErrors={clearErrors} values={draft.skills} onChange={(skills) => update({ skills })}
                blank={{ skill_id: 0, proficiency_level: 'beginner', years_of_experience: '0', is_primary: false, master: null }}>
                {(row, change, index) => <>
                    <HrSkillSelect value={row.master} onChange={(master) => change({ master, skill_id: master?.id ?? 0 })} error={errorFor(`skills.${index}.skill_id`)} />
                    <Select label="Proficiency" value={row.proficiency_level} options={proficiencyLevels.map(toOption)} onChange={(e) => change({ proficiency_level: e.target.value })} error={errorFor(`skills.${index}.proficiency_level`)} />
                </>}
            </RelatedRows>
        </TabPanel>
        <TabPanel tabsId={tabsId} tabId="certifications" active={active} keepMounted>
            <RelatedRows label="Certification" path="certifications" clearErrors={clearErrors} values={draft.certifications} onChange={(certifications) => update({ certifications })} blank={{ certification_id: 0, status: 'pending', master: null }}>
                {(row, change, index) => <>
                    <HrCertificationSelect value={row.master} onChange={(master) => change({ master, certification_id: master?.id ?? 0 })} error={errorFor(`certifications.${index}.certification_id`)} />
                    <Input label="Certificate number" value={row.certificate_number ?? ''} onChange={(e) => change({ certificate_number: e.target.value })} error={errorFor(`certifications.${index}.certificate_number`)} />
                </>}
            </RelatedRows>
        </TabPanel>
        <TabPanel tabsId={tabsId} tabId="licenses" active={active} keepMounted>
            <RelatedRows label="License" path="licenses" clearErrors={clearErrors} values={draft.licenses} onChange={(licenses) => update({ licenses })} blank={{ license_id: 0, status: 'pending', master: null }}>
                {(row, change, index) => <>
                    <HrLicenseSelect value={row.master} onChange={(master) => change({ master, license_id: master?.id ?? 0 })} error={errorFor(`licenses.${index}.license_id`)} />
                    <Input label="License number" value={row.license_number ?? ''} onChange={(e) => change({ license_number: e.target.value })} error={errorFor(`licenses.${index}.license_number`)} />
                </>}
            </RelatedRows>
        </TabPanel>
        <TabPanel tabsId={tabsId} tabId="rates" active={active} keepMounted>
            <RelatedRows label="Rate" path="rates" clearErrors={clearErrors} values={draft.rates} onChange={(rates) => update({ rates })} blank={{ rate_type: 'hourly', amount: '', is_active: true }}>
                {(row, change, index) => <>
                    <Select label="Rate type" value={row.rate_type} options={['hourly', 'daily', 'monthly', 'service', 'fixed', 'commission'].map(toOption)} onChange={(e) => change({ rate_type: e.target.value })} error={errorFor(`rates.${index}.rate_type`)} />
                    <Input label="Amount" required inputMode="decimal" value={row.amount} onChange={(e) => change({ amount: e.target.value })} error={errorFor(`rates.${index}.amount`)} />
                </>}
            </RelatedRows>
        </TabPanel>
        <TabPanel tabsId={tabsId} tabId="availability" active={active} keepMounted>
            {availability ? <div className="space-y-3">
                <div className="grid gap-3 md:grid-cols-3">
                    <Select label="Availability status" value={availability.availability_status} options={availabilityOptions}
                        onChange={(e) => {
                            const next = availabilityStatuses.find((status) => status === e.target.value);
                            if (next) {
                                clearErrors('availability.availability_status');
                                update({ availability: { ...availability, availability_status: next } });
                            }
                        }} error={errorFor('availability.availability_status')} />
                    <Input label="Availability date" type="date" value={availability.availability_date ?? ''} onChange={(e) => {
                        clearErrors('availability.availability_date');
                        update({ availability: { ...availability, availability_date: e.target.value } });
                    }} error={errorFor('availability.availability_date')} />
                    <Input label="Reason" value={availability.reason ?? ''} onChange={(e) => {
                        clearErrors('availability.reason');
                        update({ availability: { ...availability, reason: e.target.value } });
                    }} error={errorFor('availability.reason')} />
                </div>
                <Button size="sm" variant="secondary" onClick={() => { clearErrors('availability'); update({ availability: undefined }); }}>Remove availability record</Button>
            </div> : <Button variant="secondary" onClick={() => update({ availability: { availability_status: 'available' } })}>Add availability record</Button>}
        </TabPanel>
    </>;
}

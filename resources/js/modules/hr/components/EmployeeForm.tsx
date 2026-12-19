/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useId, useRef, useState, type ChangeEvent, type FormEvent } from 'react';
import { fieldError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { Panel } from '@/shared/components/Panel';
import { Select } from '@/shared/components/Select';
import { TabPanel, Tabs, type TabItem } from '@/shared/components/Tabs';
import { Textarea } from '@/shared/components/Textarea';
import type { Employee, EmployeeIdentity, EmployeePayload, EmployeeRelationsPayload } from '../hrTypes';
import { EmployeeCreationDetails, availabilityOptions, employeeDetailSections, employeeRelationsPayload, emptyRelatedDraft, toOption, type NewEmployeeTab } from './EmployeeCreationDetails';
import { EmployeeLookupSelect } from './EmployeeLookupSelect';
import { HrDepartmentSelect } from './HrDepartmentSelect';
import { HrDesignationSelect } from './HrDesignationSelect';
import { HrEmploymentTypeSelect } from './HrEmploymentTypeSelect';

const tabs: TabItem<NewEmployeeTab>[] = [{ id: 'basic', label: 'Profile' }, ...employeeDetailSections, { id: 'review', label: 'Review' }];

function sectionForField(field: string): NewEmployeeTab {
    return employeeDetailSections.find(({ id }) => id === field.split('.')[0])?.id ?? 'basic';
}

export function EmployeeForm({ initial, submitting, reloading = false, saveDisabled = false, error, onDirty, onCancel, onSubmit }: {
    initial?: Employee; submitting: boolean; reloading?: boolean; saveDisabled?: boolean; error: ApiError | null;
    onDirty: () => void; onCancel: () => void;
    onSubmit: (employee: EmployeePayload, relations: EmployeeRelationsPayload) => Promise<void>;
}) {
    const tabsId = useId();
    const [selection, setSelection] = useState<{ tab: NewEmployeeTab; lastError: ApiError | null }>({ tab: 'basic', lastError: null });
    const [department, setDepartment] = useState(initial?.department ?? null);
    const [designation, setDesignation] = useState(initial?.designation ?? null);
    const [employmentType, setEmploymentType] = useState(initial?.employment_type ?? null);
    const [manager, setManager] = useState<EmployeeIdentity | null>(initial?.reporting_manager ?? null);
    const [payload, setPayload] = useState<EmployeePayload>({
        ...(initial ? {} : { employee_number: '', status: 'pending_approval', availability_status: 'available' }),
        code: initial?.code ?? '', first_name: initial?.first_name ?? '',
        middle_name: initial?.middle_name ?? '', last_name: initial?.last_name ?? '', display_name: initial?.display_name ?? '',
        email: initial?.email ?? '', phone: initial?.phone ?? '', mobile: initial?.mobile ?? '', joined_date: initial?.joined_date ?? '',
        resigned_date: initial?.resigned_date ?? '', date_of_birth: initial?.date_of_birth ?? '', gender: initial?.gender ?? 'not_specified',
        default_hourly_rate: initial?.default_hourly_rate ?? '0.000000', default_daily_rate: initial?.default_daily_rate ?? '0.000000',
        default_service_rate: initial?.default_service_rate ?? '0.000000', notes: initial?.notes ?? '',
    });
    const [relations, setRelations] = useState(emptyRelatedDraft);
    const [corrections, setCorrections] = useState<{ error: ApiError; fields: string[] } | null>(null);
    const errorSummary = useRef<HTMLDivElement>(null);

    if (error && error !== selection.lastError) {
        const field = Object.keys(error.fields)[0];
        setSelection({ lastError: error, tab: field ? sectionForField(field) : selection.tab });
    }
    useEffect(() => { if (error) errorSummary.current?.focus(); }, [error]);

    const currentTab = selection.tab;
    const reviewSections = employeeDetailSections.filter(({ id }) => id === 'availability' ? relations.availability : relations[id].length > 0);
    const isFieldError = error?.status === 422 && Object.keys(error.fields).length > 0;
    const cleared = (field: string) => corrections?.error === error && corrections.fields.some((prefix) => field === prefix || field.startsWith(prefix + '.'));
    const remainingSections = new Set(Object.keys(error?.fields ?? {}).filter((field) => !cleared(field)).map(sectionForField));
    const errorFor = (field: string) => cleared(field) ? undefined : fieldError(error, field);
    const profileError = (field: keyof EmployeePayload) => errorFor('employee.' + field) ?? errorFor(field);

    function clearErrors(...prefixes: string[]) {
        if (!error || !isFieldError) return;
        setCorrections((current) => ({ error, fields: [...new Set([...(current?.error === error ? current.fields : []), ...prefixes])] }));
    }

    function changeProfile(field: keyof EmployeePayload) {
        clearErrors(field, 'employee.' + field);
        onDirty();
    }

    const input = (key: keyof EmployeePayload) => ({
        value: String(payload[key] ?? ''),
        onChange: (event: ChangeEvent<HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement>) => {
            const value = event.target.value;
            changeProfile(key);
            setPayload((current) => ({ ...current, [key]: value }));
        },
        error: profileError(key),
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (submitting || reloading || saveDisabled) return;
        void onSubmit({
            ...payload, department_id: department?.id ?? null, designation_id: designation?.id ?? null,
            employment_type_id: employmentType?.id ?? null, reporting_manager_id: manager?.id ?? null,
        }, employeeRelationsPayload(relations));
    }

    const profile = <div className="grid gap-4 md:grid-cols-3">
        <Input label="Employee number" {...input('employee_number')} value={initial?.employee_number ?? payload.employee_number ?? ''} disabled={Boolean(initial)} />
        <Input label="Code" {...input('code')} />
        <Input label="Display name" {...input('display_name')} required={Boolean(initial)} />
        <Input label="First name" required autoComplete="given-name" {...input('first_name')} />
        <Input label="Middle name" {...input('middle_name')} />
        <Input label="Last name" {...input('last_name')} />
        <Input label="Email" type="email" {...input('email')} />
        <Input label="Phone" type="tel" {...input('phone')} />
        <Input label="Mobile" type="tel" {...input('mobile')} />
        <HrDepartmentSelect value={department} onChange={(value) => { changeProfile('department_id'); setDepartment(value); }} error={profileError('department_id')} />
        <HrDesignationSelect value={designation} onChange={(value) => { changeProfile('designation_id'); setDesignation(value); }} error={profileError('designation_id')} />
        <HrEmploymentTypeSelect value={employmentType} onChange={(value) => { changeProfile('employment_type_id'); setEmploymentType(value); }} error={profileError('employment_type_id')} />
        <EmployeeLookupSelect label="Reporting manager" value={manager} onChange={(value) => { changeProfile('reporting_manager_id'); setManager(value); }} excludeId={initial?.id} error={profileError('reporting_manager_id')} />
        <Input label="Joined date" type="date" {...input('joined_date')} />
        <Input label="Last employment day" type="date" min={payload.joined_date || undefined} {...input('resigned_date')} />
        <Input label="Date of birth" type="date" {...input('date_of_birth')} />
        <Select label="Gender" options={['male', 'female', 'other', 'not_specified'].map(toOption)} {...input('gender')} />
        {!initial && <>
            <Select label="Status" options={['pending_approval', 'active', 'inactive', 'on_leave', 'suspended'].map(toOption)} {...input('status')} />
            <Select label="Initial availability" options={availabilityOptions} {...input('availability_status')} />
        </>}
        <Input label="Hourly rate" inputMode="decimal" {...input('default_hourly_rate')} />
        <Input label="Daily rate" inputMode="decimal" {...input('default_daily_rate')} />
        <Input label="Service rate" inputMode="decimal" {...input('default_service_rate')} />
        <div className="md:col-span-3"><Textarea label="Notes" {...input('notes')} /></div>
    </div>;

    return <Panel>
        <form noValidate onSubmit={submit}>
            {error && (!isFieldError || remainingSections.size > 0) && <div ref={errorSummary} tabIndex={-1} className="mb-4 scroll-mt-24">
                {isFieldError ? <div role="alert" className="space-y-2 rounded-lg border border-rose-200 bg-rose-50 p-3 text-sm text-rose-900">
                    <p className="font-medium">Check the highlighted fields before saving.</p>
                    {!initial && remainingSections.size > 1 && <div className="flex flex-wrap gap-2">
                        {tabs.filter(({ id }) => remainingSections.has(id)).map(({ id, label }) => <Button key={id} size="sm" variant="secondary"
                            onClick={() => setSelection({ ...selection, tab: id })}>{label}</Button>)}
                    </div>}
                </div> : <ErrorAlert error={error} title="Could not save employee" inline showToast={false} />}
            </div>}
            <fieldset disabled={submitting || reloading} className="min-w-0 space-y-5">
                {initial ? profile : <>
                    <Tabs id={tabsId} active={currentTab} onChange={(tab) => setSelection({ ...selection, tab })}
                        tabs={tabs} ariaLabel="New employee sections" mobileSelector />
                    <TabPanel tabsId={tabsId} tabId="basic" active={currentTab}>{profile}</TabPanel>
                    <EmployeeCreationDetails tabsId={tabsId} active={currentTab} draft={relations} errorFor={errorFor} clearErrors={clearErrors} update={(patch) => {
                        onDirty();
                        setRelations((current) => ({ ...current, ...patch }));
                    }} />
                    <TabPanel tabsId={tabsId} tabId="review" active={currentTab}>
                        <div className="space-y-2 rounded-lg border border-slate-200 bg-slate-50 p-4 text-sm">
                            <p className="font-semibold">{payload.display_name || payload.first_name || 'New employee'}</p>
                            {department && <p>{department.name}</p>}
                            {designation && <p>{designation.name}</p>}
                            {reviewSections.length ? <dl className="grid gap-2 sm:grid-cols-2">
                                {reviewSections.map(({ id, label }) => <div key={id} className="flex justify-between gap-2">
                                    <dt>{label}</dt><dd>{id === 'availability' ? 'One record' : relations[id].length}</dd>
                                </div>)}
                            </dl> : <p className="text-slate-700">No related records added.</p>}
                        </div>
                    </TabPanel>
                </>}
                <div className="flex flex-wrap justify-end gap-2">
                    <Button variant="secondary" onClick={onCancel}>Cancel</Button>
                    <Button type="submit" loading={submitting} disabled={saveDisabled}>{initial ? 'Save employee' : 'Create employee'}</Button>
                </div>
            </fieldset>
        </form>
    </Panel>;
}

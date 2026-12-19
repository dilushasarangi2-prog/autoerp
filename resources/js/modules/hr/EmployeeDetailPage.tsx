/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { lazy, Suspense, useCallback, useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { useParams } from 'react-router-dom';
import { hasPermission } from '@/modules/auth/accessControl';
import { accessPermissions } from '@/modules/access/accessPermissions';
import { useAuth } from '@/modules/auth/AuthProvider';
import { useTenantRouteAccess } from '@/modules/auth/useTenantRouteAccess';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { EntityDetailLayout } from '@/shared/components/EntityDetailLayout';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { Modal } from '@/shared/components/Modal';
import { Panel } from '@/shared/components/Panel';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { TabPanel, Tabs } from '@/shared/components/Tabs';
import { Textarea } from '@/shared/components/Textarea';
import { usePageTab } from '@/shared/hooks/usePageTab';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams } from '@/shared/types/lookup';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { EmployeeSummaryCard } from './components/EmployeeSummaryCard';
import { changeEmployeeStatus, getEmployee, getEmployeeAccount, linkEmployeeAccount, searchEmployeeAccounts } from './hrApi';
import { hrPermissions } from './hrPermissions';
import type { Employee, EmployeeStatus } from './hrTypes';

const EmployeeContactTab = lazy(() => import('./components/EmployeeContactTab').then((module) => ({ default: module.EmployeeContactTab })));
const EmployeeAddressTab = lazy(() => import('./components/EmployeeAddressTab').then((module) => ({ default: module.EmployeeAddressTab })));
const EmployeeDocumentTab = lazy(() => import('./components/EmployeeDocumentTab').then((module) => ({ default: module.EmployeeDocumentTab })));
const EmployeeSkillTab = lazy(() => import('./components/EmployeeSkillTab').then((module) => ({ default: module.EmployeeSkillTab })));
const EmployeeCertificationTab = lazy(() => import('./components/EmployeeCertificationTab').then((module) => ({ default: module.EmployeeCertificationTab })));
const EmployeeLicenseTab = lazy(() => import('./components/EmployeeLicenseTab').then((module) => ({ default: module.EmployeeLicenseTab })));
const EmployeeRateTab = lazy(() => import('./components/EmployeeRateTab').then((module) => ({ default: module.EmployeeRateTab })));
const EmployeeAvailabilityTab = lazy(() => import('./components/EmployeeAvailabilityTab').then((module) => ({ default: module.EmployeeAvailabilityTab })));
const EmployeeStatusHistoryTab = lazy(() => import('./components/EmployeeStatusHistoryTab').then((module) => ({ default: module.EmployeeStatusHistoryTab })));
const EmployeeCredentialTab = lazy(() => import('./components/EmployeeCredentialTab').then((module) => ({ default: module.EmployeeCredentialTab })));

type Tab = 'summary' | 'contacts' | 'addresses' | 'documents' | 'skills' | 'certifications' | 'licenses' | 'rates' | 'availability' | 'credentials' | 'history';

const tabs = [
    { id: 'summary', label: 'Summary' },
    { id: 'contacts', label: 'Contacts' },
    { id: 'addresses', label: 'Addresses' },
    { id: 'documents', label: 'Documents' },
    { id: 'skills', label: 'Skills' },
    { id: 'certifications', label: 'Certifications' },
    { id: 'licenses', label: 'Licenses' },
    { id: 'rates', label: 'Rates' },
    { id: 'availability', label: 'Availability' },
    { id: 'credentials', label: 'Badges & Credentials' },
    { id: 'history', label: 'Status History' },
] satisfies Array<{ id: Tab; label: string }>;

function EmployeeProfilePanel({ tabsId, tabId, active, children }: { tabsId: string; tabId: Tab; active: Tab; children: ReactNode }) {
    return <TabPanel tabsId={tabsId} tabId={tabId} active={active} keepMounted>
        <Suspense fallback={<LoadingState label="Loading employee section…" />}>{children}</Suspense>
    </TabPanel>;
}

export default function EmployeeDetailPage() {
    const id = Number(useParams().id);

    return <EmployeeDetail key={id} id={id} />;
}

function EmployeeDetail({ id }: { id: number }) {
    const auth = useAuth();
    const canUpdate = hasPermission(auth, hrPermissions.employeesUpdate);
    const canLinkAccount = canUpdate && hasPermission(auth, accessPermissions.usersManageOrganizationAccess);
    const canOpenServiceJobs = useTenantRouteAccess('/vehicle-service/jobs');
    const tabsId = useId();
    const [employee, setEmployee] = useState<Employee | null>(null);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);
    const [account, setAccount] = useState<NamedResource | null>(null);
    const [showAccount, setShowAccount] = useState(false);
    const [accountBusy, setAccountBusy] = useState(false);
    const [accountReady, setAccountReady] = useState(false);
    const [accountError, setAccountError] = useState<ApiError | null>(null);
    const [showStatus, setShowStatus] = useState(false);
    const [nextStatus, setNextStatus] = useState<EmployeeStatus | ''>('');
    const [statusReason, setStatusReason] = useState('');
    const [lastEmploymentDay, setLastEmploymentDay] = useState('');
    const [statusBusy, setStatusBusy] = useState(false);
    const [statusError, setStatusError] = useState<ApiError | null>(null);
    const statusErrorSummary = useRef<HTMLDivElement>(null);
    const lastEmploymentDayInput = useRef<HTMLInputElement>(null);
    const lastEmploymentDayError = fieldError(statusError, 'resigned_date');
    const dateOnlyError = statusError?.status === 422 && lastEmploymentDayError !== undefined && Object.keys(statusError.fields).length === 1;
    useEffect(() => {
        if (!statusError) return;
        if (dateOnlyError) lastEmploymentDayInput.current?.focus();
        else statusErrorSummary.current?.focus();
    }, [dateOnlyError, statusError]);
    const { active, open } = usePageTab<Tab>(tabs, 'summary');
    const [openedTabs, setOpenedTabs] = useState(() => new Set([active]));
    const shortcutTarget = useRef<Tab>(null);
    if (!openedTabs.has(active)) setOpenedTabs(new Set([...openedTabs, active]));
    const searchAccounts = useCallback((params: LookupLoadParams) => searchEmployeeAccounts(id, params), [id]);

    const focusSection = useCallback((section: Tab) => {
        const picker = document.getElementById(`${tabsId}-section-select`);
        const target = picker?.getClientRects().length ? picker : document.getElementById(`${tabsId}-${section}-tab`);
        target?.focus();
    }, [tabsId]);

    useEffect(() => {
        if (shortcutTarget.current === active) {
            shortcutTarget.current = null;
            focusSection(active);
        }
    }, [active, focusSection]);

    function openSection(section: Tab) {
        if (active === section) focusSection(section);
        else {
            shortcutTarget.current = section;
            open(section);
        }
    }

    useEffect(() => {
        const controller = new AbortController();
        queueMicrotask(() => {
            if (controller.signal.aborted) return;
            setLoading(true);
            setError(null);
        });
        getEmployee(id, controller.signal)
            .then((value) => {
                if (!controller.signal.aborted) setEmployee(value);
            })
            .catch((requestError) => {
                if (!controller.signal.aborted) setError(toApiError(requestError));
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });

        return () => controller.abort();
    }, [id]);

    if (loading) return <LoadingState label="Loading employee..." />;
    if (!employee) return <ErrorAlert error={error} inline />;

    const statusOptions = (employee.allowed_status_transitions ?? []).map((status) => ({
        value: status,
        label: status[0].toUpperCase() + status.slice(1).replaceAll('_', ' '),
    }));
    const needsLastEmploymentDay = employee.status === 'terminated' && !employee.resigned_date;
    const statusAction = needsLastEmploymentDay ? 'Record last employment day' : 'Change employment status';

    const saveStatus = async () => {
        if (!nextStatus || statusBusy) return;
        setStatusError(null);
        setStatusBusy(true);
        try {
            setEmployee(await changeEmployeeStatus(
                id, nextStatus, employee.row_version, statusReason.trim() || undefined,
                nextStatus === 'terminated' ? lastEmploymentDay : undefined,
            ));
            setShowStatus(false);
            openSection('history');
        } catch (requestError) {
            setStatusError(toApiError(requestError));
        } finally {
            setStatusBusy(false);
        }
    };

    const openAccount = async () => {
        setShowAccount(true);
        setAccountReady(false);
        setAccountError(null);
        setAccountBusy(true);
        try {
            setAccount(await getEmployeeAccount(id));
            setAccountReady(true);
        } catch (requestError) {
            setAccountError(toApiError(requestError));
        } finally {
            setAccountBusy(false);
        }
    };

    const saveAccount = async () => {
        setAccountError(null);
        setAccountBusy(true);
        try {
            setEmployee(await linkEmployeeAccount(id, account?.id ?? null, employee.row_version));
            setShowAccount(false);
        } catch (requestError) {
            setAccountError(toApiError(requestError));
        } finally {
            setAccountBusy(false);
        }
    };

    return (
        <div>
            <ContentHeader
                title={employee.display_name}
                description={`${employee.employee_number} / ${employee.designation?.name ?? 'No designation'}`}
                badge={<StatusBadge status={employee.status} />}
                actions={canUpdate && employee.status !== 'terminated' ? <LinkButton to={`/hr/employees/${id}/edit${active === 'summary' ? '' : `?tab=${active}`}`}>Edit</LinkButton> : undefined}
            />
            <ErrorAlert error={error} />
            <EntityDetailLayout actions={<>
                {canUpdate && (statusOptions.length > 0 || needsLastEmploymentDay) && <Button variant="secondary" className="w-full" onClick={() => {
                    setNextStatus(needsLastEmploymentDay ? 'terminated' : '');
                    setStatusReason('');
                    setLastEmploymentDay(employee.resigned_date ?? '');
                    setStatusError(null);
                    setShowStatus(true);
                }}>{statusAction}</Button>}
                {canLinkAccount && <Button variant="secondary" className="w-full" onClick={() => void openAccount()}>Manage sign-in account</Button>}
                {canOpenServiceJobs && <LinkButton to="/vehicle-service/jobs" variant="secondary" className="w-full">Assign service job</LinkButton>}
                <Button type="button" variant="secondary" className="w-full" onClick={() => openSection('availability')}>Check availability</Button>
                <Button type="button" variant="secondary" className="w-full" onClick={() => openSection('licenses')}>Review licenses</Button>
            </>}>
                <Panel className="p-0">
                    <Tabs<Tab> id={tabsId} active={active} onChange={open} tabs={tabs} ariaLabel="Employee profile sections" className="px-5 pt-3 sm:px-0 sm:pt-0" mobileSelector />
                    <div className="p-5">
                        <TabPanel tabsId={tabsId} tabId="summary" active={active}><EmployeeSummaryCard employee={employee} /></TabPanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="contacts" active={active}>{openedTabs.has('contacts') && <EmployeeContactTab employeeId={id} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="addresses" active={active}>{openedTabs.has('addresses') && <EmployeeAddressTab employeeId={id} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="documents" active={active}>{openedTabs.has('documents') && <EmployeeDocumentTab employeeId={id} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="skills" active={active}>{openedTabs.has('skills') && <EmployeeSkillTab employeeId={id} canManage={canUpdate} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="certifications" active={active}>{openedTabs.has('certifications') && <EmployeeCertificationTab employeeId={id} canManage={canUpdate} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="licenses" active={active}>{openedTabs.has('licenses') && <EmployeeLicenseTab employeeId={id} canManage={canUpdate} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="rates" active={active}>{openedTabs.has('rates') && <EmployeeRateTab employeeId={id} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="availability" active={active}>{openedTabs.has('availability') && <EmployeeAvailabilityTab employee={employee} onEmployeeChange={setEmployee} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="credentials" active={active}>{openedTabs.has('credentials') && <EmployeeCredentialTab employeeId={id} canManage={canUpdate} />}</EmployeeProfilePanel>
                        <EmployeeProfilePanel tabsId={tabsId} tabId="history" active={active}>{openedTabs.has('history') && <EmployeeStatusHistoryTab employeeId={id} employeeVersion={employee.row_version} />}</EmployeeProfilePanel>
                    </div>
                </Panel>
            </EntityDetailLayout>
            <Modal open={showStatus} title={statusAction} closeDisabled={statusBusy} onClose={() => setShowStatus(false)}>
                <form className="space-y-4" onSubmit={(event) => { event.preventDefault(); void saveStatus(); }}>
                    {statusError && !dateOnlyError && <div ref={statusErrorSummary} tabIndex={-1}>
                        <ErrorAlert error={statusError} inline showToast={false} />
                    </div>}
                    {!needsLastEmploymentDay && <Select label="New status" value={nextStatus} onChange={(event) => {
                        setNextStatus(event.target.value as EmployeeStatus | '');
                        if (dateOnlyError) setStatusError(null);
                    }} options={statusOptions} required />}
                    {nextStatus === 'terminated' && <Input
                        ref={lastEmploymentDayInput}
                        label="Last employment day"
                        type="date"
                        required
                        min={employee.joined_date || undefined}
                        max={businessDateInputValue()}
                        value={lastEmploymentDay}
                        onChange={(event) => {
                            setLastEmploymentDay(event.target.value);
                            if (dateOnlyError) setStatusError(null);
                        }}
                        error={lastEmploymentDayError}
                        hint="This date is included in the employee’s employment period."
                    />}
                    <Textarea label="Reason" value={statusReason} onChange={(event) => setStatusReason(event.target.value)} />
                    {nextStatus === 'terminated' && !needsLastEmploymentDay && <p className="text-sm text-rose-800">Termination is permanent. The employee’s record and status history are retained.</p>}
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" disabled={statusBusy} onClick={() => setShowStatus(false)}>Cancel</Button>
                        <Button type="submit" variant={nextStatus === 'terminated' && !needsLastEmploymentDay ? 'danger' : 'primary'} loading={statusBusy}>
                            {needsLastEmploymentDay ? 'Save last employment day' : 'Save status'}
                        </Button>
                    </div>
                </form>
            </Modal>
            <Modal open={showAccount} title="Employee Sign-in Account" onClose={() => { if (!accountBusy) setShowAccount(false); }}>
                <ErrorAlert error={accountError} inline showToast={false} />
                <LookupSelect label="Tenant account" value={account} onChange={setAccount} search={searchAccounts} disabled={accountBusy || !accountReady}
                    loadOnOpen minSearchLength={0} hint="Clear the account to unlink this employee’s self-service access." />
                <div className="mt-4 flex justify-end gap-2">
                    <Button variant="secondary" disabled={accountBusy} onClick={() => setShowAccount(false)}>Cancel</Button>
                    <Button disabled={accountBusy || !accountReady} onClick={() => void saveAccount()}>Save account link</Button>
                </div>
            </Modal>
        </div>
    );
}

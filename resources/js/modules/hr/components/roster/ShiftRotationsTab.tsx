/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Select } from '@/shared/components/Select';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import { businessDateInputValue, formatBusinessDate } from '@/shared/utils/businessDate';
import {
    assignRotation,
    cancelRotationAssignment,
    createRotationStep,
    createShiftRotation,
    deleteRotationStep,
    deleteShiftRotation,
    getShiftRotation,
    listRotationAssignments,
    listShiftRotations,
    searchShiftSwapPeers,
    updateRotationAssignment,
    updateRotationStep,
    updateShiftRotation,
} from '../../hrApi';
import { SHIFT_STATUS_OPTIONS } from '../../hrConstants';
import type {
    EmployeeIdentity,
    HrShift,
    HrShiftRotation,
    HrShiftRotationAssignment,
    HrShiftRotationStep,
    ShiftStatus,
} from '../../hrTypes';
import { EmployeeLookupSelect } from '../EmployeeLookupSelect';
import { HrShiftRotationSelect } from '../HrShiftRotationSelect';
import { HrShiftSelect } from '../HrShiftSelect';
import { extractHrApiError } from './rosterError';

interface ShiftRotationsTabProps {
    canManage: boolean;
}

export function ShiftRotationsTab({ canManage }: ShiftRotationsTabProps) {
    const { confirm, confirmDialog } = useConfirmDialog();
    const [error, setError] = useState<string | null>(null);
    const [modalError, setModalError] = useState<string | null>(null);
    const actionError = useRef<HTMLDivElement>(null);
    const formError = useRef<HTMLDivElement>(null);

    useLayoutEffect(() => { if (error) actionError.current?.focus(); }, [error]);
    useLayoutEffect(() => { if (modalError) formError.current?.focus(); }, [modalError]);

    // Rotations state
    const [rotPage, setRotPage] = useState(1);
    const rotations = useApi((signal) => listShiftRotations({ page: rotPage, per_page: 25 }, signal), [rotPage]);

    // Rotation Modal
    const [showRotModal, setShowRotModal] = useState(false);
    const [editingRot, setEditingRot] = useState<HrShiftRotation | null>(null);
    const [rotCode, setRotCode] = useState('');
    const [rotName, setRotName] = useState('');
    const [rotCycleDays, setRotCycleDays] = useState(7);
    const [rotStatus, setRotStatus] = useState<ShiftStatus>('active');
    const [rotDesc, setRotDesc] = useState('');
    const [savingRot, setSavingRot] = useState(false);

    // Steps Modal
    const [selectedRotation, setSelectedRotation] = useState<HrShiftRotation | null>(null);
    const rotationDetails = useApi((signal) => selectedRotation ? getShiftRotation(selectedRotation.id, signal) : Promise.resolve(null),
        [selectedRotation?.id], selectedRotation !== null, false);
    const stepsRotation = rotationDetails.data?.id === selectedRotation?.id ? rotationDetails.data : selectedRotation;
    const [editingStep, setEditingStep] = useState<HrShiftRotationStep | null>(null);
    const [stepDay, setStepDay] = useState(1);
    const [stepShift, setStepShift] = useState<HrShift | null>(null);
    const [stepNotes, setStepNotes] = useState('');
    const [savingStep, setSavingStep] = useState(false);
    const stepDayInput = useRef<HTMLInputElement>(null);
    useEffect(() => { if (editingStep) stepDayInput.current?.focus(); }, [editingStep]);

    // Rotation Assignments state
    const [assignPage, setAssignPage] = useState(1);
    const [filterEmployee, setFilterEmployee] = useState<EmployeeIdentity | null>(null);
    const [filterRotation, setFilterRotation] = useState<HrShiftRotation | null>(null);

    // Assignment Modal
    const [showAssignModal, setShowAssignModal] = useState(false);
    const [editingAssign, setEditingAssign] = useState<HrShiftRotationAssignment | null>(null);
    const [assignEmployee, setAssignEmployee] = useState<EmployeeIdentity | null>(null);
    const [assignRotationObj, setAssignRotationObj] = useState<HrShiftRotation | null>(null);
    const [anchorDate, setAnchorDate] = useState(() => businessDateInputValue());
    const [assignEndDate, setAssignEndDate] = useState('');
    const [assignIsActive, setAssignIsActive] = useState(true);
    const [savingAssign, setSavingAssign] = useState(false);

    const assignments = useApi((signal) => listRotationAssignments({
        employee_id: filterEmployee?.id,
        shift_rotation_id: filterRotation?.id,
        page: assignPage,
        per_page: 25,
    }, signal), [assignPage, filterEmployee?.id, filterRotation?.id]);

    // Rotation handlers
    const openCreateRot = () => {
        setEditingRot(null);
        setRotCode('');
        setRotName('');
        setRotCycleDays(7);
        setRotStatus('active');
        setRotDesc('');
        setModalError(null);
        setShowRotModal(true);
    };

    const openEditRot = (rot: HrShiftRotation) => {
        setEditingRot(rot);
        setRotCode(rot.code);
        setRotName(rot.name);
        setRotCycleDays(rot.cycle_days);
        setRotStatus(rot.status);
        setRotDesc(rot.description ?? '');
        setModalError(null);
        setShowRotModal(true);
    };

    const handleSaveRot = async (e: React.FormEvent) => {
        e.preventDefault();
        if (savingRot) return;
        setSavingRot(true);
        setModalError(null);
        try {
            const payload = {
                code: rotCode,
                name: rotName,
                cycle_days: rotCycleDays,
                status: rotStatus,
                description: rotDesc.trim() || null,
            };
            if (editingRot) {
                await updateShiftRotation(editingRot.id, {
                    ...payload,
                    expected_version: editingRot.row_version,
                });
            } else {
                await createShiftRotation(payload);
            }
            setShowRotModal(false);
            rotations.reload();
            if (editingRot) assignments.reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to save shift rotation'));
        } finally {
            setSavingRot(false);
        }
    };

    const handleDeleteRot = async (rot: HrShiftRotation) => {
        const ok = await confirm({
            title: 'Delete Shift Rotation',
            message: `Delete rotation "${rot.code} - ${rot.name}"? Rotations in use by assignments cannot be deleted.`,
            confirmLabel: 'Delete',
        });
        if (!ok) return;
        setError(null);
        try {
            await deleteShiftRotation(rot.id, rot.row_version);
            if (rotPage > 1 && rotations.data?.data.length === 1) setRotPage(rotPage - 1);
            else rotations.reload();
        } catch (err) {
            setError(extractHrApiError(err, 'Failed to delete shift rotation'));
        }
    };

    // Steps handlers
    const openStepsModal = (rot: HrShiftRotation) => {
        setSelectedRotation(rot);
        setModalError(null);
        resetStepForm();
    };

    const resetStepForm = () => {
        setEditingStep(null);
        setStepDay(1);
        setStepShift(null);
        setStepNotes('');
    };

    const startEditStep = (step: HrShiftRotationStep) => {
        setEditingStep(step);
        setStepDay(step.day_sequence);
        setStepShift(step.shift ?? null);
        setStepNotes(step.notes ?? '');
    };

    const handleSaveStep = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!stepsRotation || savingStep || rotationDetails.loading || rotationDetails.error) return;
        setSavingStep(true);
        setModalError(null);
        try {
            const payload = {
                day_sequence: stepDay,
                shift_id: stepShift?.id ?? null,
                notes: stepNotes.trim() || null,
            };
            if (editingStep) {
                await updateRotationStep(stepsRotation.id, editingStep.id, {
                    ...payload,
                    expected_version: editingStep.row_version,
                });
            } else {
                await createRotationStep(stepsRotation.id, payload);
            }
            resetStepForm();
            rotationDetails.reload();
            rotations.reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to save rotation step'));
        } finally {
            setSavingStep(false);
        }
    };

    const handleDeleteStep = async (step: HrShiftRotationStep) => {
        if (!stepsRotation || rotationDetails.loading || rotationDetails.error) return;
        const ok = await confirm({
            title: 'Delete Rotation Step',
            message: `Delete Day ${step.day_sequence} step?`,
            confirmLabel: 'Delete',
        });
        if (!ok) return;
        setModalError(null);
        try {
            await deleteRotationStep(stepsRotation.id, step.id, step.row_version);
            if (editingStep?.id === step.id) resetStepForm();
            rotationDetails.reload();
            rotations.reload();
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to delete rotation step'));
        }
    };

    // Rotation Assignment handlers
    const openCreateAssign = () => {
        setEditingAssign(null);
        setAssignEmployee(null);
        setAssignRotationObj(null);
        setAnchorDate(businessDateInputValue());
        setAssignEndDate('');
        setAssignIsActive(true);
        setModalError(null);
        setShowAssignModal(true);
    };

    const openEditAssign = (item: HrShiftRotationAssignment) => {
        setEditingAssign(item);
        setAssignEmployee(item.employee ?? null);
        setAssignRotationObj(item.rotation ?? null);
        setAnchorDate(item.anchor_date.slice(0, 10));
        setAssignEndDate(item.end_date ? item.end_date.slice(0, 10) : '');
        setAssignIsActive(item.is_active);
        setModalError(null);
        setShowAssignModal(true);
    };

    const handleSaveAssign = async (e: React.FormEvent) => {
        e.preventDefault();
        if (!assignRotationObj || (!editingAssign && !assignEmployee) || savingAssign) return;
        setSavingAssign(true);
        setModalError(null);
        try {
            if (editingAssign) {
                await updateRotationAssignment(editingAssign.id, {
                    shift_rotation_id: assignRotationObj.id,
                    anchor_date: anchorDate,
                    end_date: assignEndDate || null,
                    is_active: assignIsActive,
                    expected_version: editingAssign.row_version,
                });
            } else if (assignEmployee) {
                await assignRotation({
                    employee_id: assignEmployee.id,
                    shift_rotation_id: assignRotationObj.id,
                    anchor_date: anchorDate,
                    end_date: assignEndDate || null,
                });
            }
            setShowAssignModal(false);
            if (editingAssign || assignPage === 1) assignments.reload();
            else setAssignPage(1);
        } catch (err) {
            setModalError(extractHrApiError(err, 'Failed to save rotation assignment'));
        } finally {
            setSavingAssign(false);
        }
    };

    const handleCancelAssign = async (item: HrShiftRotationAssignment) => {
        const ok = await confirm({
            title: 'Deactivate Rotation Assignment',
            message: `Deactivate rotation "${item.rotation?.name ?? ''}" for ${item.employee?.display_name ?? 'employee'}?`,
            confirmLabel: 'Deactivate',
        });
        if (!ok) return;
        setError(null);
        try {
            await cancelRotationAssignment(item.id, item.row_version);
            assignments.reload();
        } catch (err) {
            setError(extractHrApiError(err, 'Failed to deactivate rotation assignment'));
        }
    };

    const rotationActions = (rotation: HrShiftRotation) => <div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" size="sm" onClick={() => openStepsModal(rotation)}>Steps</Button>
        {canManage && <>
            <Button variant="secondary" size="sm" onClick={() => openEditRot(rotation)}>Edit</Button>
            <Button variant="danger" size="sm" onClick={() => void handleDeleteRot(rotation)}>Delete</Button>
        </>}
    </div>;
    const rotationColumns: DataColumn<HrShiftRotation>[] = [
        { key: 'rotation', header: 'Rotation', render: (rotation) => <div className="wrap-anywhere">
            <div className="font-semibold text-slate-900">{rotation.name}</div>
            <div className="text-xs text-slate-600">{rotation.code}</div>
        </div> },
        { key: 'cycle', header: 'Cycle length', render: (rotation) => `${rotation.cycle_days} ${rotation.cycle_days === 1 ? 'day' : 'days'}` },
        { key: 'steps', header: 'Steps', render: (rotation) => rotation.steps?.length ?? '—' },
        { key: 'status', header: 'Status', render: (rotation) => <StatusBadge status={rotation.status} /> },
        { key: 'actions', header: 'Actions', mobile: false, className: 'text-right', render: rotationActions },
    ];

    const assignmentActions = (assignment: HrShiftRotationAssignment) => <div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" size="sm" onClick={() => openEditAssign(assignment)}>Edit</Button>
        {assignment.is_active && <Button variant="danger" size="sm" onClick={() => void handleCancelAssign(assignment)}>Deactivate</Button>}
    </div>;
    const assignmentColumns: DataColumn<HrShiftRotationAssignment>[] = [
        { key: 'employee', header: 'Employee', render: (assignment) => <div className="wrap-anywhere">
            <div className="font-medium text-slate-900">{assignment.employee?.display_name ?? '—'}</div>
            {assignment.employee && <div className="text-xs text-slate-600">{assignment.employee.employee_number}</div>}
        </div> },
        { key: 'rotation', header: 'Rotation', render: (assignment) => <div className="wrap-anywhere">
            <div className="font-medium text-slate-900">{assignment.rotation?.name ?? '—'}</div>
            {assignment.rotation && <div className="text-xs text-slate-600">{assignment.rotation.code}</div>}
        </div> },
        { key: 'anchor', header: 'Anchor date', render: (assignment) => formatBusinessDate(assignment.anchor_date.slice(0, 10)) },
        { key: 'end', header: 'End date', render: (assignment) => assignment.end_date ? formatBusinessDate(assignment.end_date.slice(0, 10)) : 'Ongoing' },
        { key: 'status', header: 'Status', render: (assignment) => <StatusBadge status={assignment.is_active ? 'active' : 'inactive'} /> },
    ];
    if (canManage) assignmentColumns.push({ key: 'actions', header: 'Actions', mobile: false, className: 'text-right', render: assignmentActions });

    const stepActions = (step: HrShiftRotationStep) => <div className="flex flex-wrap justify-end gap-2">
        <Button variant="secondary" size="sm" disabled={savingStep} onClick={() => startEditStep(step)}>Edit</Button>
        <Button variant="danger" size="sm" disabled={savingStep} onClick={() => void handleDeleteStep(step)}>Delete</Button>
    </div>;
    const stepColumns: DataColumn<HrShiftRotationStep>[] = [
        { key: 'day', header: 'Cycle day', render: (step) => `Day ${step.day_sequence}` },
        { key: 'shift', header: 'Shift', render: (step) => <span className="wrap-anywhere">{step.shift ? `${step.shift.code} · ${step.shift.name}` : 'Rest day'}</span> },
        { key: 'notes', header: 'Notes', render: (step) => <span className="wrap-anywhere">{step.notes || '—'}</span> },
    ];
    if (canManage) stepColumns.push({ key: 'actions', header: 'Actions', mobile: false, className: 'text-right', render: stepActions });

    return (
        <div className="space-y-8">
            {confirmDialog}
            {error && <div ref={actionError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-4 text-sm text-rose-700" role="alert">{error}</div>}

            {/* Section 1: Shift Rotations */}
            <div className="space-y-4">
                <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                    <h2 className="text-base font-semibold text-slate-900">Shift rotation patterns</h2>
                    {canManage && (
                        <Button variant="primary" size="sm" onClick={openCreateRot}>
                            New rotation
                        </Button>
                    )}
                </div>

                {rotations.error && <div className="space-y-2">
                    <ErrorAlert error={rotations.error} inline showToast={false} title="Shift rotations could not be loaded" />
                    <Button variant="secondary" onClick={rotations.reload}>Retry rotations</Button>
                </div>}
                {rotations.loading && <LoadingState label="Loading shift rotations..." />}
                {rotations.data && <>
                    <DataTable rows={rotations.data.data} columns={rotationColumns} rowKey={(rotation) => rotation.id}
                        emptyMessage="No shift rotations configured." mobileActions={rotationActions} />
                    <Pagination meta={rotations.data.meta} onPageChange={setRotPage} disabled={rotations.loading} />
                </>}
            </div>

            {/* Section 2: Rotation Assignments */}
            <div className="space-y-4">
                <div className="flex flex-wrap items-end justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs">
                    <div className="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-2">
                        <EmployeeLookupSelect
                            label="Filter by Employee"
                            value={filterEmployee}
                            loadEmployees={searchShiftSwapPeers}
                            onChange={(val) => {
                                setFilterEmployee(val);
                                setAssignPage(1);
                            }}
                        />
                        <HrShiftRotationSelect
                            label="Filter by Rotation"
                            value={filterRotation}
                            onChange={(val) => {
                                setFilterRotation(val);
                                setAssignPage(1);
                            }}
                        />
                    </div>
                    {canManage && (
                        <Button variant="primary" size="sm" onClick={openCreateAssign}>
                            Assign rotation
                        </Button>
                    )}
                </div>

                {assignments.error && <div className="space-y-2">
                    <ErrorAlert error={assignments.error} inline showToast={false} title="Rotation assignments could not be loaded" />
                    <Button variant="secondary" onClick={assignments.reload}>Retry assignments</Button>
                </div>}
                {assignments.loading && <LoadingState label="Loading rotation assignments..." />}
                {assignments.data && <>
                    <DataTable rows={assignments.data.data} columns={assignmentColumns} rowKey={(assignment) => assignment.id}
                        emptyMessage="No rotation assignments found." mobileActions={canManage ? assignmentActions : undefined} />
                    <Pagination meta={assignments.data.meta} onPageChange={setAssignPage} disabled={assignments.loading} />
                </>}
            </div>

            {/* Create / Edit Rotation Modal */}
            <Modal open={showRotModal} title={editingRot ? `Edit rotation ${editingRot.code}` : 'Create shift rotation'} closeDisabled={savingRot} onClose={() => setShowRotModal(false)}>
                <form onSubmit={handleSaveRot} className="space-y-4">
                    {modalError && <div ref={formError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <Input label="Code" value={rotCode} onChange={(event) => setRotCode(event.target.value)} maxLength={64} required />
                        <div className="sm:col-span-2">
                            <Input label="Name" value={rotName} onChange={(event) => setRotName(event.target.value)} maxLength={100} required />
                        </div>
                    </div>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <Input label="Cycle length (days)" type="number" min={1} max={365} value={rotCycleDays}
                            hint={editingRot && rotCycleDays >= 1 && rotCycleDays < editingRot.cycle_days ? `Saving removes any steps after day ${rotCycleDays}.` : undefined}
                            onChange={(event) => setRotCycleDays(Number(event.target.value))} required />
                        <Select label="Status" value={rotStatus} options={[...SHIFT_STATUS_OPTIONS]} placeholder={null}
                            onChange={(event) => setRotStatus(event.target.value as ShiftStatus)} />
                    </div>
                    <Textarea label="Description" rows={2} value={rotDesc} onChange={(event) => setRotDesc(event.target.value)} />
                    <div className="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={savingRot} onClick={() => setShowRotModal(false)}>Cancel</Button>
                        <Button type="submit" variant="primary" loading={savingRot}>
                            {editingRot ? 'Update Rotation' : 'Create Rotation'}
                        </Button>
                    </div>
                </form>
            </Modal>

            {/* Rotation Steps Modal */}
            <Modal
                open={stepsRotation !== null}
                title={stepsRotation ? `${stepsRotation.name} rotation steps` : 'Rotation steps'}
                onClose={() => { if (!savingStep) setSelectedRotation(null); }}
            >
                <div className="space-y-4">
                    {modalError && <div ref={formError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    {rotationDetails.error && <div className="space-y-2">
                        <ErrorAlert error={rotationDetails.error} inline showToast={false} title="Rotation steps could not be loaded" />
                        <Button variant="secondary" onClick={rotationDetails.reload}>Retry steps</Button>
                    </div>}
                    {rotationDetails.loading && <LoadingState label="Loading steps..." />}
                    {!rotationDetails.loading && !rotationDetails.error && stepsRotation && <DataTable
                        rows={stepsRotation.steps ?? []} columns={stepColumns} rowKey={(step) => step.id}
                        emptyMessage="No steps defined yet." mobileActions={canManage ? stepActions : undefined} />}

                    {canManage && stepsRotation && !rotationDetails.error && (
                        <form onSubmit={handleSaveStep} className="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-4">
                            <h4 className="text-sm font-semibold text-slate-800">
                                {editingStep ? `Edit Day ${editingStep.day_sequence}` : 'Add Rotation Step'}
                            </h4>
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <Input ref={stepDayInput} label={`Cycle day (1–${stepsRotation.cycle_days})`} type="number" min={1} max={stepsRotation.cycle_days}
                                    value={stepDay} onChange={(event) => setStepDay(Number(event.target.value))} required />
                                <div className="sm:col-span-2">
                                    <HrShiftSelect label="Shift (leave empty for Rest Day)" value={stepShift} onChange={setStepShift} />
                                </div>
                            </div>
                            <Input label="Notes (optional)" value={stepNotes} maxLength={255}
                                onChange={(event) => setStepNotes(event.target.value)} />
                            <div className="flex justify-end gap-2">
                                {editingStep && (
                                    <Button type="button" variant="secondary" size="sm" onClick={resetStepForm}>Cancel Edit</Button>
                                )}
                                <Button type="submit" variant="primary" size="sm" loading={savingStep} disabled={rotationDetails.loading}>
                                    {editingStep ? 'Update Step' : 'Add Step'}
                                </Button>
                            </div>
                        </form>
                    )}
                </div>
            </Modal>

            {/* Assign / Edit Rotation Assignment Modal */}
            <Modal open={showAssignModal} title={editingAssign ? 'Edit rotation assignment' : 'Assign rotation to employee'} closeDisabled={savingAssign} onClose={() => setShowAssignModal(false)}>
                <form onSubmit={handleSaveAssign} className="space-y-4">
                    {modalError && <div ref={formError} tabIndex={-1} className="rounded-md border border-rose-200 bg-rose-50 p-3 text-sm text-rose-700" role="alert">{modalError}</div>}
                    {editingAssign ? (
                        <div>
                            <p className="text-sm font-medium text-slate-700">Employee</p>
                            <div className="mt-1 rounded-md border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-700">
                                {assignEmployee?.display_name ?? '-'} {assignEmployee?.employee_number ? `(${assignEmployee.employee_number})` : ''}
                            </div>
                        </div>
                    ) : (
                        <EmployeeLookupSelect label="Employee" value={assignEmployee} onChange={setAssignEmployee} loadEmployees={searchShiftSwapPeers} />
                    )}
                    <HrShiftRotationSelect label="Shift Rotation" value={assignRotationObj} onChange={setAssignRotationObj} />
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <Input label="Anchor date (day 1)" type="date" value={anchorDate}
                            onChange={(event) => setAnchorDate(event.target.value)} required />
                        <Input label="End date (optional)" type="date" value={assignEndDate} min={anchorDate || undefined}
                            onChange={(event) => setAssignEndDate(event.target.value)} />
                    </div>
                    {editingAssign && (
                        <label className="flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" checked={assignIsActive} onChange={(e) => setAssignIsActive(e.target.checked)} />
                            Active assignment
                        </label>
                    )}
                    <div className="flex flex-wrap justify-end gap-2 border-t border-slate-100 pt-4">
                        <Button type="button" variant="secondary" disabled={savingAssign} onClick={() => setShowAssignModal(false)}>Cancel</Button>
                        <Button type="submit" variant="primary" loading={savingAssign} disabled={!assignRotationObj || (!editingAssign && !assignEmployee)}>
                            {editingAssign ? 'Update Assignment' : 'Assign Rotation'}
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}

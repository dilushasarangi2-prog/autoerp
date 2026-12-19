/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { GenericLookupSelect } from '@/shared/components/GenericLookupSelect';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Modal } from '@/shared/components/Modal';
import { Pagination } from '@/shared/components/Pagination';
import { Panel } from '@/shared/components/Panel';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { Textarea } from '@/shared/components/Textarea';
import { useApi } from '@/shared/hooks/useApi';
import type { LookupLoader } from '@/shared/types/lookup';
import {
    createAttendanceGeofence,
    createAttendanceKiosk,
    deleteAttendanceGeofence,
    deleteAttendanceKiosk,
    listAttendanceGeofences,
    listAttendanceKiosks,
    updateAttendanceGeofence,
    updateAttendanceKiosk,
} from '../../hrApi';
import type { HrAttendanceGeofence, HrAttendanceKiosk } from '../../hrTypes';

const PAGE_SIZE = 25;
const searchGeofences: LookupLoader<HrAttendanceGeofence> = ({ search, page, perPage, signal }) =>
    listAttendanceGeofences({ search, page, per_page: perPage }, signal);

interface Props {
    canManage: boolean;
    onKiosksChanged?: () => void;
}

export function GeofencesAndKiosksTab({ canManage, onKiosksChanged }: Props) {
    const [geofencePage, setGeofencePage] = useState(1);
    const [kioskPage, setKioskPage] = useState(1);
    const [error, setError] = useState<ApiError | null>(null);
    const [modalError, setModalError] = useState<ApiError | null>(null);
    const { confirm, confirmDialog } = useConfirmDialog();

    // Geofence modal state
    const [showGeofenceModal, setShowGeofenceModal] = useState(false);
    const [editingGeofence, setEditingGeofence] = useState<HrAttendanceGeofence | null>(null);
    const [gfName, setGfName] = useState('');
    const [gfCode, setGfCode] = useState('');
    const [gfLatitude, setGfLatitude] = useState('');
    const [gfLongitude, setGfLongitude] = useState('');
    const [gfRadius, setGfRadius] = useState(150);
    const [gfIpWhitelist, setGfIpWhitelist] = useState('');
    const [gfNotes, setGfNotes] = useState('');
    const [gfActive, setGfActive] = useState(true);
    const [gfSubmitting, setGfSubmitting] = useState(false);

    // Kiosk modal state
    const [showKioskModal, setShowKioskModal] = useState(false);
    const [editingKiosk, setEditingKiosk] = useState<HrAttendanceKiosk | null>(null);
    const [kioskCode, setKioskCode] = useState('');
    const [kioskName, setKioskName] = useState('');
    const [kioskRotation, setKioskRotation] = useState(20);
    const [kioskGeofence, setKioskGeofence] = useState<{ id: number | null; option: HrAttendanceGeofence | null }>({ id: null, option: null });
    const [kioskActive, setKioskActive] = useState(true);
    const [kioskSubmitting, setKioskSubmitting] = useState(false);

    const geofences = useApi(async (signal) => {
        const result = await listAttendanceGeofences({ page: geofencePage, per_page: PAGE_SIZE }, signal);
        const lastPage = result.meta?.last_page;
        if (!signal.aborted && lastPage !== undefined && geofencePage > lastPage) setGeofencePage(lastPage);
        return result;
    }, [geofencePage]);

    const kiosks = useApi(async (signal) => {
        const result = await listAttendanceKiosks({ page: kioskPage, per_page: PAGE_SIZE }, signal);
        const lastPage = result.meta?.last_page;
        if (!signal.aborted && lastPage !== undefined && kioskPage > lastPage) setKioskPage(lastPage);
        return result;
    }, [kioskPage]);

    function reloadLists() {
        geofences.reload();
        kiosks.reload();
    }

    const openCreateGeofence = () => {
        setEditingGeofence(null);
        setGfName('');
        setGfCode('');
        setGfLatitude('');
        setGfLongitude('');
        setGfRadius(150);
        setGfIpWhitelist('');
        setGfNotes('');
        setGfActive(true);
        setModalError(null);
        setShowGeofenceModal(true);
    };

    const openEditGeofence = (gf: HrAttendanceGeofence) => {
        setEditingGeofence(gf);
        setGfName(gf.name);
        setGfCode(gf.code);
        setGfLatitude(String(gf.latitude));
        setGfLongitude(String(gf.longitude));
        setGfRadius(gf.radius_meters);
        setGfIpWhitelist(gf.ip_whitelist ?? '');
        setGfNotes(gf.notes ?? '');
        setGfActive(gf.is_active);
        setModalError(null);
        setShowGeofenceModal(true);
    };

    const handleSaveGeofence = async (e: FormEvent) => {
        e.preventDefault();
        if (!canManage || gfSubmitting) return;
        setGfSubmitting(true);
        setModalError(null);
        try {
            const payload = {
                name: gfName.trim(),
                code: gfCode.trim().toUpperCase(),
                latitude: Number(gfLatitude),
                longitude: Number(gfLongitude),
                radius_meters: Number(gfRadius),
                ip_whitelist: gfIpWhitelist.trim() || null,
                notes: gfNotes.trim() || null,
                is_active: gfActive,
            };
            if (editingGeofence) {
                await updateAttendanceGeofence(editingGeofence.id, {
                    ...payload,
                    expected_version: editingGeofence.row_version,
                });
            } else {
                await createAttendanceGeofence(payload);
            }
            setShowGeofenceModal(false);
            reloadLists();
        } catch (err: unknown) {
            setModalError(toApiError(err));
        } finally {
            setGfSubmitting(false);
        }
    };

    const handleDeleteGeofence = async (gf: HrAttendanceGeofence) => {
        if (!canManage) return;
        const ok = await confirm({
            title: 'Delete Geofence',
            message: `Delete geofence "${gf.name}" (${gf.code})?`,
            confirmLabel: 'Delete',
            danger: true,
        });
        if (!ok) return;
        setError(null);
        try {
            await deleteAttendanceGeofence(gf.id, gf.row_version);
            reloadLists();
        } catch (err: unknown) {
            setError(toApiError(err));
        }
    };

    const openCreateKiosk = () => {
        setEditingKiosk(null);
        setKioskCode('');
        setKioskName('');
        setKioskRotation(20);
        setKioskGeofence({ id: null, option: null });
        setKioskActive(true);
        setModalError(null);
        setShowKioskModal(true);
    };

    const openEditKiosk = (kiosk: HrAttendanceKiosk) => {
        setEditingKiosk(kiosk);
        setKioskCode(kiosk.kiosk_code);
        setKioskName(kiosk.name);
        setKioskRotation(kiosk.rotation_seconds);
        setKioskGeofence({ id: kiosk.geofence_id ?? null, option: kiosk.geofence ?? null });
        setKioskActive(kiosk.is_active);
        setModalError(null);
        setShowKioskModal(true);
    };

    const handleSaveKiosk = async (e: FormEvent) => {
        e.preventDefault();
        if (!canManage || kioskSubmitting) return;
        setKioskSubmitting(true);
        setModalError(null);
        try {
            const payload = {
                kiosk_code: kioskCode.trim().toUpperCase(),
                name: kioskName.trim(),
                rotation_seconds: Number(kioskRotation),
                geofence_id: kioskGeofence.id,
                is_active: kioskActive,
            };
            if (editingKiosk) {
                await updateAttendanceKiosk(editingKiosk.id, {
                    ...payload,
                    expected_version: editingKiosk.row_version,
                });
            } else {
                await createAttendanceKiosk(payload);
            }
            setShowKioskModal(false);
            reloadLists();
            onKiosksChanged?.();
        } catch (err: unknown) {
            setModalError(toApiError(err));
        } finally {
            setKioskSubmitting(false);
        }
    };

    const handleDeleteKiosk = async (kiosk: HrAttendanceKiosk) => {
        if (!canManage) return;
        const ok = await confirm({
            title: 'Delete Kiosk',
            message: `Delete kiosk "${kiosk.name}" (${kiosk.kiosk_code})?`,
            confirmLabel: 'Delete',
            danger: true,
        });
        if (!ok) return;
        setError(null);
        try {
            await deleteAttendanceKiosk(kiosk.id, kiosk.row_version);
            reloadLists();
            onKiosksChanged?.();
        } catch (err: unknown) {
            setError(toApiError(err));
        }
    };

    const geofenceActions = canManage ? (record: HrAttendanceGeofence) => (
        <div className="flex flex-wrap gap-2 md:justify-end">
            <Button size="sm" variant="secondary" onClick={() => openEditGeofence(record)}>Edit</Button>
            <Button size="sm" variant="danger" onClick={() => void handleDeleteGeofence(record)}>Delete</Button>
        </div>
    ) : undefined;
    const kioskActions = canManage ? (record: HrAttendanceKiosk) => (
        <div className="flex flex-wrap gap-2 md:justify-end">
            <Button size="sm" variant="secondary" onClick={() => openEditKiosk(record)}>Edit</Button>
            <Button size="sm" variant="danger" onClick={() => void handleDeleteKiosk(record)}>Delete</Button>
        </div>
    ) : undefined;

    const geofenceColumns: DataColumn<HrAttendanceGeofence>[] = [
        { key: 'name', header: 'Geofence', render: (record) => <div className="wrap-anywhere">
            <p className="font-medium">{record.name}</p><p className="text-xs text-slate-600">{record.code}</p>
        </div> },
        { key: 'coordinates', header: 'Coordinates', render: (record) => `${record.latitude}, ${record.longitude}` },
        { key: 'radius', header: 'Radius', render: (record) => `${record.radius_meters} m` },
        { key: 'status', header: 'Status', render: (record) => <StatusBadge status={record.is_active ? 'active' : 'inactive'} /> },
    ];
    if (geofenceActions) geofenceColumns.push({ key: 'actions', header: 'Actions', className: 'text-right', mobile: false, render: geofenceActions });

    const kioskColumns: DataColumn<HrAttendanceKiosk>[] = [
        { key: 'name', header: 'Kiosk', render: (record) => <div className="wrap-anywhere">
            <p className="font-medium">{record.name}</p><p className="text-xs text-slate-600">{record.kiosk_code}</p>
        </div> },
        { key: 'geofence', header: 'Geofence', render: (record) => <span className="wrap-anywhere">
            {record.geofence ? `${record.geofence.name} (${record.geofence.code})` : record.geofence_id ? 'Unavailable' : 'Unassigned'}
        </span> },
        { key: 'rotation', header: 'Rotation', render: (record) => `${record.rotation_seconds} seconds` },
        { key: 'status', header: 'Status', render: (record) => <StatusBadge status={record.is_active ? 'active' : 'inactive'} /> },
    ];
    if (kioskActions) kioskColumns.push({ key: 'actions', header: 'Actions', className: 'text-right', mobile: false, render: kioskActions });

    return (
        <div className="space-y-4">
            <ErrorAlert error={error} inline />

            <Panel title="Attendance geofences" description="Set GPS boundaries and optional IP allowlists for attendance capture."
                headerAction={canManage ? <Button onClick={openCreateGeofence}>New geofence</Button> : undefined}>
                <ErrorAlert error={geofences.error} inline />
                {geofences.loading ? <LoadingState label="Loading geofences..." /> : <DataTable
                    rows={geofences.data?.data ?? []} columns={geofenceColumns} rowKey={(record) => record.id}
                    mobileActions={geofenceActions} emptyMessage="No attendance geofences configured." />}
                <Pagination meta={geofences.data?.meta} onPageChange={setGeofencePage} disabled={geofences.loading} />
            </Panel>

            <Panel title="QR kiosks" description="Configure stationary attendance kiosks and link them to geofences."
                headerAction={canManage ? <Button onClick={openCreateKiosk}>New kiosk</Button> : undefined}>
                <ErrorAlert error={kiosks.error} inline />
                {kiosks.loading ? <LoadingState label="Loading kiosks..." /> : <DataTable
                    rows={kiosks.data?.data ?? []} columns={kioskColumns} rowKey={(record) => record.id}
                    mobileActions={kioskActions} emptyMessage="No attendance kiosks configured." />}
                <Pagination meta={kiosks.data?.meta} onPageChange={setKioskPage} disabled={kiosks.loading} />
            </Panel>

            <Modal open={showGeofenceModal} title={editingGeofence ? 'Edit Geofence' : 'New Geofence'}
                onClose={() => setShowGeofenceModal(false)} closeDisabled={gfSubmitting}>
                <form onSubmit={handleSaveGeofence} className="space-y-4">
                    <ErrorAlert error={modalError} inline showToast={false} />
                    <fieldset disabled={gfSubmitting} className="min-w-0 space-y-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Input label="Code" value={gfCode} onChange={(event) => setGfCode(event.target.value)}
                                error={fieldError(modalError, 'code')} placeholder="HQ-GATE" required />
                            <Input label="Name" value={gfName} onChange={(event) => setGfName(event.target.value)}
                                error={fieldError(modalError, 'name')} placeholder="Main office perimeter" required />
                        </div>
                        <div className="grid gap-4 sm:grid-cols-3">
                            <Input label="Latitude" type="number" min={-90} max={90} step="any" value={gfLatitude}
                                error={fieldError(modalError, 'latitude')} onChange={(event) => setGfLatitude(event.target.value)} required />
                            <Input label="Longitude" type="number" min={-180} max={180} step="any" value={gfLongitude}
                                error={fieldError(modalError, 'longitude')} onChange={(event) => setGfLongitude(event.target.value)} required />
                            <Input label="Radius (meters)" type="number" min={10} max={50000} value={gfRadius}
                                error={fieldError(modalError, 'radius_meters')} onChange={(event) => setGfRadius(Number(event.target.value))} required />
                        </div>
                        <Input label="IP allowlist" value={gfIpWhitelist} onChange={(event) => setGfIpWhitelist(event.target.value)}
                            error={fieldError(modalError, 'ip_whitelist')} placeholder="192.168.1.0/24" />
                        <Textarea label="Notes" rows={2} value={gfNotes} onChange={(event) => setGfNotes(event.target.value)} />
                        <label className="flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" checked={gfActive} onChange={(event) => setGfActive(event.target.checked)} />
                            Active
                        </label>
                    </fieldset>
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" onClick={() => setShowGeofenceModal(false)} disabled={gfSubmitting}>Cancel</Button>
                        <Button type="submit" loading={gfSubmitting}>Save Geofence</Button>
                    </div>
                </form>
            </Modal>

            <Modal open={showKioskModal} title={editingKiosk ? 'Edit Kiosk' : 'New Kiosk'}
                onClose={() => setShowKioskModal(false)} closeDisabled={kioskSubmitting}>
                <form onSubmit={handleSaveKiosk} className="space-y-4">
                    <ErrorAlert error={modalError} inline showToast={false} />
                    <fieldset disabled={kioskSubmitting} className="min-w-0 space-y-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Input label="Kiosk code" value={kioskCode} onChange={(event) => setKioskCode(event.target.value)}
                                error={fieldError(modalError, 'kiosk_code')} placeholder="KIOSK-LOBBY-01" required />
                            <Input label="Kiosk name" value={kioskName} onChange={(event) => setKioskName(event.target.value)}
                                error={fieldError(modalError, 'name')} placeholder="Main lobby tablet" required />
                            <GenericLookupSelect label="Linked geofence" value={kioskGeofence.option}
                                onChange={(option) => setKioskGeofence({ id: option?.id ?? null, option })}
                                search={searchGeofences}
                                formatLabel={(record) => `${record.name} (${record.code})`} loadOnOpen minSearchLength={0}
                                error={fieldError(modalError, 'geofence_id')} hint="Optional. An unlinked kiosk has no geofence restriction." />
                            <Input label="QR rotation (seconds)" type="number" min={10} max={300} value={kioskRotation}
                                error={fieldError(modalError, 'rotation_seconds')} onChange={(event) => setKioskRotation(Number(event.target.value))} required />
                        </div>
                        {kioskGeofence.id !== null && !kioskGeofence.option && <Button variant="secondary" size="sm"
                            onClick={() => setKioskGeofence({ id: null, option: null })}>Remove unavailable geofence link</Button>}
                        <label className="flex items-center gap-2 text-sm text-slate-700">
                            <input type="checkbox" checked={kioskActive} onChange={(event) => setKioskActive(event.target.checked)} />
                            Active
                        </label>
                    </fieldset>
                    <div className="flex flex-wrap justify-end gap-2">
                        <Button variant="secondary" onClick={() => setShowKioskModal(false)} disabled={kioskSubmitting}>Cancel</Button>
                        <Button type="submit" loading={kioskSubmitting}>Save Kiosk</Button>
                    </div>
                </form>
            </Modal>


            {confirmDialog}
        </div>
    );
}

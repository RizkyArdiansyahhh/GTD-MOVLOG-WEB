import { useState, useEffect } from 'react';
import {
    X,
    CheckCircle2,
    AlertCircle,
    Upload,
    MapPin,
    Calendar,
    Check,
    Clock,
    FileText,
    Image as ImageIcon,
    Trash2,
    Crosshair,
    RefreshCw,
} from 'lucide-react';
import { router, usePage } from '@inertiajs/react';
import { Button } from '@/Components/ui/button';
import type { SessionStage, MovementItem, TemplateFieldOption, TemplatePhotoSlot } from '../types';

interface MovementReportModalProps {
    sessionId: string;
    stage: SessionStage;
    movement: MovementItem;
    isOpen: boolean;
    onClose: () => void;
}

export default function MovementReportModal({
    sessionId,
    stage,
    movement,
    isOpen,
    onClose,
}: MovementReportModalProps) {
    const snapshot = stage.template_snapshot;
    const report = movement.report;

    // Tahap 6.1: Movement reports on Web are strictly read-only for all roles (Super Admin, Staff, Supervisor)
    const isReadOnly = true;

    // Field values state
    const [fieldValues, setFieldValues] = useState<Record<string, any>>({});

    // Master data dropdown options (Step 1 Barges, Step 2 Berths & Storage, Step 3 Trucks & Drivers)
    const [barges, setBarges] = useState<Array<{ id: number | string; name: string; capacity_ton?: number }>>([]);
    const [berths, setBerths] = useState<Array<{ id: number | string; name: string; port_name?: string }>>([]);
    const [storageLocations, setStorageLocations] = useState<Array<{ id: number | string; name: string; area_code?: string }>>([]);
    const [trucks, setTrucks] = useState<Array<{ id: number | string; license_plate: string; vendor_name?: string; capacity_ton?: number }>>([]);
    const [drivers, setDrivers] = useState<Array<{ id: number | string; name: string; phone?: string; license_number?: string }>>([]);
    const [isLoadingMaster, setIsLoadingMaster] = useState(false);

    // Discharge progress submission state
    const [dischargeQty, setDischargeQty] = useState('');
    const [dischargeNotes, setDischargeNotes] = useState('');
    const [isSubmittingDischarge, setIsSubmittingDischarge] = useState(false);

    // Selected files per photo slot (supports multiple images per slot)
    const [photoFiles, setPhotoFiles] = useState<Record<string, File[]>>({});
    const [previewUrls, setPreviewUrls] = useState<Record<string, string[]>>({});
    const [expandedPhoto, setExpandedPhoto] = useState<{ url: string; label: string } | null>(null);

    // GPS & Event time
    const [latitude, setLatitude] = useState<string>('');
    const [longitude, setLongitude] = useState<string>('');
    const [gpsStatus, setGpsStatus] = useState<'idle' | 'fetching' | 'success' | 'denied' | 'error'>('idle');
    const [gpsErrorMsg, setGpsErrorMsg] = useState<string | null>(null);

    const [eventAt, setEventAt] = useState<string>('');

    const [isSubmitting, setIsSubmitting] = useState(false);
    const [isCompleting, setIsCompleting] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    // Optimistic Concurrency Control (OCC) State
    const [baseVersion, setBaseVersion] = useState<number>(movement.report?.version ?? 1);
    const [conflictError, setConflictError] = useState<{
        message: string;
        serverVersion: number;
    } | null>(null);
    const [isRefreshingServer, setIsRefreshingServer] = useState(false);

    // Load active master data for dropdowns when modal opens
    useEffect(() => {
        if (!isOpen) return;

        setIsLoadingMaster(true);
        Promise.all([
            fetch('/master/barges').then((r) => r.json()).catch(() => ({ data: [] })),
            fetch('/master/berths').then((r) => r.json()).catch(() => ({ data: [] })),
            fetch('/master/storage-locations').then((r) => r.json()).catch(() => ({ data: [] })),
            fetch('/master/trucks').then((r) => r.json()).catch(() => ({ data: [] })),
            fetch('/master/drivers').then((r) => r.json()).catch(() => ({ data: [] })),
        ])
            .then(([bargeJson, berthJson, storageJson, truckJson, driverJson]) => {
                if (bargeJson.success && Array.isArray(bargeJson.data)) setBarges(bargeJson.data);
                if (berthJson.success && Array.isArray(berthJson.data)) setBerths(berthJson.data);
                if (storageJson.success && Array.isArray(storageJson.data)) setStorageLocations(storageJson.data);
                if (truckJson.success && Array.isArray(truckJson.data)) setTrucks(truckJson.data);
                if (driverJson.success && Array.isArray(driverJson.data)) setDrivers(driverJson.data);
            })
            .finally(() => {
                setIsLoadingMaster(false);
            });
    }, [isOpen]);

    // Synchronize and completely reset state whenever movement or report changes
    useEffect(() => {
        const initialFields: Record<string, any> = {};
        if (movement.report?.values) {
            Object.entries(movement.report.values).forEach(([k, v]) => {
                if (v !== null && v !== undefined) {
                    initialFields[k] = v;
                }
            });
        }
        if (!initialFields['delivery_note_date'] && (movement.report as any)?.delivery_note_date) {
            initialFields['delivery_note_date'] = String((movement.report as any).delivery_note_date).slice(0, 10);
        }
        setFieldValues(initialFields);
        setPhotoFiles({});
        setPreviewUrls({});
        setErrorMessage(null);
        setConflictError(null);
        setBaseVersion(movement.report?.version ?? 1);

        if (movement.report?.latitude && movement.report?.longitude) {
            setLatitude(String(movement.report.latitude));
            setLongitude(String(movement.report.longitude));
            setGpsStatus('success');
        } else {
            setLatitude('');
            setLongitude('');
            setGpsStatus('idle');
        }

        if (movement.report?.event_at) {
            setEventAt(movement.report.event_at.replace(' ', 'T').slice(0, 16));
        } else {
            const now = new Date();
            const localIso = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
            setEventAt(localIso);
        }
    }, [movement.id, movement.report]);

    if (!isOpen) return null;

    // Real Browser Geolocation Trigger
    const fetchBrowserGps = () => {
        if (!navigator.geolocation) {
            setGpsStatus('error');
            setGpsErrorMsg('Browser tidak mendukung Geolocation API.');
            return;
        }

        setGpsStatus('fetching');
        setGpsErrorMsg(null);

        navigator.geolocation.getCurrentPosition(
            (position) => {
                const lat = position.coords.latitude.toFixed(6);
                const lng = position.coords.longitude.toFixed(6);
                setLatitude(lat);
                setLongitude(lng);
                setGpsStatus('success');
            },
            (error) => {
                if (error.code === error.PERMISSION_DENIED) {
                    setGpsStatus('denied');
                    setGpsErrorMsg('Izin akses lokasi GPS ditolak oleh pengguna/browser.');
                } else {
                    setGpsStatus('error');
                    setGpsErrorMsg('Gagal memperoleh sinyal GPS akurat.');
                }
            },
            {
                enableHighAccuracy: true,
                timeout: 10000,
                maximumAge: 0,
            }
        );
    };

    const handleFileChange = (fieldKey: string, fileList: FileList | null) => {
        if (!fileList || fileList.length === 0) {
            return;
        }
        const addedFiles = Array.from(fileList);
        const addedPreviews = addedFiles.map((f) => URL.createObjectURL(f));
        setPhotoFiles((prev) => ({
            ...prev,
            [fieldKey]: [...(prev[fieldKey] || []), ...addedFiles],
        }));
        setPreviewUrls((prev) => ({
            ...prev,
            [fieldKey]: [...(prev[fieldKey] || []), ...addedPreviews],
        }));
    };

    const handleRemovePendingPhoto = (fieldKey: string, index: number) => {
        setPhotoFiles((prev) => {
            const list = [...(prev[fieldKey] || [])];
            list.splice(index, 1);
            const next = { ...prev };
            if (list.length > 0) next[fieldKey] = list;
            else delete next[fieldKey];
            return next;
        });
        setPreviewUrls((prev) => {
            const list = [...(prev[fieldKey] || [])];
            const [removed] = list.splice(index, 1);
            if (removed) URL.revokeObjectURL(removed);
            const next = { ...prev };
            if (list.length > 0) next[fieldKey] = list;
            else delete next[fieldKey];
            return next;
        });
    };

    const handleSetCurrentTime = () => {
        const now = new Date();
        const localIso = new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
        setEventAt(localIso);
    };

    const handleFetchLatestServerReport = async () => {
        setIsRefreshingServer(true);
        try {
            const res = await fetch(
                `/api/v1/sessions/${sessionId}/checkpoints/${stage.id}/movements/${movement.id}/report`,
                {
                    headers: { 'Accept': 'application/json' },
                }
            );
            if (res.ok) {
                const json = await res.json();
                if (json.data?.version) {
                    setBaseVersion(json.data.version);
                    setConflictError(null);
                }
            }
        } catch (_) {
        } finally {
            setIsRefreshingServer(false);
        }
    };

    const handleSave = async (e: React.FormEvent) => {
        e.preventDefault();
        setErrorMessage(null);
        setConflictError(null);
        setIsSubmitting(true);

        const formData = new FormData();
        Object.entries(fieldValues).forEach(([k, v]) => {
            if (typeof v === 'object' && v !== null) {
                formData.append(`fields[${k}]`, JSON.stringify(v));
            } else {
                formData.append(`fields[${k}]`, String(v));
            }
        });

        Object.entries(photoFiles).forEach(([k, files]) => {
            if (files.length === 1) {
                formData.append(`photos[${k}]`, files[0]);
            } else {
                files.forEach((file) => {
                    formData.append(`photos[${k}][]`, file);
                });
            }
        });

        if (latitude) formData.append('latitude', latitude);
        if (longitude) formData.append('longitude', longitude);
        if (eventAt) formData.append('event_at', eventAt);
        formData.append('base_version', String(baseVersion));

        try {
            const csrfToken = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';
            const response = await fetch(
                `/sesi-pekerja/${sessionId}/stages/${stage.id}/movements/${movement.id}/reports`,
                {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: formData,
                }
            );

            if (response.status === 409) {
                const errData = await response.json();
                setIsSubmitting(false);
                setConflictError({
                    message: errData.message || 'Laporan telah diperbarui di server oleh pengguna lain.',
                    serverVersion: errData.server_version || baseVersion + 1,
                });
                return;
            }

            if (!response.ok) {
                const errData = await response.json().catch(() => ({}));
                setIsSubmitting(false);
                setErrorMessage(errData.message || 'Gagal menyimpan laporan armada.');
                return;
            }

            setIsSubmitting(false);
            router.reload({
                only: ['stages', 'session'],
                onSuccess: () => {
                    onClose();
                },
            });
        } catch (err: any) {
            setIsSubmitting(false);
            setErrorMessage(err?.message || 'Terjadi kesalahan jaringan.');
        }
    };

    const handleAddDischargeProgress = (e: React.FormEvent) => {
        e.preventDefault();
        const qty = parseFloat(dischargeQty);
        if (isNaN(qty) || qty <= 0) return;

        setIsSubmittingDischarge(true);
        router.post(
            `/sesi-pekerja/${sessionId}/stages/${stage.id}/movements/${movement.id}/discharge-progress`,
            {
                quantity: qty,
                notes: dischargeNotes || undefined,
                event_at: eventAt || undefined,
            },
            {
                onSuccess: () => {
                    setDischargeQty('');
                    setDischargeNotes('');
                    setIsSubmittingDischarge(false);
                },
                onError: (errs) => {
                    setIsSubmittingDischarge(false);
                    setErrorMessage(errs.discharge || 'Gagal mencatat progres pembongkaran.');
                },
                preserveScroll: true,
            }
        );
    };

    const handleComplete = async () => {
        setErrorMessage(null);
        setConflictError(null);
        setIsCompleting(true);

        try {
            const csrfToken = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement)?.content || '';
            const response = await fetch(
                `/sesi-pekerja/${sessionId}/stages/${stage.id}/movements/${movement.id}/complete-report`,
                {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({
                        base_version: baseVersion,
                    }),
                }
            );

            if (response.status === 409) {
                const errData = await response.json();
                setIsCompleting(false);
                setConflictError({
                    message: errData.message || 'Laporan telah diperbarui di server oleh pengguna lain.',
                    serverVersion: errData.server_version || baseVersion + 1,
                });
                return;
            }

            if (!response.ok) {
                const errData = await response.json().catch(() => ({}));
                setIsCompleting(false);
                setErrorMessage(errData.message || 'Gagal menyelesaikan laporan armada.');
                return;
            }

            setIsCompleting(false);
            router.reload({
                only: ['stages', 'session'],
                onSuccess: () => {
                    onClose();
                },
            });
        } catch (err: any) {
            setIsCompleting(false);
            setErrorMessage(err?.message || 'Terjadi kesalahan jaringan.');
        }
    };

    const fields = snapshot?.fields ? [...snapshot.fields] : [];
    const basePhotoSlots = snapshot?.photo_slots ? [...snapshot.photo_slots] : [];

    // Fallback: If snapshot has no fields (e.g. legacy session), provide default fields per step order
    if (fields.length === 0) {
        if (stage.stage_order === 1) {
            const standardStep1Fields: TemplateFieldOption[] = [
                {
                    field_key: 'nama_tongkang',
                    label: 'Nama Tongkang',
                    field_type: 'dropdown',
                    options_source: 'barges',
                    required: true,
                    sort_order: 1,
                },
                {
                    field_key: 'status_ciqp',
                    label: 'Status CIQP (Custom, Inspection, Quarantine)',
                    field_type: 'dropdown',
                    required: true,
                    sort_order: 3,
                    options: ['CLEARED', 'IN_PROGRESS', 'PENDING', 'REJECTED'],
                },
                {
                    field_key: 'kesiapan_unit',
                    label: 'Kesiapan Unit',
                    field_type: 'multiselect',
                    required: true,
                    sort_order: 4,
                    options: ['Equipment (LCT/STS)', 'PBM (angkut pekerja)', 'Mother Vessel', 'Tongkang'],
                },
                {
                    field_key: 'equipment_sts',
                    label: 'Equipment STS',
                    field_type: 'multiselect',
                    required: true,
                    sort_order: 5,
                    options: ['Forklift', 'Sling', 'Hook', 'Fender'],
                },
                {
                    field_key: 'sandar_longside',
                    label: 'Konfirmasi Proses Sandar (Longside Barge ke MV)',
                    field_type: 'toggle',
                    required: true,
                    sort_order: 6,
                },
                {
                    field_key: 'status_bongkar',
                    label: 'Status Proses Bongkar',
                    field_type: 'dropdown',
                    required: true,
                    sort_order: 7,
                    options: ['START', 'IN_PROGRESS', 'FINISHED'],
                },
                {
                    field_key: 'jumlah_dipindah_sesi',
                    label: 'Jumlah Barang yang Dipindah Sesi Ini (Ton)',
                    field_type: 'number',
                    required: true,
                    sort_order: 8,
                },
                {
                    field_key: 'barge_cast_off',
                    label: 'Konfirmasi Barge Cast Off dari Mother Vessel',
                    field_type: 'toggle',
                    required: true,
                    sort_order: 9,
                },
            ];
            fields.push(...standardStep1Fields);
        } else if (stage.stage_order === 2) {
            const standardStep2Fields: TemplateFieldOption[] = [
                {
                    field_key: 'equipment_port',
                    label: 'Equipment Port',
                    field_type: 'multiselect',
                    required: true,
                    sort_order: 1,
                    options: ['Crane', 'Sling', 'Hook'],
                },
                {
                    field_key: 'dermaga_pelindo',
                    label: 'Dermaga Pelindo',
                    field_type: 'dropdown',
                    options_source: 'berths',
                    required: true,
                    sort_order: 2,
                },
                {
                    field_key: 'waktu_sandar',
                    label: 'Waktu Sandar di Dermaga',
                    field_type: 'datetime',
                    required: true,
                    sort_order: 3,
                },
                {
                    field_key: 'status_discharge',
                    label: 'Status Discharge Pelabuhan',
                    field_type: 'dropdown',
                    required: true,
                    sort_order: 4,
                    options: ['START', 'IN_PROGRESS', 'FINISHED'],
                },
                {
                    field_key: 'jumlah_didischarge_sesi',
                    label: 'Jumlah Didischarge Sesi Ini (Ton)',
                    field_type: 'number',
                    required: true,
                    sort_order: 5,
                },
                {
                    field_key: 'lokasi_storage',
                    label: 'Lokasi Storage / Penumpukan',
                    field_type: 'dropdown',
                    options_source: 'storage_locations',
                    required: true,
                    sort_order: 6,
                },
            ];
            fields.push(...standardStep2Fields);
        } else if (stage.stage_order === 3) {
            const standardStep3Fields: TemplateFieldOption[] = [
                {
                    field_key: 'license_plate',
                    label: 'Plat Nomor Truk',
                    field_type: 'dropdown',
                    options_source: 'trucks',
                    required: true,
                    sort_order: 1,
                },
                {
                    field_key: 'driver_name',
                    label: 'Nama Supir',
                    field_type: 'dropdown',
                    options_source: 'drivers',
                    required: true,
                    sort_order: 2,
                },
                {
                    field_key: 'packing_list_item',
                    label: 'Pilih Item Packing List',
                    field_type: 'dropdown',
                    options_source: 'packing_list_items',
                    required: true,
                    sort_order: 3,
                },
                {
                    field_key: 'quantity_moved',
                    label: 'Quantity Moved (Ton)',
                    field_type: 'number',
                    required: true,
                    sort_order: 4,
                },
                {
                    field_key: 'truk_berangkat',
                    label: 'Konfirmasi Truk Berangkat ke Site',
                    field_type: 'toggle',
                    required: true,
                    sort_order: 5,
                },
                {
                    field_key: 'delivery_note_date',
                    label: 'Tanggal Surat Jalan',
                    field_type: 'date',
                    required: false,
                    sort_order: 6,
                },
            ];
            fields.push(...standardStep3Fields);
        } else if (stage.stage_order === 4) {
            const standardStep4Fields: TemplateFieldOption[] = [
                {
                    field_key: 'nama_penerima_site',
                    label: 'Nama Penerima di Site (POD)',
                    field_type: 'text',
                    required: true,
                    sort_order: 1,
                },
                {
                    field_key: 'kondisi_barang',
                    label: 'Kondisi Barang Saat Diterima',
                    field_type: 'dropdown',
                    required: true,
                    sort_order: 2,
                    options: ['LENGKAP_DAN_BAIK', 'RUSAK', 'KURANG', 'KEMASAN_SOBEK'],
                },
            ];
            fields.push(...standardStep4Fields);
        }
    }

    // Ensure legacy Step 3 snapshots also expose Tanggal Surat Jalan (delivery_note_date)
    if (stage.stage_order === 3 && !fields.some((f) => f.field_key === 'delivery_note_date')) {
        fields.push({
            field_key: 'delivery_note_date',
            label: 'Tanggal Surat Jalan',
            field_type: 'date',
            required: false,
            sort_order: 98,
        });
    }

    // Fallback: If snapshot has no photo slots, provide default slots per step order
    if (basePhotoSlots.length === 0) {
        if (stage.stage_order === 1) {
            basePhotoSlots.push(
                { field_key: 'foto_equipment_lct', label: 'Foto Equipment LCT', field_type: 'photo', required: true, sort_order: 1 },
                { field_key: 'foto_ciqp_approval', label: 'Foto Approval CIQP', field_type: 'photo', required: false, sort_order: 2 },
                { field_key: 'foto_discharge_equipment', label: 'Foto Discharge Equipment', field_type: 'photo', required: true, sort_order: 3 },
                { field_key: 'foto_sandar_longside', label: 'Foto Sandar Longside', field_type: 'photo', required: true, sort_order: 4 },
                { field_key: 'foto_lashing_tongkang', label: 'Foto Lashing Tongkang', field_type: 'photo', required: true, sort_order: 5 },
                { field_key: 'foto_barge_cast_off', label: 'Foto Barge Cast Off', field_type: 'photo', required: true, sort_order: 6 }
            );
        } else if (stage.stage_order === 2) {
            basePhotoSlots.push(
                { field_key: 'foto_crane_sling_prep', label: 'Foto Persiapan Crane & Sling', field_type: 'photo', required: true, sort_order: 1 },
                { field_key: 'foto_berthing_pelindo', label: 'Foto Sandar Pelindo', field_type: 'photo', required: true, sort_order: 2 },
                { field_key: 'foto_discharge_port', label: 'Foto Bongkar Pelabuhan', field_type: 'photo', required: true, sort_order: 3 },
                { field_key: 'foto_cargo_temporary_storage', label: 'Foto Cargo di Area Penumpukan', field_type: 'photo', required: true, sort_order: 4 }
            );
        } else if (stage.stage_order === 3) {
            basePhotoSlots.push(
                { field_key: 'foto_truk_depan', label: 'Foto Truk Depan (Plat Nomor)', field_type: 'photo', required: true, sort_order: 1 },
                { field_key: 'foto_truk_samping', label: 'Foto Truk Samping (Muatan)', field_type: 'photo', required: true, sort_order: 2 },
                { field_key: 'foto_sim_supir', label: 'Foto SIM Supir', field_type: 'photo', required: true, sort_order: 3 },
                { field_key: 'foto_stnk_truk', label: 'Foto STNK Truk', field_type: 'photo', required: true, sort_order: 4 },
                { field_key: 'tire_photos', label: 'Foto Ban', field_type: 'photo', required: false, sort_order: 5 },
                { field_key: 'foto_lashing_truk', label: 'Foto Lashing Truk', field_type: 'photo', required: true, sort_order: 6 },
                { field_key: 'foto_truk_berangkat', label: 'Foto Truk Berangkat', field_type: 'photo', required: true, sort_order: 7 },
                { field_key: 'foto_surat_jalan', label: 'Foto Surat Jalan', field_type: 'photo', required: true, sort_order: 8 }
            );
        } else if (stage.stage_order === 4) {
            basePhotoSlots.push(
                { field_key: 'foto_surat_jalan_ttd_cap', label: 'Foto Surat Jalan TTD & Cap (POD)', field_type: 'photo', required: true, sort_order: 1 }
            );
        }
    }

    // Derive dynamic equipment photo slots if equipment_selected is filled
    const dynamicPhotoSlots: TemplatePhotoSlot[] = [];
    const rawEq = fieldValues['jenis_equipment'] ?? fieldValues['equipment_selected'];
    let selectedEquipments: string[] = [];
    if (Array.isArray(rawEq)) {
        selectedEquipments = rawEq;
    } else if (typeof rawEq === 'string' && rawEq.trim()) {
        try {
            const parsed = JSON.parse(rawEq);
            if (Array.isArray(parsed)) selectedEquipments = parsed;
            else selectedEquipments = rawEq.split(',').map((s) => s.trim()).filter(Boolean);
        } catch {
            selectedEquipments = rawEq.split(',').map((s) => s.trim()).filter(Boolean);
        }
    }

    selectedEquipments.forEach((eq) => {
        const key = `foto_equipment_${eq.toLowerCase().replace(/[^a-z0-9]/g, '_')}`;
        if (!basePhotoSlots.some((ps) => ps.field_key === key)) {
            dynamicPhotoSlots.push({
                field_key: key,
                label: `Foto Bukti Alat: ${eq}`,
                field_type: 'photo',
                required: true,
                sort_order: 99,
            });
        }
    });

    const photoSlots = [...basePhotoSlots, ...dynamicPhotoSlots];
    if (stage.stage_order === 3 && !photoSlots.some((ps) => ps.field_key === 'tire_photos')) {
        photoSlots.push({
            field_key: 'tire_photos',
            label: 'Foto Ban',
            field_type: 'photo',
            required: false,
            sort_order: 98,
        });
    }

    // Helper map of existing photos grouped by field_key (supports multi-photo gallery)
    const existingPhotosBySlot = new Map<string, Array<{ id?: string | number; photo_url: string; caption?: string | null }>>();
    if (report?.photos) {
        report.photos.forEach((p) => {
            if (p.field_key) {
                const list = existingPhotosBySlot.get(p.field_key) || [];
                list.push(p);
                existingPhotosBySlot.set(p.field_key, list);
            }
        });
    }

    // Calculate completion checklist
    const completedFieldsCount = fields.filter((f) => {
        const val = fieldValues[f.field_key];
        return val !== undefined && val !== null && String(val).trim() !== '';
    }).length;

    const completedPhotosCount = photoSlots.filter((ps) => {
        return (existingPhotosBySlot.get(ps.field_key)?.length ?? 0) > 0 || photoFiles[ps.field_key] !== undefined;
    }).length;

    const totalRequirements = fields.filter((f) => f.required).length + photoSlots.filter((ps) => ps.required).length;
    const satisfiedRequirements =
        fields.filter((f) => f.required && fieldValues[f.field_key] !== undefined && String(fieldValues[f.field_key]).trim() !== '').length +
        photoSlots.filter((ps) => ps.required && ((existingPhotosBySlot.get(ps.field_key)?.length ?? 0) > 0 || photoFiles[ps.field_key] !== undefined)).length;

    const renderFieldItem = (field: TemplateFieldOption) => {
        const val = fieldValues[field.field_key] !== undefined ? String(fieldValues[field.field_key]) : '';

        // Determine options for master data or standard lists
        let selectOptions: Array<{ value: string; label: string }> = [];

        if (field.field_key === 'nama_tongkang' || field.options_source === 'barges') {
            selectOptions = barges.map((b) => ({
                value: b.name,
                label: b.name,
            }));
        } else if (field.field_key === 'dermaga_pelindo' || field.options_source === 'berths') {
            selectOptions = berths.map((b) => ({
                value: b.name,
                label: `${b.name} ${b.port_name ? `(${b.port_name})` : ''}`,
            }));
        } else if (field.field_key === 'lokasi_storage' || field.options_source === 'storage_locations') {
            selectOptions = storageLocations.map((s) => ({
                value: s.name,
                label: `${s.name} ${s.area_code ? `[${s.area_code}]` : ''}`,
            }));
        } else if (field.field_key === 'license_plate' || field.options_source === 'trucks') {
            selectOptions = trucks.map((t) => ({
                value: t.license_plate,
                label: `${t.license_plate} ${t.vendor_name ? `(${t.vendor_name})` : ''}`,
            }));
        } else if (field.field_key === 'driver_name' || field.options_source === 'drivers') {
            selectOptions = drivers.map((d) => ({
                value: d.name,
                label: `${d.name} ${d.phone ? `(${d.phone})` : ''}`,
            }));
        } else if (field.field_key === 'status_ciqp') {
            selectOptions = ['PENDING', 'IN_PROGRESS', 'CLEARED', 'REJECTED'].map((s) => ({ value: s, label: s }));
        } else if (field.field_key === 'kondisi_barang') {
            selectOptions = [
                { value: 'LENGKAP_DAN_BAIK', label: 'Lengkap dan Baik' },
                { value: 'RUSAK', label: 'Rusak Sebagian/Total' },
                { value: 'KURANG', label: 'Kurang Kuantitas' },
                { value: 'KEMASAN_SOBEK', label: 'Kemasan Sobek / Terbuka' },
            ];
        } else if (field.field_key === 'status_bongkar' || field.field_key === 'status_discharge') {
            selectOptions = [
                { value: 'START', label: 'Mulai (START)' },
                { value: 'IN_PROGRESS', label: 'Dalam Proses (IN_PROGRESS)' },
                { value: 'FINISHED', label: 'Selesai (FINISHED)' },
            ];
        } else if (field.options && field.options.length > 0) {
            selectOptions = field.options.map((opt) => ({ value: opt, label: opt }));
        }

        const isDropdownType =
            selectOptions.length > 0 ||
            field.field_type === 'select' ||
            field.field_type === 'dropdown';

        return (
            <div key={field.field_key} className="space-y-1">
                <div className="flex items-center justify-between">
                    <label className="block text-xs font-semibold text-slate-700">
                        {field.label} {field.required && <span className="text-rose-500">*</span>}
                    </label>
                    <div className="flex items-center gap-1.5">
                        {field.scope && (
                            <span className={`text-[9px] font-bold px-1.5 py-0.5 rounded uppercase ${
                                field.scope === 'CHECKPOINT' ? 'bg-blue-50 text-blue-700 border border-blue-200' : 'bg-amber-50 text-amber-700 border border-amber-200'
                            }`}>
                                {field.scope}
                            </span>
                        )}
                        {field.gate_rule === 'ciqp_cleared' && (
                            <span className="text-[9px] font-bold px-1.5 py-0.5 rounded bg-purple-50 text-purple-700 border border-purple-200">
                                🔒 Gated
                            </span>
                        )}
                    </div>
                </div>

                {isDropdownType && selectOptions.length > 0 ? (
                    <select
                        disabled={isReadOnly}
                        value={val}
                        onChange={(e) => {
                            const selected = e.target.value;
                            setFieldValues((prev) => ({ ...prev, [field.field_key]: selected }));
                        }}
                        className={`w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] transition-all ${
                            isReadOnly ? 'opacity-90 cursor-not-allowed bg-slate-100 font-medium' : ''
                        }`}
                    >
                        <option value="">{val ? val : `-- Pilih ${field.label} --`}</option>
                        {selectOptions.map((opt) => (
                            <option key={opt.value} value={opt.value}>
                                {opt.label}
                            </option>
                        ))}
                    </select>
                ) : field.field_type === 'datetime' ? (
                    <input
                        disabled={isReadOnly}
                        type="datetime-local"
                        value={val ? val.replace(' ', 'T').slice(0, 16) : ''}
                        onChange={(e) =>
                            setFieldValues((prev) => ({
                                ...prev,
                                [field.field_key]: e.target.value,
                            }))
                        }
                        className={`w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] transition-all ${
                            isReadOnly ? 'opacity-90 cursor-not-allowed bg-slate-100 font-medium' : ''
                        }`}
                    />
                ) : field.field_type === 'date' || field.field_key === 'delivery_note_date' ? (
                    <div className="space-y-1">
                        <input
                            disabled={isReadOnly}
                            type="date"
                            value={val ? String(val).slice(0, 10) : ''}
                            onChange={(e) =>
                                setFieldValues((prev) => ({
                                    ...prev,
                                    [field.field_key]: e.target.value,
                                }))
                            }
                            className={`w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] transition-all ${
                                isReadOnly ? 'opacity-90 cursor-not-allowed bg-slate-100 font-medium' : ''
                            }`}
                        />
                        {val && /^\d{4}-\d{2}-\d{2}/.test(String(val)) && (
                            <p className="text-[11px] text-slate-500">
                                Format tampilan: {String(val).slice(8, 10)}/{String(val).slice(5, 7)}/{String(val).slice(0, 4)}
                            </p>
                        )}
                    </div>
                ) : (
                    <input
                        disabled={isReadOnly}
                        type={field.field_type === 'number' ? 'number' : 'text'}
                        value={val}
                        placeholder={isReadOnly && !val ? '(Belum diisi)' : `Masukkan ${field.label.toLowerCase()}...`}
                        onChange={(e) =>
                            setFieldValues((prev) => ({
                                ...prev,
                                [field.field_key]: e.target.value,
                            }))
                        }
                        className={`w-full px-3 py-2 bg-slate-50 border border-slate-200 rounded-xl text-xs text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] transition-all ${
                            isReadOnly ? 'opacity-90 cursor-not-allowed bg-slate-100 font-medium' : ''
                        }`}
                    />
                )}
            </div>
        );
    };

    const handleRemovePhoto = (fieldKey: string) => {
        setPhotoFiles((prev) => {
            const next = { ...prev };
            delete next[fieldKey];
            return next;
        });
        setPreviewUrls((prev) => {
            const next = { ...prev };
            delete next[fieldKey];
            return next;
        });
    };

    const renderPhotoSlotItem = (slot: TemplatePhotoSlot) => {
        const photosInSlot = existingPhotosBySlot.get(slot.field_key) || [];
        const slotPreviews = previewUrls[slot.field_key] || [];
        const hasPhoto = photosInSlot.length > 0 || slotPreviews.length > 0;

        return (
            <div
                key={slot.field_key}
                className={`p-3.5 rounded-xl border transition-all ${
                    hasPhoto
                        ? 'bg-emerald-50/40 border-emerald-200'
                        : slot.required
                        ? 'bg-amber-50/30 border-amber-200/80'
                        : 'bg-slate-50 border-slate-200'
                }`}
            >
                <div className="flex items-center justify-between mb-2">
                    <div className="flex items-center gap-1.5">
                        {hasPhoto ? (
                            <CheckCircle2 size={15} className="text-emerald-600" />
                        ) : (
                            <span className="w-3.5 h-3.5 rounded-full border border-slate-300 flex items-center justify-center text-[9px] text-slate-400 font-bold" />
                        )}
                        <span className="text-xs font-bold text-[#06283A]">
                            {slot.label}
                        </span>
                    </div>
                    <div className="flex items-center gap-1.5">
                        {photosInSlot.length > 0 && (
                            <span className="text-[10px] font-bold text-emerald-700 bg-emerald-100/90 px-1.5 py-0.5 rounded-full">
                                {photosInSlot.length} Foto
                            </span>
                        )}
                        {slot.scope && (
                            <span className={`text-[9px] font-bold px-1.5 py-0.5 rounded uppercase ${
                                slot.scope === 'CHECKPOINT' ? 'bg-blue-50 text-blue-700 border border-blue-200' : 'bg-amber-50 text-amber-700 border border-amber-200'
                            }`}>
                                {slot.scope}
                            </span>
                        )}
                        {slot.gate_rule === 'ciqp_cleared' && (
                            <span className="text-[9px] font-bold px-1.5 py-0.5 rounded bg-purple-50 text-purple-700 border border-purple-200">
                                🔒 Gated
                            </span>
                        )}
                        {slot.required && (
                            <span className="text-[10px] font-bold text-amber-700 bg-amber-100/80 px-1.5 py-0.5 rounded">
                                Wajib
                            </span>
                        )}
                    </div>
                </div>

                {hasPhoto ? (
                    <div className="space-y-2">
                        <div className="flex flex-wrap items-center gap-2">
                            {slotPreviews.map((pUrl, pIdx) => (
                                <div
                                    key={`pending-${pIdx}`}
                                    className="relative group cursor-pointer"
                                    onClick={() => setExpandedPhoto({ url: pUrl, label: `${slot.label} (Baru ${pIdx + 1})` })}
                                >
                                    <img
                                        src={pUrl}
                                        alt={slot.label}
                                        className="w-16 h-14 object-cover rounded-lg border-2 border-amber-400 group-hover:opacity-90 transition-opacity"
                                    />
                                    {!isReadOnly && (
                                        <button
                                            type="button"
                                            onClick={(ev) => {
                                                ev.stopPropagation();
                                                handleRemovePendingPhoto(slot.field_key, pIdx);
                                            }}
                                            className="absolute -top-1.5 -right-1.5 w-4 h-4 rounded-full bg-rose-600 text-white text-[10px] flex items-center justify-center shadow"
                                            title="Hapus foto"
                                        >
                                            ×
                                        </button>
                                    )}
                                    <span className="absolute bottom-0 inset-x-0 bg-amber-600/80 text-[8px] text-white text-center font-bold py-0.5 rounded-b-lg">
                                        Baru
                                    </span>
                                </div>
                            ))}
                            {photosInSlot.map((p, idx) => (
                                <div
                                    key={p.id || idx}
                                    className="relative group cursor-pointer"
                                    onClick={() => setExpandedPhoto({ url: p.photo_url, label: p.caption || `${slot.label} (${idx + 1})` })}
                                >
                                    <img
                                        src={p.photo_url}
                                        alt={p.caption || slot.label}
                                        className="w-16 h-14 object-cover rounded-lg border border-slate-200 group-hover:opacity-90 transition-opacity"
                                    />
                                    <div className="absolute inset-0 bg-black/35 opacity-0 group-hover:opacity-100 transition-opacity rounded-lg flex items-center justify-center text-white text-[9px] font-bold">
                                        Perbesar
                                    </div>
                                </div>
                            ))}
                        </div>
                        <p className="text-[10px] text-slate-500">
                            {photosInSlot.length > 1
                                ? `Terdapat ${photosInSlot.length} foto dokumentasi tersimpan untuk slot ini. Klik untuk memperbesar.`
                                : 'Klik thumbnail untuk memperbesar foto.'}
                        </p>
                    </div>
                ) : (
                    <div className="text-center p-3 border border-dashed border-slate-200 rounded-lg bg-slate-50/50">
                        <ImageIcon size={20} className="mx-auto text-slate-300 mb-1" />
                        <span className="text-[11px] text-slate-400 italic">
                            Belum ada foto diunggah
                        </span>
                    </div>
                )}
                {!isReadOnly && (
                    <div className="mt-2">
                        <label className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg border border-slate-200 bg-white text-[11px] font-semibold text-[#06283A] hover:bg-slate-50 cursor-pointer">
                            <Upload size={13} />
                            <span>{slot.field_key === 'tire_photos' ? 'Pilih Foto Ban (Multiple)' : 'Pilih Foto'}</span>
                            <input
                                type="file"
                                accept="image/jpeg,image/jpg,image/png,image/webp"
                                multiple={slot.field_key === 'tire_photos'}
                                className="hidden"
                                onChange={(e) => {
                                    handleFileChange(slot.field_key, e.target.files);
                                    e.target.value = '';
                                }}
                            />
                        </label>
                    </div>
                )}
            </div>
        );
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm animate-in fade-in duration-200">
            <div className="relative w-full max-w-3xl max-h-[90vh] bg-white rounded-2xl shadow-2xl border border-slate-100 flex flex-col overflow-hidden">
                {/* ── Header ── */}
                <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 bg-slate-50/70 shrink-0">
                    <div className="flex items-center gap-3">
                        <div className="w-10 h-10 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-[#F5B800]">
                            <FileText size={20} />
                        </div>
                        <div>
                            <div className="flex items-center gap-2">
                                <h3 className="text-base font-bold text-[#06283A]">
                                    Laporan Aktivitas: {movement.movement_name}
                                </h3>
                                <span
                                    className={`inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold ${
                                        movement.is_completed
                                            ? 'bg-emerald-50 text-emerald-700 border border-emerald-200'
                                            : report
                                            ? 'bg-amber-50 text-amber-700 border border-amber-200'
                                            : 'bg-slate-100 text-slate-600 border border-slate-200'
                                    }`}
                                >
                                    {movement.is_completed
                                        ? 'SELESAI'
                                        : report
                                        ? 'DALAM PROSES'
                                        : 'BELUM DIMULAI'}
                                </span>
                            </div>
                            <p className="text-xs text-slate-500">
                                {stage.stage_name} (Tahap {stage.stage_order}) &middot; Snapshot Template: {snapshot?.template_name || 'Server-Driven'}
                            </p>
                        </div>
                    </div>
                    <Button
                        variant="icon"
                        size="icon"
                        onClick={onClose}
                        aria-label="Tutup modal"
                        title="Tutup"
                    >
                        <X />
                    </Button>
                </div>

                {/* ── Progress Requirement Bar ── */}
                <div className="px-6 py-2.5 bg-slate-50 border-b border-slate-100 flex items-center justify-between text-xs shrink-0">
                    <div className="flex items-center gap-2 text-slate-600 font-medium">
                        <span className="w-2 h-2 rounded-full bg-[#F5B800]" />
                        Kelengkapan Syarat Snapshot:
                        <span className="font-bold text-[#06283A]">
                            {satisfiedRequirements} / {totalRequirements} Syarat Terpenuhi
                        </span>
                    </div>
                    <div className="w-36 h-2 bg-slate-200 rounded-full overflow-hidden">
                        <div
                            className={`h-full transition-all duration-300 ${
                                satisfiedRequirements === totalRequirements ? 'bg-emerald-500' : 'bg-[#F5B800]'
                            }`}
                            style={{
                                width: `${totalRequirements > 0 ? (satisfiedRequirements / totalRequirements) * 100 : 0}%`,
                            }}
                        />
                    </div>
                </div>

                <div className="mx-6 mt-3 p-3 bg-amber-50 border border-amber-200 rounded-xl flex items-center gap-2.5 text-xs text-amber-900 shrink-0">
                    <AlertCircle size={16} className="text-amber-600 shrink-0" />
                    <div>
                        <span className="font-semibold">Mode Monitoring (Read-Only):</span> Seluruh pengisian data, upload foto, dan penyelesaian laporan pergerakan armada dilakukan secara eksklusif oleh Field Worker PIC di lapangan melalui aplikasi mobile.
                    </div>
                </div>

                {stage.stage_order === 4 && (
                    <div className="mx-6 mt-2 p-3 bg-emerald-50 border border-emerald-200 rounded-xl flex items-center gap-2.5 text-xs text-emerald-900 shrink-0">
                        <CheckCircle2 size={16} className="text-emerald-600 shrink-0" />
                        <div>
                            <span className="font-semibold">Trigger Finance Otomatis:</span> Sesi finansial (settlement) otomatis di-trigger oleh backend saat Step 4 selesai dan bukti POD (Nama Penerima & Surat Jalan TTD/Cap) valid.
                        </div>
                    </div>
                )}

                {/* ── Scrollable Body ── */}
                <div className="p-6 space-y-6 overflow-y-auto grow">
                    {errorMessage && (
                        <div className="p-3.5 bg-rose-50 border border-rose-200 rounded-xl flex items-start gap-2.5 text-xs text-rose-700">
                            <AlertCircle size={18} className="shrink-0 mt-0.5 text-rose-600" />
                            <div>
                                <p className="font-bold">Gagal Menyimpan / Menyelesaikan</p>
                                <p>{errorMessage}</p>
                            </div>
                        </div>
                    )}

                    {/* Optimistic Concurrency Control (OCC) Conflict Banner */}
                    {conflictError && (
                        <div className="p-4 bg-amber-500/10 border-2 border-amber-500/50 rounded-xl flex items-start gap-3 text-xs text-amber-900">
                            <AlertCircle size={20} className="shrink-0 mt-0.5 text-amber-600" />
                            <div className="grow space-y-1.5">
                                <p className="font-bold text-sm text-amber-800">Konflik Versi Terdeteksi (OCC)</p>
                                <p className="text-amber-700 leading-relaxed">{conflictError.message}</p>
                                <p className="text-[11px] text-amber-600">
                                    Versi Anda: <span className="font-mono font-bold">v{baseVersion}</span> • Versi server terkini: <span className="font-mono font-bold">v{conflictError.serverVersion}</span>.
                                    Input dan foto yang Anda ketik tetap dipertahankan.
                                </p>
                                <div className="pt-1 flex items-center gap-2">
                                    <Button
                                        variant="primary"
                                        size="sm"
                                        onClick={handleFetchLatestServerReport}
                                        loading={isRefreshingServer}
                                        className="bg-amber-600 hover:bg-amber-700 text-white"
                                    >
                                        {!isRefreshingServer && <RefreshCw />}
                                        {isRefreshingServer ? 'Memuat Versi Server...' : 'Muat Versi Server Terbaru'}
                                    </Button>
                                    <span className="text-[11px] text-slate-500">
                                        Periksa kembali data Anda sebelum menyimpan ulang.
                                    </span>
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Modular Action Groups or Fallback Flat Sections */}
                    {snapshot?.actions && snapshot.actions.length > 0 ? (
                        <div className="space-y-5">
                            <div className="flex items-center justify-between">
                                <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
                                    <span className="w-1.5 h-1.5 rounded-full bg-[#06283A]" />
                                    Tahapan Tindakan & Laporan ({snapshot.actions.length} Action Groups)
                                </h4>
                                <span className="text-[11px] font-semibold text-slate-400">
                                    Dikelompokkan per Scope & Action Key
                                </span>
                            </div>

                            {snapshot.actions.map((action: any) => {
                                const actionFields = (action.fields || []) as TemplateFieldOption[];
                                const actionPhotos = (action.photo_slots || []) as TemplatePhotoSlot[];
                                const isCheckpoint = action.scope === 'CHECKPOINT';

                                return (
                                    <div
                                        key={action.key}
                                        className="bg-white border border-slate-200/90 rounded-2xl shadow-2xs overflow-hidden transition-all hover:border-slate-300"
                                    >
                                        {/* Action Card Header */}
                                        <div className="px-5 py-3.5 bg-slate-50/70 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex items-center gap-2.5">
                                                <span className={`w-2 h-2 rounded-full ${isCheckpoint ? 'bg-blue-600' : 'bg-amber-500'}`} />
                                                <h4 className="text-xs font-bold text-[#06283A] uppercase tracking-wide">
                                                    {action.title || action.key}
                                                </h4>
                                                <span
                                                    className={`text-[9.5px] font-bold px-2 py-0.5 rounded-full uppercase tracking-wider border ${
                                                        isCheckpoint
                                                             ? 'bg-blue-50 border-blue-200 text-blue-700'
                                                             : 'bg-amber-50 border-amber-200 text-amber-800'
                                                    }`}
                                                >
                                                    {action.scope || 'MOVEMENT'}
                                                </span>
                                                {action.gate_rule === 'ciqp_cleared' && (
                                                    <span className="text-[9.5px] font-semibold px-2 py-0.5 rounded-full bg-purple-50 border border-purple-200 text-purple-700 flex items-center gap-1">
                                                        🔒 Gated: CIQP Cleared
                                                    </span>
                                                )}
                                                {action.is_repeatable && (
                                                    <span className="text-[9.5px] font-semibold px-2 py-0.5 rounded-full bg-slate-100 border border-slate-200 text-slate-600">
                                                        Repeatable / Sesi Berulang
                                                    </span>
                                                )}
                                            </div>

                                            <div className="text-[10.5px] font-medium text-slate-400">
                                                {actionFields.length} field {actionPhotos.length > 0 ? `• ${actionPhotos.length} foto` : ''}
                                            </div>
                                        </div>

                                        {/* Action Card Body */}
                                        <div className="p-5 space-y-4">
                                            {actionFields.length > 0 && (
                                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                    {actionFields.map((field) => renderFieldItem(field))}
                                                </div>
                                            )}

                                            {actionPhotos.length > 0 && (
                                                <div className="pt-3 border-t border-slate-100">
                                                    <p className="text-[10px] font-bold uppercase tracking-wider text-slate-400 mb-2.5 flex items-center gap-1.5">
                                                        <ImageIcon size={12} />
                                                        Dokumentasi Foto Bukti
                                                    </p>
                                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                                                        {actionPhotos.map((slot) => renderPhotoSlotItem(slot))}
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    ) : (
                        <>
                            {/* Section 1: Dynamic Form Fields */}
                            <div>
                                <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500 mb-3 flex items-center gap-1.5">
                                    <span className="w-1.5 h-1.5 rounded-full bg-[#06283A]" />
                                    Form Isian Data ({completedFieldsCount}/{fields.length})
                                </h4>
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    {fields.map((field: TemplateFieldOption) => renderFieldItem(field))}
                                </div>
                            </div>

                            {/* Section 2: Required Photo Slots */}
                            <div>
                                <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500 mb-3 flex items-center gap-1.5">
                                    <span className="w-1.5 h-1.5 rounded-full bg-[#06283A]" />
                                    Slot Foto Dokumentasi Bukti ({completedPhotosCount}/{photoSlots.length})
                                </h4>
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-3.5">
                                    {photoSlots.map((slot: TemplatePhotoSlot) => renderPhotoSlotItem(slot))}
                                </div>
                            </div>
                        </>
                    )}

                    {/* Section 3: Geotagging GPS & Timestamp */}
                    <div>
                        <div className="flex items-center justify-between mb-3">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
                                <span className="w-1.5 h-1.5 rounded-full bg-[#06283A]" />
                                Metadata Geotagging & Waktu
                            </h4>
                            {!isReadOnly && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={fetchBrowserGps}
                                    loading={gpsStatus === 'fetching'}
                                    className="h-7 px-2 text-[11px] font-semibold text-blue-600 hover:text-blue-800 hover:bg-blue-50"
                                >
                                    {gpsStatus !== 'fetching' && <Crosshair />}
                                    {gpsStatus === 'fetching' ? 'Mencari GPS...' : 'Ambil GPS Terkini'}
                                </Button>
                            )}
                        </div>

                        {gpsErrorMsg && (
                            <div className="p-2.5 mb-3 bg-amber-50 border border-amber-200 rounded-xl text-[11px] text-amber-800 flex items-center gap-2">
                                <AlertCircle size={14} className="shrink-0" />
                                <span>{gpsErrorMsg} Anda dapat mengisi koordinat secara manual.</span>
                            </div>
                        )}

                        <div className="grid grid-cols-1 md:grid-cols-3 gap-3">
                            <div>
                                <label className="block text-[11px] font-semibold text-slate-700 mb-1">
                                    Latitude (GPS) <span className="text-rose-500">*</span>
                                </label>
                                <div className="relative">
                                    <MapPin size={14} className="absolute left-3 top-2.5 text-slate-400" />
                                    <input
                                        disabled={isReadOnly}
                                        type="number"
                                        step="0.000001"
                                        placeholder="-1.265386"
                                        value={latitude}
                                        onChange={(e) => setLatitude(e.target.value)}
                                        className={`w-full pl-8 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] ${
                                            isReadOnly ? 'opacity-70 cursor-not-allowed bg-slate-100' : ''
                                        }`}
                                    />
                                </div>
                            </div>
                            <div>
                                <label className="block text-[11px] font-semibold text-slate-700 mb-1">
                                    Longitude (GPS) <span className="text-rose-500">*</span>
                                </label>
                                <div className="relative">
                                    <MapPin size={14} className="absolute left-3 top-2.5 text-slate-400" />
                                    <input
                                        disabled={isReadOnly}
                                        type="number"
                                        step="0.000001"
                                        placeholder="116.831200"
                                        value={longitude}
                                        onChange={(e) => setLongitude(e.target.value)}
                                        className={`w-full pl-8 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] ${
                                            isReadOnly ? 'opacity-70 cursor-not-allowed bg-slate-100' : ''
                                        }`}
                                    />
                                </div>
                            </div>
                            <div>
                                <div className="flex items-center justify-between mb-1">
                                    <label className="block text-[11px] font-semibold text-slate-700">
                                        Waktu Kejadian <span className="text-rose-500">*</span>
                                    </label>
                                    {!isReadOnly && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={handleSetCurrentTime}
                                            className="h-5 px-1.5 text-[10px] font-medium text-blue-600 hover:text-blue-800 hover:bg-blue-50"
                                        >
                                            Waktu Sekarang
                                        </Button>
                                    )}
                                </div>
                                <div className="relative">
                                    <Calendar size={14} className="absolute left-3 top-2.5 text-slate-400" />
                                    <input
                                        disabled={isReadOnly}
                                        type="datetime-local"
                                        value={eventAt}
                                        onChange={(e) => setEventAt(e.target.value)}
                                        className={`w-full pl-8 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded-xl text-xs text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] ${
                                            isReadOnly ? 'opacity-70 cursor-not-allowed bg-slate-100' : ''
                                        }`}
                                    />
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Section 4: Pencatatan Pembongkaran Muatan (Discharge Logs) */}
                    {((movement.allocated_quantity !== undefined && movement.allocated_quantity > 0) ||
                        (movement.discharge_logs && movement.discharge_logs.length > 0) ||
                        stage.stage_order <= 2) && (
                        <div className="pt-4 border-t border-slate-100 space-y-3">
                            <div className="flex items-center justify-between">
                                <div>
                                    <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500 flex items-center gap-1.5">
                                        <span className="w-1.5 h-1.5 rounded-full bg-[#06283A]" />
                                        Riwayat Pembongkaran Muatan (Discharge Progress)
                                    </h4>
                                    <p className="text-[11px] text-slate-500">
                                        Pencatatan bertahap muatan per shift / trip tanpa menimpa data sebelumnya
                                    </p>
                                </div>
                                {movement.allocated_quantity !== undefined && movement.allocated_quantity > 0 && (
                                    <div className="text-right">
                                        <span className="text-xs font-bold text-[#06283A]">
                                            {movement.reported_quantity || 0} / {movement.allocated_quantity} TON
                                        </span>
                                        <span className="ml-1.5 text-[10px] font-extrabold text-emerald-700 bg-emerald-50 border border-emerald-200 px-1.5 py-0.5 rounded">
                                            {movement.percentage || 0}%
                                        </span>
                                    </div>
                                )}
                            </div>

                            {/* Progress bar */}
                            {movement.allocated_quantity !== undefined && movement.allocated_quantity > 0 && (
                                <div className="w-full h-2 bg-slate-100 rounded-full overflow-hidden">
                                    <div
                                        className="h-full bg-emerald-500 transition-all duration-300"
                                        style={{ width: `${Math.min(100, movement.percentage || 0)}%` }}
                                    />
                                </div>
                            )}

                            {/* Existing Logs List */}
                            {movement.discharge_logs && movement.discharge_logs.length > 0 ? (
                                <div className="space-y-1.5 max-h-36 overflow-y-auto pr-1">
                                    {movement.discharge_logs.map((log) => (
                                        <div
                                            key={log.id}
                                            className="p-2 bg-slate-50 border border-slate-200 rounded-lg flex items-center justify-between text-xs"
                                        >
                                            <div>
                                                <div className="flex items-center gap-2">
                                                    <span className="font-bold text-[#06283A]">+{log.quantity} TON</span>
                                                    {log.notes && (
                                                        <span className="text-slate-600 bg-white px-1.5 py-0.5 rounded border border-slate-200 text-[10px]">
                                                            {log.notes}
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="text-[10px] text-slate-400 mt-0.5">
                                                    Petugas: {log.user_name} &bull; {log.event_at || '-'}
                                                </p>
                                            </div>
                                            <span className="text-[10px] font-bold text-emerald-700 bg-emerald-50 px-2 py-0.5 rounded-full">
                                                Tercatat
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-xs text-slate-400 italic">Belum ada riwayat pembongkaran tercatat.</p>
                            )}


                        </div>
                    )}
                </div>

                {/* ── Footer Actions ── */}
                <div className="flex items-center justify-between px-6 py-4 border-t border-slate-100 bg-slate-50/70 shrink-0">
                    <Button variant="outline" onClick={onClose}>
                        Tutup
                    </Button>


                </div>
            </div>

            {/* ── Photo Lightbox Modal ── */}
            {expandedPhoto && (
                <div
                    className="fixed inset-0 z-60 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-md animate-in fade-in duration-150"
                    onClick={() => setExpandedPhoto(null)}
                >
                    <div
                        className="relative max-w-4xl max-h-[90vh] bg-slate-900 rounded-2xl overflow-hidden shadow-2xl border border-slate-800 p-2 flex flex-col"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between px-4 py-2 text-white border-b border-slate-800 shrink-0">
                            <span className="text-xs font-bold">{expandedPhoto.label}</span>
                            <Button
                                variant="icon"
                                size="icon-sm"
                                onClick={() => setExpandedPhoto(null)}
                                className="text-slate-400 hover:text-white hover:bg-slate-800"
                                aria-label="Tutup foto"
                                title="Tutup"
                            >
                                <X />
                            </Button>
                        </div>
                        <div className="p-3 flex items-center justify-center overflow-auto grow">
                            <img
                                src={expandedPhoto.url}
                                alt={expandedPhoto.label}
                                className="max-h-[75vh] w-auto max-w-full object-contain rounded-xl"
                            />
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}

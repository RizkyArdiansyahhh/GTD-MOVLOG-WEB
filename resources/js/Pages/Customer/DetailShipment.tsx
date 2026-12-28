import { useState, useEffect, useMemo } from 'react';
import { Head, Link } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { useRealtimeUpdates } from '@/hooks/useRealtimeUpdates';
import type {
    ShipmentDetail,
    SessionUnitItem,
    ShipmentTimelineItem,
    CustomerPackingListProgress,
    OperationalPhoto,
} from '@/types/customer';
import {
    ArrowLeft,
    MapPin,
    Calendar,
    CheckCircle2,
    Clock,
    Truck,
    Package,
    ArrowRight,
    MessageSquare,
    Ship,
    Anchor,
    Camera,
    ChevronLeft,
    ChevronRight,
    X,
    ImageOff,
} from 'lucide-react';

interface DetailShipmentProps {
    shipment: ShipmentDetail;
    units: SessionUnitItem[];
    cargo_progress?: CustomerPackingListProgress | null;
    timeline: ShipmentTimelineItem[];
    operational_photos?: OperationalPhoto[];
}

const PHOTO_STAGES = [
    { sequence: 1, label: 'Vessel Loading', icon: Ship },
    { sequence: 2, label: 'Barge Transfer / Transit', icon: Anchor },
    { sequence: 3, label: 'Port Unloading', icon: MapPin },
    { sequence: 4, label: 'Site Receipt', icon: Truck },
] as const;

export default function DetailShipment({
    shipment,
    units = [],
    cargo_progress = null,
    timeline = [],
    operational_photos = [],
}: DetailShipmentProps) {
    useRealtimeUpdates();

    const [activePhotoStage, setActivePhotoStage] = useState<number | 'all'>('all');
    const [lightboxPhotos, setLightboxPhotos] = useState<OperationalPhoto[]>([]);
    const [lightboxIndex, setLightboxIndex] = useState<number | null>(null);
    const [failedPhotoIds, setFailedPhotoIds] = useState<Record<string, boolean>>({});

    const activeLightboxPhoto =
        lightboxIndex !== null && lightboxPhotos[lightboxIndex]
            ? lightboxPhotos[lightboxIndex]
            : null;

    const openLightbox = (photos: OperationalPhoto[], index: number) => {
        setLightboxPhotos(photos);
        setLightboxIndex(index);
    };

    const closeLightbox = () => {
        setLightboxIndex(null);
    };

    const showPrevPhoto = () => {
        setLightboxIndex((prev) => {
            if (prev === null || lightboxPhotos.length === 0) return null;
            return (prev - 1 + lightboxPhotos.length) % lightboxPhotos.length;
        });
    };

    const showNextPhoto = () => {
        setLightboxIndex((prev) => {
            if (prev === null || lightboxPhotos.length === 0) return null;
            return (prev + 1) % lightboxPhotos.length;
        });
    };

    useEffect(() => {
        if (lightboxIndex === null) return;
        const handleKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Escape') closeLightbox();
            if (e.key === 'ArrowLeft') showPrevPhoto();
            if (e.key === 'ArrowRight') showNextPhoto();
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, [lightboxIndex, lightboxPhotos.length]);

    const markPhotoFailed = (id: string) => {
        setFailedPhotoIds((prev) => ({ ...prev, [id]: true }));
    };

    const photosByStage = useMemo(() => {
        const grouped: Record<number, OperationalPhoto[]> = { 1: [], 2: [], 3: [], 4: [] };
        for (const p of operational_photos) {
            const seq = p.stage_sequence;
            if (grouped[seq]) {
                grouped[seq].push(p);
            }
        }
        return grouped;
    }, [operational_photos]);

    const visiblePhotos = useMemo(() => {
        if (activePhotoStage === 'all') return operational_photos;
        return photosByStage[activePhotoStage] ?? [];
    }, [activePhotoStage, operational_photos, photosByStage]);

    const renderStatusBadge = (status: string) => {
        const s = (status || '').toUpperCase();
        if (s === 'IN_PROGRESS' || s === 'IN_TRANSIT' || s === 'DALAM PERJALANAN') {
            return (
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-blue-700">
                    <span className="w-1.5 h-1.5 rounded-full bg-blue-600 animate-pulse" />
                    <span>In Transit</span>
                </span>
            );
        }
        if (s === 'COMPLETED' || s === 'DELIVERED' || s === 'TERKIRIM') {
            return (
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700">
                    <span className="w-1.5 h-1.5 rounded-full bg-emerald-600" />
                    <span>Delivered</span>
                </span>
            );
        }
        if (s === 'CANCELLED' || s === 'DIBATALKAN') {
            return (
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-red-700">
                    <span className="w-1.5 h-1.5 rounded-full bg-red-600" />
                    <span>Cancelled</span>
                </span>
            );
        }
        return (
            <span className="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500">
                <span className="w-1.5 h-1.5 rounded-full bg-slate-400" />
                <span>Loading Preparation</span>
            </span>
        );
    };

    const totalNodes = shipment.total_checkpoints ?? timeline.length;
    const completedNodes =
        shipment.completed_checkpoints ??
        timeline.filter((t) =>
            ['COMPLETED', 'SELESAI', 'SKIPPED', 'DILEWATI'].includes((t.status || '').toUpperCase())
        ).length;
    const progressPct = Math.min(100, Math.max(0, Number(shipment.progress_percent ?? 0)));

    const stages = [
        { sequence: 1, label: 'Vessel', desc: 'Loading & Sailing', icon: Ship },
        { sequence: 2, label: 'Barge', desc: 'Transshipment', icon: Anchor },
        { sequence: 3, label: 'Port', desc: 'Discharge & Transit', icon: MapPin },
        { sequence: 4, label: 'Site', desc: 'Arrived at Destination', icon: Truck },
    ];

    const getStageStatus = (sequence: number) => {
        const sessionStatus = (shipment.status || '').toUpperCase();
        if (sessionStatus === 'COMPLETED' || sessionStatus === 'DELIVERED') return 'completed';
        const matched = timeline.find((t) => t.sequence === sequence);
        if (!matched) return 'pending';
        const s = (matched.status || '').toUpperCase();
        if (s === 'COMPLETED' || s === 'SELESAI' || s === 'SKIPPED' || s === 'DILEWATI') return 'completed';
        if (s === 'IN_PROGRESS' || s === 'AKTIF' || s === 'SEDANG BERJALAN') return 'in_progress';
        return 'pending';
    };

    return (
        <CustomerLayout title={`Detail #${shipment.assignment_no}`}>
            <Head title={`Shipment Detail #${shipment.assignment_no} — GTD Customer Portal`} />

            <div className="space-y-6">
                {/* ── Top Navigation / Back Link ── */}
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Link
                        href="/customer/monitoring-barang"
                        className="inline-flex items-center gap-1.5 text-xs font-semibold text-slate-600 hover:text-[#06283A] transition-colors"
                    >
                        <ArrowLeft size={13} />
                        <span>Back to Cargo Monitoring</span>
                    </Link>
                    <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[#06283A] bg-white px-2.5 py-1 rounded-lg border border-slate-200 tabular-nums">
                        <span className="w-2 h-2 rounded-full bg-[#F6C343]" />
                        <span>Overall Progress: {progressPct}%</span>
                    </span>
                </div>

                {/* ── 1. Hero Operational Header ── */}
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 sm:p-6">
                    <div className="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4 pb-5 border-b border-slate-100">
                        <div>
                            <div className="flex flex-wrap items-center gap-2.5 mb-2">
                                <span className="font-mono text-xs font-bold text-[#06283A] bg-slate-100 px-2.5 py-1 rounded-lg border border-slate-200">
                                    #{shipment.assignment_no}
                                </span>
                                {renderStatusBadge(shipment.status)}
                            </div>
                            <h1 className="text-xl sm:text-2xl font-bold text-[#06283A] tracking-tight">
                                {shipment.cargo_name}
                            </h1>
                            <p className="text-xs text-slate-500 mt-1 font-normal">
                                {shipment.customer_name && (
                                    <>
                                        Customer: <span className="font-semibold text-slate-800">{shipment.customer_name}</span>
                                        {' '}&middot;{' '}
                                    </>
                                )}
                                Date Registered: <span className="font-semibold text-slate-800">{shipment.created_at}</span>
                                {shipment.contract_no && (
                                    <>
                                        {' '}&middot; Contract No.: <span className="font-semibold text-slate-800">{shipment.contract_no}</span>
                                    </>
                                )}
                                {shipment.last_updated_at && (
                                    <>
                                        {' '}&middot; Last Updated: <span className="font-semibold text-slate-800">{shipment.last_updated_at}</span>
                                    </>
                                )}
                            </p>
                        </div>

                        <div className="flex items-center gap-2">
                            <a
                                href={`https://wa.me/6281234567890?text=Hello%20GTD%2C%20I%20would%20like%20to%20coordinate%20shipment%20%23${shipment.assignment_no}`}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex items-center gap-2 px-3.5 py-2 rounded-lg bg-[#06283A] hover:bg-[#0b3b55] text-white text-xs font-semibold transition-colors cursor-pointer shadow-sm"
                            >
                                <MessageSquare size={13} />
                                <span>Support for this Shipment</span>
                            </a>
                        </div>
                    </div>

                    {/* Overall Progress Bar */}
                    <div className="pt-4 pb-1">
                        <div className="flex items-center justify-between text-[11px] mb-1.5">
                            <span className="font-semibold text-slate-600">Shipment Progress</span>
                            <span className="font-bold text-[#06283A] tabular-nums">
                                {progressPct}% &middot; {completedNodes} of {totalNodes} stages completed
                            </span>
                        </div>
                        <div className="h-2 w-full rounded-full bg-slate-100 overflow-hidden">
                            <div
                                className="h-full rounded-full transition-all duration-500"
                                style={{
                                    width: `${progressPct}%`,
                                    backgroundColor: progressPct >= 100 ? '#059669' : '#06283A',
                                }}
                            />
                        </div>
                    </div>

                    {/* 4 Key Operational Metrics in Hero */}
                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-4 pt-4 text-xs">
                        <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                            <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block">
                                Current Location
                            </span>
                            <div className="flex items-center gap-1.5 font-semibold text-slate-900 mt-1 truncate">
                                <MapPin size={13} className="text-[#F6C343] shrink-0" />
                                <span className="truncate">{shipment.current_checkpoint || 'GTD Operations Post'}</span>
                            </div>
                        </div>

                        <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                            <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block">
                                Estimated Arrival (ETA)
                            </span>
                            <div className="flex items-center gap-1.5 font-semibold text-blue-800 mt-1">
                                <Calendar size={13} className="text-blue-600 shrink-0" />
                                <span>{shipment.eta || 'Not available yet'}</span>
                            </div>
                        </div>

                        <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                            <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block">
                                Transit Route
                            </span>
                            <div className="flex items-center gap-1.5 font-semibold text-slate-900 mt-1 truncate">
                                <span className="truncate">{shipment.origin}</span>
                                <ArrowRight size={11} className="text-slate-400 shrink-0" />
                                <span className="truncate">{shipment.destination}</span>
                            </div>
                        </div>

                        <div className="p-3 rounded-lg bg-slate-50 border border-slate-200">
                            <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block">
                                Total Cargo
                            </span>
                            <div className="flex items-center gap-1.5 font-semibold text-slate-900 mt-1">
                                <Package size={13} className="text-slate-600 shrink-0" />
                                <span>
                                    {Number(shipment.total_quantity).toLocaleString('en-US')} {shipment.unit}
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                {/* ── 2. 4-Milestone Intermodal Stepper ── */}
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 sm:p-6">
                    <div className="flex flex-wrap items-center justify-between gap-2 mb-4 pb-2.5 border-b border-slate-100">
                        <h2 className="font-bold text-xs sm:text-sm text-[#06283A] uppercase tracking-wider">
                            Intermodal Journey Stages
                        </h2>
                        <span className="text-xs font-medium text-slate-500">
                            {completedNodes} of {totalNodes} Checkpoints Completed ({progressPct}%)
                        </span>
                    </div>

                    <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                        {stages.map((stg, idx) => {
                            const status = getStageStatus(stg.sequence);
                            const Icon = stg.icon;
                            const stagePhotoCount = photosByStage[stg.sequence]?.length ?? 0;

                            return (
                                <div
                                    key={idx}
                                    className={`p-3.5 rounded-lg border transition-all ${
                                        status === 'completed'
                                            ? 'bg-emerald-50/60 border-emerald-200'
                                            : status === 'in_progress'
                                            ? 'bg-amber-50/60 border-[#F6C343] ring-1 ring-[#F6C343]/60'
                                            : 'bg-slate-50/70 border-slate-200'
                                    }`}
                                >
                                    <div className="flex items-center justify-between mb-2">
                                        <div
                                            className={`w-7 h-7 rounded-md flex items-center justify-center text-xs font-bold ${
                                                status === 'completed'
                                                    ? 'bg-emerald-600 text-white'
                                                    : status === 'in_progress'
                                                    ? 'bg-[#F6C343] text-[#06283A]'
                                                    : 'bg-slate-200 text-slate-500'
                                            }`}
                                        >
                                            <Icon size={13} />
                                        </div>
                                        <span className="text-[10px] font-semibold uppercase tracking-wider text-slate-700">
                                            {status === 'completed'
                                                ? 'Completed'
                                                : status === 'in_progress'
                                                ? 'In Progress'
                                                : 'Pending'}
                                        </span>
                                    </div>
                                    <h4 className="font-semibold text-xs text-slate-900">
                                        {idx + 1}. {stg.label}
                                    </h4>
                                    <p className="text-[11px] text-slate-500 mt-0.5 font-normal">{stg.desc}</p>
                                    {stagePhotoCount > 0 && (
                                        <p className="mt-1.5 inline-flex items-center gap-1 text-[10px] font-medium text-[#06283A]">
                                            <Camera size={10} />
                                            <span>{stagePhotoCount} {stagePhotoCount === 1 ? 'photo' : 'photos'}</span>
                                        </p>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </div>

                {/* ── 3. Structured 2-Column Operational Summary ── */}
                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    {/* Left: Route & Schedule */}
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 space-y-3.5">
                        <h3 className="font-bold text-xs uppercase tracking-wider text-slate-400 pb-2 border-b border-slate-100">
                            Route &amp; Schedule Information
                        </h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                            <div>
                                <span className="text-[10px] text-slate-400 block font-semibold uppercase">Origin:</span>
                                <span className="font-semibold text-slate-900">{shipment.origin}</span>
                            </div>
                            <div>
                                <span className="text-[10px] text-slate-400 block font-semibold uppercase">Final Destination:</span>
                                <span className="font-semibold text-slate-900">{shipment.destination}</span>
                            </div>
                            <div>
                                <span className="text-[10px] text-slate-400 block font-semibold uppercase">Creation Date:</span>
                                <span className="font-medium text-slate-800">{shipment.created_at}</span>
                            </div>
                            <div>
                                <span className="text-[10px] text-slate-400 block font-semibold uppercase">Estimated Arrival (ETA):</span>
                                <span className="font-semibold text-blue-800">{shipment.eta || 'Not determined yet'}</span>
                            </div>
                        </div>

                        <div className="pt-2.5 border-t border-slate-100 grid grid-cols-2 gap-3 text-xs">
                            <div>
                                <span className="text-[10px] text-slate-400 block font-semibold uppercase">Cargo Type:</span>
                                <span className="font-medium text-slate-800">{shipment.cargo_type || 'Standard Cargo'}</span>
                            </div>
                            <div>
                                <span className="text-[10px] text-slate-400 block font-semibold uppercase">Last Updated:</span>
                                <span className="font-medium text-slate-800">{shipment.last_updated_at || shipment.created_at}</span>
                            </div>
                            {shipment.contract_no && (
                                <div>
                                    <span className="text-[10px] text-slate-400 block font-semibold uppercase">Contract No.:</span>
                                    <span className="font-medium text-slate-800">{shipment.contract_no}</span>
                                </div>
                            )}
                            {shipment.total_weight && (
                                <div>
                                    <span className="text-[10px] text-slate-400 block font-semibold uppercase">Total Weight:</span>
                                    <span className="font-medium text-slate-800">{shipment.total_weight}</span>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Right: Cargo Manifest / Packing List Progress */}
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 flex flex-col justify-between">
                        <div>
                            <div className="flex items-center justify-between pb-2 border-b border-slate-100">
                                <h3 className="font-bold text-xs uppercase tracking-wider text-slate-400">
                                    Cargo Manifest &amp; Progress
                                </h3>
                                {cargo_progress && (
                                    <span className="text-[11px] font-semibold text-[#06283A] tabular-nums">
                                        {Math.round(cargo_progress.overall.percentage)}% &middot; {cargo_progress.overall.status_label}
                                    </span>
                                )}
                            </div>
                            <div className="mt-3 space-y-2 text-xs">
                                {cargo_progress && cargo_progress.items.length > 0 ? (
                                    cargo_progress.items.map((item, idx) => (
                                        <div
                                            key={idx}
                                            className="py-2 px-3 rounded-lg bg-slate-50 border border-slate-200 text-xs font-medium space-y-1.5"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="text-slate-800 truncate">{item.item_name}</span>
                                                <span className="font-semibold text-slate-900 px-2 py-0.5 rounded bg-white border border-slate-200 whitespace-nowrap tabular-nums">
                                                    {item.done_quantity} / {item.total_quantity} {item.unit}
                                                </span>
                                            </div>
                                            <div className="h-1.5 w-full rounded-full bg-slate-200 overflow-hidden">
                                                <div
                                                    className="h-full rounded-full transition-all duration-300"
                                                    style={{
                                                        width: `${Math.min(100, Math.max(0, item.percentage))}%`,
                                                        backgroundColor: item.percentage >= 100 ? '#059669' : '#06283A',
                                                    }}
                                                />
                                            </div>
                                            <div className="flex items-center justify-between text-[10px] text-slate-500">
                                                <span>{item.status_label}</span>
                                                <span className="tabular-nums">{Math.round(item.percentage)}%</span>
                                            </div>
                                        </div>
                                    ))
                                ) : units.length === 0 ? (
                                    <div className="flex items-center justify-between py-2 border-b border-slate-100">
                                        <span className="font-semibold text-slate-800">{shipment.cargo_name}</span>
                                        <span className="font-bold text-slate-900">
                                            {Number(shipment.total_quantity).toLocaleString('en-US')} {shipment.unit}
                                        </span>
                                    </div>
                                ) : (
                                    units.map((u, idx) => (
                                        <div
                                            key={idx}
                                            className="flex items-center justify-between py-2 px-3 rounded-lg bg-slate-50 border border-slate-200 text-xs font-medium"
                                        >
                                            <div className="min-w-0">
                                                <span className="text-slate-800 block truncate">{u.unit_name}</span>
                                                {u.notes && (
                                                    <span className="text-[10px] text-slate-500 font-normal block truncate">{u.notes}</span>
                                                )}
                                            </div>
                                            <span className="font-semibold text-slate-900 px-2 py-0.5 rounded bg-white border border-slate-200 shrink-0">
                                                ×{u.quantity}
                                            </span>
                                        </div>
                                    ))
                                )}
                            </div>
                        </div>
                        <p className="text-[11px] text-slate-400 pt-3 mt-3 border-t border-slate-100 font-normal">
                            {cargo_progress?.stage_name
                                ? `Latest cargo progress at stage: ${cargo_progress.stage_name}.`
                                : 'Summary of registered cargo volume for this shipment.'}
                        </p>
                    </div>
                </div>

                {/* ── 4. Vertical Timeline (7) vs Operational Photo Documentation (5) ── */}
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                    {/* Vertical Timeline (7 Columns) */}
                    <div className="lg:col-span-7 rounded-xl bg-white border border-slate-200 shadow-sm p-5 sm:p-6">
                        <div className="flex items-center justify-between mb-5 pb-3 border-b border-slate-100">
                            <div className="flex items-center gap-2">
                                <MapPin size={16} className="text-[#F6C343]" />
                                <h2 className="text-sm sm:text-base font-bold text-[#06283A]">
                                    Checkpoint Timeline
                                </h2>
                            </div>
                            <span className="text-xs font-medium text-slate-500">
                                {completedNodes} of {totalNodes} Checkpoints Completed
                            </span>
                        </div>

                        <div className="relative pl-6 space-y-4 before:absolute before:left-3 before:top-2 before:bottom-2 before:w-[2px] before:bg-slate-200">
                            {timeline.length === 0 ? (
                                <p className="text-xs text-slate-400 italic py-4">No checkpoints recorded yet.</p>
                            ) : (
                                timeline.map((node, idx) => {
                                    const normalizedNodeStatus = (node.status || '').toUpperCase();
                                    const isCompleted = ['COMPLETED', 'SELESAI', 'SKIPPED', 'DILEWATI'].includes(normalizedNodeStatus);
                                    const isInProgress = ['IN_PROGRESS', 'AKTIF', 'SEDANG BERJALAN'].includes(normalizedNodeStatus);
                                    const nodePhotos = node.photos ?? [];

                                    return (
                                        <div key={idx} className="relative">
                                            <div
                                                className={`absolute -left-[27px] top-0 w-6 h-6 rounded-full flex items-center justify-center text-xs font-bold ring-4 ring-white ${
                                                    isCompleted
                                                        ? 'bg-emerald-600 text-white'
                                                        : isInProgress
                                                        ? 'bg-[#F6C343] text-[#06283A]'
                                                        : 'bg-slate-100 text-slate-500 border border-slate-300'
                                                }`}
                                            >
                                                {isCompleted ? (
                                                    <CheckCircle2 size={13} />
                                                ) : isInProgress ? (
                                                    <Clock size={13} />
                                                ) : (
                                                    node.sequence
                                                )}
                                            </div>

                                            <div className="bg-slate-50/80 rounded-lg p-3.5 border border-slate-200">
                                                <div className="flex items-center justify-between gap-2">
                                                    <div>
                                                        <h4 className="text-xs font-semibold text-slate-900">
                                                            {node.checkpoint_name}
                                                        </h4>
                                                        {node.stage_label && (
                                                            <p className="text-[10px] text-slate-500">
                                                                {node.stage_label}
                                                            </p>
                                                        )}
                                                    </div>
                                                    {isCompleted ? (
                                                        <span className="text-[10px] font-semibold text-emerald-700">
                                                            Completed
                                                        </span>
                                                    ) : isInProgress ? (
                                                        <span className="text-[10px] font-semibold text-blue-700">
                                                            In Progress
                                                        </span>
                                                    ) : (
                                                        <span className="text-[10px] font-medium text-slate-500">
                                                            Pending
                                                        </span>
                                                    )}
                                                </div>

                                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 mt-3 pt-2.5 border-t border-slate-200 text-xs">
                                                    <div>
                                                        <span className="text-[10px] text-slate-400 block font-semibold uppercase">Start Time:</span>
                                                        <span className="font-medium text-slate-800">{node.actual_start || '-'}</span>
                                                    </div>
                                                    <div>
                                                        <span className="text-[10px] text-slate-400 block font-semibold uppercase">Completion Time:</span>
                                                        <span className="font-medium text-slate-800">{node.actual_finish || '-'}</span>
                                                    </div>
                                                </div>

                                                {node.latest_activity_at && (
                                                    <div className="mt-2 text-[11px] text-slate-500 font-normal">
                                                        Latest update: <strong className="text-slate-700 font-medium">{node.latest_activity_at}</strong>
                                                    </div>
                                                )}

                                                {(node.movements_total ?? 0) > 0 && (
                                                    <div className="mt-2.5 pt-2.5 border-t border-slate-200 text-[11px] text-slate-600 space-y-1.5">
                                                        <div className="flex items-center justify-between">
                                                            <span className="text-[10px] font-semibold uppercase text-slate-400">
                                                                Active Fleet Progress
                                                            </span>
                                                            <span className="font-semibold text-slate-800 tabular-nums">
                                                                {node.movements_completed ?? 0}/{node.movements_total} completed
                                                            </span>
                                                        </div>
                                                        {node.movements && node.movements.length > 0 && (
                                                            <div className="flex flex-wrap gap-1.5">
                                                                {node.movements.map((m, mIdx) => {
                                                                    const mStatus = (m.status || '').toUpperCase();
                                                                    const mLabel =
                                                                        mStatus === 'COMPLETED'
                                                                            ? 'Completed'
                                                                            : mStatus === 'IN_PROGRESS'
                                                                            ? 'In Progress'
                                                                            : 'Pending';
                                                                    return (
                                                                        <span
                                                                            key={mIdx}
                                                                            className="px-2 py-0.5 rounded bg-white border border-slate-200 text-[10px] text-slate-700"
                                                                        >
                                                                            {m.name} &middot; {mLabel}
                                                                        </span>
                                                                    );
                                                                })}
                                                            </div>
                                                        )}
                                                    </div>
                                                )}

                                                {node.packing_list_progress && (
                                                    <div className="mt-2.5 pt-2.5 border-t border-slate-200 text-[11px] text-slate-600">
                                                        <div className="flex items-center justify-between">
                                                            <span className="text-[10px] font-semibold uppercase text-slate-400">
                                                                Cargo Progress
                                                            </span>
                                                            <span className="font-semibold text-slate-800 tabular-nums">
                                                                {Math.round(node.packing_list_progress.overall.percentage)}% &middot; {node.packing_list_progress.overall.status_label}
                                                            </span>
                                                        </div>
                                                        {node.packing_list_progress.overall.calculation_mode === 'single_unit' &&
                                                            node.packing_list_progress.overall.unit && (
                                                                <div className="text-[10px] text-slate-500 mt-0.5 tabular-nums">
                                                                    {node.packing_list_progress.overall.done_quantity} of {node.packing_list_progress.overall.total_quantity} {node.packing_list_progress.overall.unit} processed
                                                                </div>
                                                            )}
                                                    </div>
                                                )}

                                                {node.discharge_summary &&
                                                    (node.discharge_summary.active_session_count > 0 ||
                                                        node.discharge_summary.bongkar_status !== 'NOT_STARTED') && (
                                                        <div className="mt-2.5 pt-2.5 border-t border-slate-200 text-[11px] text-slate-600 space-y-1.5">
                                                            <div className="flex items-center justify-between">
                                                                <span className="text-[10px] font-semibold uppercase text-slate-400">
                                                                    Unloading Progress
                                                                </span>
                                                                <span className="font-semibold text-slate-800">
                                                                    {node.discharge_summary.status_label} &middot; {node.discharge_summary.active_session_count}{' '}
                                                                    {node.discharge_summary.active_session_count === 1 ? 'session' : 'sessions'}
                                                                </span>
                                                            </div>
                                                            {node.discharge_summary.sessions.length > 0 && (
                                                                <div className="space-y-1">
                                                                    {node.discharge_summary.sessions.map((ds, dsIdx) => (
                                                                        <div
                                                                            key={dsIdx}
                                                                            className="px-2.5 py-1.5 rounded bg-white border border-slate-200 text-[10px] flex flex-wrap items-center justify-between gap-2"
                                                                        >
                                                                            <span className="font-medium text-slate-800">
                                                                                {ds.movement_name} &middot; Session #{ds.session_number} ({ds.status === 'CLOSED' ? 'Completed' : 'In Progress'})
                                                                            </span>
                                                                            <span className="text-slate-600 tabular-nums">
                                                                                {ds.summary.length > 0
                                                                                    ? ds.summary.map((si) => `${si.item_name}: ${si.total_quantity} ${si.unit}`).join(', ')
                                                                                    : ds.total_quantity}
                                                                            </span>
                                                                        </div>
                                                                    ))}
                                                                </div>
                                                            )}
                                                        </div>
                                                    )}

                                                {/* Inline Operational Photo Thumbnails for this Checkpoint */}
                                                {nodePhotos.length > 0 && (
                                                    <div className="mt-2.5 pt-2.5 border-t border-slate-200">
                                                        <div className="flex items-center justify-between mb-1.5">
                                                            <span className="text-[10px] font-semibold uppercase text-slate-400 inline-flex items-center gap-1">
                                                                <Camera size={11} />
                                                                Operational Photos ({nodePhotos.length})
                                                            </span>
                                                        </div>
                                                        <div className="grid grid-cols-4 sm:grid-cols-5 gap-2">
                                                            {nodePhotos.slice(0, 5).map((photo, pIdx) => (
                                                                <button
                                                                    key={photo.id}
                                                                    type="button"
                                                                    onClick={() => openLightbox(nodePhotos, pIdx)}
                                                                    className="group relative aspect-square overflow-hidden rounded-md border border-slate-200 bg-slate-100 cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#F6C343]"
                                                                    title={photo.caption || photo.stage_label}
                                                                >
                                                                    {failedPhotoIds[photo.id] ? (
                                                                        <div className="w-full h-full flex items-center justify-center text-slate-400">
                                                                            <ImageOff size={14} />
                                                                        </div>
                                                                    ) : (
                                                                        <img
                                                                            src={photo.url}
                                                                            alt={photo.caption || photo.stage_label}
                                                                            loading="lazy"
                                                                            onError={() => markPhotoFailed(photo.id)}
                                                                            className="w-full h-full object-cover transition-transform duration-200 group-hover:scale-105"
                                                                        />
                                                                    )}
                                                                    {pIdx === 4 && nodePhotos.length > 5 && (
                                                                        <span className="absolute inset-0 bg-[#06283A]/70 text-white text-[11px] font-bold flex items-center justify-center">
                                                                            +{nodePhotos.length - 5}
                                                                        </span>
                                                                    )}
                                                                </button>
                                                            ))}
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })
                            )}
                        </div>
                    </div>

                    {/* Operational Photo Documentation Gallery (5 Columns) */}
                    <div className="lg:col-span-5 rounded-xl bg-white border border-slate-200 shadow-sm p-5 sm:p-6 flex flex-col">
                        <div className="flex items-center justify-between mb-3 pb-3 border-b border-slate-100">
                            <div className="flex items-center gap-2">
                                <Camera size={16} className="text-[#06283A]" />
                                <h2 className="text-sm sm:text-base font-bold text-[#06283A]">
                                    Operational Photo Documentation
                                </h2>
                            </div>
                            <span className="text-[11px] font-semibold text-[#06283A] bg-slate-100 border border-slate-200 px-2 py-0.5 rounded-md tabular-nums">
                                {operational_photos.length} {operational_photos.length === 1 ? 'Photo' : 'Photos'}
                            </span>
                        </div>

                        <p className="text-xs text-slate-500 mb-3 font-normal leading-relaxed">
                            Field documentation photos captured across the four shipment stages. Click any thumbnail to view full size.
                        </p>

                        {/* 4-Stage Filter Pills */}
                        <div className="flex flex-wrap gap-1.5 mb-4">
                            <button
                                type="button"
                                onClick={() => setActivePhotoStage('all')}
                                className={`px-2.5 py-1 rounded-md text-[11px] font-semibold transition-colors cursor-pointer border ${
                                    activePhotoStage === 'all'
                                        ? 'bg-[#06283A] text-white border-[#06283A]'
                                        : 'bg-slate-50 text-slate-600 border-slate-200 hover:bg-slate-100'
                                }`}
                            >
                                All ({operational_photos.length})
                            </button>
                            {PHOTO_STAGES.map((stage) => {
                                const count = photosByStage[stage.sequence]?.length ?? 0;
                                const isActive = activePhotoStage === stage.sequence;
                                return (
                                    <button
                                        key={stage.sequence}
                                        type="button"
                                        onClick={() => setActivePhotoStage(stage.sequence)}
                                        className={`px-2.5 py-1 rounded-md text-[11px] font-semibold transition-colors cursor-pointer border ${
                                            isActive
                                                ? 'bg-[#06283A] text-white border-[#06283A]'
                                                : 'bg-slate-50 text-slate-600 border-slate-200 hover:bg-slate-100'
                                        }`}
                                    >
                                        {stage.sequence}. {stage.label.split(' / ')[0]} ({count})
                                    </button>
                                );
                            })}
                        </div>

                        {/* Photo Grid or Empty State */}
                        {visiblePhotos.length === 0 ? (
                            <div className="p-8 rounded-lg bg-slate-50 border border-dashed border-slate-200 text-center text-slate-400 text-xs">
                                <Camera size={26} className="mx-auto mb-2 text-slate-300" />
                                <p className="font-semibold text-slate-700">
                                    {activePhotoStage === 'all'
                                        ? 'No operational photos available yet.'
                                        : 'No photos recorded for this stage yet.'}
                                </p>
                                <p className="text-slate-400 mt-1">
                                    Photos will appear here once field operations capture documentation for your shipment.
                                </p>
                            </div>
                        ) : (
                            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-2 gap-3">
                                {visiblePhotos.map((photo, idx) => (
                                    <button
                                        key={photo.id}
                                        type="button"
                                        onClick={() => openLightbox(visiblePhotos, idx)}
                                        className="group text-left rounded-lg border border-slate-200 bg-slate-50 overflow-hidden hover:border-[#06283A]/40 hover:shadow-sm transition-all cursor-pointer focus:outline-none focus:ring-2 focus:ring-[#F6C343]"
                                    >
                                        <div className="relative aspect-[4/3] bg-slate-100 overflow-hidden">
                                            {failedPhotoIds[photo.id] ? (
                                                <div className="w-full h-full flex flex-col items-center justify-center text-slate-400 text-[10px] gap-1">
                                                    <ImageOff size={18} />
                                                    <span>Unavailable</span>
                                                </div>
                                            ) : (
                                                <img
                                                    src={photo.url}
                                                    alt={photo.caption || photo.stage_label}
                                                    loading="lazy"
                                                    onError={() => markPhotoFailed(photo.id)}
                                                    className="w-full h-full object-cover transition-transform duration-300 group-hover:scale-105"
                                                />
                                            )}
                                            <span className="absolute top-2 left-2 px-1.5 py-0.5 rounded bg-[#06283A]/85 text-white text-[9.5px] font-semibold">
                                                {photo.stage_sequence}. {photo.stage_label.split(' / ')[0]}
                                            </span>
                                        </div>
                                        <div className="p-2.5 space-y-0.5">
                                            <p className="text-[11px] font-semibold text-slate-800 truncate">
                                                {photo.caption || photo.stage_label}
                                            </p>
                                            <p className="text-[10px] text-slate-500 truncate">
                                                {photo.movement_name ? `${photo.movement_name}` : photo.checkpoint_name}
                                            </p>
                                            {photo.taken_at && (
                                                <p className="text-[10px] text-slate-400 tabular-nums">
                                                    {photo.taken_at}
                                                </p>
                                            )}
                                        </div>
                                    </button>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* ── Lightbox Modal ── */}
            {activeLightboxPhoto && lightboxIndex !== null && (
                <div
                    role="dialog"
                    aria-modal="true"
                    aria-label={activeLightboxPhoto.caption || activeLightboxPhoto.stage_label}
                    className="fixed inset-0 z-50 flex items-center justify-center bg-[#06283A]/85 backdrop-blur-xs p-4"
                    onClick={closeLightbox}
                >
                    <div
                        className="relative w-full max-w-3xl rounded-2xl bg-white shadow-2xl overflow-hidden"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between gap-3 border-b border-slate-200 px-5 py-3.5">
                            <div className="min-w-0">
                                <div className="flex items-center gap-2">
                                    <span className="px-2 py-0.5 rounded bg-[#06283A] text-[#F6C343] text-[10px] font-bold">
                                        {activeLightboxPhoto.stage_sequence}. {activeLightboxPhoto.stage_label}
                                    </span>
                                    <span className="text-[11px] text-slate-400 tabular-nums">
                                        {lightboxIndex + 1} / {lightboxPhotos.length}
                                    </span>
                                </div>
                                <p className="text-sm font-bold text-[#06283A] truncate mt-1">
                                    {activeLightboxPhoto.caption || activeLightboxPhoto.stage_label}
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={closeLightbox}
                                aria-label="Close photo preview"
                                className="p-2 rounded-lg text-slate-500 hover:text-slate-900 hover:bg-slate-100 transition-colors cursor-pointer shrink-0"
                            >
                                <X size={18} />
                            </button>
                        </div>

                        <div className="relative bg-slate-950 flex items-center justify-center min-h-[300px] max-h-[68vh] p-4">
                            {failedPhotoIds[activeLightboxPhoto.id] ? (
                                <div className="flex flex-col items-center justify-center text-slate-400 py-12 gap-2">
                                    <ImageOff size={28} />
                                    <p className="text-xs">Unable to load this photo.</p>
                                </div>
                            ) : (
                                <img
                                    src={activeLightboxPhoto.url}
                                    alt={activeLightboxPhoto.caption || activeLightboxPhoto.stage_label}
                                    onError={() => markPhotoFailed(activeLightboxPhoto.id)}
                                    className="max-h-[62vh] w-auto object-contain rounded-lg"
                                />
                            )}

                            {lightboxPhotos.length > 1 && (
                                <>
                                    <button
                                        type="button"
                                        onClick={showPrevPhoto}
                                        aria-label="Previous photo"
                                        className="absolute left-3 top-1/2 -translate-y-1/2 w-9 h-9 rounded-full bg-white/90 hover:bg-white text-[#06283A] flex items-center justify-center shadow-md cursor-pointer transition"
                                    >
                                        <ChevronLeft size={18} />
                                    </button>
                                    <button
                                        type="button"
                                        onClick={showNextPhoto}
                                        aria-label="Next photo"
                                        className="absolute right-3 top-1/2 -translate-y-1/2 w-9 h-9 rounded-full bg-white/90 hover:bg-white text-[#06283A] flex items-center justify-center shadow-md cursor-pointer transition"
                                    >
                                        <ChevronRight size={18} />
                                    </button>
                                </>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-2 px-5 py-3 bg-slate-50 border-t border-slate-200 text-[11px] text-slate-600">
                            <span>
                                Checkpoint: <strong className="text-slate-900">{activeLightboxPhoto.checkpoint_name}</strong>
                                {activeLightboxPhoto.movement_name && (
                                    <>
                                        {' '}&middot; Fleet: <strong className="text-slate-900">{activeLightboxPhoto.movement_name}</strong>
                                    </>
                                )}
                            </span>
                            {activeLightboxPhoto.taken_at && (
                                <span className="tabular-nums text-slate-500">
                                    Captured: {activeLightboxPhoto.taken_at}
                                </span>
                            )}
                        </div>
                    </div>
                </div>
            )}
        </CustomerLayout>
    );
}

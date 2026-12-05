import { useState, useMemo, useEffect, useRef } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Check, ChevronDown, Search, X } from 'lucide-react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import PageHeader from '@/Components/PageHeader';
import PackingListProgressCard from '@/Components/PackingListProgressCard';
import type { WorkSession, FieldWorker, SessionStage } from './types';
import { STAGE_LABELS } from './types';
import { mockWorkSessions, mockFieldWorkers } from './mockData';
import { useAutoRefresh } from '@/hooks/useAutoRefresh';

interface ShowProps {
    session?: WorkSession | null;
    requestedId?: string;
    fieldWorkers?: FieldWorker[];
    canEditAllocation?: boolean;
}

function getStageWorkers(
    stage: SessionStage,
    fieldWorkers: FieldWorker[],
    overrideWorkerIds?: string[]
): FieldWorker[] {
    const resolveWorker = (
        id: string,
        fallback?: { name?: string; email?: string; phone?: string }
    ): FieldWorker | null => {
        if (!id) return null;
        const fromList = fieldWorkers.find((w) => w.id === id);
        if (fromList) return fromList;
        if (fallback?.name) {
            return {
                id,
                name: fallback.name,
                email: fallback.email,
                phone: fallback.phone,
            };
        }
        return null;
    };

    const result: FieldWorker[] = [];
    const seen = new Set<string>();

    if (overrideWorkerIds !== undefined) {
        overrideWorkerIds.forEach((id) => {
            if (!id || seen.has(id)) return;
            const resolved = resolveWorker(id);
            if (resolved) {
                seen.add(id);
                result.push(resolved);
            }
        });
        return result;
    }

    if (stage.workers && stage.workers.length > 0) {
        const sorted = [...stage.workers].sort(
            (a, b) => (b.is_primary ? 1 : 0) - (a.is_primary ? 1 : 0)
        );
        sorted.forEach((w) => {
            if (!w.id || seen.has(w.id)) return;
            const resolved = resolveWorker(w.id, w);
            if (resolved) {
                seen.add(w.id);
                result.push(resolved);
            }
        });
    }

    if (result.length === 0 && stage.pic_user?.id && !seen.has(stage.pic_user.id)) {
        const resolved = resolveWorker(stage.pic_user.id, stage.pic_user);
        if (resolved) {
            result.push(resolved);
        }
    }

    return result;
}

function getInitials(name?: string): string {
    if (!name) return '—';
    const parts = name.trim().split(/\s+/);
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

function formatSessionDate(raw?: string): string {
    if (!raw) return '—';
    const normalized = raw.includes('T') ? raw : raw.replace(' ', 'T');
    const date = new Date(normalized);
    if (Number.isNaN(date.getTime())) return raw;

    const months = [
        'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun',
        'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des',
    ];
    const day = date.getDate();
    const month = months[date.getMonth()];
    const year = date.getFullYear();
    const hours = String(date.getHours()).padStart(2, '0');
    const minutes = String(date.getMinutes()).padStart(2, '0');
    return `${day} ${month} ${year}, ${hours}:${minutes}`;
}

interface InlinePicSelectProps {
    workers: FieldWorker[];
    value: string[];
    lockedPrimaryId?: string;
    onChange: (workerIds: string[]) => void;
}

function InlinePicSelect({
    workers,
    value,
    lockedPrimaryId,
    onChange,
}: InlinePicSelectProps) {
    const [isOpen, setIsOpen] = useState(false);
    const [query, setQuery] = useState('');
    const containerRef = useRef<HTMLDivElement>(null);
    const searchRef = useRef<HTMLInputElement>(null);

    const selectedWorkers = useMemo(() => {
        return value
            .map((id) => workers.find((w) => w.id === id))
            .filter((w): w is FieldWorker => Boolean(w));
    }, [workers, value]);

    const filteredWorkers = useMemo(() => {
        if (!query.trim()) return workers;
        const q = query.toLowerCase().trim();
        return workers.filter(
            (w) =>
                w.name.toLowerCase().includes(q) ||
                (w.email && w.email.toLowerCase().includes(q)) ||
                (w.phone && w.phone.toLowerCase().includes(q))
        );
    }, [workers, query]);

    useEffect(() => {
        if (!isOpen) return;
        const handleOutside = (e: MouseEvent) => {
            if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
                setIsOpen(false);
            }
        };
        const handleKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setIsOpen(false);
        };
        document.addEventListener('mousedown', handleOutside);
        document.addEventListener('keydown', handleKey);
        return () => {
            document.removeEventListener('mousedown', handleOutside);
            document.removeEventListener('keydown', handleKey);
        };
    }, [isOpen]);

    useEffect(() => {
        if (isOpen && searchRef.current) {
            searchRef.current.focus();
        }
    }, [isOpen]);

    const toggleWorker = (workerId: string) => {
        if (lockedPrimaryId && workerId === lockedPrimaryId) {
            return;
        }
        if (value.includes(workerId)) {
            onChange(value.filter((id) => id !== workerId));
        } else {
            onChange([...value, workerId]);
        }
    };

    const promoteToPrimary = (workerId: string, e: React.MouseEvent) => {
        e.stopPropagation();
        if (lockedPrimaryId) return;
        const others = value.filter((id) => id !== workerId);
        onChange([workerId, ...others]);
    };

    const primaryWorker = selectedWorkers[0] || null;
    const extraCount = Math.max(0, selectedWorkers.length - 1);

    return (
        <div ref={containerRef} className="relative flex-1 min-w-0">
            <button
                type="button"
                onClick={() => setIsOpen((prev) => !prev)}
                className={`w-full h-9 px-3 rounded-lg border bg-white flex items-center justify-between gap-2 text-left transition-all cursor-pointer ${
                    isOpen
                        ? 'border-slate-400 ring-2 ring-slate-100'
                        : 'border-slate-200 hover:border-slate-300'
                }`}
            >
                <div className="flex items-center gap-2 min-w-0">
                    {primaryWorker ? (
                        <>
                            <span className="w-5 h-5 rounded-full bg-slate-100 text-[#06283A] text-[9px] font-semibold flex items-center justify-center shrink-0">
                                {getInitials(primaryWorker.name)}
                            </span>
                            <span className="text-xs font-medium text-[#06283A] truncate">
                                {primaryWorker.name}
                            </span>
                            {extraCount > 0 ? (
                                <span className="text-[11px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 shrink-0">
                                    +{extraCount} pendamping
                                </span>
                            ) : (
                                primaryWorker.email && (
                                    <span className="text-[11px] text-slate-400 truncate hidden sm:inline">
                                        &middot; {primaryWorker.email}
                                    </span>
                                )
                            )}
                        </>
                    ) : (
                        <span className="text-xs text-slate-400">Pilih petugas lapangan</span>
                    )}
                </div>

                <ChevronDown
                    size={14}
                    className={`text-slate-400 shrink-0 transition-transform duration-150 ${
                        isOpen ? 'rotate-180 text-slate-600' : ''
                    }`}
                />
            </button>

            {isOpen && (
                <div className="absolute z-40 left-0 right-0 mt-1.5 bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
                    {workers.length > 4 && (
                        <div className="p-2 border-b border-slate-100 flex items-center gap-2 bg-slate-50/70">
                            <Search size={13} className="text-slate-400 ml-1 shrink-0" />
                            <input
                                ref={searchRef}
                                type="text"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder="Cari petugas..."
                                className="w-full text-xs bg-transparent text-[#06283A] placeholder:text-slate-400 focus:outline-none"
                            />
                        </div>
                    )}

                    <div className="max-h-56 overflow-y-auto py-1">
                        {filteredWorkers.length === 0 ? (
                            <p className="py-4 text-center text-[11px] text-slate-400">
                                Petugas tidak ditemukan.
                            </p>
                        ) : (
                            filteredWorkers.map((w) => {
                                const selectedIndex = value.indexOf(w.id);
                                const isSelected = selectedIndex !== -1;
                                const isPrimary = selectedIndex === 0;
                                const isLockedPrimary = Boolean(
                                    lockedPrimaryId && w.id === lockedPrimaryId
                                );

                                return (
                                    <div
                                        key={w.id}
                                        role="button"
                                        tabIndex={isLockedPrimary ? -1 : 0}
                                        onClick={() => toggleWorker(w.id)}
                                        onKeyDown={(e) => {
                                            if (
                                                !isLockedPrimary &&
                                                (e.key === 'Enter' || e.key === ' ')
                                            ) {
                                                e.preventDefault();
                                                toggleWorker(w.id);
                                            }
                                        }}
                                        className={`w-full px-3 py-2 flex items-center justify-between gap-2.5 text-left transition-colors ${
                                            isLockedPrimary
                                                ? 'bg-slate-50/90 cursor-default'
                                                : isSelected
                                                ? 'bg-slate-50 cursor-pointer'
                                                : 'hover:bg-slate-50/70 cursor-pointer'
                                        }`}
                                    >
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <span className="w-6 h-6 rounded-full bg-slate-100 text-slate-600 text-[10px] font-semibold flex items-center justify-center shrink-0">
                                                {getInitials(w.name)}
                                            </span>
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-1.5">
                                                    <span className="text-xs font-medium text-[#06283A] truncate">
                                                        {w.name}
                                                    </span>
                                                    {isPrimary && (
                                                        <span className="text-[10px] px-1.5 rounded bg-slate-200/80 text-slate-700 font-medium shrink-0">
                                                            {isLockedPrimary
                                                                ? 'Utama · Tetap'
                                                                : 'Utama'}
                                                        </span>
                                                    )}
                                                </div>
                                                {w.email && (
                                                    <p className="text-[11px] text-slate-400 truncate">
                                                        {w.email}
                                                    </p>
                                                )}
                                            </div>
                                        </div>

                                        <div className="flex items-center gap-2 shrink-0">
                                            {isSelected && !isPrimary && !lockedPrimaryId && (
                                                <button
                                                    type="button"
                                                    onClick={(e) => promoteToPrimary(w.id, e)}
                                                    className="text-[10px] font-medium text-slate-500 hover:text-[#06283A] px-1.5 py-0.5 rounded hover:bg-slate-200/60 transition-colors cursor-pointer"
                                                >
                                                    Jadikan Utama
                                                </button>
                                            )}

                                            <span
                                                className={`w-4 h-4 rounded border flex items-center justify-center ${
                                                    isLockedPrimary
                                                        ? 'border-slate-300 bg-slate-200 text-slate-500'
                                                        : isSelected
                                                        ? 'border-[#06283A] bg-[#06283A] text-white'
                                                        : 'border-slate-300 bg-white'
                                                }`}
                                            >
                                                {isSelected && <Check size={10} strokeWidth={3} />}
                                            </span>
                                        </div>
                                    </div>
                                );
                            })
                        )}
                    </div>

                    <div className="px-3 py-2 border-t border-slate-100 bg-slate-50/50 flex items-center justify-between text-[11px] text-slate-400">
                        <span>{selectedWorkers.length} petugas dipilih</span>
                        <button
                            type="button"
                            onClick={() => setIsOpen(false)}
                            className="font-medium text-slate-600 hover:text-[#06283A] cursor-pointer"
                        >
                            Selesai
                        </button>
                    </div>
                </div>
            )}
        </div>
    );
}

export default function KelolaSesiShow({
    session: propSession,
    requestedId: propRequestedId,
    fieldWorkers: propFieldWorkers,
    canEditAllocation: propCanEditAllocation,
}: ShowProps) {
    const page = usePage<{
        session?: WorkSession | null;
        requestedId?: string;
        fieldWorkers?: FieldWorker[];
        canEditAllocation?: boolean;
        flash?: { success?: string };
        errors?: Record<string, string>;
    }>();
    const pageProps = page.props;
    const canEditAllocation = Boolean(propCanEditAllocation ?? pageProps.canEditAllocation ?? false);

    const requestedId = useMemo(() => {
        if (propRequestedId) return propRequestedId;
        if (pageProps.requestedId) return pageProps.requestedId;
        const segments = (page.url || '').split('?')[0].split('/').filter(Boolean);
        return segments[segments.length - 1] || '';
    }, [propRequestedId, pageProps.requestedId, page.url]);

    const serverSession = propSession ?? pageProps.session ?? null;

    const session = useMemo(() => {
        if (serverSession) return serverSession;
        if (!requestedId) return null;
        return (
            mockWorkSessions.find(
                (s) =>
                    s.id.toLowerCase() === requestedId.toLowerCase() ||
                    s.sessionId.toLowerCase() === requestedId.toLowerCase()
            ) || null
        );
    }, [serverSession, requestedId]);

    const isMockSession = !serverSession && Boolean(session);

    const fieldWorkers = useMemo(() => {
        const raw = propFieldWorkers || pageProps.fieldWorkers || [];
        return raw.length > 0 ? raw : mockFieldWorkers;
    }, [propFieldWorkers, pageProps.fieldWorkers]);

    const stages = useMemo(() => session?.stages || [], [session?.stages]);
    const isSessionDelivered = session?.status === 'delivered' || session?.status === 'selesai';

    const defaultProgressStageId = useMemo(() => {
        const active = stages.find((s) => s.status === 'aktif');
        return active?.id ?? stages[0]?.id ?? '';
    }, [stages]);
    const [selectedProgressStageId, setSelectedProgressStageId] = useState<string>('');
    const activeProgressStage = useMemo(() => {
        const targetId = selectedProgressStageId || defaultProgressStageId;
        return stages.find((s) => s.id === targetId) ?? stages[0] ?? null;
    }, [stages, selectedProgressStageId, defaultProgressStageId]);

    // Inline row editing state (Multi-PIC: index 0 = PIC Utama, sisanya = Pendamping)
    const [editingStageId, setEditingStageId] = useState<string | null>(null);
    const [draftWorkerIds, setDraftWorkerIds] = useState<string[]>([]);
    const [applyToRemaining, setApplyToRemaining] = useState(false);
    const [isSaving, setIsSaving] = useState(false);
    const [picOverrides, setPicOverrides] = useState<Record<string, string[]>>({});
    const [savedMessage, setSavedMessage] = useState<string | null>(null);

    useEffect(() => {
        setEditingStageId(null);
        setPicOverrides({});
        setSavedMessage(null);
    }, [session?.id]);

    useAutoRefresh({
        only: ['session'],
        intervalMs: 25000,
        enabled: Boolean(session) && !isMockSession && !isSessionDelivered && !editingStageId,
    });

    if (!session) {
        return (
            <DashboardLayout>
                <Head title="Detail Sesi — Global Trans Djaya" />
                <div className="space-y-6">
                    <PageHeader
                        title="Sesi Tidak Ditemukan"
                        subtitle="Data sesi pekerja tidak ditemukan atau sudah dihapus."
                        breadcrumbs={[
                            { label: 'Worker Sessions', href: '/sesi-pekerja' },
                            { label: requestedId || 'Detail' },
                        ]}
                    />
                    <div className="bg-white rounded-2xl border border-gray-100 shadow-sm p-12 text-center space-y-4">
                        <p className="text-sm font-medium text-gray-600">
                            Sesi{' '}
                            <span className="font-mono font-semibold text-[#06283A]">
                                {requestedId}
                            </span>{' '}
                            tidak ditemukan.
                        </p>
                        <Link
                            href="/sesi-pekerja"
                            className="inline-flex items-center justify-center rounded-xl px-5 text-sm font-semibold transition-all hover:brightness-105"
                            style={{ height: 42, backgroundColor: '#F5B800', color: '#06283A' }}
                        >
                            Kembali ke Worker Sessions
                        </Link>
                    </div>
                </div>
            </DashboardLayout>
        );
    }

    const unitSummary =
        session.units && session.units.length > 0
            ? session.units
                  .map((u) => `${u.unit_name}${u.quantity > 1 ? ` ×${u.quantity}` : ''}`)
                  .join(', ')
            : session.cargoName || session.unitName || '—';

    const isInTransit = session.status === 'in_transit' || session.status === 'in_transitS';
    const statusLabel = isSessionDelivered
        ? 'Selesai'
        : isInTransit
        ? 'Dalam Perjalanan'
        : 'Menunggu';

    const assignedStagesCount = stages.filter(
        (st) => getStageWorkers(st, fieldWorkers, picOverrides[st.id]).length > 0
    ).length;

    const activeStage = stages.find((st) => st.status === 'aktif');
    const currentStageLabel = isSessionDelivered
        ? 'Selesai di Site'
        : activeStage
        ? activeStage.stage_name ||
          STAGE_LABELS[activeStage.stage_type] ||
          `Tahap ${activeStage.stage_order}`
        : 'Belum Dimulai';

    const quantityLabel =
        session.totalQuantity && session.totalQuantity > 0
            ? `${Number(session.totalQuantity).toLocaleString('id-ID')} ${session.cargoUnit || 'Unit'}`
            : null;

    const startEdit = (st: SessionStage) => {
        if (st.status === 'selesai') return;
        const currentWorkers = getStageWorkers(st, fieldWorkers, picOverrides[st.id]);
        setEditingStageId(st.id);
        setDraftWorkerIds(
            currentWorkers.length > 0
                ? currentWorkers.map((w) => w.id)
                : fieldWorkers[0]?.id
                ? [fieldWorkers[0].id]
                : []
        );
        setApplyToRemaining(false);
        setSavedMessage(null);
    };

    const cancelEdit = () => {
        setEditingStageId(null);
        setApplyToRemaining(false);
    };

    const handleSaveStage = (st: SessionStage, stageIndex: number) => {
        if (draftWorkerIds.length === 0 || st.status === 'selesai') return;

        let cleanIds = Array.from(new Set(draftWorkerIds.filter(Boolean)));
        if (cleanIds.length === 0) return;

        // Pada tahap sedang berlangsung yang sudah punya PIC Utama, pastikan PIC Utama tetap di indeks 0
        if (st.status === 'aktif') {
            const currentStageWorkers = getStageWorkers(st, fieldWorkers, picOverrides[st.id]);
            const lockedPrimary = currentStageWorkers[0]?.id;
            if (lockedPrimary) {
                cleanIds = [lockedPrimary, ...cleanIds.filter((id) => id !== lockedPrimary)];
            }
        }

        const primaryWorker = fieldWorkers.find((w) => w.id === cleanIds[0]);
        const primaryName = primaryWorker?.name || 'Petugas';
        const extraLabel =
            cleanIds.length > 1 ? ` (+${cleanIds.length - 1} pendamping)` : '';
        const stageName =
            st.stage_name || STAGE_LABELS[st.stage_type] || `Tahap ${st.stage_order}`;

        const targetStages = applyToRemaining
            ? stages.slice(stageIndex).filter((t) => t.status !== 'selesai')
            : [st];

        if (isMockSession) {
            setIsSaving(true);
            setTimeout(() => {
                const next: Record<string, string[]> = {};
                targetStages.forEach((t) => {
                    next[t.id] = cleanIds;
                });
                setPicOverrides((prev) => ({ ...prev, ...next }));
                setSavedMessage(
                    applyToRemaining
                        ? `PIC Tahap ${stageName} dan tahap berikutnya ditetapkan ke ${primaryName}${extraLabel}.`
                        : `PIC Tahap ${stageName} berhasil ditetapkan ke ${primaryName}${extraLabel}.`
                );
                setEditingStageId(null);
                setIsSaving(false);
            }, 220);
            return;
        }

        setIsSaving(true);

        if (applyToRemaining && targetStages.length > 1) {
            const assignmentsPayload: Record<string, string[]> = {};
            targetStages.forEach((t) => {
                assignmentsPayload[t.id] = cleanIds;
            });

            router.post(
                `/sesi-pekerja/${session.id}/assign-all`,
                { assignments: assignmentsPayload },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        const next: Record<string, string[]> = {};
                        targetStages.forEach((t) => {
                            next[t.id] = cleanIds;
                        });
                        setPicOverrides((prev) => ({ ...prev, ...next }));
                        setSavedMessage(
                            `PIC Tahap ${stageName} dan tahap berikutnya ditetapkan ke ${primaryName}${extraLabel}.`
                        );
                        setEditingStageId(null);
                    },
                    onFinish: () => setIsSaving(false),
                }
            );
        } else {
            router.post(
                `/sesi-pekerja/${session.id}/stages/${st.id}/assign`,
                {
                    pic_user_id: cleanIds[0],
                    worker_ids: cleanIds,
                },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setPicOverrides((prev) => ({ ...prev, [st.id]: cleanIds }));
                        setSavedMessage(
                            `PIC Tahap ${stageName} berhasil ditetapkan ke ${primaryName}${extraLabel}.`
                        );
                        setEditingStageId(null);
                    },
                    onFinish: () => setIsSaving(false),
                }
            );
        }
    };

    return (
        <DashboardLayout>
            <Head title={`Sesi ${session.sessionId} — Global Trans Djaya`} />

            <div className="space-y-6">
                {/* ── Page Header ── */}
                <PageHeader
                    title={session.sessionId}
                    subtitle="Pengelolaan penugasan petugas lapangan (PIC) pada setiap tahapan pengiriman."
                    breadcrumbs={[
                        { label: 'Worker Sessions', href: '/sesi-pekerja' },
                        { label: session.sessionId },
                    ]}
                    actions={
                        <Link
                            href="/sesi-pekerja"
                            className="inline-flex items-center px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-medium text-slate-600 transition-colors"
                        >
                            &larr; Kembali
                        </Link>
                    }
                />

                {/* ── Notifikasi Sukses / Error ── */}
                {(savedMessage || pageProps.flash?.success) && (
                    <div className="px-4 py-3 rounded-xl bg-emerald-50 border border-emerald-200 flex items-center justify-between gap-3 text-xs font-medium text-emerald-800">
                        <div className="flex items-center gap-2">
                            <Check size={15} strokeWidth={2.5} className="text-emerald-600 shrink-0" />
                            <span>{savedMessage || pageProps.flash?.success}</span>
                        </div>
                        <button
                            type="button"
                            onClick={() => setSavedMessage(null)}
                            className="text-emerald-600 hover:text-emerald-800 cursor-pointer"
                        >
                            <X size={14} />
                        </button>
                    </div>
                )}

                {pageProps.errors?.stage && (
                    <div className="px-4 py-3 rounded-xl bg-rose-50 border border-rose-200 text-xs font-medium text-rose-700">
                        {pageProps.errors.stage}
                    </div>
                )}

                {/* ── Split 2-Kolom Layout ── */}
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
                    {/* ── Kiri (4 Kolom): Informasi Sesi ── */}
                    <div className="lg:col-span-4 bg-white rounded-2xl border border-slate-200/70 shadow-2xs overflow-hidden">
                        {/* Identitas & Status */}
                        <div className="p-5 border-b border-slate-100">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-[11px] font-medium text-slate-400">
                                    Informasi Sesi
                                </span>
                                <span
                                    className={`inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-medium ${
                                        isSessionDelivered
                                            ? 'bg-emerald-50 text-emerald-700'
                                            : isInTransit
                                            ? 'bg-amber-50 text-amber-800'
                                            : 'bg-slate-100 text-slate-600'
                                    }`}
                                >
                                    <span
                                        className={`w-1.5 h-1.5 rounded-full ${
                                            isSessionDelivered
                                                ? 'bg-emerald-500'
                                                : isInTransit
                                                ? 'bg-[#F5B800]'
                                                : 'bg-slate-400'
                                        }`}
                                    />
                                    {statusLabel}
                                </span>
                            </div>

                            <p className="text-[15px] font-semibold tracking-tight text-[#06283A] mt-1.5">
                                {session.sessionId}
                            </p>
                            {session.createdAt && (
                                <p className="text-[11px] text-slate-400 mt-0.5">
                                    Dibuat {formatSessionDate(session.createdAt)}
                                </p>
                            )}
                        </div>

                        {/* Detail Pengiriman */}
                        <div className="p-5 space-y-4">
                            <div className="grid grid-cols-1 gap-3.5">
                                <div className="flex items-start justify-between gap-4">
                                    <span className="text-[11px] text-slate-400 shrink-0">
                                        Pelanggan
                                    </span>
                                    <span className="text-xs font-medium text-[#06283A] text-right">
                                        {session.customerName || '—'}
                                    </span>
                                </div>

                                <div className="flex items-start justify-between gap-4">
                                    <span className="text-[11px] text-slate-400 shrink-0">
                                        Muatan
                                    </span>
                                    <span className="text-xs font-medium text-slate-700 text-right leading-relaxed">
                                        {unitSummary}
                                    </span>
                                </div>

                                {quantityLabel && (
                                    <div className="flex items-start justify-between gap-4">
                                        <span className="text-[11px] text-slate-400 shrink-0">
                                            Kuantitas
                                        </span>
                                        <span className="text-xs font-medium text-slate-700 text-right">
                                            {quantityLabel}
                                        </span>
                                    </div>
                                )}

                                <div className="flex items-start justify-between gap-4">
                                    <span className="text-[11px] text-slate-400 shrink-0">
                                        Tahap Saat Ini
                                    </span>
                                    <span className="text-xs font-medium text-[#06283A] text-right">
                                        {currentStageLabel}
                                    </span>
                                </div>
                            </div>

                            {(session.origin || session.destination) && (
                                <div className="rounded-xl bg-slate-50/70 border border-slate-100 p-3.5">
                                    <p className="text-[11px] font-medium text-slate-400 mb-2.5">
                                        Rute Pengiriman
                                    </p>
                                    <div className="relative pl-4 space-y-3 before:content-[''] before:absolute before:left-[3px] before:top-2 before:bottom-2 before:w-px before:bg-slate-200">
                                        <div className="relative">
                                            <span className="absolute -left-4 top-1 w-[7px] h-[7px] rounded-full bg-[#06283A]" />
                                            <p className="text-[10px] text-slate-400 leading-none">
                                                Asal
                                            </p>
                                            <p className="text-xs font-medium text-[#06283A] mt-0.5">
                                                {session.origin || '—'}
                                            </p>
                                        </div>

                                        <div className="relative">
                                            <span className="absolute -left-4 top-1 w-[7px] h-[7px] rounded-full bg-[#F5B800]" />
                                            <p className="text-[10px] text-slate-400 leading-none">
                                                Tujuan
                                            </p>
                                            <p className="text-xs font-medium text-[#06283A] mt-0.5">
                                                {session.destination || '—'}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {session.notes && (
                                <div className="pt-3 border-t border-slate-100">
                                    <p className="text-[11px] text-slate-400 mb-1">Catatan</p>
                                    <p className="text-xs text-slate-600 leading-relaxed">
                                        {session.notes}
                                    </p>
                                </div>
                            )}
                        </div>

                        {/* Footer Kelengkapan PIC */}
                        <div className="px-5 py-3.5 bg-slate-50/50 border-t border-slate-100 flex items-center justify-between text-[11px]">
                            <span className="text-slate-400">Kelengkapan PIC</span>
                            <span
                                className={`font-medium ${
                                    assignedStagesCount === stages.length && stages.length > 0
                                        ? 'text-emerald-700'
                                        : 'text-[#06283A]'
                                }`}
                            >
                                {assignedStagesCount === stages.length && stages.length > 0
                                    ? 'Seluruh Tahap Terisi'
                                    : `${assignedStagesCount} dari ${stages.length} Tahap`}
                            </span>
                        </div>
                    </div>

                    {/* ── Kanan (8 Kolom): Daftar Penugasan PIC ── */}
                    <div className="lg:col-span-8 bg-white rounded-2xl border border-slate-200/70 shadow-2xs">
                        <div className="px-5 py-4 border-b border-slate-100">
                            <h2 className="text-sm font-semibold text-[#06283A]">
                                Daftar Penugasan PIC
                            </h2>
                            <p className="text-[11px] text-slate-400 mt-0.5">
                                Tetapkan petugas penanggung jawab untuk setiap tahapan operasional.
                            </p>
                        </div>

                        <div className="divide-y divide-slate-100">
                            {stages.map((st, idx) => {
                                const stageName =
                                    st.stage_name ||
                                    STAGE_LABELS[st.stage_type] ||
                                    `Tahap ${st.stage_order}`;
                                const isDone = st.status === 'selesai';
                                const isActive = st.status === 'aktif';
                                const isEditing = editingStageId === st.id;
                                const stageWorkers = getStageWorkers(
                                    st,
                                    fieldWorkers,
                                    picOverrides[st.id]
                                );
                                const hasWorkers = stageWorkers.length > 0;
                                const hasNextEditableStages = stages
                                    .slice(idx + 1)
                                    .some((t) => t.status !== 'selesai');

                                return (
                                    <div
                                        key={st.id}
                                        className={`px-5 py-4 transition-colors ${
                                            idx === stages.length - 1 ? 'rounded-b-2xl' : ''
                                        } ${
                                            isEditing
                                                ? 'bg-slate-50/80'
                                                : isActive
                                                ? 'bg-amber-50/20'
                                                : 'bg-white'
                                        }`}
                                    >
                                        <div className="flex items-start gap-3.5">
                                            {/* Step Number Circle */}
                                            <div className="pt-0.5 shrink-0">
                                                <div
                                                    className={`w-6 h-6 rounded-full flex items-center justify-center text-[11px] font-semibold ${
                                                        isDone
                                                            ? 'bg-[#06283A] text-white'
                                                            : isActive
                                                            ? 'bg-[#F5B800] text-[#06283A] ring-3 ring-amber-100'
                                                            : 'bg-slate-100 text-slate-500'
                                                    }`}
                                                >
                                                    {isDone ? (
                                                        <Check size={11} strokeWidth={3} />
                                                    ) : (
                                                        st.stage_order
                                                    )}
                                                </div>
                                            </div>

                                            {/* Stage Content */}
                                            <div className="flex-1 min-w-0">
                                                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                                    <div className="flex items-center gap-2 flex-wrap">
                                                        <h3 className="text-[13px] font-semibold text-[#06283A]">
                                                            Tahap {st.stage_order} &mdash; {stageName}
                                                        </h3>
                                                        <span
                                                            className={`text-[11px] font-medium px-2 py-0.5 rounded-md ${
                                                                isDone
                                                                    ? 'bg-emerald-50 text-emerald-700'
                                                                    : isActive
                                                                    ? 'bg-amber-100/80 text-amber-900'
                                                                    : 'bg-slate-100 text-slate-500'
                                                            }`}
                                                        >
                                                            {isDone
                                                                ? 'Selesai'
                                                                : isActive
                                                                ? 'Sedang Berlangsung'
                                                                : 'Belum Dimulai'}
                                                        </span>
                                                    </div>

                                                    {isDone ? (
                                                        <span className="text-[11px] text-slate-400">
                                                            Tidak dapat diubah
                                                        </span>
                                                    ) : !isEditing ? (
                                                        <button
                                                            type="button"
                                                            onClick={() => startEdit(st)}
                                                            className={`px-3 py-1 rounded-lg text-[11px] font-medium transition-colors cursor-pointer self-start sm:self-auto ${
                                                                hasWorkers
                                                                    ? 'border border-slate-200 bg-white hover:bg-slate-50 text-slate-700'
                                                                    : 'bg-[#F5B800] hover:bg-[#E5AC00] text-[#06283A] font-semibold'
                                                            }`}
                                                        >
                                                            {hasWorkers
                                                                ? isActive
                                                                    ? 'Atur Pendamping'
                                                                    : 'Ubah PIC'
                                                                : 'Tetapkan PIC'}
                                                        </button>
                                                    ) : null}
                                                </div>

                                                {/* View Mode: Clean Worker List (Single or Multi-PIC) */}
                                                {!isEditing && (
                                                    <div className="mt-2.5 space-y-2">
                                                        {hasWorkers ? (
                                                            stageWorkers.map((w, wIdx) => (
                                                                <div
                                                                    key={w.id}
                                                                    className="flex items-center gap-2.5"
                                                                >
                                                                    <div className="w-7 h-7 rounded-full bg-slate-100 text-[#06283A] flex items-center justify-center text-[10px] font-semibold shrink-0">
                                                                        {getInitials(w.name)}
                                                                    </div>
                                                                    <div className="min-w-0">
                                                                        <div className="flex items-center gap-1.5">
                                                                            <p className="text-xs font-medium text-slate-700 truncate">
                                                                                {w.name}
                                                                            </p>
                                                                            {stageWorkers.length >
                                                                                1 && (
                                                                                <span className="text-[10px] px-1.5 rounded bg-slate-100 text-slate-500 shrink-0">
                                                                                    {wIdx === 0
                                                                                        ? 'Utama'
                                                                                        : 'Pendamping'}
                                                                                </span>
                                                                            )}
                                                                        </div>
                                                                        <p className="text-[11px] text-slate-400 truncate">
                                                                            {w.email ||
                                                                                w.phone ||
                                                                                'Petugas Lapangan'}
                                                                        </p>
                                                                    </div>
                                                                </div>
                                                            ))
                                                        ) : (
                                                            <div className="flex items-center gap-2.5">
                                                                <div className="w-7 h-7 rounded-full bg-slate-50 text-slate-300 border border-dashed border-slate-200 flex items-center justify-center text-[10px] font-semibold shrink-0">
                                                                    —
                                                                </div>
                                                                <p className="text-[11px] text-slate-400">
                                                                    Belum ditetapkan
                                                                </p>
                                                            </div>
                                                        )}
                                                    </div>
                                                )}

                                                {/* Edit Mode: Inline Multi-PIC Selector */}
                                                {isEditing && !isDone && (
                                                    <div className="mt-3 space-y-2.5">
                                                        {isActive && hasWorkers && (
                                                            <p className="text-[11px] text-slate-600 bg-slate-100/80 border border-slate-200/80 rounded-lg px-3 py-2">
                                                                Tahap ini sedang berlangsung. PIC
                                                                Utama tetap terkunci; Anda hanya
                                                                dapat menambah atau mengatur petugas
                                                                pendamping.
                                                            </p>
                                                        )}

                                                        <div className="flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                                                            <InlinePicSelect
                                                                workers={fieldWorkers}
                                                                value={draftWorkerIds}
                                                                lockedPrimaryId={
                                                                    isActive && hasWorkers
                                                                        ? stageWorkers[0]?.id
                                                                        : undefined
                                                                }
                                                                onChange={setDraftWorkerIds}
                                                            />

                                                            <div className="flex items-center gap-1.5 shrink-0">
                                                                <button
                                                                    type="button"
                                                                    onClick={cancelEdit}
                                                                    className="h-9 px-3.5 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-xs font-medium text-slate-600 cursor-pointer transition-colors"
                                                                >
                                                                    Batal
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    disabled={
                                                                        isSaving ||
                                                                        draftWorkerIds.length === 0
                                                                    }
                                                                    onClick={() =>
                                                                        handleSaveStage(st, idx)
                                                                    }
                                                                    className="h-9 px-4 rounded-lg text-xs font-semibold transition-all hover:brightness-105 disabled:opacity-50 cursor-pointer"
                                                                    style={{
                                                                        backgroundColor: '#F5B800',
                                                                        color: '#06283A',
                                                                    }}
                                                                >
                                                                    {isSaving
                                                                        ? 'Menyimpan...'
                                                                        : 'Simpan'}
                                                                </button>
                                                            </div>
                                                        </div>

                                                        {hasNextEditableStages && !(isActive && hasWorkers) && (
                                                            <label className="inline-flex items-center gap-2 text-[11px] text-slate-500 cursor-pointer select-none">
                                                                <input
                                                                    type="checkbox"
                                                                    checked={applyToRemaining}
                                                                    onChange={(e) =>
                                                                        setApplyToRemaining(
                                                                            e.target.checked
                                                                        )
                                                                    }
                                                                    className="rounded border-slate-300 text-[#06283A] focus:ring-amber-200"
                                                                />
                                                                <span>
                                                                    Terapkan juga untuk tahapan
                                                                    berikutnya
                                                                </span>
                                                            </label>
                                                        )}
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </div>

                {/* ── Progress Packing List per Tahap (Step 1–4) ── */}
                {stages.some((st) => Boolean(st.packing_list_progress)) && (
                    <div className="space-y-3">
                        <div className="flex items-center gap-2 flex-wrap">
                            {stages.map((st) => {
                                const isSelected = activeProgressStage?.id === st.id;
                                const stageLabel =
                                    st.stage_name ||
                                    STAGE_LABELS[st.stage_type] ||
                                    `Tahap ${st.stage_order}`;
                                const pct = st.packing_list_progress?.overall?.percentage ?? 0;

                                return (
                                    <button
                                        key={`pl-tab-${st.id}`}
                                        type="button"
                                        onClick={() => setSelectedProgressStageId(st.id)}
                                        className={`px-3 py-1.5 rounded-xl text-xs font-medium border transition-colors cursor-pointer ${
                                            isSelected
                                                ? 'bg-[#06283A] text-white border-[#06283A]'
                                                : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-50'
                                        }`}
                                    >
                                        Tahap {st.stage_order}: {stageLabel} ({Math.round(pct)}%)
                                    </button>
                                );
                            })}
                        </div>

                        {activeProgressStage?.packing_list_progress && (
                            <PackingListProgressCard
                                progress={activeProgressStage.packing_list_progress}
                                sessionId={session.id}
                                canEditAllocation={canEditAllocation}
                            />
                        )}
                    </div>
                )}
            </div>
        </DashboardLayout>
    );
}

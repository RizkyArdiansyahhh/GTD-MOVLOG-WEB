import { useState, useEffect, useMemo } from 'react';
import { Check, Plus, Trash2, Pencil, Search, X, CheckCircle2, User } from 'lucide-react';
import { router } from '@inertiajs/react';
import type { SessionStage, FieldWorker, MovementItem } from '../types';
import { STAGE_LABELS } from '../types';
import AddMovementModal from './AddMovementModal';
import MovementReportModal from './MovementReportModal';

interface StageStepperProps {
    sessionId: string;
    stages: SessionStage[];
    fieldWorkers: FieldWorker[];
    isMockSession?: boolean;
    onModalOpenChange?: (isOpen: boolean) => void;
}

function getStagePrimaryWorker(
    stage: SessionStage | undefined,
    fieldWorkers: FieldWorker[],
    localOverrideId?: string
): FieldWorker | null {
    if (!stage) return null;

    if (localOverrideId) {
        const found = fieldWorkers.find((w) => w.id === localOverrideId);
        if (found) return found;
    }

    if (stage.pic_user?.id) {
        const fromList = fieldWorkers.find((w) => w.id === stage.pic_user?.id);
        return (
            fromList || {
                id: stage.pic_user.id,
                name: stage.pic_user.name,
                email: stage.pic_user.email,
            }
        );
    }

    if (stage.workers && stage.workers.length > 0) {
        const sorted = [...stage.workers].sort(
            (a, b) => (b.is_primary ? 1 : 0) - (a.is_primary ? 1 : 0)
        );
        const primary = sorted[0];
        if (primary) {
            const fromList = fieldWorkers.find((w) => w.id === primary.id);
            return (
                fromList || {
                    id: primary.id,
                    name: primary.name,
                    email: primary.email,
                    phone: primary.phone,
                }
            );
        }
    }

    return null;
}

function getInitials(name?: string): string {
    if (!name) return 'PIC';
    const parts = name.trim().split(/\s+/);
    if (parts.length === 1) return parts[0].slice(0, 2).toUpperCase();
    return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
}

export default function StageStepper({
    sessionId,
    stages,
    fieldWorkers,
    isMockSession = false,
    onModalOpenChange,
}: StageStepperProps) {
    const defaultStageIndex = () => {
        const activeIdx = stages.findIndex((s) => s.status === 'aktif');
        if (activeIdx !== -1) return activeIdx;
        const allDone = stages.length > 0 && stages.every((s) => s.status === 'selesai');
        return allDone ? stages.length - 1 : 0;
    };

    const [selectedIdx, setSelectedIdx] = useState<number>(defaultStageIndex);
    const currentStage = stages[selectedIdx] || stages[0];

    const [picOverrides, setPicOverrides] = useState<Record<string, string>>({});
    const [picSuccessMessage, setPicSuccessMessage] = useState<string | null>(null);

    // Edit PIC Modal state
    const [isEditPicOpen, setIsEditPicOpen] = useState(false);
    const [selectedWorkerId, setSelectedWorkerId] = useState<string>('');
    const [applyToAllStages, setApplyToAllStages] = useState(false);
    const [workerSearch, setWorkerSearch] = useState('');
    const [isSavingPic, setIsSavingPic] = useState(false);

    // Stage completion & Movement modals state
    const [isSubmittingStage, setIsSubmittingStage] = useState(false);
    const [isAddMovementOpen, setIsAddMovementOpen] = useState(false);
    const [selectedMovementForReport, setSelectedMovementForReport] = useState<MovementItem | null>(
        null
    );

    useEffect(() => {
        setSelectedIdx(defaultStageIndex());
        setPicOverrides({});
        setPicSuccessMessage(null);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sessionId]);

    const notifyModalState = (
        addMovOpen: boolean,
        reportMov: MovementItem | null,
        editPicOpen: boolean
    ) => {
        onModalOpenChange?.(addMovOpen || reportMov !== null || editPicOpen);
    };

    const setAddMovementOpen = (open: boolean) => {
        setIsAddMovementOpen(open);
        notifyModalState(open, selectedMovementForReport, isEditPicOpen);
    };

    const setSelectedMovement = (mov: MovementItem | null) => {
        setSelectedMovementForReport(mov);
        notifyModalState(isAddMovementOpen, mov, isEditPicOpen);
    };

    const openEditPicModal = () => {
        const currentPic = getStagePrimaryWorker(
            currentStage,
            fieldWorkers,
            currentStage ? picOverrides[currentStage.id] : undefined
        );
        setSelectedWorkerId(currentPic?.id || fieldWorkers[0]?.id || '');
        setApplyToAllStages(false);
        setWorkerSearch('');
        setIsEditPicOpen(true);
        notifyModalState(isAddMovementOpen, selectedMovementForReport, true);
    };

    const closeEditPicModal = () => {
        setIsEditPicOpen(false);
        notifyModalState(isAddMovementOpen, selectedMovementForReport, false);
    };

    const filteredWorkers = useMemo(() => {
        if (!workerSearch.trim()) return fieldWorkers;
        const q = workerSearch.toLowerCase().trim();
        return fieldWorkers.filter(
            (w) =>
                w.name.toLowerCase().includes(q) ||
                (w.email && w.email.toLowerCase().includes(q)) ||
                (w.phone && w.phone.toLowerCase().includes(q))
        );
    }, [fieldWorkers, workerSearch]);

    if (!currentStage) {
        return (
            <div className="bg-white rounded-2xl border border-slate-200/80 shadow-2xs p-12 text-center text-sm text-slate-400">
                Data tahapan belum tersedia.
            </div>
        );
    }

    const stageTitle =
        currentStage.stage_name ||
        STAGE_LABELS[currentStage.stage_type] ||
        `Tahap ${currentStage.stage_order}`;
    const movementLabel =
        currentStage.movement_label ||
        (currentStage.stage_order <= 2 ? 'Tongkang / LCT' : 'Armada Truk');

    const isSelesai = currentStage.status === 'selesai';
    const isAktif = currentStage.status === 'aktif';

    const currentPicWorker = getStagePrimaryWorker(
        currentStage,
        fieldWorkers,
        picOverrides[currentStage.id]
    );

    const movements = currentStage.movements || [];
    const isReadyToComplete = Boolean(currentStage.is_ready_to_complete);
    const hasPic = Boolean(currentPicWorker);
    const canComplete = isAktif && hasPic && isReadyToComplete;

    const handleSavePic = (e: React.FormEvent) => {
        e.preventDefault();
        if (!selectedWorkerId) return;

        const chosenWorker = fieldWorkers.find((w) => w.id === selectedWorkerId);
        const chosenName = chosenWorker?.name || 'Petugas';

        if (isMockSession) {
            setIsSavingPic(true);
            setTimeout(() => {
                if (applyToAllStages) {
                    const nextOverrides: Record<string, string> = {};
                    stages.forEach((st) => {
                        nextOverrides[st.id] = selectedWorkerId;
                    });
                    setPicOverrides((prev) => ({ ...prev, ...nextOverrides }));
                    setPicSuccessMessage(
                        `PIC seluruh tahapan berhasil diubah menjadi ${chosenName}.`
                    );
                } else {
                    setPicOverrides((prev) => ({ ...prev, [currentStage.id]: selectedWorkerId }));
                    setPicSuccessMessage(
                        `PIC Tahap ${stageTitle} berhasil diubah menjadi ${chosenName}.`
                    );
                }
                setIsSavingPic(false);
                closeEditPicModal();
            }, 250);
            return;
        }

        setIsSavingPic(true);

        if (applyToAllStages) {
            const assignmentsPayload: Record<string, string[]> = {};
            stages.forEach((st) => {
                assignmentsPayload[st.id] = [selectedWorkerId];
            });

            router.post(
                `/sesi-pekerja/${sessionId}/assign-all`,
                { assignments: assignmentsPayload },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        const nextOverrides: Record<string, string> = {};
                        stages.forEach((st) => {
                            nextOverrides[st.id] = selectedWorkerId;
                        });
                        setPicOverrides((prev) => ({ ...prev, ...nextOverrides }));
                        setPicSuccessMessage(
                            `PIC seluruh tahapan berhasil diubah menjadi ${chosenName}.`
                        );
                        closeEditPicModal();
                    },
                    onFinish: () => setIsSavingPic(false),
                }
            );
        } else {
            router.post(
                `/sesi-pekerja/${sessionId}/stages/${currentStage.id}/assign`,
                {
                    pic_user_id: selectedWorkerId,
                    worker_ids: [selectedWorkerId],
                },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setPicOverrides((prev) => ({
                            ...prev,
                            [currentStage.id]: selectedWorkerId,
                        }));
                        setPicSuccessMessage(
                            `PIC Tahap ${stageTitle} berhasil diubah menjadi ${chosenName}.`
                        );
                        closeEditPicModal();
                    },
                    onFinish: () => setIsSavingPic(false),
                }
            );
        }
    };

    const handleCompleteStage = () => {
        if (
            !confirm(
                `Selesaikan Tahap ${stageTitle}? Sesi logistik akan otomatis berlanjut ke tahap berikutnya.`
            )
        ) {
            return;
        }
        setIsSubmittingStage(true);
        router.post(
            `/sesi-pekerja/${sessionId}/stages/${currentStage.id}/complete`,
            {},
            { onFinish: () => setIsSubmittingStage(false), preserveScroll: true }
        );
    };

    const handleDeleteMovement = (mov: MovementItem) => {
        if (!confirm(`Hapus armada '${mov.movement_name}'?`)) return;
        router.delete(`/sesi-pekerja/${sessionId}/movements/${mov.id}`, {
            preserveScroll: true,
        });
    };

    return (
        <div className="space-y-4">
            {/* ── 1. Tab Tahap Minimalis (Tanpa Kotak & Tombol Berulang) ── */}
            <div className="flex items-center gap-6 overflow-x-auto border-b border-slate-200 px-1">
                {stages.map((st, idx) => {
                    const active = selectedIdx === idx;
                    const stName =
                        st.stage_name || STAGE_LABELS[st.stage_type] || `Tahap ${st.stage_order}`;
                    const stDone = st.status === 'selesai';
                    const stAktif = st.status === 'aktif';

                    return (
                        <button
                            key={st.id || idx}
                            type="button"
                            onClick={() => {
                                setSelectedIdx(idx);
                                setPicSuccessMessage(null);
                            }}
                            className={`relative pb-3 pt-1 inline-flex items-center gap-2 text-sm transition-colors cursor-pointer shrink-0 ${
                                active
                                    ? 'text-[#06283A] font-semibold'
                                    : 'text-slate-500 hover:text-slate-800 font-medium'
                            }`}
                        >
                            <span>
                                {st.stage_order}. {stName}
                            </span>

                            {stDone ? (
                                <span className="w-4 h-4 rounded-full bg-emerald-50 text-emerald-600 inline-flex items-center justify-center">
                                    <Check size={10} strokeWidth={3} />
                                </span>
                            ) : stAktif ? (
                                <span
                                    className="w-2 h-2 rounded-full bg-[#F5B800]"
                                    title="Tahap Aktif"
                                />
                            ) : null}

                            {active && (
                                <span className="absolute bottom-0 left-0 right-0 h-0.5 bg-[#06283A] rounded-full" />
                            )}
                        </button>
                    );
                })}
            </div>

            {/* ── 2. Notifikasi Sukses Ubah PIC ── */}
            {picSuccessMessage && (
                <div className="px-4 py-3 rounded-xl bg-emerald-50 border border-emerald-200/80 flex items-center justify-between gap-3 text-xs font-medium text-emerald-800">
                    <div className="flex items-center gap-2">
                        <CheckCircle2 size={15} className="text-emerald-600 shrink-0" />
                        <span>{picSuccessMessage}</span>
                    </div>
                    <button
                        type="button"
                        onClick={() => setPicSuccessMessage(null)}
                        className="text-emerald-600 hover:text-emerald-800 p-0.5 cursor-pointer"
                    >
                        <X size={14} />
                    </button>
                </div>
            )}

            {/* ── 3. Kartu Konten Tahap Terpilih ── */}
            <div className="bg-white border border-slate-200/80 rounded-2xl shadow-2xs overflow-hidden">
                {/* Bagian A: Area Petugas Lapangan (PIC) */}
                <div className="px-6 py-5 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div className="flex items-center gap-3.5 min-w-0">
                        <div className="w-10 h-10 rounded-full bg-slate-100 text-[#06283A] flex items-center justify-center text-xs font-bold shrink-0">
                            {currentPicWorker ? (
                                getInitials(currentPicWorker.name)
                            ) : (
                                <User size={16} className="text-slate-400" />
                            )}
                        </div>

                        <div className="min-w-0">
                            <div className="flex items-center gap-2 flex-wrap">
                                <span className="text-xs font-medium text-slate-400">
                                    PIC Tahap {stageTitle}
                                </span>
                                <span className="text-slate-300">·</span>
                                <span
                                    className={`text-xs font-medium ${
                                        isSelesai
                                            ? 'text-emerald-600'
                                            : isAktif
                                            ? 'text-[#06283A]'
                                            : 'text-slate-400'
                                    }`}
                                >
                                    {isSelesai
                                        ? 'Selesai'
                                        : isAktif
                                        ? 'Sedang Berjalan'
                                        : 'Menunggu Giliran'}
                                </span>
                            </div>

                            {currentPicWorker ? (
                                <div className="flex items-baseline gap-2 flex-wrap mt-0.5">
                                    <span className="text-sm font-semibold text-[#06283A]">
                                        {currentPicWorker.name}
                                    </span>
                                    {(currentPicWorker.email || currentPicWorker.phone) && (
                                        <span className="text-xs text-slate-400 truncate">
                                            {[currentPicWorker.email, currentPicWorker.phone]
                                                .filter(Boolean)
                                                .join(' • ')}
                                        </span>
                                    )}
                                </div>
                            ) : (
                                <p className="text-sm text-slate-400 mt-0.5">
                                    Belum ada petugas yang ditugaskan
                                </p>
                            )}
                        </div>
                    </div>

                    <button
                        type="button"
                        onClick={openEditPicModal}
                        className={`inline-flex items-center justify-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold transition-colors cursor-pointer shrink-0 ${
                            currentPicWorker
                                ? 'border border-slate-200 bg-white hover:bg-slate-50 text-[#06283A]'
                                : 'bg-[#06283A] hover:bg-slate-800 text-white'
                        }`}
                    >
                        <Pencil size={13} />
                        {currentPicWorker ? 'Ubah PIC' : 'Pilih PIC'}
                    </button>
                </div>

                {/* Bagian B: Daftar Armada & Laporan */}
                <div className="px-6 py-5 space-y-4">
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <h3 className="text-sm font-semibold text-[#06283A]">
                                Daftar {movementLabel}{' '}
                                <span className="text-slate-400 font-normal">
                                    ({movements.length})
                                </span>
                            </h3>
                            <p className="text-xs text-slate-400 mt-0.5">
                                Klik baris armada untuk membuka rincian laporan dan dokumentasi foto.
                            </p>
                        </div>

                        <div className="flex items-center gap-2 shrink-0">
                            {isAktif && currentStage.can_add_movement && (
                                <button
                                    type="button"
                                    onClick={() => setAddMovementOpen(true)}
                                    className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-semibold text-[#06283A] transition-colors cursor-pointer"
                                >
                                    <Plus size={14} />
                                    Tambah {currentStage.stage_order === 1 ? 'Tongkang' : 'Truk'}
                                </button>
                            )}

                            {canComplete && (
                                <button
                                    type="button"
                                    onClick={handleCompleteStage}
                                    disabled={isSubmittingStage}
                                    className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold text-white bg-[#06283A] hover:bg-slate-800 transition-colors cursor-pointer"
                                >
                                    <Check size={14} />
                                    {isSubmittingStage ? 'Memproses...' : 'Selesaikan Tahap'}
                                </button>
                            )}
                        </div>
                    </div>

                    {movements.length === 0 ? (
                        <div className="py-12 px-4 text-center rounded-xl bg-slate-50/50 border border-slate-100">
                            <p className="text-sm font-medium text-slate-600">
                                Belum ada {movementLabel.toLowerCase()} terdaftar
                            </p>
                            <p className="text-xs text-slate-400 mt-1">
                                {isAktif && currentStage.can_add_movement
                                    ? `Klik "+ Tambah ${currentStage.stage_order === 1 ? 'Tongkang' : 'Truk'}" di atas untuk mendaftarkan armada.`
                                    : 'Data armada akan muncul setelah tahapan ini berjalan.'}
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto -mx-6">
                            <table className="w-full text-left border-collapse">
                                <thead>
                                    <tr className="border-y border-slate-100 bg-slate-50/60 text-[11px] font-semibold uppercase tracking-wider text-slate-400">
                                        <th className="py-3 pl-6 pr-4">Nama {movementLabel}</th>
                                        <th className="py-3 px-4">Keterangan</th>
                                        <th className="py-3 px-4">Status Laporan</th>
                                        <th className="py-3 pl-4 pr-6 text-right">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-slate-100">
                                    {movements.map((mov) => {
                                        const hasQty =
                                            mov.allocated_quantity !== undefined &&
                                            mov.allocated_quantity > 0;
                                        const infoText = [
                                            mov.parent_name ? `Asal: ${mov.parent_name}` : null,
                                            hasQty
                                                ? `${mov.reported_quantity || 0} / ${mov.allocated_quantity} Ton`
                                                : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' • ');

                                        return (
                                            <tr
                                                key={mov.id}
                                                onClick={() => setSelectedMovement(mov)}
                                                className="hover:bg-slate-50/70 transition-colors cursor-pointer"
                                            >
                                                <td className="py-3.5 pl-6 pr-4 whitespace-nowrap">
                                                    <span className="text-sm font-semibold text-[#06283A]">
                                                        {mov.movement_name}
                                                    </span>
                                                </td>

                                                <td className="py-3.5 px-4 whitespace-nowrap text-xs text-slate-500">
                                                    {infoText || `Armada #${mov.sequence}`}
                                                </td>

                                                <td className="py-3.5 px-4 whitespace-nowrap">
                                                    <span className="inline-flex items-center gap-1.5 text-xs font-medium text-slate-600">
                                                        <span
                                                            className={`w-1.5 h-1.5 rounded-full ${
                                                                mov.is_completed
                                                                    ? 'bg-emerald-500'
                                                                    : mov.report_status ===
                                                                      'in_progress'
                                                                    ? 'bg-[#F5B800]'
                                                                    : 'bg-slate-300'
                                                            }`}
                                                        />
                                                        {mov.is_completed
                                                            ? 'Selesai'
                                                            : mov.report_status === 'in_progress'
                                                            ? 'Dalam Proses'
                                                            : 'Belum Lapor'}
                                                    </span>
                                                </td>

                                                <td
                                                    className="py-3.5 pl-4 pr-6 text-right whitespace-nowrap"
                                                    onClick={(e) => e.stopPropagation()}
                                                >
                                                    <div className="inline-flex items-center justify-end gap-2">
                                                        <button
                                                            type="button"
                                                            onClick={() => setSelectedMovement(mov)}
                                                            className="text-xs font-semibold text-[#06283A] hover:underline cursor-pointer"
                                                        >
                                                            Lihat Laporan
                                                        </button>

                                                        {isAktif &&
                                                            currentStage.can_add_movement &&
                                                            !mov.is_completed &&
                                                            mov.report_status === 'not_started' && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        handleDeleteMovement(mov)
                                                                    }
                                                                    className="p-1 text-slate-400 hover:text-rose-600 rounded-lg transition-colors cursor-pointer"
                                                                    title="Hapus armada"
                                                                >
                                                                    <Trash2 size={14} />
                                                                </button>
                                                            )}
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>

            {/* ── Modal Ubah Petugas PIC ── */}
            {isEditPicOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 backdrop-blur-[1px] p-4">
                    <div className="bg-white rounded-2xl border border-slate-200 shadow-xl w-full max-w-md overflow-hidden">
                        <div className="px-6 py-4 border-b border-slate-100 flex items-center justify-between">
                            <div>
                                <h3 className="text-sm font-bold text-[#06283A]">
                                    Ubah PIC — Tahap {stageTitle}
                                </h3>
                                <p className="text-xs text-slate-400 mt-0.5">
                                    Pilih petugas lapangan yang bertanggung jawab pada tahap ini.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={closeEditPicModal}
                                className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors cursor-pointer"
                            >
                                <X size={16} />
                            </button>
                        </div>

                        <form onSubmit={handleSavePic}>
                            <div className="p-6 space-y-4">
                                {fieldWorkers.length > 3 && (
                                    <div className="relative">
                                        <Search
                                            size={14}
                                            className="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400"
                                        />
                                        <input
                                            type="text"
                                            value={workerSearch}
                                            onChange={(e) => setWorkerSearch(e.target.value)}
                                            placeholder="Cari nama atau email petugas..."
                                            className="w-full pl-9 pr-3.5 py-2 text-xs bg-slate-50 border border-slate-200 rounded-xl text-[#06283A] placeholder:text-slate-400 focus:outline-none focus:bg-white focus:border-[#06283A]"
                                        />
                                    </div>
                                )}

                                <div className="space-y-2 max-h-64 overflow-y-auto pr-0.5">
                                    {filteredWorkers.length === 0 ? (
                                        <div className="py-8 text-center text-xs text-slate-400">
                                            Tidak ada petugas lapangan yang ditemukan.
                                        </div>
                                    ) : (
                                        filteredWorkers.map((worker) => {
                                            const isSelected = selectedWorkerId === worker.id;
                                            const isCurrentPic = currentPicWorker?.id === worker.id;

                                            return (
                                                <div
                                                    key={worker.id}
                                                    onClick={() => setSelectedWorkerId(worker.id)}
                                                    className={`p-3 rounded-xl border transition-all cursor-pointer flex items-center justify-between gap-3 ${
                                                        isSelected
                                                            ? 'border-[#06283A] bg-slate-50/90 ring-1 ring-[#06283A]'
                                                            : 'border-slate-200 bg-white hover:border-slate-300'
                                                    }`}
                                                >
                                                    <div className="flex items-center gap-3 min-w-0">
                                                        <div
                                                            className={`w-8 h-8 rounded-full flex items-center justify-center text-xs font-bold shrink-0 ${
                                                                isSelected
                                                                    ? 'bg-[#06283A] text-white'
                                                                    : 'bg-slate-100 text-slate-600'
                                                            }`}
                                                        >
                                                            {getInitials(worker.name)}
                                                        </div>

                                                        <div className="min-w-0">
                                                            <div className="flex items-center gap-2">
                                                                <span className="text-sm font-semibold text-[#06283A] truncate">
                                                                    {worker.name}
                                                                </span>
                                                                {isCurrentPic && (
                                                                    <span className="px-2 py-0.5 rounded-full text-[10px] font-medium bg-slate-100 text-slate-600 shrink-0">
                                                                        Saat ini
                                                                    </span>
                                                                )}
                                                            </div>
                                                            <p className="text-xs text-slate-400 truncate">
                                                                {[worker.email, worker.phone]
                                                                    .filter(Boolean)
                                                                    .join(' • ')}
                                                            </p>
                                                        </div>
                                                    </div>

                                                    <div
                                                        className={`w-4 h-4 rounded-full border flex items-center justify-center shrink-0 ${
                                                            isSelected
                                                                ? 'border-[#06283A] bg-[#06283A] text-white'
                                                                : 'border-slate-300 bg-white'
                                                        }`}
                                                    >
                                                        {isSelected && (
                                                            <Check size={10} strokeWidth={3} />
                                                        )}
                                                    </div>
                                                </div>
                                            );
                                        })
                                    )}
                                </div>

                                <label className="flex items-center gap-2.5 pt-3 border-t border-slate-100 cursor-pointer select-none">
                                    <input
                                        type="checkbox"
                                        checked={applyToAllStages}
                                        onChange={(e) => setApplyToAllStages(e.target.checked)}
                                        className="rounded border-slate-300 text-[#06283A] focus:ring-[#06283A]"
                                    />
                                    <span className="text-xs text-slate-600">
                                        Terapkan juga ke semua tahapan (Tahap 1–4)
                                    </span>
                                </label>
                            </div>

                            <div className="px-6 py-3.5 bg-slate-50 border-t border-slate-100 flex items-center justify-end gap-2">
                                <button
                                    type="button"
                                    onClick={closeEditPicModal}
                                    className="px-3.5 py-2 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-xs font-semibold text-slate-600 transition-colors cursor-pointer"
                                >
                                    Batal
                                </button>
                                <button
                                    type="submit"
                                    disabled={isSavingPic || !selectedWorkerId}
                                    className="px-4 py-2 rounded-xl bg-[#06283A] hover:bg-slate-800 disabled:opacity-50 text-xs font-semibold text-white transition-colors cursor-pointer"
                                >
                                    {isSavingPic ? 'Menyimpan...' : 'Simpan PIC'}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* ── Modals Armada & Laporan ── */}
            <AddMovementModal
                sessionId={sessionId}
                stage={currentStage}
                isOpen={isAddMovementOpen}
                onClose={() => setAddMovementOpen(false)}
            />

            {selectedMovementForReport && (
                <MovementReportModal
                    sessionId={sessionId}
                    stage={currentStage}
                    movement={selectedMovementForReport}
                    isOpen={Boolean(selectedMovementForReport)}
                    onClose={() => setSelectedMovement(null)}
                />
            )}
        </div>
    );
}

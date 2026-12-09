import { useState, useMemo, useEffect } from 'react';
import { router } from '@inertiajs/react';
import type { SessionStage, FieldWorker } from '../types';
import { STAGE_LABELS } from '../types';
import WorkerMultiSelect from './WorkerMultiSelect';

interface TeamAssignmentCardProps {
    sessionId: string;
    stages: SessionStage[];
    fieldWorkers: FieldWorker[];
    isMockSession?: boolean;
}

function buildAssignmentsFromStages(stages: SessionStage[]): Record<string, string[]> {
    const initial: Record<string, string[]> = {};
    stages.forEach((s) => {
        if (s.workers && s.workers.length > 0) {
            const sorted = [...s.workers].sort(
                (a, b) => (b.is_primary ? 1 : 0) - (a.is_primary ? 1 : 0)
            );
            initial[s.id] = sorted.map((w) => w.id).filter(Boolean);
        } else if (s.pic_user?.id) {
            initial[s.id] = [s.pic_user.id];
        } else {
            initial[s.id] = [];
        }
    });
    return initial;
}

export default function TeamAssignmentCard({
    sessionId,
    stages,
    fieldWorkers,
    isMockSession = false,
}: TeamAssignmentCardProps) {
    const [assignments, setAssignments] = useState<Record<string, string[]>>(() =>
        buildAssignmentsFromStages(stages)
    );

    useEffect(() => {
        setAssignments(buildAssignmentsFromStages(stages));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [sessionId]);

    const [isSaving, setIsSaving] = useState(false);
    const [savedSuccess, setSavedSuccess] = useState(false);

    const handleStageWorkersChange = (stageId: string, workerIds: string[]) => {
        setAssignments((prev) => ({ ...prev, [stageId]: workerIds }));
        setSavedSuccess(false);
    };

    const handleCopyFromPrevious = (currentStageIndex: number) => {
        if (currentStageIndex <= 0) return;
        const prevStage = stages[currentStageIndex - 1];
        if (!prevStage) return;

        const prevWorkers = assignments[prevStage.id] || [];
        if (prevWorkers.length === 0) return;

        const currentStage = stages[currentStageIndex];
        setAssignments((prev) => ({
            ...prev,
            [currentStage.id]: [...prevWorkers],
        }));
        setSavedSuccess(false);
    };

    const unassignedStages = useMemo(() => {
        return stages.filter(
            (s) => s.status !== 'selesai' && (!assignments[s.id] || assignments[s.id].length === 0)
        );
    }, [stages, assignments]);

    const isAllAssigned = unassignedStages.length === 0;
    const assignedStagesCount = stages.length - unassignedStages.length;

    const handleSaveAll = (e: React.FormEvent) => {
        e.preventDefault();

        if (!isAllAssigned) {
            return;
        }

        if (isMockSession) {
            setIsSaving(true);
            setTimeout(() => {
                setIsSaving(false);
                setSavedSuccess(true);
                setTimeout(() => setSavedSuccess(false), 3000);
            }, 300);
            return;
        }

        setIsSaving(true);
        setSavedSuccess(false);

        router.post(
            `/sesi-pekerja/${sessionId}/assign-all`,
            { assignments },
            {
                onSuccess: () => {
                    setSavedSuccess(true);
                    setTimeout(() => setSavedSuccess(false), 3000);
                },
                onFinish: () => {
                    setIsSaving(false);
                },
                preserveScroll: true,
            }
        );
    };

    return (
        <div className="bg-white rounded-xl border border-slate-200/90 shadow-2xs overflow-hidden flex flex-col">
            {/* Header Panel */}
            <div className="p-5 border-b border-slate-100">
                <h3 className="text-base font-bold text-[#06283A] tracking-tight">
                    Penugasan Tim PIC
                </h3>
                <p className="text-xs text-slate-500 mt-0.5">
                    Pilih petugas lapangan untuk setiap tahap operasional.
                </p>
            </div>

            <form onSubmit={handleSaveAll} className="flex flex-col flex-1">
                {/* Body: 4 Stage Inputs */}
                <div className="p-5 space-y-3.5">
                    {stages.map((stage, index) => {
                        const stageTitle =
                            stage.stage_name ||
                            STAGE_LABELS[stage.stage_type] ||
                            `Tahap ${stage.stage_order}`;
                        const isCompleted = stage.status === 'selesai';
                        const stageWorkerIds = assignments[stage.id] || [];
                        const canCopyPrev =
                            !isCompleted &&
                            index > 0 &&
                            (assignments[stages[index - 1]?.id]?.length || 0) > 0;

                        return (
                            <div key={stage.id} className="space-y-1.5">
                                <div className="flex items-center justify-between text-xs">
                                    <label className="font-semibold text-slate-700">
                                        {stage.stage_order}. {stageTitle}
                                    </label>

                                    {isCompleted ? (
                                        <span className="text-[11px] text-slate-400">
                                            Terkunci
                                        </span>
                                    ) : canCopyPrev ? (
                                        <button
                                            type="button"
                                            onClick={() => handleCopyFromPrevious(index)}
                                            className="text-[11px] font-medium text-slate-400 hover:text-[#06283A] transition-colors cursor-pointer"
                                        >
                                            Salin tahap {index}
                                        </button>
                                    ) : null}
                                </div>

                                <WorkerMultiSelect
                                    fieldWorkers={fieldWorkers}
                                    value={stageWorkerIds}
                                    onChange={(newIds) => handleStageWorkersChange(stage.id, newIds)}
                                    disabled={isCompleted}
                                    placeholder={`Pilih petugas ${stageTitle}...`}
                                />
                            </div>
                        );
                    })}
                </div>

                {/* Footer Tetap */}
                <div className="px-5 py-4 bg-slate-50/60 border-t border-slate-100 space-y-2.5">
                    <div className="flex items-center justify-between text-[11px] h-4">
                        <span className="text-slate-400 font-medium">Kelengkapan PIC:</span>
                        <span className="font-bold text-[#06283A]">
                            {savedSuccess
                                ? 'Tersimpan'
                                : `${assignedStagesCount}/${stages.length} Tahap Terisi`}
                        </span>
                    </div>

                    <button
                        type="submit"
                        disabled={isSaving || !isAllAssigned}
                        className={`w-full py-2.5 px-4 rounded-xl text-xs font-semibold transition-all ${
                            isAllAssigned && !isSaving
                                ? 'bg-[#06283A] hover:bg-slate-800 text-white cursor-pointer active:scale-[0.99]'
                                : 'bg-slate-200/80 text-slate-400 cursor-not-allowed'
                        }`}
                    >
                        {isSaving
                            ? 'Menyimpan Penugasan...'
                            : !isAllAssigned
                            ? `Lengkapi PIC (${unassignedStages.length} Tahap)`
                            : 'Simpan Penugasan PIC'}
                    </button>
                </div>
            </form>
        </div>
    );
}

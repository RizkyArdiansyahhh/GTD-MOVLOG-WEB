import React, { useState } from "react";
import { Head } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import CheckpointDetailHeader from "./components/CheckpointDetailHeader";
import CheckpointHorizontalStepper from "./components/CheckpointHorizontalStepper";
import CheckpointSelectedDetail from "./components/CheckpointSelectedDetail";
import PackingListProgressCard from "@/Components/PackingListProgressCard";
import type { CheckpointDetailPageProps } from "./types/MonitoringCheckpoint";
import { useAutoRefresh } from "@/hooks/useAutoRefresh";

/**
 * Halaman detail penuh 1 shipment (Monitoring Checkpoint).
 * Menggunakan Horizontal Stepper + Single-Step Detail dengan accordion armada.
 * Route: GET /monitoring-checkpoint/{assignmentNo}
 */
function fmtSidebarDate(iso: string | null | undefined): string {
    if (!iso) return "—";
    return new Date(iso).toLocaleString("id-ID", {
        day: "numeric",
        month: "short",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    });
}

export default function CheckpointDetail({ shipment, canEditAllocation = false }: CheckpointDetailPageProps) {
    const steps = shipment.steps ?? [];

    // Auto-refresh detail progres dan laporan checkpoint setiap 20 detik
    useAutoRefresh({
        only: ['shipment'],
        intervalMs: 20000,
    });

    const defaultStepId =
        shipment.currentCheckpointId &&
        steps.some((s) => s.checkpointId === shipment.currentCheckpointId)
            ? shipment.currentCheckpointId
            : (steps[0]?.checkpointId ?? 1);

    const [selectedStepId, setSelectedStepId] = useState<number>(defaultStepId);

    const selectedStep = steps.find((s) => s.checkpointId === selectedStepId) ?? steps[0];
    const selectedIndex = steps.findIndex((s) => s.checkpointId === selectedStepId);
    const hasPrev = selectedIndex > 0;
    const hasNext = selectedIndex < steps.length - 1;

    const completedCount = steps.filter((s) => {
        const raw = (s.status ?? "").toLowerCase();
        return raw === "completed" || raw === "selesai";
    }).length;

    const progressPercentage =
        steps.length > 0 ? Math.round((completedCount / steps.length) * 100) : 0;

    const currentStep = steps.find((s) => s.checkpointId === shipment.currentCheckpointId);

    const selectedMovements = selectedStep?.movements ?? [];
    const completedMovementsCount = selectedMovements.filter((m) => {
        const s = (m.status ?? "").toLowerCase();
        return s === "completed" || s === "selesai";
    }).length;
    const stepStatusRaw = (selectedStep?.status ?? "pending").toLowerCase();
    const isStepDone = stepStatusRaw === "completed" || stepStatusRaw === "selesai";
    const isStepActive = stepStatusRaw === "in_progress" || stepStatusRaw === "aktif";
    const stepArmadaPct = isStepDone
        ? 100
        : selectedMovements.length > 0
        ? Math.round((completedMovementsCount / selectedMovements.length) * 100)
        : 0;

    return (
        <DashboardLayout>
            <Head title={`Checkpoint — ${shipment.assignmentNo}`} />

            <div className="space-y-4">
                <CheckpointDetailHeader
                    assignmentNo={shipment.assignmentNo}
                    customerName={shipment.customerName}
                    cargoName={shipment.cargoName}
                    currentCheckpointLabel={currentStep?.title ?? null}
                    completedSteps={completedCount}
                    totalSteps={steps.length}
                    progressPercentage={progressPercentage}
                />

                <CheckpointHorizontalStepper
                    steps={steps}
                    selectedStepId={selectedStepId}
                    onSelectStep={(id) => setSelectedStepId(id)}
                />

                {selectedStep && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,13fr)_minmax(0,7fr)] items-start">
                        {/* Panel Kiri (65%): Laporan-laporan */}
                        <div className="min-w-0">
                            <CheckpointSelectedDetail
                                step={selectedStep}
                                totalSteps={steps.length}
                                onPrevStep={() =>
                                    hasPrev && setSelectedStepId(steps[selectedIndex - 1].checkpointId)
                                }
                                onNextStep={() =>
                                    hasNext && setSelectedStepId(steps[selectedIndex + 1].checkpointId)
                                }
                                hasPrev={hasPrev}
                                hasNext={hasNext}
                            />
                        </div>

                        {/* Panel Kanan (35%): Card Progres & Info PIC */}
                        <aside className="space-y-4 lg:sticky lg:top-6">
                            {/* Card Progres */}
                            <div className="rounded-xl border border-zinc-200/80 bg-white p-4 shadow-2xs space-y-3.5">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400">
                                            Progres Tahap {selectedStep.order}
                                        </p>
                                        <h3 className="mt-0.5 truncate text-xs font-semibold tracking-tight text-zinc-900">
                                            {selectedStep.title}
                                        </h3>
                                    </div>
                                    <span className="shrink-0 text-base font-bold tracking-tight tabular-nums text-[#06283A]">
                                        {stepArmadaPct}%
                                    </span>
                                </div>

                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-zinc-100">
                                    <div
                                        className="h-full rounded-full bg-[#06283A] transition-all duration-500"
                                        style={{ width: `${stepArmadaPct}%` }}
                                    />
                                </div>

                                <div className="grid grid-cols-2 gap-3 border-t border-zinc-100 pt-3">
                                    <div>
                                        <p className="text-[10px] text-zinc-400">Armada Selesai</p>
                                        <p className="mt-0.5 text-[11px] font-semibold tabular-nums text-zinc-900">
                                            {completedMovementsCount} / {selectedMovements.length}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] text-zinc-400">Total Shipment</p>
                                        <p className="mt-0.5 text-[11px] font-semibold tabular-nums text-zinc-900">
                                            {completedCount} / {steps.length} tahap
                                        </p>
                                    </div>
                                </div>
                            </div>

                            {selectedStep.packingListProgress && (
                                <PackingListProgressCard
                                    progress={selectedStep.packingListProgress}
                                    sessionId={shipment.id}
                                    canEditAllocation={canEditAllocation}
                                />
                            )}

                            {/* Card Info PIC */}
                            <div className="rounded-xl border border-zinc-200/80 bg-white p-4 shadow-2xs space-y-3.5">
                                <div className="flex items-center justify-between">
                                    <p className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400">
                                        Penanggung Jawab
                                    </p>
                                    <span className="inline-flex items-center gap-1.5 text-[10.5px] font-medium text-zinc-600">
                                        <span
                                            className={`h-1.5 w-1.5 rounded-full ${
                                                isStepDone
                                                    ? "bg-[#06283A]"
                                                    : isStepActive
                                                    ? "bg-amber-500"
                                                    : "bg-zinc-300"
                                            }`}
                                        />
                                        {isStepDone ? "Selesai" : isStepActive ? "Berlangsung" : "Menunggu"}
                                    </span>
                                </div>

                                {selectedStep.picName ? (
                                    <div className="flex items-center gap-3">
                                        <div className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[#06283A] text-[11px] font-semibold text-white">
                                            {selectedStep.picName.charAt(0).toUpperCase()}
                                        </div>
                                        <div className="min-w-0">
                                            <p className="truncate text-[11.5px] font-semibold text-zinc-900">
                                                {selectedStep.picName}
                                            </p>
                                            <p className="text-[10px] text-zinc-400">
                                                PIC Lapangan · Tahap {selectedStep.order}
                                            </p>
                                        </div>
                                    </div>
                                ) : (
                                    <p className="text-xs italic text-zinc-400">Belum ditugaskan</p>
                                )}

                                <div className="grid grid-cols-2 gap-3 border-t border-zinc-100 pt-3">
                                    <div>
                                        <p className="text-[10px] text-zinc-400">Mulai</p>
                                        <p className="mt-0.5 text-[11px] font-medium text-zinc-700">
                                            {fmtSidebarDate(selectedStep.actualStart)}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-[10px] text-zinc-400">Selesai</p>
                                        <p className="mt-0.5 text-[11px] font-medium text-zinc-700">
                                            {fmtSidebarDate(selectedStep.actualFinish)}
                                        </p>
                                    </div>
                                </div>
                            </div>
                        </aside>
                    </div>
                )}
            </div>
        </DashboardLayout>
    );
}
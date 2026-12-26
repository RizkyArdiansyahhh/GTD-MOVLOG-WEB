import React, { useState } from "react";
import { Head } from "@inertiajs/react";
import DashboardLayout from "@/Layouts/DashboardLayout";
import { Button } from "@/Components/ui/button";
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
    const [showPackingListDetail, setShowPackingListDetail] = useState<boolean>(false);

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
                    <div className="space-y-4">
                        {/* Strip Ringkas 3 Kolom: Progres Tahap · Packing List · PIC */}
                        <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                            {/* 1. Progres Tahap */}
                            <div className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs flex flex-col justify-between gap-2.5">
                                <div className="flex items-start justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="text-[10.5px] font-semibold uppercase tracking-wider text-slate-600">
                                            Progres Tahap {selectedStep.order}
                                        </p>
                                        <p className="mt-0.5 truncate text-xs font-bold text-[#06283A]">
                                            {selectedStep.title}
                                        </p>
                                    </div>
                                    <span className="shrink-0 text-sm font-bold tracking-tight tabular-nums text-[#06283A]">
                                        {stepArmadaPct}%
                                    </span>
                                </div>
                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-slate-200">
                                    <div
                                        className="h-full rounded-full bg-[#06283A] transition-all duration-500"
                                        style={{ width: `${stepArmadaPct}%` }}
                                    />
                                </div>
                                <div className="flex items-center justify-between text-[11px] font-medium text-slate-600">
                                    <span>Armada selesai: <strong className="text-slate-900">{completedMovementsCount}/{selectedMovements.length}</strong></span>
                                    <span>Shipment: <strong className="text-slate-900">{completedCount}/{steps.length}</strong></span>
                                </div>
                            </div>

                            {/* 2. Progres Packing List (ringkas + tombol expand) */}
                            <div className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs flex flex-col justify-between gap-2.5">
                                {selectedStep.packingListProgress ? (
                                    <>
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="text-[10.5px] font-semibold uppercase tracking-wider text-slate-600">
                                                    Progres Packing List
                                                </p>
                                                <p className="mt-0.5 truncate text-xs font-bold text-[#06283A]">
                                                    {selectedStep.packingListProgress.overall.status_badge}
                                                </p>
                                            </div>
                                            <span className="shrink-0 text-sm font-bold tracking-tight tabular-nums text-[#06283A]">
                                                {Math.round(selectedStep.packingListProgress.overall.percentage)}%
                                            </span>
                                        </div>
                                        <div className="h-1.5 w-full overflow-hidden rounded-full bg-slate-200">
                                            <div
                                                className="h-full rounded-full bg-[#06283A] transition-all duration-500"
                                                style={{ width: `${Math.min(selectedStep.packingListProgress.overall.percentage, 100)}%` }}
                                            />
                                        </div>
                                        <div className="flex items-center justify-between text-[11px] font-medium text-slate-600">
                                            <span>
                                                {selectedStep.packingListProgress.items.length} barang
                                                {selectedStep.packingListProgress.warnings.length > 0 && (
                                                    <span className="ml-1.5 text-amber-700 font-semibold">
                                                        · {selectedStep.packingListProgress.warnings.length} peringatan
                                                    </span>
                                                )}
                                            </span>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => setShowPackingListDetail((prev) => !prev)}
                                                className="h-6 px-2 text-[11px] font-semibold text-[#06283A] hover:underline"
                                            >
                                                {showPackingListDetail ? "Tutup Rincian" : "Lihat Rincian"}
                                            </Button>
                                        </div>
                                    </>
                                ) : (
                                    <div className="flex h-full items-center justify-center text-xs text-slate-500">
                                        Tidak ada packing list aktif
                                    </div>
                                )}
                            </div>

                            {/* 3. Penanggung Jawab & Waktu */}
                            <div className="rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs flex flex-col justify-between gap-2.5">
                                <div className="flex items-center justify-between">
                                    <p className="text-[10.5px] font-semibold uppercase tracking-wider text-slate-600">
                                        Penanggung Jawab
                                    </p>
                                    <span className="inline-flex items-center gap-1.5 text-[11px] font-semibold text-slate-700">
                                        <span
                                            className={`h-1.5 w-1.5 rounded-full ${
                                                isStepDone
                                                    ? "bg-[#06283A]"
                                                    : isStepActive
                                                    ? "bg-amber-500"
                                                    : "bg-slate-400"
                                            }`}
                                        />
                                        {isStepDone ? "Selesai" : isStepActive ? "Berlangsung" : "Menunggu"}
                                    </span>
                                </div>
                                {selectedStep.picName ? (
                                    <div className="flex items-center gap-2.5">
                                        <div className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-[#06283A] text-xs font-semibold text-white">
                                            {selectedStep.picName.charAt(0).toUpperCase()}
                                        </div>
                                        <div className="min-w-0">
                                            <p className="truncate text-xs font-bold text-slate-900">
                                                {selectedStep.picName}
                                            </p>
                                            <p className="text-[10.5px] font-medium text-slate-600">
                                                PIC Tahap {selectedStep.order}
                                            </p>
                                        </div>
                                    </div>
                                ) : (
                                    <p className="text-xs italic text-slate-500">Belum ditugaskan</p>
                                )}
                                <div className="flex items-center justify-between text-[11px] font-medium text-slate-600">
                                    <span>Mulai: <strong className="text-slate-800">{fmtSidebarDate(selectedStep.actualStart)}</strong></span>
                                    <span>Selesai: <strong className="text-slate-800">{fmtSidebarDate(selectedStep.actualFinish)}</strong></span>
                                </div>
                            </div>
                        </div>

                        {/* Rincian Packing List (opsional saat diklik Lihat Rincian) */}
                        {showPackingListDetail && selectedStep.packingListProgress && (
                            <PackingListProgressCard
                                progress={selectedStep.packingListProgress}
                                sessionId={shipment.id}
                                canEditAllocation={canEditAllocation}
                            />
                        )}

                        {/* Master–Detail Penuh: Kiri = Daftar, Kanan = Detail Laporan */}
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
                )}
            </div>
        </DashboardLayout>
    );
}
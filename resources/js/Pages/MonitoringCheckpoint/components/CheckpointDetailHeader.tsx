import React from "react";
import { router } from "@inertiajs/react";
import { ArrowLeft } from "lucide-react";

interface CheckpointDetailHeaderProps {
    assignmentNo: string;
    customerName: string;
    currentCheckpointLabel: string | null;
    cargoName?: string;
    completedSteps?: number;
    totalSteps?: number;
    progressPercentage?: number;
}

/**
 * Header halaman CheckpointDetail — clean, minimal, luxury.
 * Tidak ada icon berlebihan. Hanya teks & progress bar.
 */
export default function CheckpointDetailHeader({
    assignmentNo,
    customerName,
    cargoName,
    completedSteps = 0,
    totalSteps = 4,
    progressPercentage = 0,
}: CheckpointDetailHeaderProps) {
    return (
        <div className="space-y-2.5">
            {/* Back button */}
            <button
                type="button"
                onClick={() => router.visit("/monitoring-checkpoint")}
                className="group inline-flex items-center gap-1.5 text-xs font-medium text-zinc-500 transition hover:text-zinc-900 cursor-pointer"
            >
                <ArrowLeft className="h-3.5 w-3.5 transition-transform group-hover:-translate-x-0.5" />
                Kembali ke Monitoring
            </button>

            {/* Compact header card */}
            <div className="rounded-xl border border-zinc-200/80 bg-white px-4 py-3.5 shadow-2xs">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    {/* Left */}
                    <div className="min-w-0">
                        <p className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400">
                            Nomor Penugasan
                        </p>
                        <h1 className="mt-0.5 text-sm font-bold tracking-tight text-zinc-900">
                            {assignmentNo}
                        </h1>
                        <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[11px] text-zinc-500">
                            <span className="font-medium text-zinc-700">{customerName}</span>
                            {cargoName && (
                                <>
                                    <span className="text-zinc-300">·</span>
                                    <span>{cargoName}</span>
                                </>
                            )}
                        </div>
                    </div>

                    {/* Right: progress */}
                    <div className="flex items-center gap-4 border-t border-zinc-100 pt-3 sm:border-t-0 sm:pt-0">
                        <div className="flex flex-col gap-1.5">
                            <div className="flex items-center justify-between gap-4">
                                <span className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400">
                                    Progres
                                </span>
                                <span className="text-[11px] font-semibold tabular-nums text-zinc-900">
                                    {completedSteps}/{totalSteps} Tahap
                                </span>
                            </div>
                            <div className="h-1.5 w-36 overflow-hidden rounded-full bg-zinc-100">
                                <div
                                    className="h-full rounded-full transition-all duration-500"
                                    style={{
                                        width: `${progressPercentage}%`,
                                        backgroundColor:
                                            progressPercentage >= 100 ? "#06283A" : "#B7791F",
                                    }}
                                />
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
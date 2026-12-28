import React from "react";
import { router } from "@inertiajs/react";
import { ArrowLeft } from "lucide-react";
import { Button } from "@/Components/ui/button";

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
}: CheckpointDetailHeaderProps) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-2.5">
            {/* Back button */}
            <Button
                variant="ghost"
                size="sm"
                onClick={() => router.visit("/monitoring-checkpoint")}
                className="group text-slate-600 hover:text-[#06283A]"
            >
                <ArrowLeft className="transition-transform group-hover:-translate-x-0.5" />
                Kembali ke Monitoring
            </Button>

            {/* Ultra-compact session number card */}
            <div className="inline-flex items-center gap-2 rounded-lg border border-slate-200 bg-white px-3.5 py-1.5 shadow-2xs">
                <span className="text-[11px] font-medium text-slate-500">
                    No. Sesi
                </span>
                <span className="text-slate-300">·</span>
                <h1 className="text-xs font-bold tracking-tight text-[#06283A]">
                    {assignmentNo}
                </h1>
            </div>
        </div>
    );
}
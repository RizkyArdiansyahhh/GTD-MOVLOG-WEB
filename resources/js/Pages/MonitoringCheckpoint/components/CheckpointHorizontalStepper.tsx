import React from "react";
import { Check } from "lucide-react";
import type { CheckpointStepView } from "../types/MonitoringCheckpoint";

interface CheckpointHorizontalStepperProps {
    steps: CheckpointStepView[];
    selectedStepId: number;
    onSelectStep: (checkpointId: number) => void;
}

/**
 * Stepper horizontal minimalis, ramping, dan luxury.
 * Sesuai referensi gambar: bulatan simpel, garis presisi, warna brand GTD Dark Navy & Gold.
 */
export default function CheckpointHorizontalStepper({
    steps,
    selectedStepId,
    onSelectStep,
}: CheckpointHorizontalStepperProps) {
    return (
        <div className="rounded-xl border border-zinc-200/80 bg-white px-4 py-3.5 shadow-2xs">
            <div className="relative mx-auto max-w-3xl">
                {/* Stepper Track */}
                <div className="flex items-center justify-between">
                    {steps.map((step, index) => {
                        const rawStatus = (step.status ?? "pending").toLowerCase();
                        const isCompleted = rawStatus === "completed" || rawStatus === "selesai";
                        const isInProgress = rawStatus === "in_progress" || rawStatus === "aktif";
                        const isSelected = step.checkpointId === selectedStepId;
                        const isLast = index === steps.length - 1;

                        // Cek apakah step berikutnya juga completed untuk warna garis penghubung
                        const nextStep = steps[index + 1];
                        const nextRawStatus = (nextStep?.status ?? "pending").toLowerCase();
                        const nextIsCompleted = nextRawStatus === "completed" || nextRawStatus === "selesai";
                        const isLineActive = isCompleted && (nextIsCompleted || nextRawStatus === "in_progress");

                        return (
                            <React.Fragment key={step.checkpointId}>
                                {/* Node Circle & Label */}
                                <button
                                    type="button"
                                    onClick={() => onSelectStep(step.checkpointId)}
                                    className="group relative z-10 flex flex-col items-center focus:outline-hidden cursor-pointer"
                                >
                                    {/* Circle Button */}
                                    <div
                                        className={`flex h-7 w-7 items-center justify-center rounded-full transition-all duration-200 ${
                                            isSelected
                                                ? "ring-2 ring-[#06283A]/20 scale-105"
                                                : "group-hover:scale-105"
                                        } ${
                                            isCompleted
                                                ? "bg-[#06283A] text-white"
                                                : isInProgress
                                                ? "border border-[#B7791F] bg-amber-50 text-[#B7791F] font-semibold"
                                                : "border border-zinc-300 bg-white text-zinc-400 font-medium"
                                        }`}
                                    >
                                        {isCompleted ? (
                                            <Check className="h-3.5 w-3.5 stroke-[2.5]" />
                                        ) : (
                                            <span className="text-[11px] tabular-nums">
                                                {step.order}
                                            </span>
                                        )}
                                    </div>

                                    {/* Label Bawah */}
                                    <div className="mt-1.5 text-center">
                                        <span
                                            className={`text-[9.5px] uppercase tracking-wider block transition-colors ${
                                                isSelected
                                                    ? "font-semibold text-zinc-900"
                                                    : "font-medium text-zinc-400 group-hover:text-zinc-600"
                                            }`}
                                        >
                                            Tahap {step.order}
                                        </span>
                                        <span
                                            className={`text-[11px] block transition-colors ${
                                                isSelected
                                                    ? "font-semibold text-[#06283A]"
                                                    : isCompleted
                                                    ? "font-medium text-zinc-700 group-hover:text-zinc-900"
                                                    : "font-normal text-zinc-500 group-hover:text-zinc-700"
                                            }`}
                                        >
                                            {step.title}
                                        </span>
                                    </div>
                                </button>

                                {/* Connecting Line */}
                                {!isLast && (
                                    <div className="relative flex-1 mx-2 sm:mx-3 -mt-5">
                                        <div className="h-px w-full bg-zinc-200">
                                            <div
                                                className={`h-full transition-all duration-300 ${
                                                    isLineActive
                                                        ? "bg-[#06283A] w-full"
                                                        : isCompleted
                                                        ? "bg-[#06283A] w-1/2"
                                                        : "w-0"
                                                }`}
                                            />
                                        </div>
                                    </div>
                                )}
                            </React.Fragment>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}

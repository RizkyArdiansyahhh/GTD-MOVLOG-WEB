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
        <div className="rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div className="mx-auto flex max-w-3xl items-center justify-between">
                {steps.map((step, index) => {
                    const rawStatus = (step.status ?? "pending").toLowerCase();
                    const isCompleted = rawStatus === "completed" || rawStatus === "selesai";
                    const isInProgress = rawStatus === "in_progress" || rawStatus === "aktif";
                    const isSelected = step.checkpointId === selectedStepId;
                    const isLast = index === steps.length - 1;

                    const nextStep = steps[index + 1];
                    const nextRawStatus = (nextStep?.status ?? "pending").toLowerCase();
                    const nextIsCompleted = nextRawStatus === "completed" || nextRawStatus === "selesai";
                    const isLineActive = isCompleted && (nextIsCompleted || nextRawStatus === "in_progress");

                    return (
                        <React.Fragment key={step.checkpointId}>
                            {/* Node Circle & Single Label */}
                            <button
                                type="button"
                                onClick={() => onSelectStep(step.checkpointId)}
                                className="group relative z-10 flex flex-col items-center focus:outline-hidden cursor-pointer"
                            >
                                <div
                                    className={`flex h-7 w-7 items-center justify-center rounded-full text-xs font-bold transition-all duration-200 ${
                                        isSelected
                                            ? "ring-2 ring-[#06283A]/20 scale-105"
                                            : "group-hover:scale-105"
                                    } ${
                                        isCompleted
                                            ? "bg-[#06283A] text-white"
                                            : isInProgress
                                            ? "border-2 border-[#B7791F] bg-amber-50 text-[#B7791F]"
                                            : isSelected
                                            ? "border-2 border-[#06283A] bg-white text-[#06283A]"
                                            : "border border-slate-300 bg-white text-slate-600 group-hover:border-slate-400"
                                    }`}
                                >
                                    {isCompleted ? (
                                        <Check className="h-3.5 w-3.5 stroke-[2.5]" />
                                    ) : (
                                        <span className="tabular-nums">{step.order}</span>
                                    )}
                                </div>

                                <span
                                    className={`mt-1 text-xs whitespace-nowrap transition-colors ${
                                        isSelected
                                            ? "font-semibold text-[#06283A]"
                                            : isCompleted || isInProgress
                                            ? "font-medium text-slate-800 group-hover:text-[#06283A]"
                                            : "font-medium text-slate-600 group-hover:text-slate-800"
                                    }`}
                                >
                                    {step.title}
                                </span>
                            </button>

                            {/* Connecting Line */}
                            {!isLast && (
                                <div className="relative mx-2 flex-1 -mt-4 sm:mx-3">
                                    <div className="h-[1.5px] w-full overflow-hidden rounded-full bg-slate-200">
                                        <div
                                            className={`h-full transition-all duration-300 ${
                                                isLineActive
                                                    ? "w-full bg-[#06283A]"
                                                    : isCompleted
                                                    ? "w-1/2 bg-[#06283A]"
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
    );
}

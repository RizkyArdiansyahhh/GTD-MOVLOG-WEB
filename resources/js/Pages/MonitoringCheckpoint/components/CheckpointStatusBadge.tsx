import { Check, Loader } from 'lucide-react';
import { FALLBACK_CHECKPOINT_LABEL } from '../constants/checkpointSteps';

interface CheckpointStatusBadgeProps {
    label: string | null;
    isCompleted?: boolean;
}

export default function CheckpointStatusBadge({
    label,
    isCompleted = false,
}: CheckpointStatusBadgeProps) {
    const isNotStarted = !label;
    const displayLabel = label ?? FALLBACK_CHECKPOINT_LABEL;

    return (
        <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200 whitespace-nowrap">
            {isCompleted ? (
                <span className="w-3 h-3 rounded-full bg-emerald-500 text-white inline-flex items-center justify-center shrink-0">
                    <Check size={8} strokeWidth={3.5} />
                </span>
            ) : isNotStarted ? (
                <span className="w-1.5 h-1.5 rounded-full bg-zinc-300 shrink-0" />
            ) : (
                <Loader size={11} className="text-zinc-500 shrink-0" strokeWidth={2} />
            )}
            {displayLabel}
        </span>
    );
}

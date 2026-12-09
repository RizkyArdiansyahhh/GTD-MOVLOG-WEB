import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    AlertTriangle,
    Edit3,
    Lock,
    Ship,
    Truck,
    X,
} from 'lucide-react';

export interface PackingListProgressOverall {
    calculation_mode: 'empty' | 'single_unit' | 'mixed_unit_average' | string;
    total_quantity: number | null;
    done_quantity: number | null;
    remaining_quantity: number | null;
    unit: string | null;
    percentage: number;
    is_over_100: boolean;
    is_within_tolerance: boolean;
    status_badge: string;
}

export interface PackingListProgressItemRow {
    id: string;
    line_no: number;
    item_name: string;
    measure_type: 'COUNT' | 'BULK' | string;
    unit: string;
    is_active: boolean;
    total_quantity: number;
    done_quantity: number;
    remaining_quantity: number;
    percentage: number;
    is_over_100: boolean;
    is_within_tolerance: boolean;
    status_badge: string;
    exceeds_previous_step: boolean;
    previous_step_done: number | null;
}

export interface PackingListMovementProgressRow {
    id: string;
    movement_name: string;
    movement_type: string;
    status: string;
    parent_movement_id: string | null;
    parent_movement_name: string | null;
    allocated_quantity: number | null;
    allocated_unit: string | null;
    reported_quantity: number;
    unit: string;
    progress_percent: number | null;
    parent_allocated_quantity: number | null;
    parent_trucks_reported_quantity: number | null;
    parent_progress_percent: number | null;
    allocation_locked: boolean;
}

export interface PackingListProgressWarning {
    code: string;
    packing_list_item_id?: string;
    item_name?: string;
    message: string;
}

export interface PackingListProgressData {
    session_id: string;
    checkpoint_id: string;
    checkpoint_sequence: number;
    stage_label: string;
    action_key: string | null;
    field_key: string | null;
    cargo_type: 'COUNT' | 'BULK' | string;
    tolerance_percent: number;
    overall: PackingListProgressOverall;
    items: PackingListProgressItemRow[];
    movements: PackingListMovementProgressRow[];
    warnings: PackingListProgressWarning[];
}

interface PackingListProgressCardProps {
    progress: PackingListProgressData | null | undefined;
    sessionId?: string;
    canEditAllocation?: boolean;
    className?: string;
}

function formatQty(val: number | null | undefined, measureType?: string): string {
    if (val === null || val === undefined || Number.isNaN(val)) return '—';
    const isInt = measureType === 'COUNT' || Math.abs(val - Math.round(val)) < 0.0005;
    return val.toLocaleString('id-ID', {
        minimumFractionDigits: isInt ? 0 : 2,
        maximumFractionDigits: isInt ? 0 : 3,
    });
}

function formatPct(val: number | null | undefined): string {
    if (val === null || val === undefined || Number.isNaN(val)) return '—';
    return `${val.toLocaleString('id-ID', {
        minimumFractionDigits: 0,
        maximumFractionDigits: 2,
    })}%`;
}

export default function PackingListProgressCard({
    progress,
    sessionId,
    canEditAllocation = false,
    className = '',
}: PackingListProgressCardProps) {
    const [editingMovementId, setEditingMovementId] = useState<string | null>(null);
    const [draftAllocQty, setDraftAllocQty] = useState<string>('');
    const [draftAllocUnit, setDraftAllocUnit] = useState<string>('');
    const [savingAlloc, setSavingAlloc] = useState(false);

    if (!progress) {
        return null;
    }

    const { overall, items, movements, warnings } = progress;
    const clampedBarWidth = Math.max(0, Math.min(overall.percentage ?? 0, 100));

    const startAllocationEdit = (m: PackingListMovementProgressRow) => {
        setEditingMovementId(m.id);
        setDraftAllocQty(m.allocated_quantity !== null ? String(m.allocated_quantity) : '');
        setDraftAllocUnit(m.allocated_unit || m.unit || '');
    };

    const submitAllocationEdit = (movementId: string) => {
        const targetSessionId = sessionId || progress.session_id;
        if (!targetSessionId) return;

        const trimmed = draftAllocQty.trim();
        const parsedQty = trimmed === '' ? null : Number(trimmed.replace(',', '.'));
        if (parsedQty !== null && (Number.isNaN(parsedQty) || parsedQty < 0)) {
            return;
        }

        setSavingAlloc(true);
        router.patch(
            `/sesi-pekerja/${targetSessionId}/movements/${movementId}/allocation`,
            {
                allocated_quantity: parsedQty,
                allocated_unit: draftAllocUnit.trim() || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setEditingMovementId(null);
                },
                onFinish: () => setSavingAlloc(false),
            }
        );
    };

    return (
        <div
            className={`bg-white rounded-xl border border-zinc-200/80 shadow-2xs overflow-hidden ${className}`}
        >
            {/* Header */}
            <div className="px-4 py-3.5 space-y-3">
                <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        <div className="flex items-center gap-1.5 flex-wrap">
                            <span className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400">
                                Packing List · Tahap {progress.checkpoint_sequence}
                            </span>
                            <span className="text-zinc-300">·</span>
                            <span className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-500">
                                {progress.cargo_type === 'BULK' ? 'Bulk' : 'Unit'}
                            </span>
                        </div>
                        <h3 className="mt-0.5 text-xs font-semibold text-zinc-900 truncate">
                            {progress.stage_label}
                        </h3>
                    </div>

                    <div className="flex items-center gap-2 shrink-0">
                        <span className="inline-flex items-center gap-1.5 whitespace-nowrap text-[10.5px] font-medium text-zinc-500">
                            <span
                                className={`h-1.5 w-1.5 rounded-full ${
                                    overall.is_within_tolerance || overall.percentage >= 100
                                        ? 'bg-[#06283A]'
                                        : overall.percentage > 0
                                        ? 'bg-zinc-500'
                                        : 'bg-zinc-300'
                                }`}
                            />
                            {overall.is_over_100
                                ? 'Melebihi Target'
                                : overall.is_within_tolerance
                                ? 'Selesai'
                                : overall.status_badge}
                        </span>
                        <span className="text-base font-bold tracking-tight text-zinc-900 tabular-nums">
                            {formatPct(overall.percentage)}
                        </span>
                    </div>
                </div>

                {/* Progress Bar */}
                <div>
                    <div className="w-full h-1.5 rounded-full bg-zinc-100 overflow-hidden">
                        <div
                            className="h-full rounded-full bg-[#06283A] transition-all duration-300"
                            style={{ width: `${clampedBarWidth}%` }}
                        />
                    </div>
                    {overall.calculation_mode === 'single_unit' && overall.unit && (
                        <div className="mt-2 flex items-center justify-between text-[10.5px] text-zinc-500">
                            <span>
                                Terlapor{' '}
                                <strong className="font-semibold text-zinc-900 tabular-nums">
                                    {formatQty(overall.done_quantity, progress.cargo_type)}{' '}
                                    {overall.unit}
                                </strong>
                            </span>
                            <span>
                                Target{' '}
                                <strong className="font-semibold text-zinc-900 tabular-nums">
                                    {formatQty(overall.total_quantity, progress.cargo_type)}{' '}
                                    {overall.unit}
                                </strong>
                            </span>
                        </div>
                    )}
                </div>
            </div>

            {/* Non-blocking Warnings */}
            {warnings && warnings.length > 0 && (
                <div className="px-4 py-2.5 bg-zinc-50 border-t border-zinc-200/80 space-y-1">
                    {warnings.map((w, idx) => (
                        <div
                            key={`${w.code}-${idx}`}
                            className="flex items-start gap-2 text-[11px] text-zinc-700"
                        >
                            <AlertTriangle
                                size={12}
                                className="text-zinc-500 shrink-0 mt-0.5"
                            />
                            <span>{w.message}</span>
                        </div>
                    ))}
                </div>
            )}

            {/* Packing List Items Minimalist Table */}
            <div className="px-4 py-3 border-t border-zinc-100">
                <p className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400 mb-2">
                    Rincian Barang ({items.length})
                </p>

                {items.length === 0 ? (
                    <p className="text-[11px] text-zinc-400 italic">
                        Belum ada item packing list terstruktur untuk sesi ini.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left border-collapse">
                            <thead>
                                <tr className="border-b border-zinc-200/70 text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400">
                                    <th className="py-1.5 pr-2">Barang</th>
                                    <th className="py-1.5 px-2 text-right">Terlapor</th>
                                    <th className="py-1.5 px-2 text-right">Target</th>
                                    <th className="py-1.5 pl-2 text-right">Progres</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-zinc-100 text-[11px]">
                                {items.map((item) => (
                                    <tr key={item.id}>
                                        <td className="py-2 pr-2">
                                            <div className="font-medium text-zinc-900">
                                                {item.item_name}
                                            </div>
                                            <div className="text-[9.5px] text-zinc-400 mt-0.5">
                                                {item.measure_type} · {item.unit}
                                                {!item.is_active ? ' · Nonaktif' : ''}
                                            </div>
                                        </td>
                                        <td className="py-2 px-2 text-right tabular-nums font-medium text-zinc-900 whitespace-nowrap">
                                            {formatQty(item.done_quantity, item.measure_type)}{' '}
                                            <span className="font-normal text-zinc-400">
                                                {item.unit}
                                            </span>
                                        </td>
                                        <td className="py-2 px-2 text-right tabular-nums text-zinc-600 whitespace-nowrap">
                                            {formatQty(item.total_quantity, item.measure_type)}{' '}
                                            <span className="text-zinc-400">{item.unit}</span>
                                        </td>
                                        <td className="py-2 pl-2 text-right tabular-nums font-semibold text-zinc-900 whitespace-nowrap">
                                            {formatPct(item.percentage)}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {/* Per-Armada Minimalist Table */}
            {movements && movements.length > 0 && (
                <div className="px-4 py-3 border-t border-zinc-100">
                    <p className="text-[9.5px] font-semibold uppercase tracking-wider text-zinc-400 mb-2">
                        Progres Per Armada ({movements.length})
                    </p>
                    <div className="divide-y divide-zinc-100">
                        {movements.map((mov) => {
                            const isTruck =
                                progress.checkpoint_sequence >= 3 ||
                                mov.movement_type === 'hauling';
                            const isEditing = editingMovementId === mov.id;
                            const isCancelled = mov.status.toLowerCase() === 'cancelled';

                            return (
                                <div key={mov.id} className="py-2 first:pt-0 last:pb-0">
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="flex items-center gap-2 min-w-0">
                                            <div className="w-6 h-6 rounded-md bg-zinc-100 text-zinc-700 flex items-center justify-center shrink-0">
                                                {isTruck ? <Truck size={12} /> : <Ship size={12} />}
                                            </div>
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-1.5 flex-wrap">
                                                    <span className="text-[11px] font-medium text-zinc-900 truncate">
                                                        {mov.movement_name}
                                                    </span>
                                                    {isCancelled && (
                                                        <span className="text-[9.5px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-500 font-medium">
                                                            Dibatalkan
                                                        </span>
                                                    )}
                                                    {!isTruck && mov.allocation_locked && (
                                                        <span
                                                            title="Alokasi terkunci untuk pekerja karena sudah ada laporan/log"
                                                            className="inline-flex items-center gap-0.5 text-[9.5px] px-1.5 py-0.5 rounded bg-zinc-100 text-zinc-500"
                                                        >
                                                            <Lock size={9} />
                                                            Terkunci
                                                        </span>
                                                    )}
                                                </div>
                                                {isTruck && mov.parent_movement_name && (
                                                    <p className="text-[9.5px] text-zinc-400 truncate">
                                                        Induk: {mov.parent_movement_name}
                                                    </p>
                                                )}
                                            </div>
                                        </div>

                                        <div className="flex items-center gap-2.5 shrink-0">
                                            <div className="text-right">
                                                {isTruck ? (
                                                    <>
                                                        <div className="text-[11px] font-semibold text-zinc-900 tabular-nums">
                                                            {formatQty(
                                                                mov.reported_quantity,
                                                                progress.cargo_type
                                                            )}{' '}
                                                            {mov.unit}
                                                        </div>
                                                        {mov.parent_allocated_quantity !== null && (
                                                            <div className="text-[9.5px] text-zinc-400 tabular-nums">
                                                                Target induk{' '}
                                                                {formatQty(
                                                                    mov.parent_allocated_quantity,
                                                                    progress.cargo_type
                                                                )}{' '}
                                                                {mov.unit} · {formatPct(mov.parent_progress_percent)}
                                                            </div>
                                                        )}
                                                    </>
                                                ) : mov.allocated_quantity !== null ? (
                                                    <>
                                                        <div className="text-[11px] font-semibold text-zinc-900 tabular-nums">
                                                            {formatQty(
                                                                mov.reported_quantity,
                                                                progress.cargo_type
                                                            )}{' '}
                                                            {mov.unit}
                                                            <span className="font-normal text-zinc-400">
                                                                {' '}
                                                                · Target{' '}
                                                                {formatQty(
                                                                    mov.allocated_quantity,
                                                                    progress.cargo_type
                                                                )}
                                                            </span>
                                                        </div>
                                                        <div className="text-[9.5px] text-zinc-400 tabular-nums">
                                                            {formatPct(mov.progress_percent)}
                                                        </div>
                                                    </>
                                                ) : (
                                                    <>
                                                        <div className="text-[11px] font-semibold text-zinc-900 tabular-nums">
                                                            {formatQty(
                                                                mov.reported_quantity,
                                                                progress.cargo_type
                                                            )}{' '}
                                                            {mov.unit}
                                                        </div>
                                                        <div className="text-[9.5px] text-zinc-400">
                                                            Tanpa target
                                                        </div>
                                                    </>
                                                )}
                                            </div>

                                            {canEditAllocation && !isTruck && !isCancelled && !isEditing && (
                                                <button
                                                    type="button"
                                                    onClick={() => startAllocationEdit(mov)}
                                                    className="inline-flex items-center gap-1 px-2 py-1 rounded-md border border-zinc-200 bg-white hover:bg-zinc-50 text-[11px] font-medium text-zinc-700 cursor-pointer shrink-0"
                                                >
                                                    <Edit3 size={10} />
                                                    Alokasi
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {/* Inline Allocation Editor (Admin / Supervisor only) */}
                                    {isEditing && (
                                        <div className="mt-2 pt-2 border-t border-zinc-100 flex flex-col sm:flex-row items-stretch sm:items-center gap-1.5">
                                            <div className="flex-1 flex items-center gap-1.5">
                                                <input
                                                    type="number"
                                                    step="any"
                                                    min="0"
                                                    value={draftAllocQty}
                                                    onChange={(e) => setDraftAllocQty(e.target.value)}
                                                    placeholder="Kosongkan untuk tanpa alokasi"
                                                    className="w-full h-7 rounded-md border border-zinc-200 px-2 text-xs text-zinc-900 focus:outline-none focus:border-[#06283A]"
                                                />
                                                <input
                                                    type="text"
                                                    value={draftAllocUnit}
                                                    onChange={(e) => setDraftAllocUnit(e.target.value)}
                                                    placeholder="Satuan"
                                                    className="w-20 h-7 rounded-md border border-zinc-200 px-2 text-xs text-zinc-900 focus:outline-none focus:border-[#06283A]"
                                                />
                                            </div>
                                            <div className="flex items-center gap-1">
                                                <button
                                                    type="button"
                                                    onClick={() => setEditingMovementId(null)}
                                                    className="h-7 px-2 rounded-md border border-zinc-200 bg-white text-xs text-zinc-600 hover:bg-zinc-50 cursor-pointer"
                                                >
                                                    <X size={12} />
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={savingAlloc}
                                                    onClick={() => submitAllocationEdit(mov.id)}
                                                    className="h-7 px-2.5 rounded-md bg-[#06283A] text-white text-[11px] font-medium hover:bg-[#0b3b55] disabled:opacity-50 cursor-pointer"
                                                >
                                                    {savingAlloc ? 'Menyimpan...' : 'Simpan'}
                                                </button>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}
        </div>
    );
}

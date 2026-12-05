import React, { useState } from 'react';
import { router } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Edit3,
    Lock,
    Package,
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
            className={`bg-white rounded-2xl border border-slate-200/80 shadow-2xs overflow-hidden ${className}`}
        >
            {/* Header */}
            <div className="px-5 py-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="flex items-start gap-3">
                    <div className="w-9 h-9 rounded-xl bg-slate-100 text-[#06283A] flex items-center justify-center shrink-0">
                        <Package size={18} />
                    </div>
                    <div>
                        <div className="flex items-center gap-2 flex-wrap">
                            <h3 className="text-sm font-semibold text-[#06283A]">
                                Progress Packing List &mdash; Tahap {progress.checkpoint_sequence}
                            </h3>
                            <span className="inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-semibold uppercase tracking-wide bg-slate-100 text-slate-600">
                                {progress.cargo_type === 'BULK' ? 'BULK (Curah)' : 'COUNT (Unit)'}
                            </span>
                        </div>
                        <p className="text-xs text-slate-500 mt-0.5">
                            {progress.stage_label}
                            {overall.calculation_mode === 'mixed_unit_average' && (
                                <span className="text-slate-400">
                                    {' '}
                                    &bull; Rata-rata per barang (satuan campur)
                                </span>
                            )}
                        </p>
                    </div>
                </div>

                {/* Overall percentage & badge */}
                <div className="flex items-center gap-2.5 self-start sm:self-center">
                    {overall.is_over_100 ? (
                        <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-amber-50 text-amber-800 border border-amber-200">
                            <AlertTriangle size={12} />
                            Melebihi 100%
                        </span>
                    ) : overall.is_within_tolerance ? (
                        <span className="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                            <CheckCircle2 size={12} />
                            Selesai (dalam toleransi)
                        </span>
                    ) : (
                        <span className="inline-flex items-center px-2.5 py-1 rounded-full text-[11px] font-medium bg-slate-100 text-slate-600">
                            {overall.status_badge}
                        </span>
                    )}
                    <span className="text-xl font-bold tracking-tight text-[#06283A] tabular-nums">
                        {formatPct(overall.percentage)}
                    </span>
                </div>
            </div>

            {/* Overall Progress Bar */}
            <div className="px-5 pt-3.5 pb-4 bg-slate-50/50 border-b border-slate-100">
                <div className="w-full h-2.5 rounded-full bg-slate-200/80 overflow-hidden">
                    <div
                        className={`h-full rounded-full transition-all duration-300 ${
                            overall.is_over_100
                                ? 'bg-amber-500'
                                : overall.is_within_tolerance
                                ? 'bg-emerald-600'
                                : 'bg-[#06283A]'
                        }`}
                        style={{ width: `${clampedBarWidth}%` }}
                    />
                </div>
                {overall.calculation_mode === 'single_unit' && overall.unit && (
                    <div className="mt-2 flex items-center justify-between text-[11px] text-slate-500">
                        <span>
                            Sudah di tahap ini:{' '}
                            <strong className="text-[#06283A]">
                                {formatQty(overall.done_quantity, progress.cargo_type)}{' '}
                                {overall.unit}
                            </strong>
                        </span>
                        <span>
                            Sisa:{' '}
                            <strong className="text-slate-700">
                                {formatQty(overall.remaining_quantity, progress.cargo_type)}{' '}
                                {overall.unit}
                            </strong>{' '}
                            / Total{' '}
                            <strong className="text-slate-700">
                                {formatQty(overall.total_quantity, progress.cargo_type)}{' '}
                                {overall.unit}
                            </strong>
                        </span>
                    </div>
                )}
            </div>

            {/* Non-blocking Warnings */}
            {warnings && warnings.length > 0 && (
                <div className="px-5 py-3 bg-amber-50/70 border-b border-amber-200/70 space-y-1.5">
                    {warnings.map((w, idx) => (
                        <div
                            key={`${w.code}-${idx}`}
                            className="flex items-start gap-2 text-xs text-amber-900"
                        >
                            <AlertTriangle
                                size={14}
                                className="text-amber-600 shrink-0 mt-0.5"
                            />
                            <span>{w.message}</span>
                        </div>
                    ))}
                </div>
            )}

            {/* Packing List Items Table */}
            <div className="px-5 py-4">
                <p className="text-[10px] font-bold uppercase tracking-widest text-slate-400 mb-2.5">
                    Rincian Barang Packing List ({items.length})
                </p>

                {items.length === 0 ? (
                    <p className="text-xs text-slate-400 italic py-2">
                        Belum ada item packing list terstruktur untuk sesi ini.
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-left border-collapse">
                            <thead>
                                <tr className="border-b border-slate-100 text-[11px] font-semibold text-slate-500">
                                    <th className="py-2 pr-3">Barang</th>
                                    <th className="py-2 px-3 text-right">Total</th>
                                    <th className="py-2 px-3 text-right">Tahap Ini</th>
                                    <th className="py-2 px-3 text-right">Sisa</th>
                                    <th className="py-2 pl-3 text-right">Progres</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 text-xs">
                                {items.map((item) => (
                                    <tr key={item.id} className="hover:bg-slate-50/60">
                                        <td className="py-2.5 pr-3">
                                            <div className="font-medium text-[#06283A]">
                                                {item.item_name}
                                            </div>
                                            <div className="flex items-center gap-1.5 mt-0.5 flex-wrap">
                                                <span className="text-[10px] text-slate-400">
                                                    {item.measure_type} &bull; {item.unit}
                                                </span>
                                                {!item.is_active && (
                                                    <span className="text-[10px] px-1.5 py-0.2 rounded bg-slate-100 text-slate-500">
                                                        Nonaktif
                                                    </span>
                                                )}
                                                {item.exceeds_previous_step && (
                                                    <span className="text-[10px] px-1.5 py-0.2 rounded bg-amber-100 text-amber-800 font-medium">
                                                        Melebihi Tahap{' '}
                                                        {progress.checkpoint_sequence - 1}
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                        <td className="py-2.5 px-3 text-right tabular-nums text-slate-600">
                                            {formatQty(item.total_quantity, item.measure_type)}{' '}
                                            <span className="text-slate-400">{item.unit}</span>
                                        </td>
                                        <td className="py-2.5 px-3 text-right tabular-nums font-semibold text-[#06283A]">
                                            {formatQty(item.done_quantity, item.measure_type)}{' '}
                                            <span className="font-normal text-slate-400">
                                                {item.unit}
                                            </span>
                                        </td>
                                        <td className="py-2.5 px-3 text-right tabular-nums text-slate-600">
                                            {formatQty(item.remaining_quantity, item.measure_type)}{' '}
                                            <span className="text-slate-400">{item.unit}</span>
                                        </td>
                                        <td className="py-2.5 pl-3 text-right">
                                            <div className="inline-flex flex-col items-end gap-0.5">
                                                <span
                                                    className={`font-semibold tabular-nums ${
                                                        item.is_over_100
                                                            ? 'text-amber-700'
                                                            : item.is_within_tolerance
                                                            ? 'text-emerald-700'
                                                            : 'text-[#06283A]'
                                                    }`}
                                                >
                                                    {formatPct(item.percentage)}
                                                </span>
                                                {item.is_within_tolerance && (
                                                    <span className="text-[10px] text-emerald-600">
                                                        Selesai (toleransi)
                                                    </span>
                                                )}
                                                {item.is_over_100 && (
                                                    <span className="text-[10px] text-amber-700">
                                                        &gt; 100%
                                                    </span>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {/* Per-Armada Progress Breakdown */}
            {movements && movements.length > 0 && (
                <div className="px-5 py-4 border-t border-slate-100 bg-slate-50/40">
                    <p className="text-[10px] font-bold uppercase tracking-widest text-slate-400 mb-2.5">
                        Progres Per Armada ({movements.length})
                    </p>
                    <div className="space-y-2">
                        {movements.map((mov) => {
                            const isTruck =
                                progress.checkpoint_sequence >= 3 ||
                                mov.movement_type === 'hauling';
                            const isEditing = editingMovementId === mov.id;
                            const isCancelled = mov.status.toLowerCase() === 'cancelled';

                            return (
                                <div
                                    key={mov.id}
                                    className="rounded-xl border border-slate-200/80 bg-white px-3.5 py-2.5"
                                >
                                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <div className="w-7 h-7 rounded-lg bg-slate-100 text-[#06283A] flex items-center justify-center shrink-0">
                                                {isTruck ? <Truck size={14} /> : <Ship size={14} />}
                                            </div>
                                            <div className="min-w-0">
                                                <div className="flex items-center gap-1.5 flex-wrap">
                                                    <span className="text-xs font-semibold text-[#06283A] truncate">
                                                        {mov.movement_name}
                                                    </span>
                                                    {isCancelled && (
                                                        <span className="text-[10px] px-1.5 py-0.5 rounded bg-rose-50 text-rose-700 font-medium">
                                                            Dibatalkan
                                                        </span>
                                                    )}
                                                    {!isTruck && mov.allocation_locked && (
                                                        <span
                                                            title="Alokasi terkunci untuk pekerja karena sudah ada laporan/log"
                                                            className="inline-flex items-center gap-0.5 text-[10px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-500"
                                                        >
                                                            <Lock size={10} />
                                                            Terkunci di mobile
                                                        </span>
                                                    )}
                                                </div>
                                                {isTruck && mov.parent_movement_name && (
                                                    <p className="text-[11px] text-slate-400">
                                                        Tongkang induk: {mov.parent_movement_name}
                                                    </p>
                                                )}
                                            </div>
                                        </div>

                                        <div className="flex items-center gap-3 self-end sm:self-center">
                                            <div className="text-right">
                                                {isTruck ? (
                                                    <>
                                                        <div className="text-xs font-semibold text-[#06283A] tabular-nums">
                                                            Dilaporkan:{' '}
                                                            {formatQty(
                                                                mov.reported_quantity,
                                                                progress.cargo_type
                                                            )}{' '}
                                                            {mov.unit}
                                                        </div>
                                                        {mov.parent_allocated_quantity !== null && (
                                                            <div className="text-[11px] text-slate-500 tabular-nums">
                                                                Total truk tongkang induk:{' '}
                                                                {formatQty(
                                                                    mov.parent_trucks_reported_quantity,
                                                                    progress.cargo_type
                                                                )}{' '}
                                                                /{' '}
                                                                {formatQty(
                                                                    mov.parent_allocated_quantity,
                                                                    progress.cargo_type
                                                                )}{' '}
                                                                {mov.unit} (
                                                                {formatPct(
                                                                    mov.parent_progress_percent
                                                                )}
                                                                )
                                                            </div>
                                                        )}
                                                    </>
                                                ) : mov.allocated_quantity !== null ? (
                                                    <>
                                                        <div className="text-xs font-semibold text-[#06283A] tabular-nums">
                                                            {formatQty(
                                                                mov.reported_quantity,
                                                                progress.cargo_type
                                                            )}{' '}
                                                            /{' '}
                                                            {formatQty(
                                                                mov.allocated_quantity,
                                                                progress.cargo_type
                                                            )}{' '}
                                                            {mov.unit}
                                                        </div>
                                                        <div className="text-[11px] text-slate-500 tabular-nums">
                                                            Progres alokasi:{' '}
                                                            {formatPct(mov.progress_percent)}
                                                        </div>
                                                    </>
                                                ) : (
                                                    <>
                                                        <div className="text-xs font-semibold text-[#06283A] tabular-nums">
                                                            {formatQty(
                                                                mov.reported_quantity,
                                                                progress.cargo_type
                                                            )}{' '}
                                                            {mov.unit}
                                                        </div>
                                                        <div className="text-[11px] text-slate-400">
                                                            Tanpa target alokasi
                                                        </div>
                                                    </>
                                                )}
                                            </div>

                                            {canEditAllocation && !isTruck && !isCancelled && !isEditing && (
                                                <button
                                                    type="button"
                                                    onClick={() => startAllocationEdit(mov)}
                                                    className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-[11px] font-medium text-slate-700 cursor-pointer shrink-0"
                                                >
                                                    <Edit3 size={11} />
                                                    Alokasi
                                                </button>
                                            )}
                                        </div>
                                    </div>

                                    {/* Inline Allocation Editor (Admin / Supervisor only) */}
                                    {isEditing && (
                                        <div className="mt-2.5 pt-2.5 border-t border-slate-100 flex flex-col sm:flex-row items-stretch sm:items-center gap-2">
                                            <div className="flex-1 flex items-center gap-2">
                                                <input
                                                    type="number"
                                                    step="any"
                                                    min="0"
                                                    value={draftAllocQty}
                                                    onChange={(e) => setDraftAllocQty(e.target.value)}
                                                    placeholder="Kosongkan untuk tanpa alokasi"
                                                    className="w-full h-8 rounded-lg border border-slate-200 px-2.5 text-xs text-[#06283A] focus:outline-none focus:border-[#06283A]"
                                                />
                                                <input
                                                    type="text"
                                                    value={draftAllocUnit}
                                                    onChange={(e) => setDraftAllocUnit(e.target.value)}
                                                    placeholder="Satuan"
                                                    className="w-24 h-8 rounded-lg border border-slate-200 px-2.5 text-xs text-[#06283A] focus:outline-none focus:border-[#06283A]"
                                                />
                                            </div>
                                            <div className="flex items-center gap-1.5">
                                                <button
                                                    type="button"
                                                    onClick={() => setEditingMovementId(null)}
                                                    className="h-8 px-2.5 rounded-lg border border-slate-200 bg-white text-xs text-slate-600 hover:bg-slate-50 cursor-pointer"
                                                >
                                                    <X size={13} />
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={savingAlloc}
                                                    onClick={() => submitAllocationEdit(mov.id)}
                                                    className="h-8 px-3 rounded-lg bg-[#06283A] text-white text-xs font-medium hover:bg-[#0b3b55] disabled:opacity-50 cursor-pointer"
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

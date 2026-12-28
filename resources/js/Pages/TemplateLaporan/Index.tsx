import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { Head } from '@inertiajs/react';
import { ArrowUpRight, Camera, Check, Lock, Search, X } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import DashboardLayout from '@/Layouts/DashboardLayout';
import PageHeader from '@/Components/PageHeader';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/ui/table';
import type { CheckpointOption, MasterTemplateItem, SopFieldItem } from './types';

interface IndexProps {
    templates: MasterTemplateItem[];
    checkpoints: CheckpointOption[];
}

const INPUT_TYPE_LABELS: Record<string, string> = {
    text: 'Teks',
    textarea: 'Catatan Panjang',
    number: 'Angka',
    datetime: 'Tanggal & Waktu',
    date: 'Tanggal',
    dropdown: 'Pilihan Dropdown',
    checklist: 'Checklist',
    milestone: 'Milestone GPS',
    event_toggle: 'Milestone GPS',
    photo: 'Foto Bukti',
    photo_multi: 'Multi Foto',
    readonly: 'Otomatis',
    trigger: 'Trigger Sistem',
};

const OPTIONS_SOURCE_LABELS: Record<string, string> = {
    barges: 'Master Tongkang',
    berths: 'Master Dermaga',
    storage_locations: 'Master Lokasi Simpan',
    trucks: 'Master Truk',
    drivers: 'Master Sopir',
    packing_list_items: 'Item Packing List',
    equipment_types: 'Daftar Alat',
    units: 'Satuan Muatan',
};

function formatInputType(field: SopFieldItem): string {
    const key = (field.input_type || field.field_type || 'text').toLowerCase();
    return INPUT_TYPE_LABELS[key] ?? field.input_type ?? field.field_type;
}

function SopDetailDialog({
    template,
    onClose,
}: {
    template: MasterTemplateItem;
    onClose: () => void;
}) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const actions = template.actions ?? [];

    useEffect(() => {
        const dialog = dialogRef.current;
        if (!dialog) return;

        if (!dialog.open) {
            dialog.showModal();
        }

        const supportsClosedBy =
            typeof HTMLDialogElement !== 'undefined' && 'closedBy' in HTMLDialogElement.prototype;

        if (supportsClosedBy) return;

        const handleBackdropClick = (event: MouseEvent) => {
            if (event.target !== dialog) return;
            const rect = dialog.getBoundingClientRect();
            const isInsideDialog =
                rect.top <= event.clientY &&
                event.clientY <= rect.top + rect.height &&
                rect.left <= event.clientX &&
                event.clientX <= rect.left + rect.width;

            if (!isInsideDialog) {
                dialog.close();
            }
        };

        dialog.addEventListener('click', handleBackdropClick);
        return () => {
            dialog.removeEventListener('click', handleBackdropClick);
        };
    }, []);

    const handleClose = () => {
        const dialog = dialogRef.current;
        if (dialog?.open) {
            dialog.close();
        } else {
            onClose();
        }
    };

    return (
        <dialog
            ref={dialogRef}
            {...({ closedby: 'any' } as Record<string, string>)}
            aria-labelledby={titleId}
            onClose={onClose}
            className="inset-0 ml-auto mr-3 my-3 sm:mr-4 sm:my-4 p-0 max-h-none max-w-none h-[calc(100dvh-1.5rem)] sm:h-[calc(100dvh-2rem)] w-[min(540px,calc(100vw-1.5rem))] sm:w-[min(560px,calc(100vw-2rem))] rounded-xl border border-zinc-200/90 bg-white text-zinc-900 shadow-xl overflow-hidden open:flex flex-col backdrop:bg-zinc-950/20 backdrop:backdrop-blur-[1px]"
        >
            {/* Header */}
            <div className="sticky top-0 z-10 flex items-center justify-between gap-3 px-5 py-3.5 bg-white border-b border-zinc-200/80 shrink-0">
                <div className="min-w-0">
                    <div className="flex items-center gap-2">
                        <span className="text-[11px] font-medium text-zinc-500">
                            Tahap {template.checkpoint_sequence} — {template.checkpoint_name}
                        </span>
                        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-normal text-zinc-600 bg-zinc-50 border border-zinc-200">
                            <Lock size={9} className="text-zinc-400" />
                            Standar Sistem
                        </span>
                    </div>
                    <h2
                        id={titleId}
                        className="text-sm font-semibold text-zinc-900 tracking-tight truncate mt-0.5"
                    >
                        {template.name}
                    </h2>
                </div>

                <Button
                    variant="icon"
                    size="icon-sm"
                    onClick={handleClose}
                    aria-label="Tutup rincian SOP"
                    title="Tutup"
                    className="text-zinc-400 hover:text-zinc-900 hover:bg-zinc-100 shrink-0"
                >
                    <X />
                </Button>
            </div>

            {/* Body */}
            <div className="flex-1 overflow-y-auto px-5 py-4 space-y-4">
                {template.description && (
                    <p className="text-xs text-zinc-500 leading-relaxed">{template.description}</p>
                )}

                {/* 3-Column Summary Strip */}
                <div className="rounded-lg border border-zinc-200/80 bg-white grid grid-cols-1 sm:grid-cols-3 divide-y sm:divide-y-0 sm:divide-x divide-zinc-200/70">
                    <div className="px-3.5 py-2.5">
                        <div className="text-[10px] text-zinc-400">Sub-Tahap SOP</div>
                        <div className="text-xs font-semibold text-zinc-900 mt-0.5 tabular-nums">
                            {actions.length} Aktivitas
                        </div>
                    </div>
                    <div className="px-3.5 py-2.5">
                        <div className="text-[10px] text-zinc-400">Field Data</div>
                        <div className="text-xs font-semibold text-zinc-900 mt-0.5 tabular-nums">
                            {template.fields_count} Field
                        </div>
                    </div>
                    <div className="px-3.5 py-2.5">
                        <div className="text-[10px] text-zinc-400">Bukti Dokumentasi</div>
                        <div className="text-xs font-semibold text-zinc-900 mt-0.5 tabular-nums">
                            {template.photo_slots_count} Slot Foto
                        </div>
                    </div>
                </div>

                {/* Read-Only Governance Note */}
                <div className="rounded-lg border border-zinc-200/80 bg-zinc-50/60 px-3.5 py-2.5 text-[11px] text-zinc-500 leading-relaxed">
                    Struktur laporan tahap ini dikunci mengikuti standar operasional lapangan,
                    validasi master data, dan form aplikasi mobile agar histori pengiriman tetap
                    konsisten.
                </div>

                {/* Sub-Steps / Action Groups */}
                <div className="space-y-3">
                    {actions.map((action, idx) => {
                        const isCheckpointScope = action.scope === 'CHECKPOINT';
                        return (
                            <div
                                key={action.key}
                                className="rounded-lg border border-zinc-200/80 bg-white overflow-hidden"
                            >
                                {/* Action Header */}
                                <div className="px-3.5 py-2.5 bg-zinc-50/70 border-b border-zinc-100 flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-2 min-w-0">
                                        <span className="w-5 h-5 rounded-md bg-white border border-zinc-200 text-[10px] font-semibold text-zinc-700 inline-flex items-center justify-center shrink-0 tabular-nums">
                                            {idx + 1}
                                        </span>
                                        <span className="text-xs font-semibold text-zinc-900 truncate">
                                            {action.title}
                                        </span>
                                    </div>

                                    <div className="flex items-center gap-1.5 shrink-0">
                                        <span className="px-2 py-0.5 rounded-full text-[10px] font-normal bg-white border border-zinc-200 text-zinc-600">
                                            {isCheckpointScope ? 'Umum Tahap' : 'Per Armada'}
                                        </span>
                                        {action.gate_rule === 'ciqp_cleared' && (
                                            <span className="px-2 py-0.5 rounded-full text-[10px] font-normal bg-white border border-zinc-200 text-zinc-500">
                                                Syarat: CIQP Cleared
                                            </span>
                                        )}
                                    </div>
                                </div>

                                {/* Fields & Photo Slots */}
                                <div className="divide-y divide-zinc-100">
                                    {action.fields.map((field) => {
                                        const sourceLabel = field.options_source
                                            ? OPTIONS_SOURCE_LABELS[field.options_source] ??
                                              field.options_source
                                            : null;

                                        return (
                                            <div
                                                key={field.field_key}
                                                className="px-3.5 py-2 flex items-start justify-between gap-3 text-xs"
                                            >
                                                <div className="min-w-0">
                                                    <div className="font-medium text-zinc-800">
                                                        {field.label}
                                                    </div>
                                                    <div className="flex flex-wrap items-center gap-1.5 mt-0.5 text-[10px] text-zinc-400">
                                                        <span>{formatInputType(field)}</span>
                                                        {sourceLabel && (
                                                            <>
                                                                <span>&middot;</span>
                                                                <span className="text-zinc-500">
                                                                    Ref: {sourceLabel}
                                                                </span>
                                                            </>
                                                        )}
                                                        {!sourceLabel &&
                                                            field.options &&
                                                            field.options.length > 0 && (
                                                                <>
                                                                    <span>&middot;</span>
                                                                    <span className="truncate max-w-[240px]">
                                                                        {field.options.join(', ')}
                                                                    </span>
                                                                </>
                                                            )}
                                                    </div>
                                                </div>

                                                <span
                                                    className={`text-[10px] px-1.5 py-0.5 rounded border shrink-0 ${
                                                        field.required
                                                            ? 'border-zinc-200 bg-zinc-50 text-zinc-700 font-medium'
                                                            : 'border-zinc-100 bg-white text-zinc-400'
                                                    }`}
                                                >
                                                    {field.required ? 'Wajib' : 'Opsional'}
                                                </span>
                                            </div>
                                        );
                                    })}

                                    {action.photo_slots.map((slot) => (
                                        <div
                                            key={slot.field_key}
                                            className="px-3.5 py-2 flex items-start justify-between gap-3 text-xs bg-zinc-50/25"
                                        >
                                            <div className="flex items-start gap-2 min-w-0">
                                                <Camera
                                                    size={13}
                                                    className="text-zinc-400 shrink-0 mt-0.5"
                                                />
                                                <div className="min-w-0">
                                                    <div className="font-medium text-zinc-800">
                                                        {slot.label}
                                                    </div>
                                                    <div className="text-[10px] text-zinc-400 mt-0.5">
                                                        {slot.allow_multiple
                                                            ? 'Slot Foto (Multi-unggah)'
                                                            : 'Slot Foto Bukti'}
                                                    </div>
                                                </div>
                                            </div>

                                            <span
                                                className={`text-[10px] px-1.5 py-0.5 rounded border shrink-0 ${
                                                    slot.required
                                                        ? 'border-zinc-200 bg-zinc-50 text-zinc-700 font-medium'
                                                        : 'border-zinc-100 bg-white text-zinc-400'
                                                }`}
                                            >
                                                {slot.required ? 'Wajib' : 'Opsional'}
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>
        </dialog>
    );
}

export default function TemplateLaporanIndex({
    templates = [],
    checkpoints = [],
}: IndexProps) {
    const [selectedCheckpoint, setSelectedCheckpoint] = useState<string>('all');
    const [searchQuery, setSearchQuery] = useState('');
    const [activeTemplate, setActiveTemplate] = useState<MasterTemplateItem | null>(null);

    const summary = useMemo(() => {
        const totalActions = templates.reduce((acc, t) => acc + (t.actions_count ?? 0), 0);
        const totalFields = templates.reduce((acc, t) => acc + (t.fields_count ?? 0), 0);
        const totalPhotos = templates.reduce((acc, t) => acc + (t.photo_slots_count ?? 0), 0);
        return {
            stages: templates.length,
            actions: totalActions,
            fields: totalFields,
            photos: totalPhotos,
        };
    }, [templates]);

    const filteredTemplates = useMemo(() => {
        return templates.filter((tpl) => {
            if (
                selectedCheckpoint !== 'all' &&
                String(tpl.checkpoint_id) !== selectedCheckpoint
            ) {
                return false;
            }

            if (!searchQuery.trim()) return true;
            const q = searchQuery.trim().toLowerCase();
            const actionMatch = (tpl.actions ?? []).some(
                (a) =>
                    a.title.toLowerCase().includes(q) ||
                    a.fields.some((f) => f.label.toLowerCase().includes(q)) ||
                    a.photo_slots.some((p) => p.label.toLowerCase().includes(q))
            );

            return (
                tpl.name.toLowerCase().includes(q) ||
                (tpl.description || '').toLowerCase().includes(q) ||
                (tpl.checkpoint_name || '').toLowerCase().includes(q) ||
                actionMatch
            );
        });
    }, [templates, selectedCheckpoint, searchQuery]);

    return (
        <DashboardLayout>
            <Head title="Report Templates — Global Trans Djaya" />

            <div className="space-y-4">
                <PageHeader
                    title="Report Templates"
                    subtitle="Standar baku struktur formulir SOP dan slot foto dokumentasi pada 4 tahapan pengiriman."
                />

                {/* ── 4 Summary Stat Cards (shadcn clean border style) ── */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    <div className="rounded-lg border border-zinc-200/90 bg-white px-4 py-3.5">
                        <span className="text-[11px] font-medium text-zinc-500">
                            Tahap Baku Pengiriman
                        </span>
                        <p className="mt-1.5 text-xl font-semibold tracking-tight text-zinc-900 tabular-nums">
                            {summary.stages}
                        </p>
                        <p className="mt-0.5 text-[11px] text-zinc-400">
                            Kapal, Tongkang, Pelabuhan, Site
                        </p>
                    </div>

                    <div className="rounded-lg border border-zinc-200/90 bg-white px-4 py-3.5">
                        <span className="text-[11px] font-medium text-zinc-500">
                            Total Sub-Tahap SOP
                        </span>
                        <p className="mt-1.5 text-xl font-semibold tracking-tight text-zinc-900 tabular-nums">
                            {summary.actions}
                        </p>
                        <p className="mt-0.5 text-[11px] text-zinc-400">
                            Kelompok aktivitas operasional
                        </p>
                    </div>

                    <div className="rounded-lg border border-zinc-200/90 bg-white px-4 py-3.5">
                        <span className="text-[11px] font-medium text-zinc-500">
                            Field Data Aktif
                        </span>
                        <p className="mt-1.5 text-xl font-semibold tracking-tight text-zinc-900 tabular-nums">
                            {summary.fields}
                        </p>
                        <p className="mt-0.5 text-[11px] text-zinc-400">
                            Checklist, master data &amp; milestone GPS
                        </p>
                    </div>

                    <div className="rounded-lg border border-zinc-200/90 bg-white px-4 py-3.5">
                        <span className="text-[11px] font-medium text-zinc-500">
                            Slot Foto Dokumentasi
                        </span>
                        <p className="mt-1.5 text-xl font-semibold tracking-tight text-zinc-900 tabular-nums">
                            {summary.photos}
                        </p>
                        <p className="mt-0.5 text-[11px] text-zinc-400">
                            Bukti wajib &amp; pendukung lapangan
                        </p>
                    </div>
                </div>

                {/* ── shadcn Toolbar: Segmented Filter + Search ── */}
                <div className="flex flex-col md:flex-row md:items-center justify-between gap-3 pt-1">
                    <div className="inline-flex items-center bg-zinc-100/80 p-1 rounded-lg gap-0.5 overflow-x-auto self-start">
                        <button
                            type="button"
                            onClick={() => setSelectedCheckpoint('all')}
                            className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-[11px] font-medium transition-all cursor-pointer shrink-0 ${
                                selectedCheckpoint === 'all'
                                    ? 'bg-white text-zinc-900 shadow-2xs'
                                    : 'text-zinc-500 hover:text-zinc-900'
                            }`}
                        >
                            <span>Semua Tahap</span>
                            <span
                                className={`text-[10px] px-1.5 rounded-full ${
                                    selectedCheckpoint === 'all'
                                        ? 'bg-zinc-100 text-zinc-700'
                                        : 'text-zinc-400'
                                }`}
                            >
                                {templates.length}
                            </span>
                        </button>

                        {checkpoints.map((cp) => {
                            const active = selectedCheckpoint === String(cp.id);
                            return (
                                <button
                                    key={cp.id}
                                    type="button"
                                    onClick={() => setSelectedCheckpoint(String(cp.id))}
                                    className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-[11px] font-medium transition-all cursor-pointer shrink-0 ${
                                        active
                                            ? 'bg-white text-zinc-900 shadow-2xs'
                                            : 'text-zinc-500 hover:text-zinc-900'
                                    }`}
                                >
                                    <span>
                                        Tahap {cp.sequence}: {cp.name}
                                    </span>
                                </button>
                            );
                        })}
                    </div>

                    <div className="relative w-full md:w-64 shrink-0">
                        <Search
                            size={14}
                            className="absolute left-3 top-1/2 -translate-y-1/2 text-zinc-400 pointer-events-none"
                        />
                        <input
                            type="text"
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                            placeholder="Cari tahap, field, atau foto..."
                            className="w-full h-8 pl-8 pr-7 text-xs bg-white border border-zinc-200 rounded-lg text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-400 transition-colors"
                        />
                        {searchQuery && (
                            <Button
                                variant="icon"
                                size="icon-sm"
                                onClick={() => setSearchQuery('')}
                                className="absolute right-1 top-1/2 -translate-y-1/2 h-6 w-6 text-zinc-400 hover:text-zinc-600"
                                aria-label="Hapus pencarian"
                                title="Hapus pencarian"
                            >
                                <X />
                            </Button>
                        )}
                    </div>
                </div>

                {/* ── shadcn Data Table ── */}
                {filteredTemplates.length === 0 ? (
                    <div className="rounded-lg border border-zinc-200/90 bg-white py-14 px-4 text-center">
                        <p className="text-xs font-medium text-zinc-700">
                            Tidak ada template yang cocok
                        </p>
                        <p className="text-[11px] text-zinc-400 mt-1">
                            Coba ubah filter tahapan atau kata kunci pencarian.
                        </p>
                    </div>
                ) : (
                    <div className="rounded-lg border border-zinc-200/90 bg-white overflow-hidden">
                        <Table>
                            <TableHeader>
                                <TableRow className="hover:bg-transparent">
                                    <TableHead className="pl-5">Tahapan</TableHead>
                                    <TableHead>Standar Laporan SOP</TableHead>
                                    <TableHead>Sub-Tahap</TableHead>
                                    <TableHead>Komponen Laporan</TableHead>
                                    <TableHead>Status Struktur</TableHead>
                                    <TableHead className="w-12 pr-4 text-right" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {filteredTemplates.map((tpl) => {
                                    const isSelected = activeTemplate?.id === tpl.id;
                                    return (
                                        <TableRow
                                            key={tpl.id}
                                            className={isSelected ? 'bg-zinc-50' : undefined}
                                        >
                                            <TableCell className="pl-5 whitespace-nowrap">
                                                <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-700 bg-white border border-zinc-200">
                                                    Tahap {tpl.checkpoint_sequence} —{' '}
                                                    {tpl.checkpoint_name}
                                                </span>
                                            </TableCell>

                                            <TableCell className="max-w-md">
                                                <div className="font-medium text-zinc-900">
                                                    {tpl.name}
                                                </div>
                                                {tpl.description && (
                                                    <div className="text-[11px] text-zinc-400 truncate mt-0.5">
                                                        {tpl.description}
                                                    </div>
                                                )}
                                            </TableCell>

                                            <TableCell className="whitespace-nowrap text-zinc-600 tabular-nums">
                                                {tpl.actions_count ?? (tpl.actions?.length ?? 0)}{' '}
                                                aktivitas
                                            </TableCell>

                                            <TableCell className="whitespace-nowrap text-zinc-600 tabular-nums">
                                                <span className="font-medium text-zinc-900">
                                                    {tpl.fields_count}
                                                </span>{' '}
                                                field
                                                <span className="text-zinc-300 mx-1.5">
                                                    &middot;
                                                </span>
                                                <span className="font-medium text-zinc-900">
                                                    {tpl.photo_slots_count}
                                                </span>{' '}
                                                slot foto
                                            </TableCell>

                                            <TableCell className="whitespace-nowrap">
                                                <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200">
                                                    <span className="w-3 h-3 rounded-full bg-emerald-500 text-white inline-flex items-center justify-center shrink-0">
                                                        <Check size={8} strokeWidth={3.5} />
                                                    </span>
                                                    Standar Sistem
                                                </span>
                                            </TableCell>

                                            <TableCell className="pr-4 text-right">
                                                <Button
                                                    variant="icon"
                                                    size="icon-sm"
                                                    onClick={() => setActiveTemplate(tpl)}
                                                    className="text-zinc-400 hover:text-zinc-900 hover:bg-zinc-100"
                                                    title="Lihat rincian SOP"
                                                    aria-label={`Lihat rincian ${tpl.name}`}
                                                >
                                                    <ArrowUpRight />
                                                </Button>
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                )}

                {activeTemplate && (
                    <SopDetailDialog
                        template={activeTemplate}
                        onClose={() => setActiveTemplate(null)}
                    />
                )}
            </div>
        </DashboardLayout>
    );
}

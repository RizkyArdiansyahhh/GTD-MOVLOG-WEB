import { useEffect, useId, useRef } from 'react';
import {
    AlertCircle,
    ArrowRight,
    ArrowUpRight,
    Check,
    FileText,
    Loader,
    X,
} from 'lucide-react';
import { Button, buttonVariants } from '@/Components/ui/button';
import { cn } from '@/lib/utils';
import type { MonitoringItem, CiCargoDetail } from '../types/monitoringBarang';
import { StatusBadge } from './StatusBadge';

interface DetailBarangDrawerProps {
    item: MonitoringItem;
    onClose: () => void;
}

function formatWeight(value: string): string {
    const trimmed = value.trim();
    if (!trimmed || trimmed === '-') return '—';
    if (/[a-zA-Z]/.test(trimmed)) return trimmed;
    return `${trimmed} kg`;
}

function DocumentStatusPill({ status }: { status: string }) {
    const normalized = status.toLowerCase();
    const isApproved = normalized === 'approved' || normalized === 'disetujui';
    const isRejected = normalized === 'rejected' || normalized === 'ditolak';
    const isPending =
        normalized === 'pending verification' ||
        normalized === 'menunggu verifikasi' ||
        normalized === 'pending';

    const label = isApproved
        ? 'Disetujui'
        : isRejected
          ? 'Ditolak'
          : isPending
            ? 'Menunggu'
            : status;

    return (
        <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200 whitespace-nowrap">
            {isApproved ? (
                <span className="w-3 h-3 rounded-full bg-emerald-500 text-white inline-flex items-center justify-center shrink-0">
                    <Check size={8} strokeWidth={3.5} />
                </span>
            ) : isRejected ? (
                <AlertCircle size={11} className="text-rose-500 shrink-0" strokeWidth={2.2} />
            ) : isPending ? (
                <Loader size={10} className="text-zinc-400 shrink-0" strokeWidth={2} />
            ) : (
                <span className="w-1.5 h-1.5 rounded-full bg-zinc-300 shrink-0" />
            )}
            {label}
        </span>
    );
}

export function DetailBarangDrawer({ item, onClose }: DetailBarangDrawerProps) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const cargoList: CiCargoDetail[] = item.cargos && item.cargos.length > 0 ? item.cargos : [];
    const totalCargoLabel =
        cargoList.length > 0
            ? `${cargoList.length} Item`
            : item.itemCount
              ? `${item.itemCount} Item`
              : '1 Item';

    useEffect(() => {
        const dialog = dialogRef.current;
        if (!dialog) return;

        if (!dialog.open) {
            dialog.showModal();
        }

        // Fallback light-dismiss for browsers without native <dialog closedby="any"> support (e.g. Safari)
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
            className="inset-0 ml-auto mr-3 my-3 sm:mr-4 sm:my-4 p-0 max-h-none max-w-none h-[calc(100dvh-1.5rem)] sm:h-[calc(100dvh-2rem)] w-[min(496px,calc(100vw-1.5rem))] sm:w-[min(504px,calc(100vw-2rem))] rounded-xl border border-zinc-200/90 bg-white text-zinc-900 shadow-xl overflow-hidden open:flex flex-col backdrop:bg-zinc-950/20 backdrop:backdrop-blur-[1px]"
        >
            {/* Header */}
            <div className="sticky top-0 z-10 flex items-center justify-between gap-3 px-5 py-3.5 bg-white border-b border-zinc-200/80 shrink-0">
                <div className="min-w-0">
                    <h2
                        id={titleId}
                        className="text-sm font-semibold text-zinc-900 tracking-tight truncate"
                    >
                        Detail Kargo &amp; Pengiriman
                    </h2>
                    <p className="text-[11px] text-zinc-500 mt-0.5 truncate">
                        No. Penugasan:{' '}
                        <span className="font-medium text-zinc-800">
                            {item.shippingSession || item.id}
                        </span>
                    </p>
                </div>

                <Button
                    variant="icon"
                    size="icon-sm"
                    onClick={handleClose}
                    aria-label="Tutup detail kargo"
                    title="Tutup"
                    className="text-zinc-400 hover:text-zinc-900 hover:bg-zinc-100 shrink-0"
                >
                    <X />
                </Button>
            </div>

            {/* Scrollable Body */}
            <div className="flex-1 overflow-y-auto px-5 py-4 space-y-5">
                {/* 1. Identitas Muatan & Status */}
                <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h3 className="text-[13px] font-semibold text-zinc-900 leading-snug">
                            {item.itemName}
                        </h3>
                        <p className="text-xs text-zinc-500 mt-1">
                            Pelanggan:{' '}
                            <span className="font-medium text-zinc-800">{item.customerName}</span>
                        </p>
                        {item.itemCode && item.itemCode !== '-' && (
                            <p className="text-[11px] text-zinc-400 mt-0.5 tabular-nums">
                                HS Code: {item.itemCode}
                            </p>
                        )}
                    </div>

                    <div className="shrink-0">
                        <StatusBadge status={item.status} />
                    </div>
                </div>

                {/* 2. Rute Pengiriman */}
                <div className="rounded-lg border border-zinc-200/80 bg-zinc-50/50 px-3.5 py-3">
                    <div className="text-[11px] font-medium text-zinc-500 mb-2">
                        Rute Pengiriman
                    </div>

                    <div className="grid grid-cols-[1fr_auto_1fr] items-center gap-3">
                        <div className="min-w-0">
                            <span className="block text-[10px] text-zinc-400">
                                Pelabuhan Muat (Asal)
                            </span>
                            <span className="block text-xs font-medium text-zinc-900 mt-0.5 truncate" title={item.origin || '-'}>
                                {item.origin || '—'}
                            </span>
                        </div>

                        <ArrowRight size={13} className="text-zinc-300 shrink-0" />

                        <div className="min-w-0 text-right">
                            <span className="block text-[10px] text-zinc-400">
                                Pelabuhan Bongkar (Tujuan)
                            </span>
                            <span
                                className="block text-xs font-medium text-zinc-900 mt-0.5 truncate"
                                title={item.finalDestination ?? item.destination}
                            >
                                {item.finalDestination ?? item.destination ?? '—'}
                            </span>
                        </div>
                    </div>
                </div>

                {/* 3. Ringkasan Spesifikasi Kargo */}
                <div className="rounded-lg border border-zinc-200/80 bg-white grid grid-cols-1 sm:grid-cols-3 divide-y sm:divide-y-0 sm:divide-x divide-zinc-200/70">
                    <div className="px-3 py-2.5 min-w-0">
                        <div className="text-[10px] text-zinc-400 truncate">Berat Keseluruhan</div>
                        <div className="text-xs font-semibold text-zinc-900 mt-0.5 tabular-nums truncate">
                            {item.totalWeight && item.totalWeight !== '-' ? item.totalWeight : '—'}
                        </div>
                    </div>

                    <div className="px-3 py-2.5 min-w-0">
                        <div className="text-[10px] text-zinc-400 truncate">Total Item Kargo</div>
                        <div className="text-xs font-semibold text-zinc-900 mt-0.5 tabular-nums truncate">
                            {totalCargoLabel}
                        </div>
                    </div>

                    <div className="px-3 py-2.5 min-w-0">
                        <div className="text-[10px] text-zinc-400 truncate">Brand</div>
                        <div
                            className="text-xs font-semibold text-zinc-900 mt-0.5 truncate"
                            title={item.manufacturer && item.manufacturer !== '-' ? item.manufacturer : undefined}
                        >
                            {item.manufacturer && item.manufacturer !== '-'
                                ? item.manufacturer
                                : '—'}
                        </div>
                    </div>
                </div>

                {/* 4. Rincian Seluruh Kargo */}
                <section>
                    <div className="flex items-center justify-between mb-2">
                        <h4 className="text-xs font-semibold text-zinc-900">
                            Rincian Kargo ({cargoList.length})
                        </h4>
                        <span className="text-[11px] text-zinc-400 tabular-nums">
                            {cargoList.length} item terdaftar
                        </span>
                    </div>

                    {cargoList.length === 0 ? (
                        <div className="rounded-lg border border-dashed border-zinc-200 bg-zinc-50/40 px-3.5 py-4 text-center text-xs text-zinc-400">
                            Belum ada rincian kargo yang tersedia.
                        </div>
                    ) : (
                        <div className="space-y-2.5">
                            {cargoList.map((cargo, idx) => (
                                <div
                                    key={cargo.id || idx}
                                    className="rounded-lg border border-zinc-200/80 bg-white overflow-hidden"
                                >
                                    <div className="px-3.5 py-2.5 bg-zinc-50/60 border-b border-zinc-100 flex items-start justify-between gap-2">
                                        <div className="min-w-0">
                                            <div className="text-[10px] font-medium text-zinc-400 tabular-nums">
                                                Item #{idx + 1}
                                            </div>
                                            <div className="text-xs font-semibold text-zinc-900 leading-snug mt-0.5">
                                                {cargo.descriptionOfGoods ||
                                                    `Item Kargo #${idx + 1}`}
                                            </div>
                                        </div>

                                        {cargo.type && cargo.type !== '-' && (
                                            <span className="text-[10px] px-2 py-0.5 rounded-full bg-white text-zinc-600 font-medium shrink-0 border border-zinc-200">
                                                {cargo.type}
                                            </span>
                                        )}
                                    </div>

                                    <div className="px-3.5 py-2.5 grid grid-cols-2 gap-x-4 gap-y-2 text-[11px]">
                                        <div>
                                            <span className="block text-[10px] text-zinc-400">
                                                Brand
                                            </span>
                                            <span className="text-zinc-800 font-medium">
                                                {cargo.brand && cargo.brand !== '-'
                                                    ? cargo.brand
                                                    : '—'}
                                            </span>
                                        </div>

                                        <div>
                                            <span className="block text-[10px] text-zinc-400">
                                                Jumlah
                                            </span>
                                            <span className="text-zinc-800 font-medium tabular-nums">
                                                {cargo.quantity || '—'} {cargo.unit || ''}
                                            </span>
                                        </div>

                                        {cargo.netWeight && (
                                            <div>
                                                <span className="block text-[10px] text-zinc-400">
                                                    Berat Bersih (Net)
                                                </span>
                                                <span className="text-zinc-800 font-medium tabular-nums">
                                                    {formatWeight(cargo.netWeight)}
                                                </span>
                                            </div>
                                        )}

                                        {cargo.grossWeight && (
                                            <div>
                                                <span className="block text-[10px] text-zinc-400">
                                                    Berat Kotor (Gross)
                                                </span>
                                                <span className="text-zinc-800 font-medium tabular-nums">
                                                    {formatWeight(cargo.grossWeight)}
                                                </span>
                                            </div>
                                        )}

                                        {cargo.price && (
                                            <div>
                                                <span className="block text-[10px] text-zinc-400">
                                                    Harga
                                                </span>
                                                <span className="text-zinc-800 font-medium tabular-nums">
                                                    {cargo.price}
                                                </span>
                                            </div>
                                        )}

                                        {cargo.hsCode && cargo.hsCode !== '-' && (
                                            <div className="col-span-2">
                                                <span className="block text-[10px] text-zinc-400">
                                                    HS Code
                                                </span>
                                                <span className="text-zinc-800 font-medium tabular-nums">
                                                    {cargo.hsCode}
                                                </span>
                                            </div>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </section>

                {/* 5. Dokumen Terlampir */}
                <section>
                    <div className="flex items-center justify-between mb-2">
                        <h4 className="text-xs font-semibold text-zinc-900">
                            Dokumen Terlampir ({item.documents.length})
                        </h4>
                        <span className="text-[11px] text-zinc-400 tabular-nums">
                            {item.documents.length} berkas
                        </span>
                    </div>

                    {item.documents.length === 0 ? (
                        <div className="rounded-lg border border-dashed border-zinc-200 bg-zinc-50/40 px-3.5 py-4 text-center text-xs text-zinc-400">
                            Belum ada berkas PDF yang diunggah.
                        </div>
                    ) : (
                        <div className="rounded-lg border border-zinc-200/80 bg-white divide-y divide-zinc-100">
                            {item.documents.map((doc) => (
                                <div
                                    key={doc.id}
                                    className="flex items-center justify-between gap-2.5 px-3.5 py-2.5 hover:bg-zinc-50/70 transition-colors"
                                >
                                    <div className="flex items-center gap-2.5 min-w-0">
                                        <FileText
                                            size={14}
                                            className="text-zinc-400 shrink-0"
                                            strokeWidth={1.8}
                                        />
                                        <div className="min-w-0">
                                            <div className="text-xs font-medium text-zinc-900 truncate">
                                                {doc.type}
                                            </div>
                                            <div className="text-[11px] text-zinc-400 truncate">
                                                {doc.name}
                                            </div>
                                        </div>
                                    </div>

                                    <div className="flex items-center gap-1.5 shrink-0">
                                        <DocumentStatusPill status={doc.status} />

                                        {doc.fileUrl && (
                                            <a
                                                href={doc.fileUrl}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className={cn(
                                                    buttonVariants({ variant: 'icon', size: 'icon-sm' }),
                                                    'text-zinc-400 hover:text-zinc-900 hover:bg-zinc-100',
                                                )}
                                                title="Buka Dokumen PDF"
                                                aria-label={`Buka dokumen ${doc.type}`}
                                            >
                                                <ArrowUpRight />
                                            </a>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </section>

                {/* 6. Riwayat Status Pengiriman */}
                <section>
                    <div className="flex items-center justify-between mb-2">
                        <h4 className="text-xs font-semibold text-zinc-900">
                            Riwayat Status Pengiriman
                        </h4>
                        <span className="text-[11px] text-zinc-400 tabular-nums">
                            {item.completedCheckpoints} dari {item.totalCheckpoints} tahap
                        </span>
                    </div>

                    <div className="rounded-lg border border-zinc-200/80 bg-white px-4 py-3.5">
                        <div className="flex flex-col">
                            {item.checkpoints.map((cp, idx, arr) => {
                                const isCompleted = cp.status === 'completed';
                                const isCurrent = cp.status === 'current';
                                const isLast = idx === arr.length - 1;
                                const timestamp = [cp.date, cp.time].filter(Boolean).join(', ');

                                return (
                                    <div key={cp.id} className="flex gap-3 relative">
                                        <div className="flex flex-col items-center">
                                            {isCompleted ? (
                                                <span className="w-4 h-4 rounded-full bg-emerald-500 text-white inline-flex items-center justify-center shrink-0 mt-0.5">
                                                    <Check size={9} strokeWidth={3.5} />
                                                </span>
                                            ) : isCurrent ? (
                                                <span className="w-4 h-4 rounded-full border border-zinc-900 bg-white inline-flex items-center justify-center shrink-0 mt-0.5">
                                                    <span className="w-1.5 h-1.5 rounded-full bg-zinc-900" />
                                                </span>
                                            ) : (
                                                <span className="w-4 h-4 rounded-full border border-zinc-200 bg-zinc-50 inline-flex items-center justify-center shrink-0 mt-0.5">
                                                    <span className="w-1 h-1 rounded-full bg-zinc-300" />
                                                </span>
                                            )}

                                            {!isLast && (
                                                <span className="w-px flex-1 bg-zinc-200 my-1 min-h-[20px]" />
                                            )}
                                        </div>

                                        <div
                                            className={`flex-1 min-w-0 ${isLast ? 'pb-0' : 'pb-3.5'}`}
                                        >
                                            <div className="flex items-baseline justify-between gap-2">
                                                <div
                                                    className={`text-xs font-medium ${
                                                        isCompleted || isCurrent
                                                            ? 'text-zinc-900'
                                                            : 'text-zinc-400'
                                                    }`}
                                                >
                                                    {cp.name}
                                                </div>

                                                {timestamp && (
                                                    <span className="text-[10px] text-zinc-400 tabular-nums shrink-0">
                                                        {timestamp}
                                                    </span>
                                                )}
                                            </div>

                                            {cp.notes && (
                                                <p
                                                    className={`text-[11px] mt-0.5 leading-relaxed ${
                                                        isCompleted || isCurrent
                                                            ? 'text-zinc-500'
                                                            : 'text-zinc-400'
                                                    }`}
                                                >
                                                    {cp.notes}
                                                </p>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </section>
            </div>
        </dialog>
    );
}

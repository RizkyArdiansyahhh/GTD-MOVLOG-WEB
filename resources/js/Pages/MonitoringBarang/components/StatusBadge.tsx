import { AlertCircle, Check, Loader } from 'lucide-react';
import type { ShippingStatus } from '../types/monitoringBarang';

export function StatusBadge({ status }: { status: ShippingStatus }) {
    const isCompleted = status === 'Sampai Tujuan' || status === 'Delivered';
    const isDanger = status === 'Terlambat' || status === 'Dibatalkan' || status === 'Cancelled';
    const isPending =
        status === 'Menunggu' || status === 'Pending' || status === 'Pending Verification';

    const labelMap: Partial<Record<ShippingStatus, string>> = {
        'In Transit': 'Dalam Perjalanan',
        Delivered: 'Sampai Tujuan',
        Pending: 'Menunggu',
        Cancelled: 'Dibatalkan',
        'Pending Verification': 'Menunggu Verifikasi',
    };

    const label = labelMap[status] ?? status;

    return (
        <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200 whitespace-nowrap">
            {isCompleted ? (
                <span className="w-3 h-3 rounded-full bg-emerald-500 text-white inline-flex items-center justify-center shrink-0">
                    <Check size={8} strokeWidth={3.5} />
                </span>
            ) : isDanger ? (
                <AlertCircle size={11} className="text-rose-500 shrink-0" strokeWidth={2.2} />
            ) : isPending ? (
                <span className="w-1.5 h-1.5 rounded-full bg-zinc-300 shrink-0" />
            ) : (
                <Loader size={11} className="text-zinc-500 shrink-0" strokeWidth={2} />
            )}
            {label}
        </span>
    );
}

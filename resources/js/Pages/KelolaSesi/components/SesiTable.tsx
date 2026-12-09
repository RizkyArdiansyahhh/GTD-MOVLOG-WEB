import { Link } from '@inertiajs/react';
import { ArrowUpRight, Check, Loader } from 'lucide-react';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/ui/table';
import type { WorkSession } from '../types';

interface SesiTableProps {
    sessions: WorkSession[];
}

export default function SesiTable({ sessions }: SesiTableProps) {
    if (sessions.length === 0) {
        return (
            <div className="flex flex-col items-center justify-center py-14 px-4 text-center bg-white">
                <p className="text-xs font-medium text-zinc-700">Tidak ada sesi ditemukan</p>
                <p className="text-[11px] text-zinc-400 mt-1">
                    Coba ubah filter penugasan atau kata kunci pencarian.
                </p>
            </div>
        );
    }

    return (
        <Table>
            <TableHeader>
                <TableRow className="hover:bg-transparent">
                    <TableHead className="pl-5">Sesi</TableHead>
                    <TableHead>Pelanggan</TableHead>
                    <TableHead>Muatan</TableHead>
                    <TableHead>Tahap Aktif</TableHead>
                    <TableHead>Status Penugasan</TableHead>
                    <TableHead>PIC Aktif</TableHead>
                    <TableHead className="w-12 pr-4 text-right" />
                </TableRow>
            </TableHeader>
            <TableBody>
                {sessions.map((session) => {
                    const isDelivered =
                        session.status === 'delivered' || session.status === 'selesai';
                    const hasWorker = Boolean(session.petugas && session.petugas !== '-');

                    const stages = session.stages || [];
                    const totalStages = stages.length || 4;
                    const assignedCount = stages.filter(
                        (st) =>
                            Boolean(st.pic_user?.id) ||
                            Boolean(st.workers && st.workers.length > 0)
                    ).length;
                    const isPicComplete = stages.length > 0 && assignedCount === totalStages;

                    const activeStage = stages.find((st) => st.status === 'aktif');
                    const activeCompanions = Math.max(
                        0,
                        (activeStage?.workers?.length || 0) - 1
                    );

                    const detailUrl = `/sesi-pekerja/${session.id}`;

                    return (
                        <TableRow key={session.id}>
                            {/* 1. Sesi */}
                            <TableCell className="pl-5 font-medium text-zinc-900 whitespace-nowrap">
                                {session.sessionId || session.id}
                            </TableCell>

                            {/* 2. Pelanggan */}
                            <TableCell className="text-zinc-600 whitespace-nowrap max-w-[180px] truncate">
                                {session.customerName || '—'}
                            </TableCell>

                            {/* 3. Muatan */}
                            <TableCell className="text-zinc-700 max-w-[220px] truncate">
                                <span title={session.unitName}>{session.unitName || '—'}</span>
                            </TableCell>

                            {/* 4. Tahap Aktif (shadcn outlined neutral pill) */}
                            <TableCell className="whitespace-nowrap">
                                <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200">
                                    {isDelivered ? 'Site' : session.currentStage || 'Kapal'}
                                </span>
                            </TableCell>

                            {/* 5. Status Penugasan (shadcn outlined pill + subtle icon) */}
                            <TableCell className="whitespace-nowrap">
                                {isDelivered || isPicComplete ? (
                                    <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200">
                                        <span className="w-3 h-3 rounded-full bg-emerald-500 text-white inline-flex items-center justify-center shrink-0">
                                            <Check size={8} strokeWidth={3.5} />
                                        </span>
                                        {isDelivered ? 'Selesai' : 'Lengkap'}
                                    </span>
                                ) : (
                                    <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200">
                                        <Loader
                                            size={11}
                                            className="text-zinc-500 shrink-0"
                                            strokeWidth={2}
                                        />
                                        {assignedCount} dari {totalStages} tahap
                                    </span>
                                )}
                            </TableCell>

                            {/* 6. PIC Aktif */}
                            <TableCell className="whitespace-nowrap">
                                {hasWorker ? (
                                    <div className="inline-flex items-center gap-1.5">
                                        <span className="text-zinc-800">{session.petugas}</span>
                                        {!isDelivered && activeCompanions > 0 && (
                                            <span className="text-[11px] px-1.5 py-0.2 rounded-full border border-zinc-200 bg-zinc-50 text-zinc-500">
                                                +{activeCompanions}
                                            </span>
                                        )}
                                    </div>
                                ) : (
                                    <span className="text-zinc-400">Belum ditetapkan</span>
                                )}
                            </TableCell>

                            {/* 7. Aksi: Panah Kanan Atas (Hanya aksi ini untuk buka detail) */}
                            <TableCell className="pr-4 text-right whitespace-nowrap">
                                <Link
                                    href={detailUrl}
                                    title={isDelivered ? 'Lihat detail sesi' : 'Kelola PIC'}
                                    aria-label={`Buka detail ${session.sessionId || session.id}`}
                                    className="inline-flex items-center justify-center w-7 h-7 rounded-md border border-transparent text-zinc-400 hover:text-zinc-900 hover:bg-zinc-100 hover:border-zinc-200/80 transition-colors cursor-pointer"
                                >
                                    <ArrowUpRight size={15} strokeWidth={2} />
                                </Link>
                            </TableCell>
                        </TableRow>
                    );
                })}
            </TableBody>
        </Table>
    );
}

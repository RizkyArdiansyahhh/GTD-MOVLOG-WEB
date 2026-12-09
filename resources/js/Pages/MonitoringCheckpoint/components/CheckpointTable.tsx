import { useState, useMemo, useEffect } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowUpRight } from 'lucide-react';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/ui/table';
import { DataPagination } from '@/Components/ui/pagination';
import CheckpointStatusBadge from './CheckpointStatusBadge';
import type { ShipmentCheckpointSummary } from '../types/MonitoringCheckpoint';

interface CheckpointTableProps {
    shipments: ShipmentCheckpointSummary[];
    itemsPerPage?: number;
}

export default function CheckpointTable({
    shipments,
    itemsPerPage = 8,
}: CheckpointTableProps) {
    const [currentPage, setCurrentPage] = useState(1);
    const totalPages = Math.max(1, Math.ceil(shipments.length / itemsPerPage));

    useEffect(() => {
        setCurrentPage(1);
    }, [shipments]);

    const paginatedShipments = useMemo(() => {
        const start = (currentPage - 1) * itemsPerPage;
        return shipments.slice(start, start + itemsPerPage);
    }, [shipments, currentPage, itemsPerPage]);

    if (shipments.length === 0) {
        return (
            <div className="rounded-lg border border-zinc-200/90 bg-white py-14 px-4 text-center">
                <p className="text-xs font-medium text-zinc-700">Tidak ada data pengiriman</p>
                <p className="mt-1 text-[11px] text-zinc-400 max-w-sm mx-auto">
                    Belum ada pengiriman yang terdaftar atau tidak ditemukan data yang sesuai.
                </p>
            </div>
        );
    }

    return (
        <div className="space-y-3">
            <div className="rounded-lg border border-zinc-200/90 bg-white overflow-hidden">
                <Table>
                    <TableHeader>
                        <TableRow className="hover:bg-transparent">
                            <TableHead className="pl-5">No. Penugasan</TableHead>
                            <TableHead>Pelanggan</TableHead>
                            <TableHead>Checkpoint Terkini</TableHead>
                            <TableHead>Progres</TableHead>
                            <TableHead>Pembaruan Terakhir</TableHead>
                            <TableHead className="w-12 pr-4 text-right" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {paginatedShipments.map((shipment) => {
                            const isCompleted = shipment.progressPercentage >= 100;
                            const isZero = shipment.progressPercentage === 0;
                            const detailUrl = `/monitoring-checkpoint/${shipment.assignmentNo}`;

                            return (
                                <TableRow key={shipment.id}>
                                    {/* 1. No. Penugasan */}
                                    <TableCell className="pl-5 font-medium text-zinc-900 whitespace-nowrap">
                                        {shipment.assignmentNo}
                                    </TableCell>

                                    {/* 2. Pelanggan */}
                                    <TableCell className="text-zinc-600 max-w-[200px] truncate">
                                        <span title={shipment.customerName}>
                                            {shipment.customerName || '—'}
                                        </span>
                                    </TableCell>

                                    {/* 3. Checkpoint Terkini */}
                                    <TableCell className="whitespace-nowrap">
                                        <CheckpointStatusBadge
                                            label={shipment.currentCheckpointLabel}
                                            isCompleted={isCompleted}
                                        />
                                    </TableCell>

                                    {/* 4. Progres */}
                                    <TableCell className="whitespace-nowrap">
                                        <div className="flex items-center gap-2.5">
                                            <div className="h-1.5 w-24 overflow-hidden rounded-full bg-zinc-100">
                                                <div
                                                    className="h-full rounded-full transition-all duration-300"
                                                    style={{
                                                        width: `${shipment.progressPercentage}%`,
                                                        backgroundColor: isCompleted
                                                            ? '#16A34A'
                                                            : isZero
                                                            ? '#D4D4D8'
                                                            : '#06283A',
                                                    }}
                                                />
                                            </div>
                                            <span className="text-[11px] font-medium text-zinc-600 tabular-nums">
                                                {shipment.progressPercentage}%
                                            </span>
                                        </div>
                                    </TableCell>

                                    {/* 5. Pembaruan Terakhir */}
                                    <TableCell className="text-zinc-500 whitespace-nowrap">
                                        {shipment.lastUpdatedAt
                                            ? new Date(shipment.lastUpdatedAt).toLocaleString(
                                                  'id-ID',
                                                  {
                                                      dateStyle: 'medium',
                                                      timeStyle: 'short',
                                                  }
                                              )
                                            : '—'}
                                    </TableCell>

                                    {/* 6. Aksi: Panah kanan atas (Hanya aksi ini untuk buka detail) */}
                                    <TableCell className="pr-4 text-right whitespace-nowrap">
                                        <Link
                                            href={detailUrl}
                                            title="Lihat detail checkpoint"
                                            aria-label={`Buka detail ${shipment.assignmentNo}`}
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
            </div>

            <DataPagination
                currentPage={currentPage}
                totalPages={totalPages}
                totalItems={shipments.length}
                itemsPerPage={itemsPerPage}
                onPageChange={setCurrentPage}
                itemLabel="pengiriman"
            />
        </div>
    );
}

import { useState, useMemo, useEffect } from 'react';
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
import type { MonitoringItem } from '../types/monitoringBarang';
import { StatusBadge } from './StatusBadge';
import { formatDateTime } from '../utils/formatter';

interface MonitoringTableProps {
    data: MonitoringItem[];
    onViewDetail: (item: MonitoringItem) => void;
    selectedId?: string;
    itemsPerPage?: number;
}

export function MonitoringTable({
    data,
    onViewDetail,
    selectedId,
    itemsPerPage = 8,
}: MonitoringTableProps) {
    const [currentPage, setCurrentPage] = useState(1);
    const totalPages = Math.max(1, Math.ceil(data.length / itemsPerPage));

    useEffect(() => {
        setCurrentPage(1);
    }, [data]);

    const paginatedData = useMemo(() => {
        const start = (currentPage - 1) * itemsPerPage;
        return data.slice(start, start + itemsPerPage);
    }, [data, currentPage, itemsPerPage]);

    if (data.length === 0) {
        return (
            <div className="rounded-lg border border-zinc-200/90 bg-white py-14 px-4 text-center">
                <p className="text-xs font-medium text-zinc-700">Tidak ada data pengiriman</p>
                <p className="text-[11px] text-zinc-400 mt-1">
                    Coba ubah filter status atau kata kunci pencarian.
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
                            <TableHead className="pl-5">Kontrak &amp; Penugasan</TableHead>
                            <TableHead>Muatan</TableHead>
                            <TableHead>Asal</TableHead>
                            <TableHead>Tujuan</TableHead>
                            <TableHead>Status</TableHead>
                            <TableHead>Pembaruan Terakhir</TableHead>
                            <TableHead className="w-12 pr-4 text-right" />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {paginatedData.map((item) => {
                            const cargoList =
                                item.cargos && item.cargos.length > 0 ? item.cargos : [];
                            const primaryCargo =
                                cargoList.length > 0
                                    ? cargoList[0].descriptionOfGoods
                                    : item.itemName;
                            const extraCargoCount = Math.max(0, cargoList.length - 1);
                            const isSelected = selectedId === item.id;

                            return (
                                <TableRow
                                    key={item.id}
                                    className={isSelected ? 'bg-zinc-50' : undefined}
                                >
                                    {/* 1. Kontrak & Penugasan */}
                                    <TableCell className="pl-5 whitespace-nowrap">
                                        <div className="font-medium text-zinc-900">
                                            {item.contractId && item.contractId !== '-'
                                                ? item.contractId
                                                : item.id}
                                        </div>
                                        <div className="text-[11px] text-zinc-400">
                                            {item.shippingSession || item.id}
                                        </div>
                                    </TableCell>

                                    {/* 2. Muatan */}
                                    <TableCell className="max-w-[220px]">
                                        <div className="flex items-center gap-1.5 min-w-0">
                                            <span
                                                className="text-zinc-800 truncate"
                                                title={primaryCargo}
                                            >
                                                {primaryCargo || '—'}
                                            </span>
                                            {extraCargoCount > 0 && (
                                                <span className="text-[10px] px-1.5 py-0.2 rounded-full border border-zinc-200 bg-zinc-50 text-zinc-500 shrink-0">
                                                    +{extraCargoCount}
                                                </span>
                                            )}
                                        </div>
                                    </TableCell>

                                    {/* 3. Asal */}
                                    <TableCell className="text-zinc-600 max-w-[160px] truncate">
                                        <span title={item.origin}>{item.origin || '—'}</span>
                                    </TableCell>

                                    {/* 4. Tujuan */}
                                    <TableCell className="text-zinc-600 max-w-[160px] truncate">
                                        <span title={item.destination}>
                                            {item.destination || '—'}
                                        </span>
                                    </TableCell>

                                    {/* 5. Status */}
                                    <TableCell className="whitespace-nowrap">
                                        <StatusBadge status={item.status} />
                                    </TableCell>

                                    {/* 6. Pembaruan Terakhir */}
                                    <TableCell className="text-zinc-500 whitespace-nowrap">
                                        {formatDateTime(item.lastUpdate)}
                                    </TableCell>

                                    {/* 7. Aksi (Hanya ikon panah kanan atas untuk buka detail) */}
                                    <TableCell className="pr-4 text-right whitespace-nowrap">
                                        <button
                                            type="button"
                                            onClick={() => onViewDetail(item)}
                                            title="Lihat detail kargo"
                                            aria-label={`Lihat detail ${item.contractId || item.id}`}
                                            className="inline-flex items-center justify-center w-7 h-7 rounded-md border border-transparent text-zinc-400 hover:text-zinc-900 hover:bg-zinc-100 hover:border-zinc-200/80 transition-colors cursor-pointer"
                                        >
                                            <ArrowUpRight size={15} strokeWidth={2} />
                                        </button>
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
                totalItems={data.length}
                itemsPerPage={itemsPerPage}
                onPageChange={setCurrentPage}
                itemLabel="pengiriman"
            />
        </div>
    );
}

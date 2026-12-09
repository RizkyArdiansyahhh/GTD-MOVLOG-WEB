import { useMemo, useState, useEffect } from 'react';
import { AlertCircle, ArrowUpRight, Check, Loader, Search, X } from 'lucide-react';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/ui/table';
import { DataPagination } from '@/Components/ui/pagination';
import type { AssignmentSummary } from '../types/SubmitBerkas';

interface DocumentAssignmentTableProps {
    assignments: AssignmentSummary[];
    onOpenAssignment?: (assignment: AssignmentSummary) => void;
}

type StatusFilterType = 'ALL' | 'REJECTED' | 'DRAFT' | 'PENDING' | 'VERIFIED';

const ITEMS_PER_PAGE = 8;

export function DocumentAssignmentTable({
    assignments = [],
    onOpenAssignment,
}: DocumentAssignmentTableProps) {
    const [searchQuery, setSearchQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState<StatusFilterType>('ALL');
    const [currentPage, setCurrentPage] = useState(1);

    const statusCounts = useMemo(() => {
        return {
            ALL: assignments.length,
            REJECTED: assignments.filter((a) => a.status === 'REJECTED').length,
            DRAFT: assignments.filter((a) => a.status === 'DRAFT').length,
            PENDING: assignments.filter((a) => a.status === 'PENDING').length,
            VERIFIED: assignments.filter((a) => a.status === 'VERIFIED').length,
        };
    }, [assignments]);

    const filteredData = useMemo(() => {
        return assignments.filter((item) => {
            const q = searchQuery.toLowerCase().trim();
            const matchSearch =
                !q ||
                item.customer_name.toLowerCase().includes(q) ||
                item.assignment_no_ref.toLowerCase().includes(q) ||
                Boolean(item.customer_pic && item.customer_pic.toLowerCase().includes(q));

            const matchStatus = statusFilter === 'ALL' || item.status === statusFilter;
            return matchSearch && matchStatus;
        });
    }, [assignments, searchQuery, statusFilter]);

    useEffect(() => {
        setCurrentPage(1);
    }, [searchQuery, statusFilter]);

    const totalItems = filteredData.length;
    const totalPages = Math.max(1, Math.ceil(totalItems / ITEMS_PER_PAGE));
    const startIndex = (currentPage - 1) * ITEMS_PER_PAGE;
    const paginatedData = useMemo(() => {
        return filteredData.slice(startIndex, startIndex + ITEMS_PER_PAGE);
    }, [filteredData, startIndex]);

    const renderStatusBadge = (status: string) => {
        switch (status) {
            case 'VERIFIED':
                return (
                    <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200 whitespace-nowrap">
                        <span className="w-3 h-3 rounded-full bg-emerald-500 text-white inline-flex items-center justify-center shrink-0">
                            <Check size={8} strokeWidth={3.5} />
                        </span>
                        Terverifikasi
                    </span>
                );
            case 'REJECTED':
                return (
                    <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200 whitespace-nowrap">
                        <AlertCircle size={11} className="text-rose-500 shrink-0" strokeWidth={2.2} />
                        Perlu Revisi
                    </span>
                );
            case 'PENDING':
                return (
                    <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200 whitespace-nowrap">
                        <Loader size={11} className="text-zinc-500 shrink-0" strokeWidth={2} />
                        Menunggu
                    </span>
                );
            default:
                return (
                    <span className="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200 whitespace-nowrap">
                        <span className="w-1.5 h-1.5 rounded-full bg-zinc-300 shrink-0" />
                        Draft
                    </span>
                );
        }
    };

    const filterTabs: { key: StatusFilterType; label: string }[] = [
        { key: 'ALL', label: 'Semua' },
        { key: 'REJECTED', label: 'Revisi' },
        { key: 'DRAFT', label: 'Draft' },
        { key: 'PENDING', label: 'Menunggu' },
        { key: 'VERIFIED', label: 'Terverifikasi' },
    ];

    return (
        <div className="space-y-3">
            {/* ── shadcn Toolbar: Segmented Filter + Search ── */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="inline-flex items-center bg-zinc-100/80 p-1 rounded-lg gap-0.5 overflow-x-auto self-start">
                    {filterTabs.map((tab) => {
                        const active = statusFilter === tab.key;
                        const count = statusCounts[tab.key];
                        return (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => setStatusFilter(tab.key)}
                                className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-[11px] font-medium transition-all cursor-pointer shrink-0 ${
                                    active
                                        ? 'bg-white text-zinc-900 shadow-2xs'
                                        : 'text-zinc-500 hover:text-zinc-900'
                                }`}
                            >
                                <span>{tab.label}</span>
                                <span
                                    className={`text-[10px] px-1.5 rounded-full ${
                                        active ? 'bg-zinc-100 text-zinc-700' : 'text-zinc-400'
                                    }`}
                                >
                                    {count}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <div className="relative w-full sm:w-56 shrink-0">
                    <Search
                        size={14}
                        className="absolute left-3 top-1/2 -translate-y-1/2 text-zinc-400 pointer-events-none"
                    />
                    <input
                        type="text"
                        placeholder="Cari penugasan atau pelanggan..."
                        value={searchQuery}
                        onChange={(e) => setSearchQuery(e.target.value)}
                        className="w-full h-8 pl-8 pr-7 rounded-lg border border-zinc-200 bg-white text-xs text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-400 transition-colors"
                    />
                    {searchQuery && (
                        <button
                            type="button"
                            onClick={() => setSearchQuery('')}
                            className="absolute right-2 top-1/2 -translate-y-1/2 text-zinc-400 hover:text-zinc-600 cursor-pointer"
                            aria-label="Hapus pencarian"
                        >
                            <X size={13} />
                        </button>
                    )}
                </div>
            </div>

            {/* ── shadcn Data Table Container ── */}
            <div className="rounded-lg border border-zinc-200/90 bg-white overflow-hidden">
                {filteredData.length === 0 ? (
                    <div className="py-14 px-6 text-center">
                        <p className="text-xs font-medium text-zinc-700">
                            Tidak ada penugasan ditemukan
                        </p>
                        <p className="text-[11px] text-zinc-400 mt-1 max-w-sm mx-auto">
                            {searchQuery || statusFilter !== 'ALL'
                                ? 'Coba ubah filter status atau kata kunci pencarian.'
                                : 'Pilih pelanggan di panel sebelah kanan untuk membuat pengajuan berkas baru.'}
                        </p>
                    </div>
                ) : (
                    <Table>
                        <TableHeader>
                            <TableRow className="hover:bg-transparent">
                                <TableHead className="pl-5">No. Penugasan</TableHead>
                                <TableHead>Pelanggan</TableHead>
                                <TableHead>Kelengkapan</TableHead>
                                <TableHead>Status</TableHead>
                                <TableHead className="w-12 pr-4 text-right" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {paginatedData.map((item) => {
                                const docCount = Math.min(item.total_documents || 0, 5);
                                const formattedDate = item.created_at
                                    ? new Date(item.created_at).toLocaleString('id-ID', {
                                          day: '2-digit',
                                          month: 'short',
                                          year: 'numeric',
                                          hour: '2-digit',
                                          minute: '2-digit',
                                      })
                                    : '—';

                                const actionTitle =
                                    item.status === 'REJECTED'
                                        ? 'Revisi dokumen'
                                        : item.status === 'DRAFT'
                                        ? 'Lanjutkan pengisian'
                                        : 'Lihat dokumen';

                                return (
                                    <TableRow key={item.assignment_no_ref}>
                                        {/* 1. No. Penugasan & Tanggal */}
                                        <TableCell className="pl-5 whitespace-nowrap">
                                            <div className="font-medium text-zinc-900">
                                                {item.assignment_no_ref}
                                            </div>
                                            <div className="text-[11px] text-zinc-400">
                                                {formattedDate}
                                            </div>
                                        </TableCell>

                                        {/* 2. Pelanggan & PIC */}
                                        <TableCell className="max-w-[200px]">
                                            <div
                                                className="text-zinc-800 truncate"
                                                title={item.customer_name}
                                            >
                                                {item.customer_name}
                                            </div>
                                            {item.customer_pic && (
                                                <div className="text-[11px] text-zinc-400 truncate">
                                                    {item.customer_pic}
                                                </div>
                                            )}
                                        </TableCell>

                                        {/* 3. Kelengkapan (shadcn outlined pill) */}
                                        <TableCell className="whitespace-nowrap">
                                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-normal text-zinc-600 bg-white border border-zinc-200 tabular-nums">
                                                {docCount} dari 5 dokumen
                                            </span>
                                        </TableCell>

                                        {/* 4. Status */}
                                        <TableCell className="whitespace-nowrap">
                                            {renderStatusBadge(item.status)}
                                        </TableCell>

                                        {/* 5. Aksi: Panah kanan atas (Hanya aksi ini untuk membuka dokumen) */}
                                        <TableCell className="pr-4 text-right whitespace-nowrap">
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    onOpenAssignment && onOpenAssignment(item)
                                                }
                                                title={actionTitle}
                                                aria-label={`${actionTitle} ${item.assignment_no_ref}`}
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
                )}
            </div>

            {/* ── Pagination Bar (Outside Table Card) ── */}
            <DataPagination
                currentPage={currentPage}
                totalPages={totalPages}
                totalItems={totalItems}
                itemsPerPage={ITEMS_PER_PAGE}
                onPageChange={setCurrentPage}
                itemLabel="penugasan"
            />
        </div>
    );
}

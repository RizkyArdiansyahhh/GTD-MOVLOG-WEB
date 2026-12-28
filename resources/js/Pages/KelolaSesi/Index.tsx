import { useState, useMemo } from 'react';
import { Head, usePage } from '@inertiajs/react';
import { Search, X } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import DashboardLayout from '@/Layouts/DashboardLayout';
import PageHeader from '@/Components/PageHeader';
import { mockWorkSessions } from './mockData';
import type { WorkSession, FieldWorker } from './types';
import SesiTable from './components/SesiTable';
import SesiPagination from './components/SesiPagination';
import { useAutoRefresh } from '@/hooks/useAutoRefresh';

const ITEMS_PER_PAGE = 8;

type AssignmentFilter = 'all' | 'incomplete' | 'complete' | 'completed';

interface KelolaSesiIndexProps {
    fieldWorkers?: FieldWorker[];
    sessions?: WorkSession[];
}

function getSessionPicStats(session: WorkSession) {
    const isDelivered = session.status === 'delivered' || session.status === 'selesai';
    const stages = session.stages || [];
    const totalStages = stages.length || 4;
    const assignedCount = stages.filter(
        (st) => Boolean(st.pic_user?.id) || Boolean(st.workers && st.workers.length > 0)
    ).length;
    const isPicComplete = stages.length > 0 && assignedCount === totalStages;

    return { isDelivered, assignedCount, totalStages, isPicComplete };
}

export default function KelolaSesiIndex({ sessions }: KelolaSesiIndexProps) {
    const pageProps = usePage<{ flash?: { success?: string } }>().props;
    const flash = pageProps.flash;
    const [searchQuery, setSearchQuery] = useState('');
    const [filter, setFilter] = useState<AssignmentFilter>('all');
    const [currentPage, setCurrentPage] = useState(1);

    useAutoRefresh({
        only: ['sessions'],
        intervalMs: 25000,
    });

    const activeSessions = sessions && sessions.length > 0 ? sessions : mockWorkSessions;

    const counts = useMemo(() => {
        let incomplete = 0;
        let complete = 0;
        let completed = 0;

        activeSessions.forEach((s) => {
            const { isDelivered, isPicComplete } = getSessionPicStats(s);
            if (isDelivered) {
                completed++;
            } else if (isPicComplete) {
                complete++;
            } else {
                incomplete++;
            }
        });

        return { all: activeSessions.length, incomplete, complete, completed };
    }, [activeSessions]);

    const filteredSessions = useMemo(() => {
        return activeSessions.filter((s) => {
            const { isDelivered, isPicComplete } = getSessionPicStats(s);

            if (filter === 'incomplete' && (isDelivered || isPicComplete)) return false;
            if (filter === 'complete' && (isDelivered || !isPicComplete)) return false;
            if (filter === 'completed' && !isDelivered) return false;

            if (!searchQuery.trim()) return true;
            const q = searchQuery.toLowerCase().trim();
            return (
                (s.sessionId || s.id).toLowerCase().includes(q) ||
                (s.customerName || '').toLowerCase().includes(q) ||
                (s.unitName || '').toLowerCase().includes(q) ||
                (s.petugas || '').toLowerCase().includes(q) ||
                (s.currentStage || '').toLowerCase().includes(q)
            );
        });
    }, [searchQuery, filter, activeSessions]);

    const totalPages = Math.max(1, Math.ceil(filteredSessions.length / ITEMS_PER_PAGE));
    const paginatedSessions = useMemo(() => {
        const start = (currentPage - 1) * ITEMS_PER_PAGE;
        return filteredSessions.slice(start, start + ITEMS_PER_PAGE);
    }, [filteredSessions, currentPage]);

    const handleSearchChange = (e: React.ChangeEvent<HTMLInputElement>) => {
        setSearchQuery(e.target.value);
        setCurrentPage(1);
    };

    const handleFilterChange = (next: AssignmentFilter) => {
        setFilter(next);
        setCurrentPage(1);
    };

    const filterTabs: { key: AssignmentFilter; label: string; count: number }[] = [
        { key: 'all', label: 'Semua', count: counts.all },
        { key: 'incomplete', label: 'Belum Lengkap', count: counts.incomplete },
        { key: 'complete', label: 'PIC Lengkap', count: counts.complete },
        { key: 'completed', label: 'Selesai', count: counts.completed },
    ];

    return (
        <DashboardLayout>
            <Head title="Worker Sessions — Global Trans Djaya" />

            <div className="space-y-4">
                {/* ── Page Header ── */}
                <PageHeader
                    title="Worker Sessions"
                    subtitle="Kelola penugasan petugas lapangan (PIC) pada setiap sesi pengiriman."
                />

                {/* ── Flash Message ── */}
                {flash?.success && (
                    <div className="px-4 py-2.5 rounded-lg bg-emerald-50 border border-emerald-200 text-xs font-medium text-emerald-700">
                        {flash.success}
                    </div>
                )}

                {/* ── shadcn Toolbar: Segmented Filter + Search ── */}
                <div className="flex flex-col md:flex-row md:items-center justify-between gap-3">
                    <div className="inline-flex items-center bg-zinc-100/80 p-1 rounded-lg gap-0.5 overflow-x-auto self-start">
                        {filterTabs.map((tab) => {
                            const active = filter === tab.key;
                            return (
                                <button
                                    key={tab.key}
                                    type="button"
                                    onClick={() => handleFilterChange(tab.key)}
                                    className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md text-[11px] font-medium transition-all cursor-pointer shrink-0 ${
                                        active
                                            ? 'bg-white text-zinc-900 shadow-2xs'
                                            : 'text-zinc-500 hover:text-zinc-900'
                                    }`}
                                >
                                    <span>{tab.label}</span>
                                    <span
                                        className={`text-[10px] px-1.5 rounded-full ${
                                            active
                                                ? 'bg-zinc-100 text-zinc-700'
                                                : 'text-zinc-400'
                                        }`}
                                    >
                                        {tab.count}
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
                            onChange={handleSearchChange}
                            placeholder="Cari sesi, pelanggan, atau PIC..."
                            className="w-full h-8 pl-8 pr-7 text-xs bg-white border border-zinc-200 rounded-lg text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-400 transition-colors"
                        />
                        {searchQuery && (
                            <Button
                                variant="icon"
                                size="icon-sm"
                                onClick={() => {
                                    setSearchQuery('');
                                    setCurrentPage(1);
                                }}
                                className="absolute right-1 top-1/2 -translate-y-1/2 h-6 w-6 text-zinc-400 hover:text-zinc-600"
                                aria-label="Hapus pencarian"
                                title="Hapus pencarian"
                            >
                                <X />
                            </Button>
                        )}
                    </div>
                </div>

                {/* ── shadcn Data Table Container (Crisp 1px Border, Zero Heavy Shadow) ── */}
                <div className="rounded-lg border border-zinc-200/90 bg-white overflow-hidden">
                    <SesiTable sessions={paginatedSessions} />
                </div>

                {/* ── Pagination Bar ── */}
                <SesiPagination
                    currentPage={currentPage}
                    totalPages={totalPages}
                    totalItems={filteredSessions.length}
                    itemsPerPage={ITEMS_PER_PAGE}
                    onPageChange={(page) => setCurrentPage(page)}
                />
            </div>
        </DashboardLayout>
    );
}

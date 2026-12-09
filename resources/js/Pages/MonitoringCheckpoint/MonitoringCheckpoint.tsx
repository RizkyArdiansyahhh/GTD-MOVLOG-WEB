import { useMemo, useState } from 'react';
import { Head } from '@inertiajs/react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import PageHeader from '@/Components/PageHeader';
import MonitoringTabs from '@/Components/MonitoringTabs';
import CheckpointTable from './components/CheckpointTable';
import SearchBar from './components/SearchBar';
import type { MonitoringCheckpointPageProps } from './types/MonitoringCheckpoint';
import { useAutoRefresh } from '@/hooks/useAutoRefresh';

type CheckpointFilter = 'all' | 'in_progress' | 'completed' | 'pending';

export default function MonitoringCheckpoint({ shipments }: MonitoringCheckpointPageProps) {
    const [search, setSearch] = useState('');
    const [filter, setFilter] = useState<CheckpointFilter>('all');

    useAutoRefresh({
        only: ['shipments'],
        intervalMs: 25000,
    });

    const stats = useMemo(() => {
        const total = shipments.length;
        const completed = shipments.filter((s) => s.progressPercentage >= 100).length;
        const inProgress = shipments.filter(
            (s) => s.progressPercentage > 0 && s.progressPercentage < 100
        ).length;
        const pending = shipments.filter((s) => s.progressPercentage === 0).length;
        return { total, completed, inProgress, pending };
    }, [shipments]);

    const filteredShipments = useMemo(() => {
        return shipments.filter((shipment) => {
            if (filter === 'completed' && shipment.progressPercentage < 100) return false;
            if (
                filter === 'in_progress' &&
                (shipment.progressPercentage <= 0 || shipment.progressPercentage >= 100)
            ) {
                return false;
            }
            if (filter === 'pending' && shipment.progressPercentage !== 0) return false;

            if (!search.trim()) return true;
            const keyword = search.trim().toLowerCase();
            return (
                shipment.assignmentNo.toLowerCase().includes(keyword) ||
                shipment.customerName.toLowerCase().includes(keyword) ||
                (shipment.currentCheckpointLabel || '').toLowerCase().includes(keyword)
            );
        });
    }, [shipments, filter, search]);

    const summaryCards: {
        key: CheckpointFilter;
        label: string;
        value: number;
        dotClass: string;
        helper: string;
    }[] = [
        {
            key: 'all',
            label: 'Total Pengiriman',
            value: stats.total,
            dotClass: 'bg-[#06283A]',
            helper: 'Seluruh penugasan aktif & selesai',
        },
        {
            key: 'in_progress',
            label: 'Sedang Berjalan',
            value: stats.inProgress,
            dotClass: 'bg-[#F5B800]',
            helper: 'Dalam proses checkpoint',
        },
        {
            key: 'completed',
            label: 'Selesai',
            value: stats.completed,
            dotClass: 'bg-emerald-500',
            helper: 'Tiba di Site (100%)',
        },
        {
            key: 'pending',
            label: 'Belum Dimulai',
            value: stats.pending,
            dotClass: 'bg-zinc-300',
            helper: 'Menunggu tahap awal',
        },
    ];

    const filterTabs: { key: CheckpointFilter; label: string; count: number }[] = [
        { key: 'all', label: 'Semua', count: stats.total },
        { key: 'in_progress', label: 'Sedang Berjalan', count: stats.inProgress },
        { key: 'completed', label: 'Selesai', count: stats.completed },
        { key: 'pending', label: 'Belum Dimulai', count: stats.pending },
    ];

    return (
        <DashboardLayout>
            <Head title="Checkpoint Monitoring — Global Trans Djaya" />

            <div className="space-y-4">
                <PageHeader
                    title="Checkpoint Monitoring"
                    subtitle="Pantau pergerakan kargo bertahap dari Kapal, Tongkang, Pelabuhan hingga Site tujuan."
                />

                <MonitoringTabs activeTab="checkpoint" />

                {/* ── 4 Summary Stat Cards (shadcn clean border style) ── */}
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                    {summaryCards.map((card) => {
                        const isSelected = filter === card.key;
                        return (
                            <button
                                key={card.key}
                                type="button"
                                onClick={() => setFilter(card.key)}
                                className={`text-left rounded-lg border bg-white px-4 py-3.5 transition-colors cursor-pointer ${
                                    isSelected
                                        ? 'border-zinc-400 bg-zinc-50/40'
                                        : 'border-zinc-200/90 hover:border-zinc-300'
                                }`}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-[11px] font-medium text-zinc-500">
                                        {card.label}
                                    </span>
                                    <span className={`w-1.5 h-1.5 rounded-full ${card.dotClass}`} />
                                </div>
                                <p className="mt-1.5 text-xl font-semibold tracking-tight text-zinc-900 tabular-nums">
                                    {card.value}
                                </p>
                                <p className="mt-0.5 text-[11px] text-zinc-400">{card.helper}</p>
                            </button>
                        );
                    })}
                </div>

                {/* ── shadcn Toolbar: Segmented Filter + Search ── */}
                <div className="flex flex-col md:flex-row md:items-center justify-between gap-3 pt-1">
                    <div className="inline-flex items-center bg-zinc-100/80 p-1 rounded-lg gap-0.5 overflow-x-auto self-start">
                        {filterTabs.map((tab) => {
                            const active = filter === tab.key;
                            return (
                                <button
                                    key={tab.key}
                                    type="button"
                                    onClick={() => setFilter(tab.key)}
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

                    <div className="w-full md:w-64 shrink-0">
                        <SearchBar value={search} onChange={setSearch} />
                    </div>
                </div>

                <CheckpointTable shipments={filteredShipments} />
            </div>
        </DashboardLayout>
    );
}

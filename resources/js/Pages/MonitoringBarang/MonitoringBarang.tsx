import { Head, usePage } from '@inertiajs/react';
import { useState, useMemo } from 'react';
import { Search, X } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import DashboardLayout from '@/Layouts/DashboardLayout';
import PageHeader from '@/Components/PageHeader';
import MonitoringTabs from '@/Components/MonitoringTabs';
import type { MonitoringItem } from './types/monitoringBarang';
import { MonitoringTable } from './components/MonitoringTable';
import { DetailBarangDrawer } from './components/DetailBarangDrawer';

interface MonitoringBarangProps {
    items?: MonitoringItem[];
}

type CargoFilter = 'all' | 'in_transit' | 'delivered' | 'pending';

export default function MonitoringBarang({ items: propItems }: MonitoringBarangProps) {
    const pageProps = usePage<{ items?: MonitoringItem[] }>().props;
    const items = propItems && propItems.length > 0 ? propItems : pageProps.items ?? [];
    const [selectedItem, setSelectedItem] = useState<MonitoringItem | null>(null);
    const [searchQuery, setSearchQuery] = useState('');
    const [filter, setFilter] = useState<CargoFilter>('all');

    const counts = useMemo(() => {
        let inTransit = 0;
        let delivered = 0;
        let pending = 0;
        items.forEach((item) => {
            if (item.status === 'Sampai Tujuan' || item.status === 'Delivered') delivered++;
            else if (
                item.status === 'Dalam Perjalanan' ||
                item.status === 'In Transit' ||
                item.status === 'Sampai Checkpoint'
            ) {
                inTransit++;
            } else {
                pending++;
            }
        });
        return { all: items.length, in_transit: inTransit, delivered, pending };
    }, [items]);

    const filteredItems = useMemo(() => {
        return items.filter((item) => {
            const isDelivered = item.status === 'Sampai Tujuan' || item.status === 'Delivered';
            const isInTransit =
                item.status === 'Dalam Perjalanan' ||
                item.status === 'In Transit' ||
                item.status === 'Sampai Checkpoint';

            if (filter === 'delivered' && !isDelivered) return false;
            if (filter === 'in_transit' && !isInTransit) return false;
            if (filter === 'pending' && (isDelivered || isInTransit)) return false;

            if (!searchQuery.trim()) return true;
            const q = searchQuery.toLowerCase().trim();
            const cargoNames = (item.cargos || []).map((c) => c.descriptionOfGoods).join(' ');
            return (
                (item.contractId || '').toLowerCase().includes(q) ||
                (item.shippingSession || '').toLowerCase().includes(q) ||
                (item.itemName || '').toLowerCase().includes(q) ||
                cargoNames.toLowerCase().includes(q) ||
                (item.origin || '').toLowerCase().includes(q) ||
                (item.destination || '').toLowerCase().includes(q)
            );
        });
    }, [items, filter, searchQuery]);

    const filterTabs: { key: CargoFilter; label: string; count: number }[] = [
        { key: 'all', label: 'Semua', count: counts.all },
        { key: 'in_transit', label: 'Dalam Perjalanan', count: counts.in_transit },
        { key: 'delivered', label: 'Sampai Tujuan', count: counts.delivered },
        { key: 'pending', label: 'Menunggu', count: counts.pending },
    ];

    return (
        <DashboardLayout title="Cargo Monitoring">
            <Head title="Cargo Monitoring — Global Trans Djaya" />

            <div className="space-y-4">
                <PageHeader
                    title="Cargo Monitoring"
                    subtitle="Pantau status kargo, dokumen pengiriman, dan pergerakan logistik operasional terkini."
                />

                <MonitoringTabs activeTab="cargo" />

                {/* ── shadcn Toolbar: Segmented Filter + Search ── */}
                <div className="flex flex-col md:flex-row md:items-center justify-between gap-3">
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

                    <div className="relative w-full md:w-64 shrink-0">
                        <Search
                            size={14}
                            className="absolute left-3 top-1/2 -translate-y-1/2 text-zinc-400 pointer-events-none"
                        />
                        <input
                            type="text"
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                            placeholder="Cari kontrak, muatan, atau rute..."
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

                <div className="flex gap-4">
                    <div className="flex-1 min-w-0">
                        {items.length === 0 ? (
                            <div className="rounded-lg border border-zinc-200/90 bg-white p-12 text-center">
                                <p className="text-xs font-medium text-zinc-700">
                                    Belum ada data pengiriman
                                </p>
                                <p className="text-[11px] text-zinc-400 mt-1 max-w-md mx-auto">
                                    Data kargo akan muncul setelah dokumen penugasan diajukan
                                    melalui menu Submit Documents.
                                </p>
                            </div>
                        ) : (
                            <MonitoringTable
                                data={filteredItems}
                                onViewDetail={setSelectedItem}
                                selectedId={selectedItem?.id}
                            />
                        )}
                    </div>

                    {selectedItem && (
                        <DetailBarangDrawer
                            item={selectedItem}
                            onClose={() => setSelectedItem(null)}
                        />
                    )}
                </div>
            </div>
        </DashboardLayout>
    );
}

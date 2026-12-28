import { useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { Button, buttonVariants } from '@/Components/ui/button';
import { cn } from '@/lib/utils';
import { useRealtimeUpdates } from '@/hooks/useRealtimeUpdates';
import type { CustomerShipmentListItem, PaginatedData } from '@/types/customer';
import {
    Search,
    MapPin,
    ArrowRight,
    PackageSearch,
    RotateCcw,
    Calendar,
    Building2,
    Loader2,
} from 'lucide-react';

interface MonitoringBarangProps {
    shipments: PaginatedData<CustomerShipmentListItem>;
    filters?: {
        search?: string;
        status?: string;
    };
}

export default function MonitoringBarang({ shipments, filters }: MonitoringBarangProps) {
    useRealtimeUpdates();

    const [search, setSearch] = useState(filters?.search || '');
    const [status, setStatus] = useState(filters?.status || 'all');
    const [isFiltering, setIsFiltering] = useState(false);

    const handleSearch = (e: React.FormEvent) => {
        e.preventDefault();
        applyFilters(search, status);
    };

    const handleStatusChange = (newStatus: string) => {
        setStatus(newStatus);
        applyFilters(search, newStatus);
    };

    const handleReset = () => {
        setSearch('');
        setStatus('all');
        setIsFiltering(true);
        router.get(
            '/customer/monitoring-barang',
            {},
            {
                preserveState: true,
                replace: true,
                onFinish: () => setIsFiltering(false),
            }
        );
    };

    const applyFilters = (searchQuery: string, statusFilter: string) => {
        setIsFiltering(true);
        router.get(
            '/customer/monitoring-barang',
            { search: searchQuery.trim(), status: statusFilter },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onFinish: () => setIsFiltering(false),
            }
        );
    };

    const renderStatusBadge = (statusCode: string) => {
        const s = (statusCode || '').toUpperCase();
        if (s === 'IN_PROGRESS' || s === 'IN_TRANSIT' || s === 'DALAM PERJALANAN') {
            return (
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-blue-700">
                    <span className="w-1.5 h-1.5 rounded-full bg-blue-600 animate-pulse" />
                    <span>In Transit</span>
                </span>
            );
        }
        if (s === 'COMPLETED' || s === 'DELIVERED' || s === 'TERKIRIM') {
            return (
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-emerald-700">
                    <span className="w-1.5 h-1.5 rounded-full bg-emerald-600" />
                    <span>Delivered</span>
                </span>
            );
        }
        if (s === 'CANCELLED' || s === 'DIBATALKAN') {
            return (
                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-red-700">
                    <span className="w-1.5 h-1.5 rounded-full bg-red-600" />
                    <span>Cancelled</span>
                </span>
            );
        }
        return (
            <span className="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500">
                <span className="w-1.5 h-1.5 rounded-full bg-slate-400" />
                <span>Loading Preparation</span>
            </span>
        );
    };

    const getProgressBarColor = (statusCode: string, pct: number) => {
        const s = (statusCode || '').toUpperCase();
        if (s === 'CANCELLED' || s === 'DIBATALKAN') return '#DC2626';
        if (s === 'COMPLETED' || s === 'DELIVERED' || pct >= 100) return '#059669';
        if (pct > 0) return '#06283A';
        return '#CBD5E1';
    };

    return (
        <CustomerLayout title="Cargo Monitoring">
            <Head title="Cargo Monitoring — GTD Customer Portal" />

            <div className="space-y-6">
                {/* ── Page Header ── */}
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-5 sm:p-6">
                    <h1 className="text-xl sm:text-2xl font-bold text-[#06283A] tracking-tight">
                        Cargo &amp; Fleet Monitoring
                    </h1>
                    <p className="text-xs sm:text-sm text-slate-500 mt-1 font-normal">
                        Monitor transit routes, cargo quantities, real-time shipment progress, operational updates, and estimated arrival times (ETA).
                    </p>
                </div>

                {/* ── Search & Filter Controls ── */}
                <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
                    <form onSubmit={handleSearch} className="flex flex-col sm:flex-row gap-3">
                        <div className="relative flex-1">
                            <Search
                                size={14}
                                className="absolute left-3.5 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none"
                            />
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Search Assignment No., Cargo Name, Origin / Destination..."
                                className="w-full pl-9 pr-3 py-2 rounded-lg border border-slate-200 text-xs text-slate-800 placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-[#F6C343]/60 focus:border-[#06283A]/40 bg-slate-50/70 focus:bg-white transition-all font-medium"
                            />
                        </div>

                        <select
                            value={status}
                            onChange={(e) => handleStatusChange(e.target.value)}
                            aria-label="Filter shipment status"
                            className="px-3.5 py-2 rounded-lg border border-slate-200 text-xs text-slate-800 font-semibold focus:outline-none focus:ring-2 focus:ring-[#F6C343]/60 focus:border-[#06283A]/40 bg-slate-50/70 focus:bg-white transition-all cursor-pointer"
                        >
                            <option value="all">All Statuses</option>
                            <option value="in_progress">In Transit</option>
                            <option value="completed">Delivered</option>
                            <option value="draft">Loading Preparation</option>
                            <option value="cancelled">Cancelled</option>
                        </select>

                        <Button
                            type="submit"
                            size="sm"
                            disabled={isFiltering}
                            className="bg-[#06283A] hover:bg-[#0b3b55] text-white h-[34px] px-4 cursor-pointer"
                        >
                            {isFiltering ? <Loader2 className="animate-spin" /> : <Search />}
                            <span>Search</span>
                        </Button>

                        {(search || status !== 'all') && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={handleReset}
                                disabled={isFiltering}
                                title="Reset Filter"
                                className="h-[34px]"
                            >
                                <RotateCcw />
                                <span>Reset</span>
                            </Button>
                        )}
                    </form>
                </div>

                {/* ── Shipments Table Card ── */}
                <div className={cn(
                    'bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden transition-opacity',
                    isFiltering && 'opacity-70'
                )}>
                    <div className="overflow-x-auto">
                        <table className="w-full text-left border-collapse">
                            <thead>
                                <tr className="bg-slate-50/80 border-b border-slate-200 text-[10px] font-semibold text-slate-500 uppercase tracking-wider">
                                    <th className="py-3.5 px-5">Assignment &amp; Contract</th>
                                    <th className="py-3.5 px-4">Cargo &amp; Customer</th>
                                    <th className="py-3.5 px-4">Transit Route</th>
                                    <th className="py-3.5 px-4">Progress &amp; Checkpoint</th>
                                    <th className="py-3.5 px-4">ETA &amp; Status</th>
                                    <th className="py-3.5 px-5 text-right">Action</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 text-xs font-normal">
                                {shipments.data.length === 0 ? (
                                    <tr>
                                        <td colSpan={6} className="py-14 text-center text-slate-400">
                                            <PackageSearch size={30} className="mx-auto mb-2 text-slate-300" />
                                            <p className="font-bold text-slate-700 text-xs">No cargo shipments found</p>
                                            <p className="text-[11px] text-slate-400 mt-0.5">
                                                Try adjusting your search keywords or status filter.
                                            </p>
                                        </td>
                                    </tr>
                                ) : (
                                    shipments.data.map((item) => {
                                        const pct = Math.min(100, Math.max(0, Number(item.progress_percent ?? 0)));
                                        return (
                                            <tr key={item.id} className="hover:bg-slate-50/90 transition-colors">
                                                {/* Assignment No, Contract No & Date */}
                                                <td className="py-4 px-5 whitespace-nowrap">
                                                    <div className="font-semibold text-[#06283A] font-mono text-xs">
                                                        #{item.assignment_no}
                                                    </div>
                                                    {item.contract_no && (
                                                        <div className="text-[10px] text-slate-600 mt-0.5 font-medium">
                                                            Contract: {item.contract_no}
                                                        </div>
                                                    )}
                                                    <div className="text-[10px] text-slate-400 mt-0.5 font-normal">
                                                        Registered: {item.created_at}
                                                    </div>
                                                </td>

                                                {/* Cargo, Items, Quantity & Customer */}
                                                <td className="py-4 px-4">
                                                    <div className="font-semibold text-slate-900">{item.cargo_name}</div>
                                                    <div className="text-[11px] text-slate-600 font-normal mt-0.5">
                                                        {item.units && item.units.length > 0 ? (
                                                            <span>
                                                                {item.units.map((u, i) => (
                                                                    <span key={i}>
                                                                        {i > 0 && <span className="mx-1 text-slate-300">&middot;</span>}
                                                                        {u.name} (x{u.qty})
                                                                    </span>
                                                                ))}
                                                            </span>
                                                        ) : (
                                                            <span>
                                                                {Number(item.quantity).toLocaleString('en-US')} {item.unit}
                                                            </span>
                                                        )}
                                                        {item.cargo_type && (
                                                            <span className="text-slate-400">
                                                                {' '}&middot; {item.cargo_type}
                                                            </span>
                                                        )}
                                                    </div>
                                                    {item.customer_name && (
                                                        <div className="flex items-center gap-1 text-[10px] text-slate-400 mt-0.5">
                                                            <Building2 size={10} className="shrink-0" />
                                                            <span className="truncate max-w-[200px]">{item.customer_name}</span>
                                                        </div>
                                                    )}
                                                </td>

                                                {/* Route */}
                                                <td className="py-4 px-4">
                                                    <div className="flex items-center gap-1.5 text-slate-800 text-xs font-medium max-w-[220px]">
                                                        <span className="font-semibold text-slate-900 truncate" title={item.origin}>
                                                            {item.origin}
                                                        </span>
                                                        <ArrowRight size={11} className="text-slate-400 shrink-0" />
                                                        <span className="text-slate-700 truncate" title={item.destination}>
                                                            {item.destination}
                                                        </span>
                                                    </div>
                                                </td>

                                                {/* Checkpoint & Visual Progress */}
                                                <td className="py-4 px-4 whitespace-nowrap min-w-[190px]">
                                                    <div className="flex items-center gap-1.5 text-slate-800 font-medium text-xs">
                                                        <MapPin size={13} className="text-[#F6C343] shrink-0" />
                                                        <span className="truncate max-w-[170px]">{item.current_checkpoint}</span>
                                                    </div>
                                                    <div className="mt-1.5 flex items-center gap-2 pl-4">
                                                        <div className="h-1.5 w-20 rounded-full bg-slate-200 overflow-hidden">
                                                            <div
                                                                className="h-full rounded-full transition-all duration-300"
                                                                style={{
                                                                    width: `${pct}%`,
                                                                    backgroundColor: getProgressBarColor(item.status, pct),
                                                                }}
                                                            />
                                                        </div>
                                                        <span className="text-[10px] font-semibold text-[#06283A] tabular-nums">
                                                            {pct}%
                                                        </span>
                                                        {typeof item.completed_checkpoints === 'number' &&
                                                            typeof item.total_checkpoints === 'number' && (
                                                                <span className="text-[10px] text-slate-400 tabular-nums">
                                                                    ({item.completed_checkpoints}/{item.total_checkpoints})
                                                                </span>
                                                            )}
                                                    </div>
                                                    {item.last_updated_at && (
                                                        <div className="text-[10px] text-slate-400 mt-0.5 pl-4">
                                                            Updated: {item.last_updated_at}
                                                        </div>
                                                    )}
                                                </td>

                                                {/* ETA & Status */}
                                                <td className="py-4 px-4 whitespace-nowrap space-y-1">
                                                    <div>{renderStatusBadge(item.status)}</div>
                                                    <div className="flex items-center gap-1.5 text-[11px] font-medium text-slate-600">
                                                        <Calendar size={11} className="text-slate-400 shrink-0" />
                                                        <span>ETA: {item.eta || '-'}</span>
                                                    </div>
                                                </td>

                                                {/* Action */}
                                                <td className="py-4 px-5 text-right whitespace-nowrap">
                                                    <Link
                                                        href={`/customer/shipment/${item.id}`}
                                                        className={cn(
                                                            buttonVariants({ variant: 'outline', size: 'sm' }),
                                                            'hover:bg-[#06283A] hover:text-white hover:border-[#06283A]',
                                                        )}
                                                    >
                                                        <span>DETAIL</span>
                                                        <ArrowRight />
                                                    </Link>
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>

                    {/* Pagination */}
                    {shipments.last_page > 1 && (
                        <div className="p-4 border-t border-slate-200 bg-slate-50/50 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-slate-500">
                            <div>
                                Showing <span className="font-semibold text-slate-800">{shipments.from ?? 0}</span> -{' '}
                                <span className="font-semibold text-slate-800">{shipments.to ?? 0}</span> of{' '}
                                <span className="font-semibold text-slate-800">{shipments.total}</span> total sessions
                            </div>
                            <div className="flex items-center gap-1 flex-wrap">
                                {shipments.links.map((link, idx) => (
                                    <Link
                                        key={idx}
                                        href={link.url ?? '#'}
                                        preserveState
                                        preserveScroll
                                        className={`px-3 py-1.5 rounded-lg text-xs font-semibold transition-colors ${
                                            link.active
                                                ? 'text-[#06283A] bg-[#F6C343] shadow-xs'
                                                : link.url
                                                ? 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-100'
                                                : 'text-slate-300 pointer-events-none'
                                        }`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </CustomerLayout>
    );
}

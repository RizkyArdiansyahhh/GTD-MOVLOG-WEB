import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Plus, Search, Ship, Truck as TruckIcon, X } from 'lucide-react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/ui/table';
import type { PageProps } from '@/types';

type ArmadaStatus = 'active' | 'maintenance' | 'inactive';
type TabType = 'barges' | 'trucks';

interface BargeItem {
    id: number;
    name: string;
    call_sign: string | null;
    capacity_ton: string | number;
    status: ArmadaStatus | string;
}

interface TruckItem {
    id: number;
    license_plate: string;
    brand_model: string | null;
    vendor_name: string | null;
    capacity_ton: string | number | null;
    status: ArmadaStatus | string;
}

interface MasterArmadaProps extends PageProps {
    barges: BargeItem[];
    trucks: TruckItem[];
    flash?: {
        success?: string;
        error?: string;
    };
}

const STATUS_BADGE: Record<string, { label: string; className: string }> = {
    active: {
        label: 'Aktif',
        className: 'border-emerald-200 bg-emerald-50 text-emerald-700',
    },
    maintenance: {
        label: 'Maintenance',
        className: 'border-amber-200 bg-amber-50 text-amber-800',
    },
    inactive: {
        label: 'Nonaktif',
        className: 'border-slate-200 bg-slate-100 text-slate-600',
    },
};

function formatCapacity(val: string | number | null | undefined): string {
    if (val === null || val === undefined || val === '') return '-';
    const num = Number(val);
    if (Number.isNaN(num)) return '-';
    return `${num.toLocaleString('id-ID', { maximumFractionDigits: 2 })} Ton`;
}

export default function Index() {
    const { barges = [], trucks = [], flash } = usePage<MasterArmadaProps>().props;

    const [activeTab, setActiveTab] = useState<TabType>('barges');
    const [search, setSearch] = useState('');
    const [statusFilter, setStatusFilter] = useState<'all' | ArmadaStatus>('all');
    const [togglingId, setTogglingId] = useState<string | null>(null);

    // Modal state
    const [isModalOpen, setIsModalOpen] = useState(false);
    const [editingBarge, setEditingBarge] = useState<BargeItem | null>(null);
    const [editingTruck, setEditingTruck] = useState<TruckItem | null>(null);

    const bargeForm = useForm({
        name: '',
        call_sign: '',
        capacity_ton: '',
        status: 'active' as ArmadaStatus,
    });

    const truckForm = useForm({
        license_plate: '',
        brand_model: '',
        vendor_name: '',
        capacity_ton: '',
        status: 'active' as ArmadaStatus,
    });

    const isProcessing = bargeForm.processing || truckForm.processing;

    // Close modal on Escape
    useEffect(() => {
        if (!isModalOpen) return;
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Escape' && !isProcessing) {
                setIsModalOpen(false);
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [isModalOpen, isProcessing]);

    const filteredBarges = useMemo(() => {
        const q = search.trim().toLowerCase();
        return barges.filter((b) => {
            const matchesStatus = statusFilter === 'all' || b.status === statusFilter;
            const matchesQuery =
                !q ||
                b.name.toLowerCase().includes(q) ||
                (b.call_sign ?? '').toLowerCase().includes(q);
            return matchesStatus && matchesQuery;
        });
    }, [barges, search, statusFilter]);

    const filteredTrucks = useMemo(() => {
        const q = search.trim().toLowerCase();
        return trucks.filter((t) => {
            const matchesStatus = statusFilter === 'all' || t.status === statusFilter;
            const matchesQuery =
                !q ||
                t.license_plate.toLowerCase().includes(q) ||
                (t.brand_model ?? '').toLowerCase().includes(q) ||
                (t.vendor_name ?? '').toLowerCase().includes(q);
            return matchesStatus && matchesQuery;
        });
    }, [trucks, search, statusFilter]);

    const openCreateModal = () => {
        setEditingBarge(null);
        setEditingTruck(null);
        if (activeTab === 'barges') {
            bargeForm.clearErrors();
            bargeForm.setData({
                name: '',
                call_sign: '',
                capacity_ton: '',
                status: 'active',
            });
        } else {
            truckForm.clearErrors();
            truckForm.setData({
                license_plate: '',
                brand_model: '',
                vendor_name: '',
                capacity_ton: '',
                status: 'active',
            });
        }
        setIsModalOpen(true);
    };

    const openEditBargeModal = (barge: BargeItem) => {
        setEditingTruck(null);
        setEditingBarge(barge);
        bargeForm.clearErrors();
        bargeForm.setData({
            name: barge.name,
            call_sign: barge.call_sign ?? '',
            capacity_ton:
                barge.capacity_ton !== null && barge.capacity_ton !== undefined
                    ? String(barge.capacity_ton)
                    : '',
            status: (barge.status as ArmadaStatus) || 'active',
        });
        setIsModalOpen(true);
    };

    const openEditTruckModal = (truck: TruckItem) => {
        setEditingBarge(null);
        setEditingTruck(truck);
        truckForm.clearErrors();
        truckForm.setData({
            license_plate: truck.license_plate,
            brand_model: truck.brand_model ?? '',
            vendor_name: truck.vendor_name ?? '',
            capacity_ton:
                truck.capacity_ton !== null && truck.capacity_ton !== undefined
                    ? String(truck.capacity_ton)
                    : '',
            status: (truck.status as ArmadaStatus) || 'active',
        });
        setIsModalOpen(true);
    };

    const closeModal = () => {
        if (isProcessing) return;
        setIsModalOpen(false);
    };

    const handleSubmitBarge = (e: FormEvent) => {
        e.preventDefault();
        if (editingBarge) {
            bargeForm.put(`/master-armada/barges/${editingBarge.id}`, {
                preserveScroll: true,
                onSuccess: () => setIsModalOpen(false),
            });
        } else {
            bargeForm.post('/master-armada/barges', {
                preserveScroll: true,
                onSuccess: () => setIsModalOpen(false),
            });
        }
    };

    const handleSubmitTruck = (e: FormEvent) => {
        e.preventDefault();
        if (editingTruck) {
            truckForm.put(`/master-armada/trucks/${editingTruck.id}`, {
                preserveScroll: true,
                onSuccess: () => setIsModalOpen(false),
            });
        } else {
            truckForm.post('/master-armada/trucks', {
                preserveScroll: true,
                onSuccess: () => setIsModalOpen(false),
            });
        }
    };

    const handleToggleStatus = (type: TabType, id: number) => {
        const key = `${type}-${id}`;
        setTogglingId(key);
        router.patch(
            `/master-armada/${type}/${id}/status`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setTogglingId(null),
            }
        );
    };

    const isEditing = Boolean(editingBarge || editingTruck);
    const modalType: TabType = editingBarge
        ? 'barges'
        : editingTruck
        ? 'trucks'
        : activeTab;

    return (
        <DashboardLayout>
            <Head title="Master Armada" />

            <div className="space-y-4">
                {/* Clean Header */}
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-base font-bold text-[#06283A]">
                            Master Armada
                        </h1>
                        <p className="mt-0.5 text-xs text-slate-600">
                            Kelola daftar Tongkang dan Truk aktif untuk pilihan armada di web dan mobile.
                        </p>
                    </div>
                    <button
                        type="button"
                        onClick={openCreateModal}
                        className="inline-flex items-center justify-center gap-1.5 rounded-lg bg-[#06283A] px-3.5 py-2 text-xs font-semibold text-white shadow-2xs transition hover:bg-[#093852] cursor-pointer"
                    >
                        <Plus className="h-3.5 w-3.5" />
                        Tambah {activeTab === 'barges' ? 'Tongkang' : 'Truk'}
                    </button>
                </div>

                {/* Flash Feedback */}
                {(flash?.success || flash?.error) && (
                    <div
                        className={`rounded-lg border px-3.5 py-2.5 text-xs font-medium ${
                            flash.error
                                ? 'border-red-200 bg-red-50 text-red-700'
                                : 'border-emerald-200 bg-emerald-50 text-emerald-700'
                        }`}
                    >
                        {flash.error || flash.success}
                    </div>
                )}

                {/* Main Card */}
                <div className="rounded-xl border border-slate-200 bg-white shadow-2xs">
                    {/* Tabs + Filters */}
                    <div className="flex flex-col gap-3 border-b border-slate-200 px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                        {/* Tabs */}
                        <div className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5">
                            <button
                                type="button"
                                onClick={() => setActiveTab('barges')}
                                className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition cursor-pointer ${
                                    activeTab === 'barges'
                                        ? 'bg-white text-[#06283A] shadow-2xs'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                <Ship className="h-3.5 w-3.5" />
                                Tongkang
                                <span className="rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-700">
                                    {barges.length}
                                </span>
                            </button>
                            <button
                                type="button"
                                onClick={() => setActiveTab('trucks')}
                                className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition cursor-pointer ${
                                    activeTab === 'trucks'
                                        ? 'bg-white text-[#06283A] shadow-2xs'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                <TruckIcon className="h-3.5 w-3.5" />
                                Truk
                                <span className="rounded-full bg-slate-100 px-1.5 py-0.5 text-[10px] font-semibold text-slate-700">
                                    {trucks.length}
                                </span>
                            </button>
                        </div>

                        {/* Search & Status Filter */}
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                            <div className="relative">
                                <Search className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
                                <input
                                    type="text"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder={
                                        activeTab === 'barges'
                                            ? 'Cari nama / call sign...'
                                            : 'Cari plat / merek / vendor...'
                                    }
                                    className="w-full rounded-lg border border-slate-200 bg-white py-1.5 pl-8 pr-3 text-xs text-slate-900 placeholder:text-slate-400 focus:border-[#06283A] focus:outline-hidden sm:w-56"
                                />
                            </div>
                            <select
                                value={statusFilter}
                                onChange={(e) =>
                                    setStatusFilter(e.target.value as 'all' | ArmadaStatus)
                                }
                                className="rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 focus:border-[#06283A] focus:outline-hidden"
                            >
                                <option value="all">Semua Status</option>
                                <option value="active">Aktif</option>
                                <option value="maintenance">Maintenance</option>
                                <option value="inactive">Nonaktif</option>
                            </select>
                        </div>
                    </div>

                    {/* Table (using shared @/Components/ui/table) */}
                    {activeTab === 'barges' ? (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Nama Tongkang</TableHead>
                                    <TableHead>Call Sign</TableHead>
                                    <TableHead>Kapasitas</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead className="text-right">Aksi</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {filteredBarges.length === 0 ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="py-8 text-center text-zinc-500"
                                        >
                                            Belum ada data tongkang yang sesuai.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    filteredBarges.map((barge) => {
                                        const badge =
                                            STATUS_BADGE[barge.status] ?? STATUS_BADGE.inactive;
                                        const isToggling = togglingId === `barges-${barge.id}`;
                                        return (
                                            <TableRow key={barge.id}>
                                                <TableCell className="font-semibold text-zinc-900">
                                                    {barge.name}
                                                </TableCell>
                                                <TableCell className="text-zinc-700">
                                                    {barge.call_sign || '-'}
                                                </TableCell>
                                                <TableCell className="tabular-nums text-zinc-700">
                                                    {formatCapacity(barge.capacity_ton)}
                                                </TableCell>
                                                <TableCell>
                                                    <span
                                                        className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-medium ${badge.className}`}
                                                    >
                                                        {badge.label}
                                                    </span>
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    <div className="inline-flex items-center gap-1.5">
                                                        <button
                                                            type="button"
                                                            onClick={() => openEditBargeModal(barge)}
                                                            className="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 transition hover:bg-slate-50 cursor-pointer"
                                                        >
                                                            <Pencil className="h-3 w-3" />
                                                            Edit
                                                        </button>
                                                        <button
                                                            type="button"
                                                            disabled={isToggling}
                                                            onClick={() =>
                                                                handleToggleStatus('barges', barge.id)
                                                            }
                                                            className={`rounded-md border px-2.5 py-1 text-[11px] font-medium transition cursor-pointer disabled:opacity-50 ${
                                                                barge.status === 'active'
                                                                    ? 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                                                                    : 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100'
                                                            }`}
                                                        >
                                                            {barge.status === 'active'
                                                                ? 'Nonaktifkan'
                                                                : 'Aktifkan'}
                                                        </button>
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })
                                )}
                            </TableBody>
                        </Table>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Plat Nomor</TableHead>
                                    <TableHead>Merek / Model</TableHead>
                                    <TableHead>Vendor</TableHead>
                                    <TableHead>Kapasitas</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead className="text-right">Aksi</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {filteredTrucks.length === 0 ? (
                                    <TableRow>
                                        <TableCell
                                            colSpan={6}
                                            className="py-8 text-center text-zinc-500"
                                        >
                                            Belum ada data truk yang sesuai.
                                        </TableCell>
                                    </TableRow>
                                ) : (
                                    filteredTrucks.map((truck) => {
                                        const badge =
                                            STATUS_BADGE[truck.status] ?? STATUS_BADGE.inactive;
                                        const isToggling = togglingId === `trucks-${truck.id}`;
                                        return (
                                            <TableRow key={truck.id}>
                                                <TableCell className="font-semibold text-zinc-900">
                                                    {truck.license_plate}
                                                </TableCell>
                                                <TableCell className="text-zinc-700">
                                                    {truck.brand_model || '-'}
                                                </TableCell>
                                                <TableCell className="text-zinc-700">
                                                    {truck.vendor_name || '-'}
                                                </TableCell>
                                                <TableCell className="tabular-nums text-zinc-700">
                                                    {formatCapacity(truck.capacity_ton)}
                                                </TableCell>
                                                <TableCell>
                                                    <span
                                                        className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-medium ${badge.className}`}
                                                    >
                                                        {badge.label}
                                                    </span>
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    <div className="inline-flex items-center gap-1.5">
                                                        <button
                                                            type="button"
                                                            onClick={() => openEditTruckModal(truck)}
                                                            className="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 transition hover:bg-slate-50 cursor-pointer"
                                                        >
                                                            <Pencil className="h-3 w-3" />
                                                            Edit
                                                        </button>
                                                        <button
                                                            type="button"
                                                            disabled={isToggling}
                                                            onClick={() =>
                                                                handleToggleStatus('trucks', truck.id)
                                                            }
                                                            className={`rounded-md border px-2.5 py-1 text-[11px] font-medium transition cursor-pointer disabled:opacity-50 ${
                                                                truck.status === 'active'
                                                                    ? 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50'
                                                                    : 'border-emerald-200 bg-emerald-50 text-emerald-700 hover:bg-emerald-100'
                                                            }`}
                                                        >
                                                            {truck.status === 'active'
                                                                ? 'Nonaktifkan'
                                                                : 'Aktifkan'}
                                                        </button>
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })
                                )}
                            </TableBody>
                        </Table>
                    )}
                </div>
            </div>

            {/* Clean Add/Edit Modal */}
            {isModalOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4"
                    onClick={closeModal}
                >
                    <div
                        className="w-full max-w-md rounded-xl border border-slate-200 bg-white shadow-lg"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between border-b border-slate-200 px-4 py-3">
                            <h2 className="text-sm font-bold text-[#06283A]">
                                {isEditing ? 'Edit' : 'Tambah'}{' '}
                                {modalType === 'barges' ? 'Tongkang' : 'Truk'}
                            </h2>
                            <button
                                type="button"
                                onClick={closeModal}
                                className="rounded-md p-1 text-slate-400 transition hover:bg-slate-100 hover:text-slate-700 cursor-pointer"
                            >
                                <X className="h-4 w-4" />
                            </button>
                        </div>

                        {modalType === 'barges' ? (
                            <form onSubmit={handleSubmitBarge} className="space-y-3 p-4">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-slate-700">
                                        Nama Tongkang <span className="text-red-500">*</span>
                                    </label>
                                    <input
                                        type="text"
                                        value={bargeForm.data.name}
                                        onChange={(e) => bargeForm.setData('name', e.target.value)}
                                        placeholder="Contoh: TB. Maritim Sejahtera 05"
                                        className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                        required
                                    />
                                    {bargeForm.errors.name && (
                                        <p className="mt-1 text-[11px] text-red-600">
                                            {bargeForm.errors.name}
                                        </p>
                                    )}
                                </div>

                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-slate-700">
                                            Call Sign
                                        </label>
                                        <input
                                            type="text"
                                            value={bargeForm.data.call_sign}
                                            onChange={(e) =>
                                                bargeForm.setData('call_sign', e.target.value)
                                            }
                                            placeholder="Opsional"
                                            className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                        />
                                        {bargeForm.errors.call_sign && (
                                            <p className="mt-1 text-[11px] text-red-600">
                                                {bargeForm.errors.call_sign}
                                            </p>
                                        )}
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-slate-700">
                                            Kapasitas (Ton)
                                        </label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={bargeForm.data.capacity_ton}
                                            onChange={(e) =>
                                                bargeForm.setData('capacity_ton', e.target.value)
                                            }
                                            placeholder="0"
                                            className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                        />
                                        {bargeForm.errors.capacity_ton && (
                                            <p className="mt-1 text-[11px] text-red-600">
                                                {bargeForm.errors.capacity_ton}
                                            </p>
                                        )}
                                    </div>
                                </div>

                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-slate-700">
                                        Status
                                    </label>
                                    <select
                                        value={bargeForm.data.status}
                                        onChange={(e) =>
                                            bargeForm.setData(
                                                'status',
                                                e.target.value as ArmadaStatus
                                            )
                                        }
                                        className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                    >
                                        <option value="active">Aktif</option>
                                        <option value="maintenance">Maintenance</option>
                                        <option value="inactive">Nonaktif</option>
                                    </select>
                                    {bargeForm.errors.status && (
                                        <p className="mt-1 text-[11px] text-red-600">
                                            {bargeForm.errors.status}
                                        </p>
                                    )}
                                </div>

                                <div className="flex items-center justify-end gap-2 border-t border-slate-100 pt-3">
                                    <button
                                        type="button"
                                        onClick={closeModal}
                                        disabled={bargeForm.processing}
                                        className="rounded-lg border border-slate-200 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 transition hover:bg-slate-50 cursor-pointer"
                                    >
                                        Batal
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={bargeForm.processing}
                                        className="rounded-lg bg-[#06283A] px-4 py-1.5 text-xs font-semibold text-white transition hover:bg-[#093852] disabled:opacity-50 cursor-pointer"
                                    >
                                        {bargeForm.processing ? 'Menyimpan...' : 'Simpan'}
                                    </button>
                                </div>
                            </form>
                        ) : (
                            <form onSubmit={handleSubmitTruck} className="space-y-3 p-4">
                                <div>
                                    <label className="mb-1 block text-xs font-semibold text-slate-700">
                                        Plat Nomor <span className="text-red-500">*</span>
                                    </label>
                                    <input
                                        type="text"
                                        value={truckForm.data.license_plate}
                                        onChange={(e) =>
                                            truckForm.setData(
                                                'license_plate',
                                                e.target.value.toUpperCase()
                                            )
                                        }
                                        placeholder="Contoh: B 9123 XYZ"
                                        className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                        required
                                    />
                                    {truckForm.errors.license_plate && (
                                        <p className="mt-1 text-[11px] text-red-600">
                                            {truckForm.errors.license_plate}
                                        </p>
                                    )}
                                </div>

                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-slate-700">
                                            Merek / Model
                                        </label>
                                        <input
                                            type="text"
                                            value={truckForm.data.brand_model}
                                            onChange={(e) =>
                                                truckForm.setData('brand_model', e.target.value)
                                            }
                                            placeholder="Contoh: Hino Ranger"
                                            className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                        />
                                        {truckForm.errors.brand_model && (
                                            <p className="mt-1 text-[11px] text-red-600">
                                                {truckForm.errors.brand_model}
                                            </p>
                                        )}
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-slate-700">
                                            Vendor
                                        </label>
                                        <input
                                            type="text"
                                            value={truckForm.data.vendor_name}
                                            onChange={(e) =>
                                                truckForm.setData('vendor_name', e.target.value)
                                            }
                                            placeholder="Opsional"
                                            className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                        />
                                        {truckForm.errors.vendor_name && (
                                            <p className="mt-1 text-[11px] text-red-600">
                                                {truckForm.errors.vendor_name}
                                            </p>
                                        )}
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-slate-700">
                                            Kapasitas (Ton)
                                        </label>
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            value={truckForm.data.capacity_ton}
                                            onChange={(e) =>
                                                truckForm.setData('capacity_ton', e.target.value)
                                            }
                                            placeholder="Opsional"
                                            className="w-full rounded-lg border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                        />
                                        {truckForm.errors.capacity_ton && (
                                            <p className="mt-1 text-[11px] text-red-600">
                                                {truckForm.errors.capacity_ton}
                                            </p>
                                        )}
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-semibold text-slate-700">
                                            Status
                                        </label>
                                        <select
                                            value={truckForm.data.status}
                                            onChange={(e) =>
                                                truckForm.setData(
                                                    'status',
                                                    e.target.value as ArmadaStatus
                                                )
                                            }
                                            className="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-900 focus:border-[#06283A] focus:outline-hidden"
                                        >
                                            <option value="active">Aktif</option>
                                            <option value="maintenance">Maintenance</option>
                                            <option value="inactive">Nonaktif</option>
                                        </select>
                                        {truckForm.errors.status && (
                                            <p className="mt-1 text-[11px] text-red-600">
                                                {truckForm.errors.status}
                                            </p>
                                        )}
                                    </div>
                                </div>

                                <div className="flex items-center justify-end gap-2 border-t border-slate-100 pt-3">
                                    <button
                                        type="button"
                                        onClick={closeModal}
                                        disabled={truckForm.processing}
                                        className="rounded-lg border border-slate-200 bg-white px-3.5 py-1.5 text-xs font-medium text-slate-700 transition hover:bg-slate-50 cursor-pointer"
                                    >
                                        Batal
                                    </button>
                                    <button
                                        type="submit"
                                        disabled={truckForm.processing}
                                        className="rounded-lg bg-[#06283A] px-4 py-1.5 text-xs font-semibold text-white transition hover:bg-[#093852] disabled:opacity-50 cursor-pointer"
                                    >
                                        {truckForm.processing ? 'Menyimpan...' : 'Simpan'}
                                    </button>
                                </div>
                            </form>
                        )}
                    </div>
                </div>
            )}
        </DashboardLayout>
    );
}

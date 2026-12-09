import { useState, useEffect } from 'react';
import { X, Ship, Truck, AlertCircle, Plus, Loader2 } from 'lucide-react';
import { router } from '@inertiajs/react';
import type { SessionStage } from '../types';

interface AddMovementModalProps {
    sessionId: string;
    stage: SessionStage;
    isOpen: boolean;
    onClose: () => void;
}

interface MasterBarge {
    id: number;
    name: string;
    capacity_ton: number;
    call_sign?: string;
}

interface MasterTruck {
    id: number;
    license_plate: string;
    brand_model?: string;
    vendor_name?: string;
    capacity_ton?: number;
}

export default function AddMovementModal({ sessionId, stage, isOpen, onClose }: AddMovementModalProps) {
    const isStep1 = stage.stage_order === 1;
    const isStep3 = stage.stage_order === 3;

    const [movementName, setMovementName] = useState('');
    const [allocatedQuantity, setAllocatedQuantity] = useState<string>('');
    const [parentMovementId, setParentMovementId] = useState(
        stage.available_parents && stage.available_parents.length === 1
            ? stage.available_parents[0].id
            : ''
    );

    // Master dropdown states
    const [barges, setBarges] = useState<MasterBarge[]>([]);
    const [trucks, setTrucks] = useState<MasterTruck[]>([]);
    const [isLoadingMaster, setIsLoadingMaster] = useState(false);
    const [selectedMasterId, setSelectedMasterId] = useState<string>('');

    const [isSubmitting, setIsSubmitting] = useState(false);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);

    // Load master data when modal opens
    useEffect(() => {
        if (!isOpen) return;

        setIsLoadingMaster(true);
        const endpoint = isStep1 ? '/master/barges' : isStep3 ? '/master/trucks' : null;

        if (endpoint) {
            fetch(endpoint)
                .then((res) => res.json())
                .then((json) => {
                    if (json.success && Array.isArray(json.data)) {
                        if (isStep1) setBarges(json.data);
                        if (isStep3) setTrucks(json.data);
                    }
                })
                .catch(() => {
                    // Fallback or silent fail
                })
                .finally(() => {
                    setIsLoadingMaster(false);
                });
        } else {
            setIsLoadingMaster(false);
        }
    }, [isOpen, isStep1, isStep3]);

    if (!isOpen) return null;

    const handleSelectBarge = (bargeId: string) => {
        setSelectedMasterId(bargeId);
        const selected = barges.find((b) => String(b.id) === bargeId);
        if (selected) {
            setMovementName(selected.name);
            setAllocatedQuantity(String(selected.capacity_ton || ''));
        } else {
            setMovementName('');
            setAllocatedQuantity('');
        }
    };

    const handleSelectTruck = (truckId: string) => {
        setSelectedMasterId(truckId);
        const selected = trucks.find((t) => String(t.id) === truckId);
        if (selected) {
            const displayName = selected.vendor_name
                ? `${selected.license_plate} (${selected.vendor_name})`
                : selected.license_plate;
            setMovementName(displayName);
            if (selected.capacity_ton) {
                setAllocatedQuantity(String(selected.capacity_ton));
            }
        } else {
            setMovementName('');
            setAllocatedQuantity('');
        }
    };

    const handleSubmit = (e: React.FormEvent) => {
        e.preventDefault();
        setErrorMessage(null);

        if (!movementName.trim()) {
            setErrorMessage(isStep1 ? 'Pilih armada Tongkang dari master data.' : 'Pilih armada Truk dari master data.');
            return;
        }

        if (isStep3 && !parentMovementId) {
            setErrorMessage('Armada truk wajib memilih armada Tongkang asal muatan.');
            return;
        }

        setIsSubmitting(true);

        router.post(
            `/sesi-pekerja/${sessionId}/stages/${stage.id}/movements`,
            {
                movement_name: movementName.trim(),
                barge_id: isStep1 && selectedMasterId ? parseInt(selectedMasterId, 10) : null,
                truck_id: isStep3 && selectedMasterId ? parseInt(selectedMasterId, 10) : null,
                parent_movement_id: isStep3 ? parentMovementId : null,
                allocated_quantity: allocatedQuantity ? parseFloat(allocatedQuantity) : null,
            },
            {
                onSuccess: () => {
                    setIsSubmitting(false);
                    setMovementName('');
                    setAllocatedQuantity('');
                    setSelectedMasterId('');
                    onClose();
                },
                onError: (errors) => {
                    setIsSubmitting(false);
                    setErrorMessage(errors.movement || errors.stage || 'Gagal mendaftarkan armada.');
                },
                preserveScroll: true,
            }
        );
    };

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-900/60 backdrop-blur-sm animate-in fade-in duration-200">
            <div className="relative w-full max-w-md bg-white rounded-2xl shadow-2xl border border-slate-100 overflow-hidden">
                {/* Header */}
                <div className="flex items-center justify-between px-6 py-4 border-b border-slate-100 bg-slate-50/50">
                    <div className="flex items-center gap-2.5">
                        <div className="w-8 h-8 rounded-xl bg-amber-500/10 border border-amber-500/20 flex items-center justify-center text-[#F5B800]">
                            {isStep1 ? <Ship size={18} /> : <Truck size={18} />}
                        </div>
                        <div>
                            <h3 className="text-base font-bold text-[#06283A]">
                                {isStep1 ? 'Tambah Armada Tongkang / LCT' : 'Tambah Armada Truk'}
                            </h3>
                            <p className="text-xs text-slate-500">
                                {stage.stage_name} (Tahap {stage.stage_order})
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="w-8 h-8 rounded-lg text-slate-400 hover:text-slate-600 hover:bg-slate-100 flex items-center justify-center transition-colors"
                    >
                        <X size={18} />
                    </button>
                </div>

                {/* Form */}
                <form onSubmit={handleSubmit} className="p-6 space-y-4">
                    {errorMessage && (
                        <div className="p-3 bg-rose-50 border border-rose-200 rounded-xl flex items-start gap-2 text-xs text-rose-700">
                            <AlertCircle size={16} className="shrink-0 mt-0.5" />
                            <span>{errorMessage}</span>
                        </div>
                    )}

                    {/* Master Dropdown for Step 1 Barge */}
                    {isStep1 && (
                        <div>
                            <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                                Pilih Tongkang / LCT (Master Data) <span className="text-rose-500">*</span>
                            </label>
                            {isLoadingMaster ? (
                                <div className="flex items-center gap-2 py-2 text-xs text-slate-500">
                                    <Loader2 size={14} className="animate-spin text-[#F5B800]" />
                                    <span>Memuat master data tongkang...</span>
                                </div>
                            ) : barges.length > 0 ? (
                                <select
                                    value={selectedMasterId}
                                    onChange={(e) => handleSelectBarge(e.target.value)}
                                    className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] transition-all"
                                >
                                    <option value="">-- Pilih Armada Tongkang --</option>
                                    {barges.map((b) => (
                                        <option key={b.id} value={b.id}>
                                            {b.name} (Kapasitas: {b.capacity_ton} Ton)
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <div className="p-3 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-500">
                                    Tidak ada data armada Tongkang aktif di master database.
                                </div>
                            )}
                        </div>
                    )}

                    {/* Master Dropdown for Step 3 Truck */}
                    {isStep3 && (
                        <div>
                            <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                                Pilih Armada Truk (Master Data) <span className="text-rose-500">*</span>
                            </label>
                            {isLoadingMaster ? (
                                <div className="flex items-center gap-2 py-2 text-xs text-slate-500">
                                    <Loader2 size={14} className="animate-spin text-[#F5B800]" />
                                    <span>Memuat master data armada truk...</span>
                                </div>
                            ) : trucks.length > 0 ? (
                                <select
                                    value={selectedMasterId}
                                    onChange={(e) => handleSelectTruck(e.target.value)}
                                    className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] transition-all"
                                >
                                    <option value="">-- Pilih Armada Truk --</option>
                                    {trucks.map((t) => (
                                        <option key={t.id} value={t.id}>
                                            {t.license_plate} {t.brand_model ? `(${t.brand_model})` : ''} - {t.vendor_name || 'Vendor Internal'}
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <div className="p-3 bg-slate-50 border border-slate-200 rounded-xl text-xs text-slate-500">
                                    Tidak ada armada Truk aktif di master database.
                                </div>
                            )}
                        </div>
                    )}

                    {/* Capacity / Allocated Quantity (Default from master, editable per movement!) */}
                    <div>
                        <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                            Kapasitas / Alokasi Muatan (Ton)
                            <span className="ml-1 text-[10px] font-normal text-slate-400">
                                (Default dari master, dapat diedit per armada)
                            </span>
                        </label>
                        <input
                            type="number"
                            step="0.01"
                            placeholder="contoh: 3000"
                            value={allocatedQuantity}
                            onChange={(e) => setAllocatedQuantity(e.target.value)}
                            className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] transition-all"
                        />
                    </div>

                    {/* Step 3 Parent Tongkang Lineage */}
                    {isStep3 && (
                        <div>
                            <label className="block text-xs font-semibold text-slate-700 mb-1.5">
                                Tongkang Asal Muatan <span className="text-rose-500">*</span>
                            </label>
                            {stage.available_parents && stage.available_parents.length > 0 ? (
                                <select
                                    value={parentMovementId}
                                    onChange={(e) => setParentMovementId(e.target.value)}
                                    className="w-full px-3.5 py-2.5 bg-slate-50 border border-slate-200 rounded-xl text-sm text-[#06283A] focus:outline-none focus:ring-2 focus:ring-[#F5B800]/20 focus:border-[#F5B800] transition-all"
                                >
                                    <option value="">-- Pilih Tongkang Asal --</option>
                                    {stage.available_parents.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.movement_name}
                                        </option>
                                    ))}
                                </select>
                            ) : (
                                <div className="p-3 bg-amber-50 border border-amber-200 rounded-xl text-xs text-amber-800">
                                    Belum ada armada Tongkang yang terdaftar pada Tahap 1. Daftarkan Tongkang di Tahap 1 terlebih dahulu.
                                </div>
                            )}
                        </div>
                    )}

                    {/* Action Buttons */}
                    <div className="flex items-center justify-end gap-3 pt-4 border-t border-slate-100">
                        <button
                            type="button"
                            onClick={onClose}
                            className="px-4 py-2 text-xs font-semibold text-slate-600 bg-slate-100 hover:bg-slate-200 rounded-xl transition-colors"
                        >
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={isSubmitting || !movementName}
                            className="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-bold text-slate-900 bg-[#F5B800] hover:bg-[#E5AC00] rounded-xl shadow-sm hover:shadow transition-all disabled:opacity-50"
                        >
                            <Plus size={14} />
                            {isSubmitting ? 'Mendaftarkan...' : 'Daftarkan Armada'}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}

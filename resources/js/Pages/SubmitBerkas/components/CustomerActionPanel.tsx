import React, { useState } from 'react';
import { Button } from '@/Components/ui/button';
import type { Customer } from '../types/SubmitBerkas';

interface CustomerActionPanelProps {
    customers: Customer[];
    selectedCustomer: Customer | null;
    onSelectCustomer: (customer: Customer) => void;
    onOpenCreateModal: () => void;
    onStartWizard: () => void;
    isLoading?: boolean;
}

export function CustomerActionPanel({
    customers = [],
    selectedCustomer,
    onSelectCustomer,
    onOpenCreateModal,
    onStartWizard,
    isLoading = false,
}: CustomerActionPanelProps) {
    const [searchQuery, setSearchQuery] = useState('');

    const filteredCustomers = customers.filter(
        (c) =>
            c.companyName.toLowerCase().includes(searchQuery.toLowerCase()) ||
            c.picName?.toLowerCase().includes(searchQuery.toLowerCase())
    );

    return (
        <div className="bg-white rounded-xl border border-slate-200/90 shadow-2xs overflow-hidden flex flex-col">
            {/* Header Panel */}
            <div className="p-5 border-b border-slate-100 flex items-start justify-between gap-3">
                <div>
                    <h3 className="text-base font-bold text-[#06283A] tracking-tight">
                        Mulai Penugasan
                    </h3>
                    <p className="text-xs text-slate-500 mt-0.5">
                        Pilih customer untuk pengajuan dokumen baru.
                    </p>
                </div>

                <Button
                    variant="outline"
                    size="sm"
                    onClick={onOpenCreateModal}
                    className="shrink-0"
                >
                    + Customer Baru
                </Button>
            </div>

            {/* Body: Search & Fixed-Height Customer List */}
            <div className="p-5 space-y-3.5">
                <input
                    type="text"
                    placeholder={`Cari dari ${customers.length} customer terdaftar...`}
                    value={searchQuery}
                    onChange={(e) => setSearchQuery(e.target.value)}
                    className="w-full px-3.5 py-2 rounded-lg border border-slate-200 bg-slate-50/60 text-xs text-slate-800 placeholder:text-slate-400 focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#06283A]/15 focus:border-[#06283A] transition-all"
                />

                {/* Fixed-height list agar tinggi card selalu stabil dan tidak memanjang ke bawah */}
                <div className="h-64 overflow-y-auto space-y-1.5 pr-1">
                    {filteredCustomers.length === 0 ? (
                        <div className="h-full flex flex-col items-center justify-center text-center px-4 rounded-lg border border-dashed border-slate-200 bg-slate-50/40">
                            <p className="text-xs text-slate-400">Customer tidak ditemukan.</p>
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={onOpenCreateModal}
                                className="mt-1 underline underline-offset-2"
                            >
                                Tambah customer baru
                            </Button>
                        </div>
                    ) : (
                        filteredCustomers.map((cust) => {
                            const isSelected = selectedCustomer?.id === cust.id;
                            return (
                                <button
                                    key={cust.id}
                                    type="button"
                                    onClick={() => onSelectCustomer(cust)}
                                    className={`w-full text-left px-3.5 py-2.5 rounded-lg border transition-all cursor-pointer flex items-center justify-between gap-3 ${
                                        isSelected
                                            ? 'border-[#06283A] bg-slate-50/90 shadow-2xs'
                                            : 'border-slate-200/70 bg-white hover:border-slate-300 hover:bg-slate-50/40'
                                    }`}
                                >
                                    <div className="min-w-0 flex-1">
                                        <div
                                            className={`text-xs font-bold truncate ${
                                                isSelected ? 'text-[#06283A]' : 'text-slate-800'
                                            }`}
                                        >
                                            {cust.companyName}
                                        </div>
                                        <div className="text-[11px] text-slate-400 truncate mt-0.5">
                                            <span>PIC: {cust.picName || '—'}</span>
                                            {cust.phone && <span> • {cust.phone}</span>}
                                        </div>
                                    </div>

                                    {/* Radio Indicator */}
                                    <span
                                        className={`w-4 h-4 rounded-full border flex items-center justify-center shrink-0 transition-colors ${
                                            isSelected
                                                ? 'border-[#06283A] bg-[#06283A]'
                                                : 'border-slate-300 bg-white'
                                        }`}
                                    >
                                        {isSelected && (
                                            <span className="w-1.5 h-1.5 rounded-full bg-[#F5B800]" />
                                        )}
                                    </span>
                                </button>
                            );
                        })
                    )}
                </div>
            </div>

            {/* Footer Tetap (Tidak memanjang saat memilih customer) */}
            <div className="px-5 py-4 bg-slate-50/60 border-t border-slate-100 space-y-2.5">
                <div className="flex items-center justify-between text-[11px] h-4">
                    <span className="text-slate-400 font-medium">Terpilih:</span>
                    <span className="font-bold text-[#06283A] truncate max-w-[200px]">
                        {selectedCustomer ? selectedCustomer.companyName : 'Belum dipilih'}
                    </span>
                </div>

                <Button
                    variant="primary"
                    size="lg"
                    onClick={onStartWizard}
                    disabled={!selectedCustomer}
                    loading={isLoading}
                    className="w-full"
                >
                    {isLoading ? 'Menyiapkan Penugasan...' : 'Mulai Pengisian Dokumen'}
                </Button>
            </div>
        </div>
    );
}

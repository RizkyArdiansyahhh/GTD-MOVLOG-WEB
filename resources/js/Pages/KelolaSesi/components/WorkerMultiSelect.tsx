import { useState, useRef, useEffect, useMemo } from 'react';
import { ChevronDown, Search, Check, X } from 'lucide-react';
import type { FieldWorker } from '../types';

interface WorkerMultiSelectProps {
    fieldWorkers?: FieldWorker[];
    workers?: FieldWorker[];
    value: string[];
    onChange: (ids: string[]) => void;
    disabled?: boolean;
    placeholder?: string;
}

export default function WorkerMultiSelect({
    fieldWorkers = [],
    workers = [],
    value = [],
    onChange,
    disabled = false,
    placeholder = 'Pilih petugas lapangan...',
}: WorkerMultiSelectProps) {
    const [isOpen, setIsOpen] = useState(false);
    const [searchQuery, setSearchQuery] = useState('');
    const containerRef = useRef<HTMLDivElement>(null);
    const searchInputRef = useRef<HTMLInputElement>(null);

    const availableWorkers = useMemo(() => {
        if (Array.isArray(fieldWorkers) && fieldWorkers.length > 0) return fieldWorkers;
        if (Array.isArray(workers) && workers.length > 0) return workers;
        return [];
    }, [fieldWorkers, workers]);

    const selectedWorkers = useMemo(() => {
        return value
            .map((id) => availableWorkers.find((w) => w.id === id))
            .filter((w): w is FieldWorker => Boolean(w));
    }, [availableWorkers, value]);

    const filteredWorkers = useMemo(() => {
        if (!searchQuery.trim()) return availableWorkers;
        const q = searchQuery.toLowerCase().trim();
        return availableWorkers.filter(
            (w) =>
                w.name.toLowerCase().includes(q) ||
                (w.email && w.email.toLowerCase().includes(q)) ||
                (w.phone && w.phone.toLowerCase().includes(q))
        );
    }, [availableWorkers, searchQuery]);

    useEffect(() => {
        const handleClickOutside = (e: MouseEvent) => {
            if (containerRef.current && !containerRef.current.contains(e.target as Node)) {
                setIsOpen(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    useEffect(() => {
        if (isOpen && searchInputRef.current) {
            searchInputRef.current.focus();
        }
    }, [isOpen]);

    const toggleWorker = (workerId: string) => {
        if (value.includes(workerId)) {
            onChange(value.filter((id) => id !== workerId));
        } else {
            onChange([...value, workerId]);
        }
    };

    const removeWorker = (workerId: string, e: React.MouseEvent) => {
        e.stopPropagation();
        onChange(value.filter((id) => id !== workerId));
    };

    return (
        <div ref={containerRef} className="relative w-full">
            <div
                onClick={() => {
                    if (!disabled) setIsOpen((prev) => !prev);
                }}
                className={`min-h-[42px] w-full px-3.5 py-2 border rounded-xl text-sm flex items-center justify-between gap-2 transition-all ${
                    disabled
                        ? 'bg-slate-50 border-slate-200/80 cursor-not-allowed'
                        : isOpen
                        ? 'bg-white border-[#06283A] ring-2 ring-[#06283A]/10 cursor-pointer'
                        : 'bg-[#F8FAFC] border-slate-200 hover:border-slate-300 cursor-pointer'
                }`}
            >
                <div className="flex flex-wrap items-center gap-1.5 flex-1 min-w-0">
                    {selectedWorkers.length > 0 ? (
                        selectedWorkers.map((worker) => (
                            <span
                                key={worker.id}
                                className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-xs font-semibold bg-white text-[#06283A] border border-slate-200 shadow-2xs"
                            >
                                <span className="truncate max-w-[180px]">{worker.name}</span>
                                {!disabled && (
                                    <button
                                        type="button"
                                        onClick={(e) => removeWorker(worker.id, e)}
                                        className="rounded p-0.5 text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors"
                                        title="Hapus petugas"
                                    >
                                        <X size={12} />
                                    </button>
                                )}
                            </span>
                        ))
                    ) : (
                        <span className="text-slate-400 text-sm">{placeholder}</span>
                    )}
                </div>

                {!disabled && (
                    <ChevronDown
                        size={16}
                        className={`text-slate-400 shrink-0 transition-transform duration-150 ${
                            isOpen ? 'rotate-180 text-[#06283A]' : ''
                        }`}
                    />
                )}
            </div>

            {isOpen && (
                <div className="absolute z-50 left-0 right-0 mt-1.5 bg-white border border-slate-200 rounded-xl shadow-lg overflow-hidden">
                    <div className="p-2.5 border-b border-slate-100 bg-slate-50/70 flex items-center gap-2">
                        <Search size={14} className="text-slate-400 ml-1.5 shrink-0" />
                        <input
                            ref={searchInputRef}
                            type="text"
                            value={searchQuery}
                            onChange={(e) => setSearchQuery(e.target.value)}
                            placeholder="Cari nama atau email petugas..."
                            className="w-full py-1 pr-2 bg-transparent text-xs text-[#06283A] placeholder:text-slate-400 focus:outline-none"
                        />
                        {searchQuery && (
                            <button
                                type="button"
                                onClick={() => setSearchQuery('')}
                                className="text-slate-400 hover:text-slate-600 p-0.5"
                            >
                                <X size={13} />
                            </button>
                        )}
                    </div>

                    <div className="max-h-56 overflow-y-auto divide-y divide-slate-50">
                        {filteredWorkers.length === 0 ? (
                            <div className="p-4 text-center text-xs text-slate-400">
                                Tidak ada petugas yang cocok.
                            </div>
                        ) : (
                            filteredWorkers.map((worker) => {
                                const isSelected = value.includes(worker.id);

                                return (
                                    <button
                                        key={worker.id}
                                        type="button"
                                        onClick={() => toggleWorker(worker.id)}
                                        className={`w-full text-left px-4 py-2.5 flex items-center justify-between transition-colors hover:bg-slate-50 ${
                                            isSelected ? 'bg-slate-50/80' : ''
                                        }`}
                                    >
                                        <div className="min-w-0 pr-3">
                                            <span className="text-xs font-semibold text-[#06283A] truncate block">
                                                {worker.name}
                                            </span>
                                            {worker.email && (
                                                <p className="text-[11px] text-slate-400 truncate mt-0.5">
                                                    {worker.email}
                                                </p>
                                            )}
                                        </div>

                                        <div
                                            className={`w-4 h-4 rounded border flex items-center justify-center shrink-0 transition-colors ${
                                                isSelected
                                                    ? 'bg-[#06283A] border-[#06283A] text-white'
                                                    : 'border-slate-300 bg-white'
                                            }`}
                                        >
                                            {isSelected && <Check size={11} strokeWidth={3} />}
                                        </div>
                                    </button>
                                );
                            })
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

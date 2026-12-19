import { useState, useCallback, useRef, useEffect } from 'react';
import type {
    DateRange,
    DateRangePreset,
    DownloadHistoryItem,
    ExportFormat,
    ExportResult,
    ExportStatus,
} from '../types/laporan';
import { laporanService } from '../services/laporanService';

function getPresetDates(preset: DateRangePreset): DateRange {
    const today = new Date();
    const fmt = (d: Date) => {
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${y}-${m}-${day}`;
    };
    const addDays = (d: Date, n: number) => {
        const r = new Date(d);
        r.setDate(r.getDate() + n);
        return r;
    };

    switch (preset) {
        case '7days':
            return { from: fmt(addDays(today, -6)), to: fmt(today) };
        case 'thisMonth': {
            const start = new Date(today.getFullYear(), today.getMonth(), 1);
            return { from: fmt(start), to: fmt(today) };
        }
        case 'lastQuarter': {
            const start = new Date(today.getFullYear(), today.getMonth() - 3, 1);
            return { from: fmt(start), to: fmt(today) };
        }
        default:
            return { from: fmt(addDays(today, -6)), to: fmt(today) };
    }
}

function formatPeriodLabel(from: string, to: string): string {
    const opts: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'long', year: 'numeric' };
    const f = new Date(from).toLocaleDateString('id-ID', opts);
    const t = new Date(to).toLocaleDateString('id-ID', opts);
    return `${f} – ${t}`;
}

export function useLaporan(initialHistory: DownloadHistoryItem[] = []) {
    const [selectedPreset, setSelectedPreset] = useState<DateRangePreset>('thisMonth');
    const [dateRange, setDateRange] = useState<DateRange>(() => getPresetDates('thisMonth'));
    const [selectedFormat, setSelectedFormat] = useState<ExportFormat>('pdf');
    const [exportStatus, setExportStatus] = useState<ExportStatus>('idle');
    const [progress, setProgress] = useState<number>(0);
    const [exportResult, setExportResult] = useState<ExportResult | null>(null);
    const [errorMessage, setErrorMessage] = useState<string | null>(null);
    const [history, setHistory] = useState<DownloadHistoryItem[]>(initialHistory);
    const [showAllHistory, setShowAllHistory] = useState<boolean>(false);
    const [isLoadingHistory, setIsLoadingHistory] = useState<boolean>(false);

    const abortControllerRef = useRef<AbortController | null>(null);
    const activeBlobUrlRef = useRef<string | null>(null);

    const revokeActiveBlobUrl = useCallback(() => {
        if (activeBlobUrlRef.current?.startsWith('blob:')) {
            window.URL.revokeObjectURL(activeBlobUrlRef.current);
            activeBlobUrlRef.current = null;
        }
    }, []);

    useEffect(() => {
        return () => {
            abortControllerRef.current?.abort();
            revokeActiveBlobUrl();
        };
    }, [revokeActiveBlobUrl]);

    const refreshHistory = useCallback(async (all: boolean) => {
        setIsLoadingHistory(true);
        try {
            const items = await laporanService.fetchHistory(all);
            setHistory(items);
        } catch {
            // Keep existing history if background refresh fails.
        } finally {
            setIsLoadingHistory(false);
        }
    }, []);

    const handleToggleShowAllHistory = useCallback(() => {
        const next = !showAllHistory;
        setShowAllHistory(next);
        void refreshHistory(next);
    }, [showAllHistory, refreshHistory]);

    const handlePresetChange = useCallback((preset: DateRangePreset) => {
        setSelectedPreset(preset);
        setDateRange(getPresetDates(preset));
        setErrorMessage(null);
    }, []);

    const handleDateRangeChange = useCallback((field: keyof DateRange, value: string) => {
        setSelectedPreset('custom');
        setDateRange((prev) => ({ ...prev, [field]: value }));
        setErrorMessage(null);
    }, []);

    const handleExport = useCallback(async () => {
        if (dateRange.from && dateRange.to && dateRange.from > dateRange.to) {
            setErrorMessage('Tanggal mulai (From Date) tidak boleh lebih besar dari tanggal akhir (To Date).');
            return;
        }

        abortControllerRef.current?.abort();
        const controller = new AbortController();
        abortControllerRef.current = controller;

        revokeActiveBlobUrl();
        setErrorMessage(null);
        setExportStatus('processing');
        setProgress(0);
        setExportResult(null);

        try {
            const result = await laporanService.export(
                selectedFormat,
                dateRange.from,
                dateRange.to,
                (pct) => setProgress(pct),
                controller.signal,
            );
            activeBlobUrlRef.current = result.downloadUrl;
            setExportResult(result);
            setExportStatus('done');
            void refreshHistory(showAllHistory);
        } catch (err) {
            if (err instanceof DOMException && err.name === 'AbortError') {
                setExportStatus('idle');
                setProgress(0);
                return;
            }
            const msg = err instanceof Error ? err.message : 'Terjadi kesalahan saat mengekspor laporan.';
            setErrorMessage(msg);
            setExportStatus('idle');
            setProgress(0);
        } finally {
            if (abortControllerRef.current === controller) {
                abortControllerRef.current = null;
            }
        }
    }, [selectedFormat, dateRange, showAllHistory, refreshHistory, revokeActiveBlobUrl]);

    const handleCancel = useCallback(() => {
        abortControllerRef.current?.abort();
        abortControllerRef.current = null;
        setExportStatus('idle');
        setProgress(0);
    }, []);

    const handleReset = useCallback(() => {
        revokeActiveBlobUrl();
        setExportStatus('idle');
        setProgress(0);
        setExportResult(null);
        setErrorMessage(null);
    }, [revokeActiveBlobUrl]);

    const periodLabel = formatPeriodLabel(dateRange.from, dateRange.to);
    const formatLabel = selectedFormat === 'pdf' ? 'PDF Document' : 'Excel (.xlsx)';

    return {
        selectedPreset,
        dateRange,
        selectedFormat,
        exportStatus,
        progress,
        exportResult,
        errorMessage,
        history,
        showAllHistory,
        isLoadingHistory,
        periodLabel,
        formatLabel,
        handlePresetChange,
        handleDateRangeChange,
        handleExport,
        handleCancel,
        handleReset,
        handleToggleShowAllHistory,
        setSelectedFormat,
    };
}

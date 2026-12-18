import React, { useRef } from 'react';
import { Head } from '@inertiajs/react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import PageHeader from '@/Components/PageHeader';
import { useLaporan } from './hooks/useLaporan';
import { DateRangeCard, FileFormatCard } from './components/ExportOptionsCards';
import { DownloadHistoryTable } from './components/DownloadHistoryTable';
import { ExportSummary } from './components/ExportSummary';
import { ExportProcessing, ExportSuccess } from './components/ExportStatusScreens';
import type { DownloadHistoryItem } from './types/laporan';

interface LaporanProps {
    initialHistory?: DownloadHistoryItem[];
}

export default function Laporan({ initialHistory = [] }: LaporanProps) {
    const historyRef = useRef<HTMLDivElement | null>(null);

    const {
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
    } = useLaporan(initialHistory);

    const handleViewHistory = () => {
        handleReset();
        setTimeout(() => {
            historyRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
    };

    /* ── Processing State ─────────────────────────────── */
    if (exportStatus === 'processing') {
        return (
            <DashboardLayout title="Reports">
                <Head title="Reports" />
                <div className="space-y-6">
                    <ExportProcessing
                        progress={progress}
                        reportType="Shipment Report"
                        periodLabel={periodLabel}
                        formatLabel={formatLabel}
                        onCancel={handleCancel}
                    />
                </div>
            </DashboardLayout>
        );
    }

    /* ── Done State ───────────────────────────────────── */
    if (exportStatus === 'done' && exportResult) {
        return (
            <DashboardLayout title="Reports">
                <Head title="Reports" />
                <div className="space-y-6">
                    <ExportSuccess
                        result={exportResult}
                        periodLabel={periodLabel}
                        onReset={handleReset}
                        onViewHistory={handleViewHistory}
                    />
                </div>
            </DashboardLayout>
        );
    }

    /* ── Idle State (Main Page) ───────────────────────── */
    return (
        <DashboardLayout title="Reports">
            <Head title="Reports" />

            <div className="space-y-6">
                {/* Page Header */}
                <PageHeader
                    title="Laporan & Rekapitulasi"
                    subtitle="Ekspor dan unduh rekapitulasi pengiriman logistik dalam format Excel (.xlsx) atau PDF."
                />

                {errorMessage && (
                    <div
                        role="alert"
                        className="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700"
                    >
                        {errorMessage}
                    </div>
                )}

                {/* 2-Column Responsive Layout */}
                <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_340px] gap-6 items-start">
                    {/* Left Column */}
                    <div className="space-y-5">
                        <DateRangeCard
                            selectedPreset={selectedPreset}
                            dateRange={dateRange}
                            onPresetChange={handlePresetChange}
                            onDateChange={handleDateRangeChange}
                        />

                        <FileFormatCard
                            selectedFormat={selectedFormat}
                            onFormatChange={setSelectedFormat}
                        />

                        <div ref={historyRef}>
                            <DownloadHistoryTable
                                items={history}
                                showAll={showAllHistory}
                                isLoading={isLoadingHistory}
                                onToggleShowAll={handleToggleShowAllHistory}
                            />
                        </div>
                    </div>

                    {/* Right Column */}
                    <div className="lg:sticky lg:top-6">
                        <ExportSummary
                            reportType="Shipment Report"
                            periodLabel={periodLabel}
                            formatLabel={formatLabel}
                            onExport={handleExport}
                        />
                    </div>
                </div>
            </div>
        </DashboardLayout>
    );
}

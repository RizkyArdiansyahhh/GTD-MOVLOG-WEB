import React from 'react';
import { Head } from '@inertiajs/react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import PageHeader from '@/Components/PageHeader';
import { useLaporan } from './hooks/useLaporan';
import { DateRangeCard, FileFormatCard } from './components/ExportOptionsCards';
import { DownloadHistoryTable } from './components/DownloadHistoryTable';
import { ExportSummary } from './components/ExportSummary';
import { ExportProcessing, ExportSuccess } from './components/ExportStatusScreens';

export default function Laporan() {
    const {
        selectedPreset,
        dateRange,
        selectedFormat,
        exportStatus,
        progress,
        exportResult,
        periodLabel,
        formatLabel,
        handlePresetChange,
        handleDateRangeChange,
        handleExport,
        handleCancel,
        handleReset,
        setSelectedFormat,
    } = useLaporan();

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
                    subtitle="Ekspor dan unduh rekapitulasi pengiriman logistik dalam format Excel atau PDF."
                />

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

                        <DownloadHistoryTable />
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
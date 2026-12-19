import type { DownloadHistoryItem, ExportFormat, ExportResult } from '../types/laporan';

function parseFileName(contentDisposition: string | null, fallback: string): string {
    if (!contentDisposition) return fallback;

    const utf8Match = contentDisposition.match(/filename\*=UTF-8''([^;]+)/i);
    if (utf8Match?.[1]) {
        return decodeURIComponent(utf8Match[1].trim());
    }

    const quotedMatch = contentDisposition.match(/filename="?([^";]+)"?/i);
    if (quotedMatch?.[1]) {
        return quotedMatch[1].trim();
    }

    return fallback;
}

function formatBytes(bytes: number): string {
    if (bytes <= 0) return '0 KB';
    if (bytes >= 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
    }
    return `${(bytes / 1024).toFixed(1)} KB`;
}

export const laporanService = {
    async export(
        format: ExportFormat,
        dateFrom: string,
        dateTo: string,
        onProgress: (pct: number) => void,
        signal?: AbortSignal,
    ): Promise<ExportResult> {
        onProgress(20);

        const params = new URLSearchParams({
            format,
            date_from: dateFrom,
            date_to: dateTo,
        });

        const url = `/laporan/export?${params.toString()}`;
        const defaultExt = format === 'pdf' ? 'pdf' : 'xlsx';
        const fallbackName = `GTD_Laporan_Pengiriman_${dateFrom}_sd_${dateTo}.${defaultExt}`;

        onProgress(45);

        const response = await fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            signal,
            headers: {
                Accept: 'application/pdf, application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, text/csv, application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            let errorMessage = `Gagal mengekspor laporan (HTTP ${response.status}).`;
            try {
                const payload = await response.json();
                if (payload?.message) {
                    errorMessage = payload.message;
                }
            } catch {
                // Keep default HTTP error message when response is not JSON.
            }
            throw new Error(errorMessage);
        }

        onProgress(80);
        const blob = await response.blob();
        const fileName = parseFileName(response.headers.get('content-disposition'), fallbackName);
        const downloadUrl = window.URL.createObjectURL(blob);

        const a = document.createElement('a');
        a.href = downloadUrl;
        a.download = fileName;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);

        onProgress(100);

        return {
            fileName,
            fileSize: formatBytes(blob.size),
            downloadUrl,
        };
    },

    async fetchHistory(showAll = false): Promise<DownloadHistoryItem[]> {
        const response = await fetch(`/laporan/history?all=${showAll ? '1' : '0'}`, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            throw new Error('Gagal memuat riwayat unduhan laporan.');
        }

        const payload = await response.json();
        return Array.isArray(payload?.data) ? payload.data : [];
    },
};

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\ReportExport;
use App\Models\ShippingSession;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class LaporanController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Laporan/Laporan', [
            'initialHistory' => $this->getFormattedHistory($request->user()?->id, 5),
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $showAll = $request->boolean('all', false);
        $limit = $showAll ? 50 : 5;

        return response()->json([
            'data' => $this->getFormattedHistory($request->user()?->id, $limit),
        ]);
    }

    public function downloadHistory(Request $request, ReportExport $reportExport): BinaryFileResponse
    {
        if ($reportExport->user_id !== null && $reportExport->user_id !== $request->user()?->id) {
            abort(403, 'Anda tidak memiliki akses ke riwayat laporan ini.');
        }

        if (!$reportExport->isAvailable()) {
            if ($reportExport->status === 'ready') {
                $reportExport->update(['status' => 'expired']);
            }
            abort(404, 'File laporan sudah kedaluwarsa atau tidak tersedia.');
        }

        $absolutePath = Storage::disk('local')->path($reportExport->file_path);

        return response()->download($absolutePath, $reportExport->file_name);
    }

    /**
     * Export operational shipping sessions and checkpoint progression to PDF, Excel (.xlsx), or CSV.
     */
    public function export(Request $request): HttpResponse
    {
        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to'   => ['nullable', 'date', 'after_or_equal:date_from'],
            'format'    => ['nullable', 'string', 'in:pdf,excel,xlsx,csv'],
        ]);

        $requestedFormat = strtolower($validated['format'] ?? 'pdf');
        $normalizedFormat = match ($requestedFormat) {
            'pdf' => 'pdf',
            'csv' => 'csv',
            default => 'excel',
        };

        $query = ShippingSession::with([
            'customer:id,company_name',
            'currentCheckpoint:id,name',
            'sessionCheckpoints' => function ($q) {
                $q->with(['checkpoint', 'picUser:id,name']);
            },
        ])->latest('created_at');

        if (!empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }

        if (!empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }

        $sessions = $query->get();
        $rows = $this->buildExportRows($sessions);

        $periodLabel = $this->formatPeriodLabel(
            $validated['date_from'] ?? null,
            $validated['date_to'] ?? null,
        );

        $timestamp = now()->format('Y-m-d_His');
        $extension = match ($normalizedFormat) {
            'pdf' => 'pdf',
            'csv' => 'csv',
            default => 'xlsx',
        };

        $fileName = "GTD_Laporan_Pengiriman_{$timestamp}.{$extension}";

        $binary = match ($normalizedFormat) {
            'pdf' => $this->generatePdfBinary($rows, $periodLabel, $request->user()?->name ?? 'System'),
            'csv' => $this->generateCsvBinary($rows),
            default => $this->generateXlsxBinary($rows, $periodLabel),
        };

        $contentType = match ($normalizedFormat) {
            'pdf' => 'application/pdf',
            'csv' => 'text/csv; charset=UTF-8',
            default => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };

        $storagePath = "report-exports/{$fileName}";
        Storage::disk('local')->put($storagePath, $binary);

        $reportName = 'Shipment Report — ' . $periodLabel;
        $exportRecord = ReportExport::create([
            'user_id'         => $request->user()?->id,
            'report_name'     => $reportName,
            'format'          => $normalizedFormat === 'csv' ? 'excel' : $normalizedFormat,
            'date_from'       => $validated['date_from'] ?? null,
            'date_to'         => $validated['date_to'] ?? null,
            'file_name'       => $fileName,
            'file_path'       => $storagePath,
            'file_size_bytes' => strlen($binary),
            'status'          => 'ready',
            'expires_at'      => now()->addDays(7),
        ]);

        return response($binary, 200, [
            'Content-Type'        => $contentType,
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Content-Length'      => (string) strlen($binary),
            'X-Report-Export-Id'  => (string) $exportRecord->id,
            'Cache-Control'       => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function buildExportRows(Collection $sessions): Collection
    {
        return $sessions->values()->map(function (ShippingSession $session, int $index): array {
            $checkpoints = $session->sessionCheckpoints
                ->sortBy(fn ($cp) => $cp->checkpoint?->sequence ?? 999)
                ->values();

            $cpStatuses = [];
            for ($i = 0; $i < 4; $i++) {
                $cp = $checkpoints->get($i);
                if ($cp) {
                    $statusStr = is_object($cp->status)
                        ? ($cp->status->value ?? (string) $cp->status)
                        : (string) $cp->status;
                    $pic = $cp->picUser ? " (PIC: {$cp->picUser->name})" : '';
                    $cpStatuses[] = strtoupper($statusStr) . $pic;
                } else {
                    $cpStatuses[] = '-';
                }
            }

            $sessionStatus = is_object($session->status)
                ? ($session->status->value ?? (string) $session->status)
                : (string) $session->status;

            return [
                'no'                 => $index + 1,
                'assignment_no'      => $session->assignment_no ?? (string) $session->id,
                'customer'           => $session->customer?->company_name ?? '-',
                'cargo_name'         => $session->cargo_name ?? '-',
                'quantity'           => (float) ($session->total_quantity ?? 0),
                'unit'               => $session->unit ?? 'unit',
                'origin'             => $session->origin ?? '-',
                'destination'        => $session->destination ?? '-',
                'status'             => strtoupper($sessionStatus),
                'current_checkpoint' => $session->currentCheckpoint?->name ?? '-',
                'stage_1'            => $cpStatuses[0] ?? '-',
                'stage_2'            => $cpStatuses[1] ?? '-',
                'stage_3'            => $cpStatuses[2] ?? '-',
                'stage_4'            => $cpStatuses[3] ?? '-',
                'created_at'         => $session->created_at?->format('Y-m-d H:i:s') ?? '-',
            ];
        });
    }

    private function generatePdfBinary(Collection $rows, string $periodLabel, string $generatedBy): string
    {
        $completedCount = $rows->filter(function (array $row): bool {
            $status = strtolower((string) $row['status']);
            return str_contains($status, 'deliver') || str_contains($status, 'complet');
        })->count();

        $inProgressCount = $rows->filter(function (array $row): bool {
            return str_contains(strtolower((string) $row['status']), 'progress');
        })->count();

        return Pdf::loadView('reports.laporan-pengiriman-pdf', [
            'rows'            => $rows,
            'periodLabel'     => $periodLabel,
            'generatedAt'     => now()->format('d M Y, H:i'),
            'generatedBy'     => $generatedBy,
            'completedCount'  => $completedCount,
            'inProgressCount' => $inProgressCount,
        ])
            ->setPaper('a4', 'landscape')
            ->output();
    }

    private function generateXlsxBinary(Collection $rows, string $periodLabel): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Laporan Pengiriman');

        $sheet->setCellValue('A1', 'LAPORAN REKAPITULASI PENGIRIMAN LOGISTIK — GLOBAL TRANS DJAYA');
        $sheet->mergeCells('A1:O1');
        $sheet->getStyle('A1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '06283A']],
        ]);

        $sheet->setCellValue('A2', "Periode: {$periodLabel} | Dicetak: " . now()->format('d M Y, H:i'));
        $sheet->mergeCells('A2:O2');
        $sheet->getStyle('A2')->applyFromArray([
            'font' => ['size' => 9, 'color' => ['rgb' => '6B7280']],
        ]);

        $headers = [
            'No',
            'No Sesi / Assignment',
            'Customer',
            'Nama Kargo',
            'Jumlah',
            'Satuan',
            'Rute Asal',
            'Rute Tujuan',
            'Status Sesi',
            'Tahap Terkini',
            'Tahap 1 (Kapal)',
            'Tahap 2 (Tongkang)',
            'Tahap 3 (Pelabuhan)',
            'Tahap 4 (Site)',
            'Tanggal Dibuat',
        ];

        $headerRow = 4;
        foreach ($headers as $colIdx => $heading) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx + 1);
            $sheet->setCellValue("{$colLetter}{$headerRow}", $heading);
        }

        $sheet->getStyle("A{$headerRow}:O{$headerRow}")->applyFromArray([
            'font'      => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '06283A']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(24);

        $rowNum = $headerRow + 1;
        foreach ($rows as $row) {
            $values = [
                $row['no'],
                $row['assignment_no'],
                $row['customer'],
                $row['cargo_name'],
                $row['quantity'],
                $row['unit'],
                $row['origin'],
                $row['destination'],
                $row['status'],
                $row['current_checkpoint'],
                $row['stage_1'],
                $row['stage_2'],
                $row['stage_3'],
                $row['stage_4'],
                $row['created_at'],
            ];

            foreach ($values as $colIdx => $val) {
                $colLetter = Coordinate::stringFromColumnIndex($colIdx + 1);
                $sheet->setCellValue("{$colLetter}{$rowNum}", $val);
            }
            $rowNum++;
        }

        $lastRow = max($headerRow, $rowNum - 1);
        $sheet->getStyle("A{$headerRow}:O{$lastRow}")->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color'       => ['rgb' => 'E5E7EB'],
                ],
            ],
        ]);

        for ($col = 1; $col <= count($headers); $col++) {
            $colLetter = Coordinate::stringFromColumnIndex($col);
            $sheet->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $tempPath = tempnam(sys_get_temp_dir(), 'gtd_xlsx_');
        try {
            $writer = new Xlsx($spreadsheet);
            $writer->save($tempPath);
            $content = file_get_contents($tempPath);
            if ($content === false) {
                throw new \RuntimeException('Gagal membaca file Excel sementara.');
            }
            return $content;
        } finally {
            $spreadsheet->disconnectWorksheets();
            if ($tempPath && file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function generateCsvBinary(Collection $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fprintf($handle, chr(0xEF) . chr(0xBB) . chr(0xBF));

        fputcsv($handle, [
            'No',
            'No Sesi / Assignment',
            'Customer',
            'Nama Kargo',
            'Jumlah',
            'Satuan',
            'Rute Asal',
            'Rute Tujuan',
            'Status Sesi',
            'Tahap Terkini',
            'Tahap 1 (Kapal)',
            'Tahap 2 (Tongkang)',
            'Tahap 3 (Pelabuhan)',
            'Tahap 4 (Site)',
            'Tanggal Dibuat',
        ]);

        foreach ($rows as $row) {
            fputcsv($handle, [
                $row['no'],
                $row['assignment_no'],
                $row['customer'],
                $row['cargo_name'],
                $row['quantity'],
                $row['unit'],
                $row['origin'],
                $row['destination'],
                $row['status'],
                $row['current_checkpoint'],
                $row['stage_1'],
                $row['stage_2'],
                $row['stage_3'],
                $row['stage_4'],
                $row['created_at'],
            ]);
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return $content === false ? '' : $content;
    }

    private function formatPeriodLabel(?string $dateFrom, ?string $dateTo): string
    {
        if ($dateFrom && $dateTo) {
            $from = Carbon::parse($dateFrom)->translatedFormat('d M Y');
            $to = Carbon::parse($dateTo)->translatedFormat('d M Y');
            return "{$from} – {$to}";
        }

        if ($dateFrom) {
            return 'Mulai ' . Carbon::parse($dateFrom)->translatedFormat('d M Y');
        }

        if ($dateTo) {
            return 'Sampai ' . Carbon::parse($dateTo)->translatedFormat('d M Y');
        }

        return 'Semua Periode';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getFormattedHistory(?string $userId, int $limit): array
    {
        $query = ReportExport::query()->latest('created_at')->limit($limit);
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        return $query->get()->map(function (ReportExport $item): array {
            $available = $item->isAvailable();
            if ($item->status === 'ready' && !$available) {
                $item->update(['status' => 'expired']);
            }

            $status = $available ? 'ready' : ($item->status === 'failed' ? 'failed' : 'expired');

            return [
                'id'          => $item->id,
                'name'        => $item->report_name,
                'format'      => $item->format === 'pdf' ? 'pdf' : 'excel',
                'createdAt'   => $item->created_at?->format('d M Y, H:i') ?? '-',
                'fileSize'    => $item->formattedFileSize(),
                'status'      => $status,
                'downloadUrl' => $available ? route('laporan.history.download', $item) : null,
            ];
        })->values()->all();
    }
}

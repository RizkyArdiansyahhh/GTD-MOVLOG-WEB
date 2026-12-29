<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Http\Resources\SessionResource;
use App\Models\Report;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Services\MovementService;
use App\Services\PackingListProgressService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;

/**
 * Session API Controller
 *
 * Exposes read-only access to ShippingSession resources.
 * Enforces role-based and PIC-assignment-based data scoping.
 */
class SessionApiController extends ApiController
{
    public function __construct(
        private readonly MovementService $movementService,
        private readonly PackingListProgressService $packingListProgressService,
    ) {}
    /**
     * GET /api/v1/sessions
     * List active or filtered sessions based on user role and assignment.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = ShippingSession::query()
            ->with([
                'currentCheckpoint',
                'units',
                'sessionCheckpoints.checkpoint',
                'sessionCheckpoints.picUser',
                'sessionCheckpoints.pics.user',
            ])
            ->latest();

        // ─── Scoping by Role ──────────────────────────────────────────────
        if ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            // Field worker can only see sessions where they are assigned as PIC in at least one checkpoint
            $query->whereHas('sessionCheckpoints', function ($q) use ($user) {
                $q->where('pic_user_id', $user->id)
                  ->orWhereHas('pics', function ($picQ) use ($user) {
                      $picQ->where('user_id', $user->id);
                  });
            });
        } elseif ($user->hasRole(UserRole::Customer->value) || $user->hasRole('customer')) {
            // Customer can only see their own sessions
            $customerId = $user->customer?->id;
            if (!$customerId) {
                return $this->success([], 'No sessions found for customer.');
            }
            $query->where('customer_id', $customerId);
        }
        // Super-admin, Supervisor, and Staff can view all sessions

        // ─── Filters ──────────────────────────────────────────────────────
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('assignment_no', 'like', "%{$search}%")
                  ->orWhere('cargo_name', 'like', "%{$search}%");
            });
        }

        $perPage = (int) $request->query('per_page', 15);
        $perPage = max(1, min($perPage, 50));

        $paginator = $query->paginate($perPage);

        return $this->paginated(
            SessionResource::collection($paginator),
            'Sessions retrieved successfully.'
        );
    }

    /**
     * GET /api/v1/sessions/{session}
     * Retrieve single session details with checkpoints and units.
     */
    public function show(Request $request, string $sessionId): JsonResponse
    {
        $user = $request->user();

        $session = ShippingSession::with([
            'currentCheckpoint',
            'units',
            'sessionCheckpoints.checkpoint',
            'sessionCheckpoints.picUser',
            'sessionCheckpoints.pics.user',
        ])->find($sessionId);

        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        // ─── Authorization Check ──────────────────────────────────────────
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');
        $isSupervisor = $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor');
        $isStaff = $user->hasRole(UserRole::Staff->value) || $user->hasRole('staff');

        if ($isSuperAdmin || $isSupervisor || $isStaff) {
            // Authorized
        } elseif ($user->hasRole(UserRole::Customer->value) || $user->hasRole('customer')) {
            if ((string) $session->customer_id !== (string) $user->customer?->id) {
                return $this->forbidden('Anda tidak memiliki akses ke sesi pengiriman ini.');
            }
        } elseif ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $isAssigned = $session->sessionCheckpoints->contains(function ($chk) use ($user) {
                return (string) $chk->pic_user_id === (string) $user->id
                    || $chk->pics->contains('user_id', $user->id);
            });
            if (!$isAssigned) {
                return $this->forbidden('Anda tidak memiliki akses ke sesi pengiriman ini.');
            }
        } else {
            return $this->forbidden('Akses ditolak.');
        }

        return $this->success(
            new SessionResource($session),
            'Session details retrieved successfully.'
        );
    }

    /**
     * GET /api/v1/sessions/{session}/packing-list-items
     * Retrieve valid cargo/packing list items for selection in Step 3 reports.
     */
    public function packingListItems(Request $request, string $sessionId): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $items = $this->movementService->getPackingListItemsForSession($session);

        return $this->success(
            $items,
            'Packing list items retrieved successfully.'
        );
    }

    /**
     * GET /api/v1/sessions/{session}/pic-report/export
     * Export PDF report scoped strictly to checkpoints assigned to the authenticated PIC user,
     * only available once all of that PIC's assigned checkpoints in the session are completed.
     */
    public function exportPicReport(Request $request, string $sessionId): HttpResponse|JsonResponse
    {
        $user = $request->user();

        $session = ShippingSession::with([
            'customer:id,company_name',
            'sessionCheckpoints.checkpoint',
            'sessionCheckpoints.picUser:id,name',
            'sessionCheckpoints.pics.user:id,name',
        ])->find($sessionId);

        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $assignedCheckpoints = $session->sessionCheckpoints
            ->filter(function (SessionCheckpoint $sc) use ($user): bool {
                if ((string) $sc->pic_user_id === (string) $user->id) {
                    return true;
                }
                return $sc->pics->contains(fn ($p) => (string) $p->user_id === (string) $user->id);
            })
            ->sortBy(fn (SessionCheckpoint $sc) => $sc->checkpoint?->sequence ?? 99)
            ->values();

        if ($assignedCheckpoints->isEmpty()) {
            return $this->forbidden('Anda tidak ditugaskan sebagai PIC pada shipment ini.');
        }

        $hasIncomplete = $assignedCheckpoints->contains(
            fn (SessionCheckpoint $sc) => $sc->status !== SessionCheckpointStatus::COMPLETED && $sc->actual_finish === null
        );
        if ($hasIncomplete) {
            return $this->error(
                'Laporan PDF hanya dapat diexport setelah seluruh tahap tugas Anda selesai.',
                422
            );
        }

        $stages = [];
        $stageNumbers = [];

        foreach ($assignedCheckpoints as $sc) {
            $seq = (int) ($sc->checkpoint?->sequence ?? 0);
            $stageNumbers[] = "Step {$seq}";

            $pics = $sc->pics->map(fn ($p) => $p->user?->name)
                ->push($sc->picUser?->name)
                ->filter()
                ->unique()
                ->values()
                ->all();

            // Packing list progress for this checkpoint
            $packingListRows = [];
            try {
                $progress = $this->packingListProgressService->getCheckpointProgress($session, $sc);
                foreach ($progress['items'] ?? [] as $item) {
                    $target = (float) ($item['total_quantity'] ?? 0);
                    $reported = (float) ($item['reported_quantity'] ?? 0);
                    $pct = $target > 0 ? min(100, round(($reported / $target) * 100, 1)) : 0;
                    $packingListRows[] = [
                        'item_name'  => $item['item_name'] ?? '-',
                        'target'     => rtrim(rtrim(number_format($target, 2, '.', ''), '0'), '.'),
                        'reported'   => rtrim(rtrim(number_format($reported, 2, '.', ''), '0'), '.'),
                        'unit'       => $item['unit'] ?? '',
                        'percentage' => $pct,
                    ];
                }
            } catch (\Throwable) {
                // Session may not have packing list items
            }

            // General checkpoint-scope report (e.g. CIQP, Dokumen)
            $generalReport = Report::where('session_checkpoint_id', $sc->id)
                ->whereNull('movement_id')
                ->with(['values', 'photos'])
                ->latest('updated_at')
                ->first();

            $generalFields = $generalReport ? $this->formatReportFieldsForPdf($generalReport) : [];

            // Movements (Armada) in this stage
            $movementsData = [];
            $movements = $this->movementService->resolveMovementsForCheckpoint($session, $sc);
            foreach ($movements as $mov) {
                $movReport = Report::where('session_checkpoint_id', $sc->id)
                    ->where('movement_id', $mov->id)
                    ->with(['values', 'photos'])
                    ->latest('updated_at')
                    ->first();

                $movementsData[] = [
                    'name'         => $mov->movement_name,
                    'type'         => $mov->movement_type?->value ?? '-',
                    'status'       => $movReport?->status?->value ?? $mov->status?->value ?? '-',
                    'event_at'     => $movReport?->event_at?->timezone('Asia/Jakarta')->format('d M Y, H:i'),
                    'fields'       => $movReport ? $this->formatReportFieldsForPdf($movReport) : [],
                    'photos_count' => $movReport?->photos?->count() ?? 0,
                ];
            }

            $stages[] = [
                'sequence'       => $seq,
                'name'           => $sc->checkpoint?->name ?? "Tahap {$seq}",
                'status'         => $sc->status?->label() ?? 'Selesai',
                'actual_start'   => $sc->actual_start?->timezone('Asia/Jakarta')->format('d M Y, H:i'),
                'actual_finish'  => $sc->actual_finish?->timezone('Asia/Jakarta')->format('d M Y, H:i'),
                'pics'           => $pics,
                'packing_list'   => $packingListRows,
                'general_status' => $generalReport?->status?->value ?? '-',
                'general_fields' => $generalFields,
                'movements'      => $movementsData,
            ];
        }

        $pdf = Pdf::loadView('reports.pic-assignment-pdf', [
            'session'      => $session,
            'picUser'      => $user,
            'stages'       => $stages,
            'stageSummary' => implode(', ', $stageNumbers),
            'generatedAt'  => now()->timezone('Asia/Jakarta')->format('d M Y, H:i') . ' WIB',
        ])->setPaper('a4', 'portrait');

        $safeNo = preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $session->assignment_no);
        $fileName = "Laporan_PIC_{$safeNo}_" . now()->format('Ymd_His') . '.pdf';

        return response($pdf->output(), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
        ]);
    }

    /**
     * Format ReportValue rows into human-readable label => value pairs for PDF rendering.
     *
     * @return array<string, string>
     */
    private function formatReportFieldsForPdf(Report $report): array
    {
        $labelMap = [
            'packing_list_items'      => 'Item Packing List',
            'packing_list_item'       => 'Item Packing List',
            'quantity_moved'          => 'Jumlah Dimuat',
            'jumlah_diterima'         => 'Jumlah Diterima',
            'jumlah_dipindah_sesi'    => 'Jumlah Dipindah',
            'jumlah_didischarge_sesi' => 'Jumlah Didischarge',
            'driver_name'             => 'Nama Supir',
            'truck_plate'             => 'Plat Nomor',
            'nama_penerima'           => 'Nama Penerima',
            'nama_penerima_site'      => 'Nama Penerima',
            'kondisi_barang'          => 'Kondisi Barang',
            'catatan'                 => 'Catatan',
            'notes'                   => 'Catatan',
            'nomor_ciqp'              => 'Nomor CIQP',
            'status_ciqp'             => 'Status CIQP',
            'instansi_ciqp'           => 'Instansi CIQP',
            'equipment_used'          => 'Peralatan',
            'barge_name'              => 'Nama Tongkang',
            'jetty_berth'             => 'Dermaga / Berth',
        ];

        $skipKeys = ['packing_list_item_id', 'satuan'];
        $result = [];

        foreach ($report->values as $rv) {
            $key = (string) $rv->field_key;
            if ($key === '' || in_array($key, $skipKeys, true)) {
                continue;
            }
            $rawVal = trim((string) ($rv->value ?? ''));
            if ($rawVal === '') {
                continue;
            }

            if ($key === 'packing_list_items') {
                $decoded = json_decode($rawVal, true);
                if (is_array($decoded)) {
                    $parts = [];
                    foreach ($decoded as $entry) {
                        if (!is_array($entry)) {
                            continue;
                        }
                        $name = $entry['item_name'] ?? $entry['packing_list_item'] ?? '-';
                        $qty = $entry['quantity'] ?? '0';
                        $unit = $entry['unit'] ?? '';
                        $parts[] = trim("{$name}: {$qty} {$unit}");
                    }
                    $rawVal = implode('; ', $parts);
                }
            } elseif (str_starts_with($rawVal, '[') && str_ends_with($rawVal, ']')) {
                $decoded = json_decode($rawVal, true);
                if (is_array($decoded)) {
                    $rawVal = implode(', ', array_map('strval', $decoded));
                }
            }

            $label = $labelMap[$key] ?? ucwords(str_replace('_', ' ', $key));
            $result[$label] = $rawVal;
        }

        if ($report->description && !isset($result['Catatan'])) {
            $result['Catatan'] = $report->description;
        }

        return $result;
    }
}

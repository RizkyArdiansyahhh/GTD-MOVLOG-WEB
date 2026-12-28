<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\ReportPhoto;
use App\Models\ShippingSession;
use App\Services\CustomerMonitoringService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CustomerDashboardController extends Controller
{
    public function __construct(
        private readonly CustomerMonitoringService $monitoringService,
    ) {}

    /**
     * Helper to retrieve the authenticated customer profile.
     */
    private function getCustomer(Request $request): Customer
    {
        $user = $request->user();
        $customer = $user?->customer;

        if (!$customer) {
            abort(403, 'Akun Anda belum terhubung ke perusahaan customer manapun. Hubungi Admin GTD untuk menyelesaikan konfigurasi akun.');
        }

        return $customer;
    }

    /**
     * Customer Dashboard
     */
    public function index(Request $request): Response
    {
        $customer = $this->getCustomer($request);
        $masterCheckpoints = $this->monitoringService->getMasterCheckpoints();

        // Calculate Real-time Stats
        $totalShipments = ShippingSession::where('customer_id', $customer->id)->count();

        $activeShipments = ShippingSession::where('customer_id', $customer->id)
            ->whereIn('status', ['IN_PROGRESS', 'in_transit', 'IN_TRANSIT'])
            ->count();

        $inTransit = ShippingSession::where('customer_id', $customer->id)
            ->whereIn('status', ['IN_PROGRESS', 'in_transit', 'IN_TRANSIT'])
            ->whereNotNull('current_checkpoint_id')
            ->count();

        $completedLast7d = ShippingSession::where('customer_id', $customer->id)
            ->whereIn('status', ['COMPLETED', 'completed', 'delivered', 'DELIVERED'])
            ->where('updated_at', '>=', now()->subDays(7))
            ->count();

        $totalCargoTonnage = (float) ShippingSession::where('customer_id', $customer->id)
            ->whereNotIn('status', ['CANCELLED', 'cancelled'])
            ->sum('total_quantity');

        $stats = [
            'total_shipments'     => $totalShipments,
            'active_shipments'    => $activeShipments,
            'in_transit'          => $inTransit,
            'completed_last_7d'   => $completedLast7d,
            'total_cargo_tonnage' => $totalCargoTonnage,
        ];

        // 5 Recent Shipments (no employee relations or document records loaded)
        $sessions = ShippingSession::with([
            'currentCheckpoint:id,name',
            'sessionCheckpoints.checkpoint:id,name,sequence',
            'sessionCheckpoints.reports:id,session_checkpoint_id,status,event_at',
            'units:id,shipping_session_id,unit_name,quantity',
        ])
            ->where('customer_id', $customer->id)
            ->latest()
            ->take(5)
            ->get();

        $recentShipments = $sessions
            ->map(fn (ShippingSession $s) => $this->monitoringService->buildDashboardSummary($s, $masterCheckpoints))
            ->values()
            ->all();

        // Checkpoint Groups Overview
        $checkpointGroups = Checkpoint::with([
            'shippingSessions' => fn ($q) => $q->where('customer_id', $customer->id)
                ->whereIn('status', ['IN_PROGRESS', 'in_transit', 'IN_TRANSIT']),
        ])
            ->orderBy('sequence')
            ->get()
            ->map(function ($cp) {
                return [
                    'id'            => (int) $cp->id,
                    'name'          => (string) $cp->name,
                    'sequence'      => (int) $cp->sequence,
                    'active_fleets' => (int) $cp->shippingSessions->count(),
                    'shipments'     => $cp->shippingSessions->take(3)->map(fn ($ss) => [
                        'id'            => (string) $ss->id,
                        'assignment_no' => (string) $ss->assignment_no,
                        'cargo_name'    => (string) $ss->cargo_name,
                    ])->values()->toArray(),
                ];
            })->toArray();

        return Inertia::render('Customer/Dashboard', [
            'customer' => [
                'id'           => (string) $customer->id,
                'company_name' => (string) $customer->company_name,
                'pic_name'     => $customer->pic_name,
            ],
            'stats'            => $stats,
            'recentShipments'  => $recentShipments,
            'checkpointGroups' => $checkpointGroups,
        ]);
    }

    /**
     * Customer Cargo Monitoring
     */
    public function monitoring(Request $request): Response
    {
        $customer = $this->getCustomer($request);
        $masterCheckpoints = $this->monitoringService->getMasterCheckpoints();

        // Documents are loaded server-side solely to derive plain contract_no & total_weight strings.
        // No document records, names, categories, statuses, verification info, or URLs are returned.
        $query = ShippingSession::with([
            'customer:id,company_name',
            'currentCheckpoint:id,name',
            'sessionCheckpoints.checkpoint:id,name,sequence',
            'sessionCheckpoints.reports:id,session_checkpoint_id,status,event_at',
            'units:id,shipping_session_id,unit_name,quantity',
            'documents' => fn ($q) => $q
                ->select('id', 'shipping_session_id', 'document_type_id', 'document_data', 'status')
                ->whereIn('status', ['VERIFIED', 'APPROVED', 'verified', 'approved'])
                ->with('documentType:id,name'),
        ])->where('customer_id', $customer->id);

        // Allow-listed Status Filter
        if ($request->filled('status') && $request->status !== 'all') {
            $statusInput = strtolower(trim((string) $request->status));
            match ($statusInput) {
                'in_progress', 'in_transit' => $query->whereIn('status', ['IN_PROGRESS', 'in_transit', 'IN_TRANSIT']),
                'completed', 'delivered'    => $query->whereIn('status', ['COMPLETED', 'completed', 'delivered', 'DELIVERED']),
                'draft', 'pending'          => $query->whereIn('status', ['DRAFT', 'draft', 'pending', 'PENDING']),
                'cancelled'                 => $query->whereIn('status', ['CANCELLED', 'cancelled']),
                default                     => $query->whereRaw('1 = 0'),
            };
        }

        // Search Filter (LIKE wildcards escaped so input is matched literally)
        if ($request->filled('search')) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $request->search));
            $search = '%'.$escaped.'%';
            $query->where(function ($q) use ($search) {
                $q->whereRaw("assignment_no ILIKE ? ESCAPE '\\'", [$search])
                    ->orWhereRaw("cargo_name ILIKE ? ESCAPE '\\'", [$search])
                    ->orWhereRaw("origin ILIKE ? ESCAPE '\\'", [$search])
                    ->orWhereRaw("destination ILIKE ? ESCAPE '\\'", [$search]);
            });
        }

        $paginated = $query->orderBy('created_at', 'desc')->paginate(10)->withQueryString();

        $paginated->through(
            fn (ShippingSession $s) => $this->monitoringService->buildListItem($s, $masterCheckpoints)
        );

        return Inertia::render('Customer/MonitoringBarang', [
            'shipments' => $paginated,
            'filters'   => [
                'search' => (string) ($request->search ?? ''),
                'status' => (string) ($request->status ?? 'all'),
            ],
        ]);
    }

    /**
     * Checkpoint Overview Page
     */
    public function checkpoints(Request $request): Response
    {
        $customer = $this->getCustomer($request);
        $masterCheckpoints = $this->monitoringService->getMasterCheckpoints();

        $checkpointGroups = Checkpoint::with([
            'shippingSessions' => fn ($q) => $q
                ->where('customer_id', $customer->id)
                ->whereIn('status', ['IN_PROGRESS', 'in_transit', 'IN_TRANSIT'])
                ->with([
                    'sessionCheckpoints.checkpoint:id,name,sequence',
                    'sessionCheckpoints.reports:id,session_checkpoint_id,status,event_at',
                ]),
        ])
            ->orderBy('sequence')
            ->get()
            ->map(function ($cp) use ($masterCheckpoints) {
                return [
                    'id'            => (int) $cp->id,
                    'name'          => (string) $cp->name,
                    'sequence'      => (int) $cp->sequence,
                    'active_fleets' => (int) $cp->shippingSessions->count(),
                    'shipments'     => $cp->shippingSessions->map(function (ShippingSession $ss) use ($masterCheckpoints) {
                        $counts = $this->monitoringService->countCheckpoints($ss, $masterCheckpoints);
                        $lastUpdated = $this->monitoringService->getLastUpdatedAt($ss);

                        return [
                            'id'                    => (string) $ss->id,
                            'assignment_no'         => (string) $ss->assignment_no,
                            'cargo_name'            => (string) $ss->cargo_name,
                            'total_quantity'        => (float) $ss->total_quantity,
                            'unit'                  => (string) ($ss->unit ?? 'MT'),
                            'origin'                => (string) ($ss->origin ?? '-'),
                            'destination'           => (string) ($ss->destination ?? '-'),
                            'status_label'          => 'In Transit',
                            'progress_percent'      => $this->monitoringService->calculateProgress($ss, $masterCheckpoints),
                            'completed_checkpoints' => $counts['completed'],
                            'total_checkpoints'     => $counts['total'],
                            'eta'                   => $this->monitoringService->estimateEta($ss, $masterCheckpoints),
                            'last_updated_at'       => $lastUpdated?->format('d M Y H:i'),
                        ];
                    })->values()->toArray(),
                ];
            })->toArray();

        $totalInTransit = ShippingSession::where('customer_id', $customer->id)
            ->whereIn('status', ['IN_PROGRESS', 'in_transit', 'IN_TRANSIT'])
            ->count();

        return Inertia::render('Customer/Checkpoint', [
            'checkpoints'      => $checkpointGroups,
            'total_in_transit' => $totalInTransit,
        ]);
    }

    /**
     * Shipment Detail Page
     */
    public function detail(Request $request, string $id): Response
    {
        $this->getCustomer($request);

        // Intentionally do NOT load employee user relations (picUser, uploadedBy, verifiedBy)
        // or internal notes/remarks/GPS coordinates. Documents are loaded server-side ONLY
        // to extract plain contract_no and total_weight strings and are NEVER returned to frontend.
        $session = ShippingSession::with([
            'customer:id,company_name',
            'currentCheckpoint:id,name',
            'sessionCheckpoints.checkpoint:id,name,sequence',
            'sessionCheckpoints.reports' => fn ($q) => $q
                ->select('id', 'session_checkpoint_id', 'movement_id', 'status', 'event_at')
                ->with([
                    'movement:id,movement_name,status',
                    'photos' => fn ($pq) => $pq
                        ->select('id', 'report_id', 'field_key', 'photo_url', 'caption', 'is_cover', 'sort_order', 'taken_at', 'created_at')
                        ->orderBy('sort_order')
                        ->orderBy('created_at'),
                ]),
            'units:id,shipping_session_id,unit_name,quantity,notes',
            'documents' => fn ($q) => $q
                ->select('id', 'shipping_session_id', 'document_type_id', 'document_data', 'status')
                ->whereIn('status', ['VERIFIED', 'APPROVED', 'verified', 'approved'])
                ->with('documentType:id,name'),
        ])->findOrFail($id);

        $this->authorize('view', $session);

        $masterCheckpoints = $this->monitoringService->getMasterCheckpoints();
        $payload = $this->monitoringService->buildDetailPayload($session, $masterCheckpoints);

        return Inertia::render('Customer/DetailShipment', [
            'shipment'           => $payload['shipment'],
            'units'              => $payload['units'],
            'cargo_progress'     => $payload['cargo_progress'],
            'timeline'           => $payload['timeline'],
            'operational_photos' => $payload['operational_photos'],
        ]);
    }

    /**
     * Serve an authorized operational documentation photo for a customer's own shipment.
     * Rejects other companies' shipments (403), mismatched photo/session ownership (404),
     * cancelled movements (404), scanned documents / non-allow-listed slots (404),
     * and path traversal attempts (404).
     */
    public function servePhoto(Request $request, string $sessionId, string $photoId): BinaryFileResponse
    {
        $this->getCustomer($request);

        $session = ShippingSession::findOrFail($sessionId);
        $this->authorize('view', $session);

        $photo = ReportPhoto::with([
            'report:id,session_checkpoint_id,movement_id',
            'report.sessionCheckpoint:id,shipping_session_id',
            'report.movement:id,status',
        ])->findOrFail($photoId);

        $report = $photo->report;
        $sc = $report?->sessionCheckpoint;
        if (!$report || !$sc || (string) $sc->shipping_session_id !== (string) $session->id) {
            abort(404);
        }

        if ($report->movement) {
            $movementStatus = $this->monitoringService->normalizeStatus($report->movement->status);
            if ($movementStatus === 'CANCELLED') {
                abort(404);
            }
        }

        if (!$this->monitoringService->isAllowedOperationalPhoto($photo)) {
            abort(404);
        }

        $resolved = $this->monitoringService->resolvePhotoStoragePath($photo->photo_url);
        if ($resolved === null) {
            abort(404);
        }

        $response = response()->file($resolved['full_path'], [
            'Content-Type'           => $resolved['mime'],
            'Content-Disposition'    => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->setMaxAge(300);

        return $response;
    }
}

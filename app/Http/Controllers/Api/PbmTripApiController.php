<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\CiqpRecord;
use App\Models\PbmTrip;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Policies\PicScopePolicy;
use App\Services\PbmTripService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PbmTripApiController extends ApiController
{
    public function __construct(
        private readonly PbmTripService $pbmTripService,
    ) {
    }

    /**
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}/pbm-trips
     */
    public function index(Request $request, string $sessionId, string $checkpointId): JsonResponse
    {
        [$session, $checkpoint, $authError] = $this->resolveAndAuthorize($request, $sessionId, $checkpointId, isMutation: false);
        if ($authError) {
            return $authError;
        }

        $trips = $this->pbmTripService->listTrips($checkpoint);
        $ciqpCleared = CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
            ->whereRaw("UPPER(status) = 'CLEARED'")
            ->exists();

        return $this->success([
            'ciqp_cleared' => $ciqpCleared,
            'trips'        => $trips->map(fn (PbmTrip $t) => $this->formatTrip($t))->values(),
        ], 'Daftar perjalanan PBM berhasil dimuat.');
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/pbm-trips
     */
    public function store(Request $request, string $sessionId, string $checkpointId): JsonResponse
    {
        [$session, $checkpoint, $authError] = $this->resolveAndAuthorize($request, $sessionId, $checkpointId, isMutation: true);
        if ($authError) {
            return $authError;
        }

        $validated = $request->validate([
            'client_event_id' => ['nullable', 'string', 'max:100'],
            'notes'           => ['nullable', 'string', 'max:1000'],
        ]);

        $trip = $this->pbmTripService->createTrip(
            $session,
            $checkpoint,
            (string) $request->user()->id,
            $validated['client_event_id'] ?? null,
            $validated['notes'] ?? null,
        );

        return $this->created($this->formatTrip($trip), "Perjalanan PBM #{$trip->trip_no} berhasil dibuat.");
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/pbm-trips/{trip}/milestone
     */
    public function recordMilestone(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $tripId,
    ): JsonResponse {
        [$session, $checkpoint, $authError] = $this->resolveAndAuthorize($request, $sessionId, $checkpointId, isMutation: true);
        if ($authError) {
            return $authError;
        }

        $trip = PbmTrip::find($tripId);
        if (!$trip) {
            return $this->notFound('Perjalanan PBM tidak ditemukan.');
        }

        $validated = $request->validate([
            'milestone' => ['required', 'string', 'in:departed,arrived,onboard'],
            'latitude'  => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'event_at'  => ['nullable', 'date'],
        ]);

        $updated = $this->pbmTripService->recordMilestone(
            $session,
            $checkpoint,
            $trip,
            $validated['milestone'],
            (string) $request->user()->id,
            (float) $validated['latitude'],
            (float) $validated['longitude'],
            !empty($validated['event_at']) ? Carbon::parse($validated['event_at']) : null,
        );

        return $this->success($this->formatTrip($updated), 'Milestone perjalanan PBM berhasil dicatat.');
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/pbm-trips/{trip}/void
     */
    public function void(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $tripId,
    ): JsonResponse {
        [$session, $checkpoint, $authError] = $this->resolveAndAuthorize($request, $sessionId, $checkpointId, isMutation: true);
        if ($authError) {
            return $authError;
        }

        $trip = PbmTrip::find($tripId);
        if (!$trip) {
            return $this->notFound('Perjalanan PBM tidak ditemukan.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $voided = $this->pbmTripService->voidTrip(
            $session,
            $checkpoint,
            $trip,
            (string) $request->user()->id,
            $validated['reason'],
        );

        return $this->success($this->formatTrip($voided), "Perjalanan PBM #{$voided->trip_no} berhasil dibatalkan (void).");
    }

    private function resolveAndAuthorize(
        Request $request,
        string $sessionId,
        string $checkpointId,
        bool $isMutation,
    ): array {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return [null, null, $this->notFound('Sesi pengiriman tidak ditemukan.')];
        }

        $checkpoint = SessionCheckpoint::with(['checkpoint', 'picUser', 'pics'])->find($checkpointId);
        if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return [null, null, $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.')];
        }

        if ($isMutation) {
            if ($authError = app(PicScopePolicy::class)->authorizeAction($request->user(), $checkpoint, 'perjalanan_pbm')) {
                return [null, null, $authError];
            }
        }

        return [$session, $checkpoint, null];
    }

    private function formatTrip(PbmTrip $trip): array
    {
        return [
            'id'                    => (string) $trip->id,
            'session_checkpoint_id' => (string) $trip->session_checkpoint_id,
            'trip_no'               => (int) $trip->trip_no,
            'status'                => $trip->status,
            'departed_at'           => $trip->departed_at?->toISOString(),
            'departed_lat'          => $trip->departed_lat,
            'departed_lng'          => $trip->departed_lng,
            'departed_by'           => $trip->departed_by ? (string) $trip->departed_by : null,
            'departed_by_name'      => $trip->departedByUser?->name,
            'arrived_at'            => $trip->arrived_at?->toISOString(),
            'arrived_lat'           => $trip->arrived_lat,
            'arrived_lng'           => $trip->arrived_lng,
            'arrived_by'            => $trip->arrived_by ? (string) $trip->arrived_by : null,
            'arrived_by_name'       => $trip->arrivedByUser?->name,
            'onboard_at'            => $trip->onboard_at?->toISOString(),
            'onboard_lat'           => $trip->onboard_lat,
            'onboard_lng'           => $trip->onboard_lng,
            'onboard_by'            => $trip->onboard_by ? (string) $trip->onboard_by : null,
            'onboard_by_name'       => $trip->onboardByUser?->name,
            'notes'                 => $trip->notes,
            'void_reason'           => $trip->void_reason,
            'voided_by'             => $trip->voided_by ? (string) $trip->voided_by : null,
            'voided_by_name'        => $trip->voidedByUser?->name,
            'voided_at'             => $trip->voided_at?->toISOString(),
            'created_at'            => $trip->created_at?->toISOString(),
        ];
    }
}

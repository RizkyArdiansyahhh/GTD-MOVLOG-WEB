<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Resources\MovementResource;
use App\Models\Movement;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Services\MovementService;
use App\Services\PackingListProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Movement API Controller
 *
 * Exposes RESTful endpoints for managing physical transport movements (Tongkang & Trucks).
 * Delegates all domain invariants, lineage validation, and deletion checks to MovementService.
 */
class MovementApiController extends ApiController
{
    public function __construct(
        private readonly MovementService $movementService,
        private readonly PackingListProgressService $packingListProgressService,
    ) {}

    /**
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements
     * List resolved physical movements for a specific checkpoint stage.
     */
    public function index(Request $request, string $sessionId, string $checkpointId): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $checkpoint = SessionCheckpoint::with(['checkpoint', 'picUser'])->find($checkpointId);
        if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.');
        }

        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');
        $isSupervisor = $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor');
        $isStaff = $user->hasRole(UserRole::Staff->value) || $user->hasRole('staff');

        if ($isSuperAdmin || $isSupervisor || $isStaff) {
            // Authorized to view movements
        } elseif ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $isSessionMember = $session->sessionCheckpoints()
                ->where(function ($query) use ($user) {
                    $query->where('pic_user_id', $user->id)
                        ->orWhereHas('pics', fn ($q) => $q->where('user_id', $user->id));
                })
                ->exists();
            if (!$isSessionMember) {
                return $this->forbidden('Anda bukan petugas PIC yang ditugaskan pada sesi pengiriman ini.');
            }
        } else {
            return $this->forbidden('Anda tidak memiliki akses ke data pergerakan armada tahap ini.');
        }

        $movements = $this->movementService->resolveMovementsForCheckpoint($session, $checkpoint);
        $movements->loadMissing(['parentMovement', 'sessionCheckpoint.shippingSession']);

        return $this->success(
            MovementResource::collection($movements),
            'Movements retrieved successfully.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements
     * Register a new physical movement (Tongkang in Step 1 or Truck in Step 3).
     */
    public function store(Request $request, string $sessionId, string $checkpointId): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $checkpoint = SessionCheckpoint::with(['checkpoint', 'picUser', 'pics'])->find($checkpointId);
        if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.');
        }

        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');

        if ($isSuperAdmin) {
            // Authorized to register movement
        } elseif ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $picAssignment = \App\Models\SessionCheckpointPic::where('session_checkpoint_id', $checkpoint->id)
                ->where('user_id', $user->id)
                ->first();
            $isAssigned = (string) $checkpoint->pic_user_id === (string) $user->id || $picAssignment !== null;
            if (!$isAssigned) {
                return $this->forbidden('Anda bukan petugas PIC yang ditugaskan pada tahap checkpoint ini.');
            }

            $isLead = (string) $checkpoint->pic_user_id === (string) $user->id
                || ($picAssignment && $picAssignment->is_primary);
            $hasScope = $picAssignment && in_array(strtoupper((string) $picAssignment->responsibility_scope), ['ALL', 'OPERATIONAL'], true);

            if (!$isLead && !$hasScope) {
                return $this->forbidden('Anda bukan petugas PIC yang berwenang mendaftarkan armada fisik pada tahap ini.');
            }
        } else {
            return $this->forbidden('Anda tidak memiliki wewenang untuk mendaftarkan armada fisik.');
        }

        $validated = $request->validate([
            'id'                 => ['nullable', 'string', 'ulid'],
            'client_event_id'    => ['nullable', 'string', 'max:100'],
            'movement_name'      => ['nullable', 'string', 'max:255'],
            'barge_id'           => ['nullable', 'integer'],
            'truck_id'           => ['nullable', 'integer'],
            'allocated_quantity' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'allocated_unit'     => ['nullable', 'string', 'max:50'],
            'parent_movement_id' => ['nullable', 'string'],
            'capacity_ton'       => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'call_sign'          => ['nullable', 'string', 'max:100'],
            'brand_model'        => ['nullable', 'string', 'max:150'],
            'vendor_name'        => ['nullable', 'string', 'max:150'],
        ]);

        // Pre-check remaining unallocated for soft warning (Decision 7b: warn, do not reject)
        $allocSummaryBefore = $this->packingListProgressService->getAllocationSummary($session);
        $wasExistingByClientEvent = !empty($validated['client_event_id'])
            && Movement::where('client_event_id', trim((string) $validated['client_event_id']))->exists();

        $movement = $this->movementService->createMovement(
            $session,
            $checkpoint,
            $validated,
            (string) $user->id
        );

        $movement->loadMissing(['parentMovement', 'sessionCheckpoint.shippingSession']);

        $warnings = [];
        if (!$wasExistingByClientEvent) {
            $similarNames = $this->movementService->findSimilarMovementNames(
                $session,
                $movement->movement_type,
                $movement->movement_name,
                (string) $movement->id
            );
            if (!empty($similarNames)) {
                $warnings[] = [
                    'code'          => 'similar_movement_name',
                    'similar_names' => $similarNames,
                    'message'       => 'Nama armada mirip dengan armada lain pada sesi ini: ' . implode(', ', $similarNames),
                ];
            }

            if (
                $movement->movement_type !== \App\Enums\MovementType::HAULING
                && $movement->allocated_quantity !== null
                && (float) $allocSummaryBefore['total_packing_list'] > 0
                && (float) $movement->allocated_quantity > (float) $allocSummaryBefore['remaining_unallocated'] + 0.0005
            ) {
                $warnings[] = [
                    'code'                  => 'allocation_exceeds_remaining',
                    'allocated_quantity'    => (float) $movement->allocated_quantity,
                    'remaining_unallocated' => (float) $allocSummaryBefore['remaining_unallocated'],
                    'unit'                  => $allocSummaryBefore['unit'],
                    'message'               => "Alokasi ({$movement->allocated_quantity}) melebihi sisa packing list yang belum dialokasikan ({$allocSummaryBefore['remaining_unallocated']} {$allocSummaryBefore['unit']}).",
                ];
            }
        }

        $responsePayload = [
            'success' => true,
            'message' => 'Armada fisik berhasil didaftarkan.',
            'data'    => new MovementResource($movement),
        ];
        if (!empty($warnings)) {
            $responsePayload['warnings'] = $warnings;
        }

        return response()->json($responsePayload, 201);
    }

    /**
     * PUT|PATCH /api/v1/sessions/{session}/movements/{movement}
     * Update an existing physical movement (e.g. rename).
     */
    public function update(Request $request, string $sessionId, string $movementId): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $movement = Movement::with('sessionCheckpoint')->find($movementId);
        if (!$movement || (string) $movement->sessionCheckpoint?->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Armada tidak ditemukan pada sesi pengiriman ini.');
        }

        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');

        if ($isSuperAdmin) {
            // Authorized to update
        } elseif ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $picAssignment = \App\Models\SessionCheckpointPic::where('session_checkpoint_id', $movement->session_checkpoint_id)
                ->where('user_id', $user->id)
                ->first();
            $isLead = (string) $movement->sessionCheckpoint?->pic_user_id === (string) $user->id
                || ($picAssignment && $picAssignment->is_primary);
            $hasScope = $picAssignment && in_array(strtoupper((string) $picAssignment->responsibility_scope), ['ALL', 'OPERATIONAL'], true);

            if (!$isLead && !$hasScope) {
                return $this->forbidden('Anda bukan petugas PIC yang berwenang mengubah armada ini.');
            }
        } else {
            return $this->forbidden('Anda tidak memiliki wewenang untuk mengubah data armada fisik.');
        }

        $validated = $request->validate([
            'movement_name'      => ['required', 'string', 'max:255'],
            'allocated_quantity' => ['nullable', 'numeric', 'min:0', 'max:999999999.99'],
            'allocated_unit'     => ['nullable', 'string', 'max:50'],
        ]);

        // Decision 7d: Lock allocated_quantity for field-worker once movement has report or quantity_log
        $isMutatingAllocation = (array_key_exists('allocated_quantity', $validated)
            && (float) ($validated['allocated_quantity'] ?? -1) !== (float) ($movement->allocated_quantity ?? -1))
            || (array_key_exists('allocated_unit', $validated) && $validated['allocated_unit'] !== $movement->allocated_unit);

        if (!$isSuperAdmin && $isMutatingAllocation && $this->packingListProgressService->isAllocationLocked($movement)) {
            return $this->forbidden(
                'Alokasi armada sudah dikunci karena armada telah memiliki laporan atau catatan kuantitas. Hanya Admin/Supervisor yang dapat mengubahnya melalui web.'
            );
        }

        $updatedMovement = $this->movementService->updateMovement(
            $session,
            $movement,
            $validated,
            (string) $user->id
        );

        return $this->success(
            new MovementResource($updatedMovement),
            'Armada berhasil diperbarui.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/movements/{movement}/cancel
     * Cancel a wrong-input physical movement (status = CANCELLED) if it has no reports/logs.
     */
    public function cancel(Request $request, string $sessionId, string $movementId): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $movement = Movement::with('sessionCheckpoint')->find($movementId);
        if (!$movement || (string) $movement->sessionCheckpoint?->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Armada tidak ditemukan pada sesi pengiriman ini.');
        }

        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');

        if ($isSuperAdmin) {
            // Authorized
        } elseif ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $picAssignment = \App\Models\SessionCheckpointPic::where('session_checkpoint_id', $movement->session_checkpoint_id)
                ->where('user_id', $user->id)
                ->first();
            $isLead = (string) $movement->sessionCheckpoint?->pic_user_id === (string) $user->id
                || ($picAssignment && $picAssignment->is_primary);
            $hasScope = $picAssignment && in_array(strtoupper((string) $picAssignment->responsibility_scope), ['ALL', 'OPERATIONAL'], true);

            if (!$isLead && !$hasScope) {
                return $this->forbidden('Anda bukan petugas PIC yang berwenang membatalkan armada ini.');
            }
        } else {
            return $this->forbidden('Anda tidak memiliki wewenang untuk membatalkan armada fisik.');
        }

        $cancelled = $this->movementService->cancelMovement($session, $movement);

        return $this->success(
            new MovementResource($cancelled),
            'Armada berhasil dibatalkan.'
        );
    }

    /**
     * DELETE /api/v1/sessions/{session}/movements/{movement}
     * Delete an unstarted physical movement.
     */
    public function destroy(Request $request, string $sessionId, string $movementId): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $movement = Movement::with('sessionCheckpoint')->find($movementId);
        if (!$movement || (string) $movement->sessionCheckpoint?->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Armada tidak ditemukan pada sesi pengiriman ini.');
        }

        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');

        if ($isSuperAdmin) {
            // Authorized to delete
        } elseif ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $picAssignment = \App\Models\SessionCheckpointPic::where('session_checkpoint_id', $movement->session_checkpoint_id)
                ->where('user_id', $user->id)
                ->first();
            $isLead = (string) $movement->sessionCheckpoint?->pic_user_id === (string) $user->id
                || ($picAssignment && $picAssignment->is_primary);
            $hasScope = $picAssignment && in_array(strtoupper((string) $picAssignment->responsibility_scope), ['ALL', 'OPERATIONAL'], true);

            if (!$isLead && !$hasScope) {
                return $this->forbidden('Anda bukan petugas PIC yang berwenang menghapus armada ini.');
            }
        } else {
            return $this->forbidden('Anda tidak memiliki wewenang untuk menghapus armada fisik.');
        }

        $this->movementService->deleteMovement($session, $movement);

        return $this->success(null, 'Armada berhasil dihapus.');
    }
}

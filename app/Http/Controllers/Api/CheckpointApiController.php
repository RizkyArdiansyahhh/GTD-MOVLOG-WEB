<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Resources\CheckpointResource;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Checkpoint API Controller
 *
 * Exposes read-only access to SessionCheckpoint resources within a ShippingSession.
 * Enforces stage integrity and strict PIC assignment authorization.
 */
class CheckpointApiController extends ApiController
{
    public function __construct(
        private readonly \App\Services\SessionCheckpointService $sessionCheckpointService,
    ) {}

    /**
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}
     * Retrieve details of a specific checkpoint including its frozen template snapshot.
     */
    public function show(Request $request, string $sessionId, string $checkpointId): JsonResponse
    {
        $user = $request->user();

        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $checkpoint = SessionCheckpoint::with(['checkpoint', 'picUser', 'pics.user'])->find($checkpointId);
        if (!$checkpoint) {
            return $this->notFound('Tahap checkpoint tidak ditemukan.');
        }

        // Integrity check: checkpoint must belong to the requested session
        if ((string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.');
        }

        // ─── Authorization Check ──────────────────────────────────────────
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');
        $isSupervisor = $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor');
        $isStaff = $user->hasRole(UserRole::Staff->value) || $user->hasRole('staff');

        if ($isSuperAdmin || $isSupervisor || $isStaff) {
            // Authorized
        } elseif ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $isAssigned = (string) $checkpoint->pic_user_id === (string) $user->id
                || $checkpoint->pics->contains('user_id', $user->id);
            if (!$isAssigned) {
                return $this->forbidden('Anda bukan petugas PIC yang ditugaskan pada tahap checkpoint ini.');
            }
        } else {
            return $this->forbidden('Anda tidak memiliki akses ke tahap checkpoint ini.');
        }

        return $this->success(
            new CheckpointResource($checkpoint),
            'Checkpoint details retrieved successfully.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/complete
     * Complete the active checkpoint and advance the shipping session.
     */
    public function complete(Request $request, string $sessionId, string $checkpointId): JsonResponse
    {
        $user = $request->user();

        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $checkpoint = SessionCheckpoint::with(['checkpoint', 'picUser', 'pics.user', 'shippingSession'])->find($checkpointId);
        if (!$checkpoint) {
            return $this->notFound('Tahap checkpoint tidak ditemukan.');
        }

        // Integrity check: checkpoint must belong to the requested session
        if ((string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.');
        }

        // ─── Authorization Check ──────────────────────────────────────────
        // Normal complete: super-admin or primary/lead field-worker PIC of this checkpoint.
        // Force complete with reason: super-admin or supervisor ONLY.
        $forceComplete = $request->boolean('force_complete', false);
        $forceReason = is_string($request->input('reason')) ? trim((string) $request->input('reason')) : null;

        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');
        $isSupervisor = $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor');

        if ($forceComplete) {
            if (!$isSuperAdmin && !$isSupervisor) {
                return $this->forbidden('Hanya super-admin atau supervisor yang dapat menutup tahap secara manual dengan alasan.');
            }
        } elseif ($isSuperAdmin) {
            // Authorized
        } elseif ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $isLeadPic = (string) $checkpoint->pic_user_id === (string) $user->id
                || $checkpoint->pics->where('user_id', $user->id)->where('is_primary', true)->isNotEmpty();
            if (!$isLeadPic) {
                return $this->forbidden('Anda bukan petugas PIC yang ditugaskan pada tahap checkpoint ini.');
            }
        } else {
            return $this->forbidden('Anda tidak memiliki wewenang untuk menyelesaikan tahap checkpoint ini.');
        }

        $this->sessionCheckpointService->completeCheckpoint(
            $checkpoint,
            $user,
            $forceComplete,
            $forceReason
        );

        return $this->success(
            new CheckpointResource($checkpoint->fresh(['checkpoint', 'picUser', 'pics.user'])),
            'Tahap checkpoint berhasil diselesaikan.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/finance-trigger
     * Idempotently trigger Finance settlement report for Step 4.
     */
    public function triggerFinance(Request $request, string $sessionId, string $checkpointId): JsonResponse
    {
        $user = $request->user();

        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $checkpoint = SessionCheckpoint::with(['checkpoint', 'picUser', 'pics.user', 'shippingSession'])->find($checkpointId);
        if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.');
        }

        // Authorization: super-admin, supervisor, or primary PIC of this checkpoint
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');
        $isSupervisor = $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor');
        $isLeadPic = (string) $checkpoint->pic_user_id === (string) $user->id
            || $checkpoint->pics->where('user_id', $user->id)->where('is_primary', true)->isNotEmpty();

        if (!$isSuperAdmin && !$isSupervisor && !$isLeadPic) {
            return $this->forbidden('Anda tidak memiliki wewenang untuk memicu laporan finance.');
        }

        $notes = $request->input('notes');
        $result = $this->sessionCheckpointService->triggerFinanceSettlement($session, (string) $user->id, $notes ? (string) $notes : null);

        return $this->success(
            $result,
            $result['message']
        );
    }
}

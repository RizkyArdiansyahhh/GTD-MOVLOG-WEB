<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Services\PackingListProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PackingListProgressApiController extends ApiController
{
    public function __construct(
        private readonly PackingListProgressService $progressService,
    ) {}

    /**
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}/packing-list-progress
     */
    public function progress(Request $request, string $sessionId, string $checkpointId): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $checkpoint = SessionCheckpoint::with('checkpoint')->find($checkpointId);
        if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.');
        }

        if ($authError = $this->authorizeRead($request, $session)) {
            return $authError;
        }

        $data = $this->progressService->getCheckpointProgress($session, $checkpoint);

        return $this->success($data, 'Packing list progress retrieved successfully.');
    }

    /**
     * GET /api/v1/sessions/{session}/allocation-summary
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}/allocation-summary
     */
    public function allocationSummary(Request $request, string $sessionId, ?string $checkpointId = null): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        if ($checkpointId !== null) {
            $checkpoint = SessionCheckpoint::find($checkpointId);
            if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
                return $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.');
            }
        }

        if ($authError = $this->authorizeRead($request, $session)) {
            return $authError;
        }

        $summary = $this->progressService->getAllocationSummary($session);

        return $this->success($summary, 'Allocation summary retrieved successfully.');
    }

    private function authorizeRead(Request $request, ShippingSession $session): ?JsonResponse
    {
        $user = $request->user();
        $isPrivileged = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin')
            || $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor')
            || $user->hasRole(UserRole::Staff->value) || $user->hasRole('staff');

        if ($isPrivileged) {
            return null;
        }

        if ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $isSessionMember = $session->sessionCheckpoints()
                ->where(function ($query) use ($user) {
                    $query->where('pic_user_id', $user->id)
                        ->orWhereHas('pics', fn ($q) => $q->where('user_id', $user->id));
                })
                ->exists();

            if ($isSessionMember) {
                return null;
            }

            return $this->forbidden('Anda bukan petugas PIC yang ditugaskan pada sesi pengiriman ini.');
        }

        if ($user->hasRole(UserRole::Customer->value) || $user->hasRole('customer')) {
            if ((string) $user->customer_id === (string) $session->customer_id) {
                return null;
            }
        }

        return $this->forbidden('Anda tidak memiliki akses ke progres packing list sesi ini.');
    }
}

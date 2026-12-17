<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Models\PackingListItem;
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

        $checkpoint = null;
        if ($checkpointId !== null) {
            $checkpoint = SessionCheckpoint::find($checkpointId);
            if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
                return $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.');
            }
        }

        if ($authError = $this->authorizeRead($request, $session)) {
            return $authError;
        }

        $summary = $this->progressService->getAllocationSummary($session, $checkpoint);

        return $this->success($summary, 'Allocation summary retrieved successfully.');
    }

    /**
     * PATCH /api/v1/sessions/{session}/packing-list-items/{item}/measure-type
     * Manually override measure_type (COUNT|BULK) for a packing list item.
     * Restricted to Super Admin or Supervisor.
     */
    public function overrideMeasureType(Request $request, string $sessionId, string $itemId): JsonResponse
    {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return $this->notFound('Sesi pengiriman tidak ditemukan.');
        }

        $item = PackingListItem::where('id', $itemId)
            ->where('shipping_session_id', $session->id)
            ->first();
        if (!$item) {
            return $this->notFound('Item packing list tidak ditemukan pada sesi ini.');
        }

        $user = $request->user();
        $canOverride = $user && (
            $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin')
            || $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor')
        );
        if (!$canOverride) {
            return $this->forbidden('Hanya Admin atau Supervisor yang dapat mengubah jenis ukur (COUNT/BULK) item packing list.');
        }

        $validated = $request->validate([
            'measure_type' => ['required', 'string', 'in:COUNT,BULK,count,bulk'],
        ]);

        $updated = $this->progressService->overrideMeasureType($item, (string) $validated['measure_type']);

        return $this->success([
            'id'                    => (string) $updated->id,
            'item_name'             => $updated->item_name,
            'unit'                  => $updated->unit,
            'measure_type'          => $updated->measure_type,
            'measure_type_override' => (bool) $updated->measure_type_override,
        ], 'Jenis ukur item packing list berhasil diperbarui.');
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

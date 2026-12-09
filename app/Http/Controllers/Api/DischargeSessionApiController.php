<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Models\Movement;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Policies\PicScopePolicy;
use App\Services\DischargeSessionService;
use App\Services\MovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class DischargeSessionApiController extends ApiController
{
    public function __construct(
        private readonly DischargeSessionService $dischargeSessionService,
        private readonly MovementService $movementService,
        private readonly PicScopePolicy $picScopePolicy,
    ) {}

    /**
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions
     */
    public function index(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId
        );
        if ($authError) {
            return $authError;
        }

        $data = $this->dischargeSessionService->listSessions($session, $checkpoint, $movement);

        return $this->success($data, 'Daftar sesi bongkar berhasil diambil.');
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions
     */
    public function store(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId,
            isMutation: true
        );
        if ($authError) {
            return $authError;
        }

        if ($scopeError = $this->picScopePolicy->authorizeAction($request->user(), $checkpoint, 'DISCHARGE_SESSION')) {
            return $scopeError;
        }

        $validated = $request->validate([
            'notes'                        => ['nullable', 'string', 'max:500'],
            'started_at'                   => ['nullable', 'date'],
            'client_event_id'              => ['nullable', 'string', 'max:100'],
            'items'                        => ['nullable', 'array'],
            'items.*.packing_list_item_id' => ['nullable', 'string', 'max:36'],
            'items.*.quantity'             => ['required_with:items', 'numeric', 'gt:0'],
            'items.*.unit'                 => ['nullable', 'string', 'max:50'],
            'items.*.notes'                => ['nullable', 'string', 'max:500'],
        ]);

        $result = $this->dischargeSessionService->createSession(
            $session,
            $checkpoint,
            $movement,
            (string) $request->user()->id,
            $validated['items'] ?? [],
            $validated['notes'] ?? null,
            !empty($validated['started_at']) ? Carbon::parse($validated['started_at']) : null,
            $validated['client_event_id'] ?? $request->header('X-Idempotency-Key'),
        );

        return response()->json([
            'success'  => true,
            'message'  => 'Sesi bongkar berhasil dibuka.',
            'data'     => $result['session'],
            'bongkar_status' => $result['bongkar_status'],
            'warnings' => $result['warnings'],
        ], 201);
    }

    /**
     * PATCH /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/{dischargeSession}/items
     */
    public function updateItems(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
        string $dischargeSessionId,
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId,
            isMutation: true
        );
        if ($authError) {
            return $authError;
        }

        if ($scopeError = $this->picScopePolicy->authorizeAction($request->user(), $checkpoint, 'DISCHARGE_SESSION')) {
            return $scopeError;
        }

        $validated = $request->validate([
            'base_version'                          => ['required', 'integer', 'min:1'],
            'notes'                                 => ['nullable', 'string', 'max:500'],
            'add_items'                             => ['nullable', 'array'],
            'add_items.*.packing_list_item_id'      => ['nullable', 'string', 'max:36'],
            'add_items.*.quantity'                  => ['required_with:add_items', 'numeric', 'gt:0'],
            'add_items.*.unit'                      => ['nullable', 'string', 'max:50'],
            'add_items.*.notes'                     => ['nullable', 'string', 'max:500'],
            'replace_items'                         => ['nullable', 'array'],
            'replace_items.*.log_id'                => ['required_with:replace_items', 'string', 'max:36'],
            'replace_items.*.packing_list_item_id'  => ['nullable', 'string', 'max:36'],
            'replace_items.*.quantity'              => ['nullable', 'numeric', 'gt:0'],
            'replace_items.*.unit'                  => ['nullable', 'string', 'max:50'],
            'replace_items.*.notes'                 => ['nullable', 'string', 'max:500'],
            'remove_log_ids'                        => ['nullable', 'array'],
            'remove_log_ids.*'                      => ['string', 'max:36'],
        ]);

        $result = $this->dischargeSessionService->updateSessionItems(
            $session,
            $checkpoint,
            $movement,
            $dischargeSessionId,
            (int) $validated['base_version'],
            (string) $request->user()->id,
            $validated['add_items'] ?? [],
            $validated['replace_items'] ?? [],
            $validated['remove_log_ids'] ?? [],
            $validated['notes'] ?? null,
        );

        return response()->json([
            'success'        => true,
            'message'        => 'Item sesi bongkar berhasil diperbarui.',
            'data'           => $result['session'],
            'bongkar_status' => $result['bongkar_status'],
            'warnings'       => $result['warnings'],
        ], 200);
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/{dischargeSession}/close
     */
    public function close(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
        string $dischargeSessionId,
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId,
            isMutation: true
        );
        if ($authError) {
            return $authError;
        }

        if ($scopeError = $this->picScopePolicy->authorizeAction($request->user(), $checkpoint, 'DISCHARGE_SESSION')) {
            return $scopeError;
        }

        $validated = $request->validate([
            'base_version' => ['required', 'integer', 'min:1'],
            'ended_at'     => ['nullable', 'date'],
        ]);

        $result = $this->dischargeSessionService->closeSession(
            $session,
            $checkpoint,
            $movement,
            $dischargeSessionId,
            (int) $validated['base_version'],
            (string) $request->user()->id,
            !empty($validated['ended_at']) ? Carbon::parse($validated['ended_at']) : null,
        );

        return response()->json([
            'success'        => true,
            'message'        => 'Sesi bongkar berhasil ditutup.',
            'data'           => $result['session'],
            'bongkar_status' => $result['bongkar_status'],
            'warnings'       => $result['warnings'],
        ], 200);
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/{dischargeSession}/void
     */
    public function void(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
        string $dischargeSessionId,
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId,
            isMutation: true
        );
        if ($authError) {
            return $authError;
        }

        if ($scopeError = $this->picScopePolicy->authorizeAction($request->user(), $checkpoint, 'DISCHARGE_SESSION')) {
            return $scopeError;
        }

        $validated = $request->validate([
            'base_version' => ['required', 'integer', 'min:1'],
            'void_reason'  => ['required', 'string', 'min:5', 'max:255'],
        ]);

        try {
            $result = $this->dischargeSessionService->voidSession(
                $session,
                $checkpoint,
                $movement,
                $dischargeSessionId,
                (int) $validated['base_version'],
                (string) $validated['void_reason'],
                (string) $request->user()->id,
                $this->picScopePolicy->isSuperAdmin($request->user()),
            );
        } catch (\App\Exceptions\BusinessException $e) {
            if ($e->getCode() === 403) {
                return $this->forbidden($e->getMessage());
            }
            throw $e;
        }

        return response()->json([
            'success'        => true,
            'message'        => 'Sesi bongkar berhasil dibatalkan.',
            'data'           => $result['session'],
            'bongkar_status' => $result['bongkar_status'],
        ], 200);
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/finish-bongkar
     */
    public function finishBongkar(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId,
            isMutation: true
        );
        if ($authError) {
            return $authError;
        }

        if ($scopeError = $this->picScopePolicy->authorizeAction($request->user(), $checkpoint, 'DISCHARGE_SESSION')) {
            return $scopeError;
        }

        $result = $this->dischargeSessionService->finishBongkar(
            $session,
            $checkpoint,
            $movement,
            (string) $request->user()->id,
        );

        return $this->success($result, 'Status bongkar berhasil ditandai FINISHED.');
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-sessions/reopen-bongkar
     */
    public function reopenBongkar(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId,
            isMutation: true
        );
        if ($authError) {
            return $authError;
        }

        if ($scopeError = $this->picScopePolicy->authorizeAction($request->user(), $checkpoint, 'DISCHARGE_SESSION')) {
            return $scopeError;
        }

        $validated = $request->validate([
            'reopen_reason' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        try {
            $result = $this->dischargeSessionService->reopenBongkar(
                $session,
                $checkpoint,
                $movement,
                (string) $validated['reopen_reason'],
                (string) $request->user()->id,
                $this->picScopePolicy->isSuperAdmin($request->user()),
            );
        } catch (\App\Exceptions\BusinessException $e) {
            if ($e->getCode() === 403) {
                return $this->forbidden($e->getMessage());
            }
            throw $e;
        }

        return $this->success($result, 'Status bongkar berhasil dibuka kembali.');
    }

    /**
     * @return array{0: ?ShippingSession, 1: ?SessionCheckpoint, 2: ?Movement, 3: ?JsonResponse}
     */
    private function resolveAndAuthorize(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
        bool $isMutation = false,
    ): array {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return [null, null, null, $this->notFound('Sesi pengiriman tidak ditemukan.')];
        }

        $checkpoint = SessionCheckpoint::with(['checkpoint', 'picUser', 'pics.user'])->find($checkpointId);
        if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return [null, null, null, $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.')];
        }

        $movement = $this->movementService->resolveMovementForStage($session, $checkpoint, $movementId);

        $user = $request->user();
        if ($this->picScopePolicy->isSuperAdmin($user)) {
            return [$session, $checkpoint, $movement, null];
        }

        $isSupervisor = $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor');
        $isStaff = $user->hasRole(UserRole::Staff->value) || $user->hasRole('staff');

        if ($isSupervisor || $isStaff) {
            if ($isMutation) {
                return [null, null, null, $this->forbidden('Peran ini hanya memiliki hak akses lihat (read-only) untuk laporan.')];
            }
            return [$session, $checkpoint, $movement, null];
        }

        if ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $isDirectPic = (string) $checkpoint->pic_user_id === (string) $user->id;
            $picAssignment = SessionCheckpointPic::where('session_checkpoint_id', $checkpoint->id)
                ->where('user_id', $user->id)
                ->first();

            if (!$isDirectPic && !$picAssignment) {
                return [null, null, null, $this->forbidden('Anda bukan petugas PIC yang ditugaskan pada tahap checkpoint ini.')];
            }

            return [$session, $checkpoint, $movement, null];
        }

        return [null, null, null, $this->forbidden('Anda tidak memiliki akses ke laporan armada ini.')];
    }
}

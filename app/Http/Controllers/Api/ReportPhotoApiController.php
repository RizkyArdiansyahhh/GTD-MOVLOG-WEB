<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Models\Movement;
use App\Models\ReportPhoto;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Services\MovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Report Photo API Controller
 *
 * Manages uploading, slot-based replacement, and deletion of isolated inspection photos.
 */
class ReportPhotoApiController extends ApiController
{
    public function __construct(
        private readonly MovementService $movementService,
    ) {}

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/general-report/photos
     * Upload or replace a photo in a general checkpoint photo slot.
     */
    public function storeGeneralPhoto(
        Request $request,
        string $sessionId,
        string $checkpointId
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            movementId: null
        );

        if ($authError) {
            return $authError;
        }

        $validated = $request->validate([
            'photo'                => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            'field_key'            => ['required', 'string', 'max:100'],
            'action_key'           => ['nullable', 'string', 'max:50'],
            'client_event_id'      => ['nullable', 'string', 'max:100'],
            'caption'              => ['nullable', 'string', 'max:255'],
            'taken_at'             => ['nullable', 'date'],
            'discharge_session_id' => ['nullable', 'string', 'max:36'],
        ], [
            'photo.image' => 'File harus berupa gambar yang valid.',
            'photo.mimes' => 'Format foto tidak didukung. Gunakan JPEG, JPG, PNG, atau WEBP.',
            'photo.max'   => 'Ukuran foto maksimal 10 MB.',
        ]);

        $fieldKey = (string) $validated['field_key'];
        $snapshot = $checkpoint->template_snapshot;
        $photoSlots = collect($snapshot['photo_slots'] ?? []);
        $slot = $photoSlots->firstWhere('field_key', $fieldKey);

        // Derive scope from template_fields or snapshot
        $templateId = $snapshot['template_id']
            ?? \App\Models\ReportTemplate::where('checkpoint_id', $checkpoint->checkpoint_id)
                ->where('is_active', true)
                ->value('id');
        $templateField = \App\Models\TemplateField::where('field_key', $fieldKey)
            ->when($templateId, fn ($q) => $q->where('template_id', $templateId))
            ->first();

        $slotScope = str_starts_with($fieldKey, 'foto_equipment_')
            ? 'CHECKPOINT'
            : ($templateField?->scope ?? $slot['scope'] ?? 'MOVEMENT');
        if ($slotScope !== 'CHECKPOINT') {
            throw new \App\Exceptions\BusinessException(
                "Slot foto '{$fieldKey}' bukan slot foto laporan umum (scope: {$slotScope}). Gunakan endpoint armada.",
                422,
                'FIELD_SCOPE_MISMATCH'
            );
        }

        // PIC Authorization: exact match on derived action_key
        $scopeError = $this->authorizePicResponsibilityScope($request, $checkpoint, [$fieldKey]);
        if ($scopeError) {
            return $scopeError;
        }

        if (($slot['gate_rule'] ?? null) === 'ciqp_cleared') {
            $isClearedInDb = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                ->whereRaw("UPPER(status) = 'CLEARED'")
                ->exists();
            $hasClearedInReport = \App\Models\ReportValue::whereHas('report', fn ($q) => $q->whereNull('movement_id')->where('session_checkpoint_id', $checkpoint->id))
                ->whereIn('field_key', ['status_ciqp', 'ciqp_status'])
                ->whereRaw("UPPER(value) = 'CLEARED'")
                ->exists();

            if (!$isClearedInDb && !$hasClearedInReport) {
                throw new \App\Exceptions\BusinessException('Proses ini terkunci karena CIQP belum berstatus CLEARED.', 422);
            }
        }

        $actionKey = $templateField?->action_key
            ?? $slot['action_key']
            ?? \App\Services\SessionCheckpointService::inferActionKey($fieldKey);

        $file = $request->file('photo');
        $path = $file->store('reports/photos', 'public');
        $photoUrl = Storage::disk('public')->url($path);

        $allowMultiple = $request->boolean('allow_multiple', false) || !empty($validated['client_event_id']);

        try {
            $result = $this->movementService->uploadReportPhoto(
                $session,
                $checkpoint,
                null,
                $validated['field_key'],
                $photoUrl,
                (string) $request->user()->id,
                $validated['caption'] ?? null,
                !empty($validated['taken_at']) ? Carbon::parse($validated['taken_at']) : null,
                $actionKey,
                $validated['client_event_id'] ?? null,
                $allowMultiple,
            );
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($path);
            throw $e;
        }

        if (!empty($result['old_photo_url'])) {
            $this->deletePhysicalFile($result['old_photo_url']);
        }

        $photo = $result['photo'];

        return $this->created([
            'id'                   => (string) $photo->id,
            'template_field_id'    => $photo->template_field_id,
            'field_key'            => $photo->field_key ?? $photo->templateField?->field_key ?? $validated['field_key'],
            'action_key'           => $photo->action_key,
            'discharge_session_id' => $photo->discharge_session_id,
            'late_upload'          => (bool) $photo->late_upload,
            'client_event_id'      => $photo->client_event_id,
            'photo_url'            => $photo->photo_url,
            'caption'              => $photo->caption,
            'taken_at'             => $photo->taken_at?->toISOString(),
        ], 'Foto laporan umum berhasil diunggah.');
    }

    /**
     * DELETE /api/v1/sessions/{session}/checkpoints/{checkpoint}/general-report/photos/{photo}
     * Delete an isolated photo from a general checkpoint report.
     */
    public function destroyGeneralPhoto(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $photoId
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            movementId: null
        );

        if ($authError) {
            return $authError;
        }

        $photoModel = \App\Models\ReportPhoto::find($photoId);
        if ($photoModel && !empty($photoModel->field_key)) {
            if ($scopeError = $this->authorizePicResponsibilityScope($request, $checkpoint, [(string) $photoModel->field_key])) {
                return $scopeError;
            }
        }

        $photoUrl = $this->movementService->deleteReportPhoto(
            $session,
            $checkpoint,
            null,
            $photoId
        );

        $this->deletePhysicalFile($photoUrl);

        return $this->success(null, 'Foto laporan umum berhasil dihapus.');
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report/photos
     * Upload or replace a photo in a specific photo slot.
     */
    public function store(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId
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

        $validated = $request->validate([
            'photo'                => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            'field_key'            => ['required', 'string', 'max:100'],
            'action_key'           => ['nullable', 'string', 'max:50'],
            'client_event_id'      => ['nullable', 'string', 'max:100'],
            'caption'              => ['nullable', 'string', 'max:255'],
            'taken_at'             => ['nullable', 'date'],
            'discharge_session_id' => ['nullable', 'string', 'max:36'],
        ], [
            'photo.image' => 'File harus berupa gambar yang valid.',
            'photo.mimes' => 'Format foto tidak didukung. Gunakan JPEG, JPG, PNG, atau WEBP.',
            'photo.max'   => 'Ukuran foto maksimal 10 MB.',
        ]);

        $snapshot = $checkpoint->template_snapshot;
        $photoSlots = collect($snapshot['photo_slots'] ?? []);
        $fieldKey = (string) $validated['field_key'];
        $slot = $photoSlots->firstWhere('field_key', $fieldKey);

        $isDynamicOrAlias = str_starts_with($fieldKey, 'foto_equipment_')
            || str_starts_with($fieldKey, 'equipment_')
            || in_array($fieldKey, [
                'foto_surat_jalan_pod',
                'foto_surat_jalan_ttd_cap',
                'foto_truck_depan',
                'foto_truck_samping',
                'foto_truk_depan',
                'foto_truk_samping',
                'foto_sim_supir',
                'foto_stnk',
                'foto_stnk_truk',
                'tire_photos',
                'foto_lashing_truk',
                'foto_muat_barang',
                'foto_truk_berangkat',
                'foto_surat_jalan',
                'foto_equipment',
                'foto_equipment_lct',
                'foto_ciqp_approval',
                'foto_discharge_equipment',
                'foto_kargo_mv',
                'foto_sandar_longside',
                'foto_progress_bongkar',
                'foto_lashing_tongkang',
                'foto_barge_cast_off',
                'foto_crane_sling_prep',
                'foto_berthing_pelindo',
                'foto_discharge_port',
                'foto_cargo_temporary_storage',
                'foto_custom_inspection',
                'foto_proses_sandar_mv',
            ], true);

        if (!$slot && !$isDynamicOrAlias) {
            throw new \App\Exceptions\BusinessException("Slot foto '{$fieldKey}' tidak terdaftar pada template tahap ini.", 422);
        }

        // PIC Authorization: exact match on derived action_key
        $scopeError = $this->authorizePicResponsibilityScope($request, $checkpoint, [$fieldKey]);
        if ($scopeError) {
            return $scopeError;
        }

        if (($slot['gate_rule'] ?? null) === 'ciqp_cleared') {
            $isClearedInDb = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                ->whereRaw("UPPER(status) = 'CLEARED'")
                ->exists();
            $hasClearedInReport = \App\Models\ReportValue::whereHas('report', fn ($q) => $q->where('movement_id', $movement->id)->where('session_checkpoint_id', $checkpoint->id))
                ->whereIn('field_key', ['status_ciqp', 'ciqp_status'])
                ->whereRaw("UPPER(value) = 'CLEARED'")
                ->exists();

            if (!$isClearedInDb && !$hasClearedInReport) {
                throw new \App\Exceptions\BusinessException('Proses ini terkunci karena CIQP belum berstatus CLEARED.', 422);
            }
        }

        // Determine scope for legacy interceptor
        $templateId = $snapshot['template_id']
            ?? \App\Models\ReportTemplate::where('checkpoint_id', $checkpoint->checkpoint_id)
                ->where('is_active', true)
                ->value('id');
        $templateField = \App\Models\TemplateField::where('field_key', $fieldKey)
            ->when($templateId, fn ($q) => $q->where('template_id', $templateId))
            ->first();

        $slotScope = str_starts_with($fieldKey, 'foto_equipment_')
            ? 'CHECKPOINT'
            : ($templateField?->scope ?? $slot['scope'] ?? 'MOVEMENT');
        $targetMovement = $movement;

        if ($slotScope === 'CHECKPOINT') {
            \Illuminate\Support\Facades\Log::warning(
                "[DEPRECATION WARNING] Legacy client uploaded photo for CHECKPOINT-scoped slot '{$fieldKey}' to movement photo endpoint. " .
                "Redirecting to general checkpoint report. Planned removal: will return 422 FIELD_SCOPE_MISMATCH after transition period.",
                [
                    'checkpoint_id' => $checkpoint->id,
                    'movement_id'   => $movement->id,
                    'user_id'       => $request->user()->id,
                    'field_key'     => $fieldKey,
                ]
            );
            $targetMovement = null;
        }

        // Domain Authority: Client CANNOT dictate action_key to bypass scope
        $actionKey = $templateField?->action_key
            ?? $slot['action_key']
            ?? \App\Services\SessionCheckpointService::inferActionKey($fieldKey);

        $dischargeSessionId = !empty($validated['discharge_session_id']) ? (string) $validated['discharge_session_id'] : null;
        $lateUpload = false;
        if ($dischargeSessionId !== null) {
            $resolvedDs = app(\App\Services\DischargeSessionService::class)->resolveSessionForPhotoUpload(
                $checkpoint,
                $movement,
                $dischargeSessionId,
            );
            $lateUpload = $resolvedDs['late_upload'];
        }

        $file = $request->file('photo');
        $path = $file->store('reports/photos', 'public');
        $photoUrl = Storage::disk('public')->url($path);

        $allowMultiple = $request->boolean('allow_multiple', false) || !empty($validated['client_event_id']) || $dischargeSessionId !== null;

        try {
            $result = $this->movementService->uploadReportPhoto(
                $session,
                $checkpoint,
                $targetMovement,
                $validated['field_key'],
                $photoUrl,
                (string) $request->user()->id,
                $validated['caption'] ?? null,
                !empty($validated['taken_at']) ? Carbon::parse($validated['taken_at']) : null,
                $actionKey,
                $validated['client_event_id'] ?? null,
                $allowMultiple,
                $dischargeSessionId,
                $lateUpload,
            );
        } catch (\Throwable $e) {
            // Storage consistency: delete newly stored file if DB transaction failed
            Storage::disk('public')->delete($path);
            throw $e;
        }

        // Storage consistency: delete old physical file only after DB transaction committed
        if (!empty($result['old_photo_url'])) {
            $this->deletePhysicalFile($result['old_photo_url']);
        }

        $photo = $result['photo'];

        return $this->created([
            'id'                   => (string) $photo->id,
            'template_field_id'    => $photo->template_field_id,
            'field_key'            => $photo->field_key ?? $photo->templateField?->field_key ?? $validated['field_key'],
            'action_key'           => $photo->action_key,
            'discharge_session_id' => $photo->discharge_session_id,
            'late_upload'          => (bool) $photo->late_upload,
            'client_event_id'      => $photo->client_event_id,
            'photo_url'            => $photo->photo_url,
            'caption'              => $photo->caption,
            'taken_at'             => $photo->taken_at?->toISOString(),
        ], 'Foto berhasil diunggah.');
    }

    /**
     * DELETE /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report/photos/{photo}
     * Delete an isolated photo from a report.
     */
    public function destroy(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
        string $photoId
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

        $photoModel = \App\Models\ReportPhoto::find($photoId);
        if ($photoModel && !empty($photoModel->field_key)) {
            if ($scopeError = $this->authorizePicResponsibilityScope($request, $checkpoint, [(string) $photoModel->field_key])) {
                return $scopeError;
            }
        }

        $photoUrl = $this->movementService->deleteReportPhoto(
            $session,
            $checkpoint,
            $movement,
            $photoId
        );

        $this->deletePhysicalFile($photoUrl);

        return $this->success(null, 'Foto berhasil dihapus.');
    }


    /**
     * Helper to resolve route parameters and enforce strict role/PIC authorization.
     *
     * @return array{0: ?ShippingSession, 1: ?SessionCheckpoint, 2: ?Movement, 3: ?JsonResponse}
     */
    private function resolveAndAuthorize(
        Request $request,
        string $sessionId,
        string $checkpointId,
        ?string $movementId
    ): array {
        $session = ShippingSession::find($sessionId);
        if (!$session) {
            return [null, null, null, $this->notFound('Sesi pengiriman tidak ditemukan.')];
        }

        $checkpoint = SessionCheckpoint::with(['checkpoint', 'picUser', 'pics.user'])->find($checkpointId);
        if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
            return [null, null, null, $this->notFound('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.')];
        }

        // Domain verification: movement must be legal for this checkpoint & session if specified
        $movement = null;
        if ($movementId !== null) {
            $movement = $this->movementService->resolveMovementForStage($session, $checkpoint, $movementId);
        }

        $user = $request->user();
        $isSuperAdmin = $user->hasRole(UserRole::SuperAdmin->value) || $user->hasRole('super-admin');
        $isSupervisor = $user->hasRole(UserRole::Supervisor->value) || $user->hasRole('supervisor');
        $isStaff = $user->hasRole(UserRole::Staff->value) || $user->hasRole('staff');

        if ($isSuperAdmin) {
            return [$session, $checkpoint, $movement, null];
        }

        if ($isSupervisor || $isStaff) {
            return [null, null, null, $this->forbidden('Peran ini hanya memiliki hak akses lihat (read-only) untuk laporan.')];
        }

        if ($user->hasRole(UserRole::FieldWorker->value) || $user->hasRole('field-worker')) {
            $isDirectPic = (string) $checkpoint->pic_user_id === (string) $user->id;
            $picAssignment = \App\Models\SessionCheckpointPic::where('session_checkpoint_id', $checkpoint->id)
                ->where('user_id', $user->id)
                ->first();

            if (!$isDirectPic && !$picAssignment) {
                return [null, null, null, $this->forbidden('Anda bukan petugas PIC yang ditugaskan pada tahap checkpoint ini.')];
            }

            return [$session, $checkpoint, $movement, null];
        }

        return [null, null, null, $this->forbidden('Anda tidak memiliki wewenang untuk mengelola foto laporan ini.')];
    }

    /**
     * Authorize PIC responsibility scope for photo slots.
     */
    private function authorizePicResponsibilityScope(
        Request $request,
        SessionCheckpoint $checkpoint,
        array $fieldKeys
    ): ?JsonResponse {
        return app(\App\Policies\PicScopePolicy::class)->authorizeFieldKeys(
            $request->user(),
            $checkpoint,
            $fieldKeys,
            null,
            'Slot foto'
        );
    }

    /**
     * Safely delete physical file from storage disk without failing the request.
     */
    private function deletePhysicalFile(?string $url): void
    {
        if (empty($url)) {
            return;
        }

        try {
            $path = $url;
            if (str_contains($url, '/storage/')) {
                $path = Str::after($url, '/storage/');
            } elseif (filter_var($url, FILTER_VALIDATE_URL)) {
                $parsed = parse_url($url, PHP_URL_PATH);
                if ($parsed && str_contains($parsed, '/storage/')) {
                    $path = Str::after($parsed, '/storage/');
                }
            }

            if (Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

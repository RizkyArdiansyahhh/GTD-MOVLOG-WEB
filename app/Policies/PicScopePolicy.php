<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\TemplateField;
use App\Models\User;
use App\Services\SessionCheckpointService;
use Illuminate\Http\JsonResponse;

/**
 * Centralized PIC Responsibility Scope Policy.
 *
 * Used uniformly across:
 * - MovementApiController (store, update, cancel, destroy)
 * - ReportApiController (store, storeGeneral, storeDischargeProgress, voidDischargeProgress)
 * - ReportPhotoApiController (store, storeGeneral, destroy)
 *
 * Rules:
 * - Super Admin: allowed (Admin/Supervisor/Staff role-level gates remain enforced by controllers).
 * - Non-PIC (no assignment on checkpoint): rejected 403 (FORBIDDEN_NOT_PIC).
 * - ALL or is_primary = true: allowed for all movements, reports, discharge-progress, and photos.
 * - OPERATIONAL: allowed for movement create/update/cancel/delete and operational actions
 *   (sandar, bongkar_mv, discharge_port, muat_barang, truk_berangkat, penerimaan_site,
 *   surat_jalan, discharge-progress, etc.). Rejected 403 (FORBIDDEN_SCOPE) for CIQP and LASHING.
 * - CIQP: allowed ONLY for action_key = ciqp.
 * - LASHING: allowed ONLY for action_key = lashing.
 * - Any other explicit scope: exact case-insensitive match against action_key.
 */
class PicScopePolicy
{
    /**
     * Operational action keys permitted for scope = OPERATIONAL.
     * Explicitly excludes CIQP and LASHING.
     */
    public const OPERATIONAL_ACTIONS = [
        'SANDAR',
        'SANDAR_LONGSIDE',
        'JADWAL_SANDAR',
        'BERTHING',
        'BONGKAR_MV',
        'DISCHARGE',
        'DISCHARGE_PORT',
        'DISCHARGE_PROGRESS',
        'DISCHARGE-PROGRESS',
        'DISCHARGE_SESSION',
        'DISCHARGE_SESSIONS',
        'STORAGE',
        'MUAT_BARANG',
        'CARGO',
        'DETAIL_KENDARAAN',
        'VEHICLE',
        'TRUK_BERANGKAT',
        'PENERIMAAN_SITE',
        'SITE_DELIVERY',
        'SURAT_JALAN',
        'DOCUMENTATION',
        'DOKUMEN',
        'CAST_OFF',
        'OPERATIONAL',
        'QUANTITY',
        'PREPARATION',
        'PERSIAPAN_KAPAL',
        'PERSIAPAN_PORT',
        'DISCHARGE_EQUIPMENT',
        'KARGO_MV',
        'PBM_MOVEMENT',
        'PERJALANAN_PBM',
        'CUSTOM_INSPECTION',
    ];

    public function isSuperAdmin(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->hasRole(UserRole::SuperAdmin->value)
            || $user->hasRole('super-admin')
            || $user->hasRole('Super Admin')
            || $user->hasRole('Super-Admin');
    }

    public function isFieldWorker(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->hasRole(UserRole::FieldWorker->value)
            || $user->hasRole('field-worker');
    }

    /**
     * Resolve or materialize the PIC assignment record for a user on a checkpoint.
     */
    public function resolvePicAssignment(User $user, SessionCheckpoint $checkpoint): ?SessionCheckpointPic
    {
        $picAssignment = SessionCheckpointPic::where('session_checkpoint_id', $checkpoint->id)
            ->where('user_id', $user->id)
            ->first();

        if (!$picAssignment && (string) $checkpoint->pic_user_id === (string) $user->id) {
            $picAssignment = SessionCheckpointPic::firstOrCreate(
                [
                    'session_checkpoint_id' => $checkpoint->id,
                    'user_id'               => $user->id,
                ],
                [
                    'is_primary'           => true,
                    'responsibility_scope' => 'ALL',
                ]
            );
        }

        return $picAssignment;
    }

    /**
     * Authorize movement mutations (store, update, cancel, destroy).
     * Returns null if allowed, or a 403 JsonResponse if denied.
     */
    public function authorizeMovementMutation(
        User $user,
        SessionCheckpoint $checkpoint,
        string $operation = 'mendaftarkan',
    ): ?JsonResponse {
        if ($this->isSuperAdmin($user)) {
            return null;
        }

        if (!$this->isFieldWorker($user)) {
            return response()->json([
                'success'    => false,
                'message'    => "Anda tidak memiliki wewenang untuk {$operation} armada fisik.",
                'error_code' => 'FORBIDDEN',
            ], 403);
        }

        $picAssignment = $this->resolvePicAssignment($user, $checkpoint);
        if (!$picAssignment) {
            return response()->json([
                'success'    => false,
                'message'    => $operation === 'menghapus'
                    ? 'Anda bukan petugas PIC yang berwenang menghapus armada ini.'
                    : 'Anda bukan petugas PIC yang ditugaskan pada tahap checkpoint ini.',
                'error_code' => 'FORBIDDEN',
            ], 403);
        }

        $userScope = strtoupper(trim((string) $picAssignment->responsibility_scope));
        if ($picAssignment->is_primary || in_array($userScope, ['ALL', 'OPERATIONAL'], true)) {
            return null;
        }

        return response()->json([
            'success'    => false,
            'message'    => "Anda bukan petugas PIC yang berwenang {$operation} armada fisik pada tahap ini (scope: {$userScope}).",
            'error_code' => 'FORBIDDEN_SCOPE',
        ], 403);
    }

    /**
     * Authorize a specific operational/domain action (e.g. discharge_progress, bongkar_mv, ciqp, lashing).
     */
    public function authorizeAction(
        User $user,
        SessionCheckpoint $checkpoint,
        string $actionKey,
    ): ?JsonResponse {
        if ($this->isSuperAdmin($user)) {
            return null;
        }

        $picAssignment = $this->resolvePicAssignment($user, $checkpoint);
        if (!$picAssignment) {
            return response()->json([
                'success'    => false,
                'message'    => 'Anda tidak terdaftar sebagai petugas PIC pada tahap checkpoint ini.',
                'error_code' => 'FORBIDDEN_NOT_PIC',
            ], 403);
        }

        $userScope = strtoupper(trim((string) $picAssignment->responsibility_scope));
        if ($picAssignment->is_primary || $userScope === 'ALL') {
            return null;
        }

        if ($this->scopeAllowsAction($userScope, $actionKey)) {
            return null;
        }

        return response()->json([
            'success'    => false,
            'message'    => "Aksi '{$actionKey}' berada di luar wewenang PIC Anda ({$userScope}).",
            'error_code' => 'FORBIDDEN_SCOPE',
        ], 403);
    }

    /**
     * Authorize submitted report fields or photo slots against PIC responsibility scope.
     *
     * @param array<int, string> $fieldKeys
     */
    public function authorizeFieldKeys(
        User $user,
        SessionCheckpoint $checkpoint,
        array $fieldKeys,
        ?string $fallbackActionKey = null,
        string $entityLabel = 'Bidang data',
    ): ?JsonResponse {
        if ($this->isSuperAdmin($user)) {
            return null;
        }

        $picAssignment = $this->resolvePicAssignment($user, $checkpoint);
        if (!$picAssignment) {
            return response()->json([
                'success'    => false,
                'message'    => 'Anda tidak terdaftar sebagai petugas PIC pada tahap checkpoint ini.',
                'error_code' => 'FORBIDDEN_NOT_PIC',
            ], 403);
        }

        $userScope = strtoupper(trim((string) $picAssignment->responsibility_scope));
        if ($picAssignment->is_primary || $userScope === 'ALL') {
            return null;
        }

        if (empty($fieldKeys)) {
            if ($fallbackActionKey !== null && trim($fallbackActionKey) !== '') {
                return $this->authorizeAction($user, $checkpoint, $fallbackActionKey);
            }
            return null;
        }

        $templateId = $checkpoint->template_snapshot['template_id']
            ?? \App\Models\ReportTemplate::where('checkpoint_id', $checkpoint->checkpoint_id)
                ->where('is_active', true)
                ->value('id');
        $fieldDefs = TemplateField::whereIn('field_key', $fieldKeys)
            ->when($templateId, fn ($q) => $q->where('template_id', $templateId))
            ->get()
            ->keyBy('field_key');

        $snapshotMap = collect($checkpoint->template_snapshot['fields'] ?? [])
            ->concat($checkpoint->template_snapshot['photo_slots'] ?? [])
            ->keyBy('field_key');

        foreach ($fieldKeys as $fk) {
            $fieldDef = $fieldDefs->get((string) $fk);
            $actionKey = $fieldDef?->action_key
                ?? ($snapshotMap->get((string) $fk)['action_key'] ?? null)
                ?? SessionCheckpointService::inferActionKey((string) $fk);

            if (!$this->scopeAllowsAction($userScope, (string) $actionKey)) {
                return response()->json([
                    'success'    => false,
                    'message'    => "{$entityLabel} '{$fk}' berada pada wewenang '{$actionKey}', di luar wewenang PIC Anda ({$userScope}).",
                    'error_code' => 'FORBIDDEN_SCOPE',
                ], 403);
            }
        }

        return null;
    }

    public function scopeAllowsAction(string $userScope, string $actionKey): bool
    {
        $scope = strtoupper(trim($userScope));
        $action = strtoupper(trim($actionKey));

        if ($scope === 'ALL') {
            return true;
        }

        if ($scope === 'OPERATIONAL') {
            return in_array($action, self::OPERATIONAL_ACTIONS, true);
        }

        if ($scope === 'CIQP') {
            return $action === 'CIQP';
        }

        if ($scope === 'LASHING') {
            return $action === 'LASHING';
        }

        // Exact match for any specialized single-action scope (e.g. PREPARATION, BERTHING)
        return $action === $scope;
    }
}

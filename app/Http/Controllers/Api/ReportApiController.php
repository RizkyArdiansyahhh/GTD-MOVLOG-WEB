<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ReportStatus;
use App\Enums\UserRole;
use App\Http\Resources\ReportResource;
use App\Models\Movement;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Services\MovementService;
use App\Services\PackingListProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Report API Controller
 *
 * Manages isolated per-movement report instances, values, photos, and completion lifecycle.
 */
class ReportApiController extends ApiController
{
    public function __construct(
        private readonly MovementService $movementService,
        private readonly PackingListProgressService $packingListProgressService,
    ) {}

    /**
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}/general-report
     */
    public function showGeneral(
        Request $request,
        string $sessionId,
        string $checkpointId
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            movementId: null,
            isMutation: false
        );

        if ($authError) {
            return $authError;
        }

        $report = $this->movementService->getOrCreateGeneralReport(
            $session,
            $checkpoint,
            (string) $request->user()->id
        );

        $report->loadMissing(['reportValues.templateField', 'photos.templateField', 'createdBy', 'sessionCheckpoint.pics.user']);

        return $this->success(
            new ReportResource($report),
            'Laporan umum checkpoint berhasil diambil.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/general-report
     */
    public function storeGeneral(
        Request $request,
        string $sessionId,
        string $checkpointId
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            movementId: null,
            isMutation: true
        );

        if ($authError) {
            return $authError;
        }

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:1'],
            'action_key'   => ['nullable', 'string', 'max:50'],
            'fields'       => ['nullable', 'array'],
            'latitude'     => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'    => ['nullable', 'numeric', 'between:-180,180'],
            'event_at'     => ['nullable', 'date'],
            'description'   => ['nullable', 'string', 'max:1000'],
            'photos'        => ['nullable', 'array'],
            'ciqp_agencies' => ['nullable', 'array'],
            'is_draft'      => ['nullable', 'boolean'],
        ]);

        $fieldValues = $validated['fields'] ?? [];
        if (array_key_exists('delivery_note_date', $validated) && !array_key_exists('delivery_note_date', $fieldValues)) {
            $fieldValues['delivery_note_date'] = $validated['delivery_note_date'];
        }
        unset($fieldValues['__action_statuses'], $fieldValues['ciqp_record'], $fieldValues['ciqp_available_photos']);
        $ciqpAgencies = $validated['ciqp_agencies'] ?? ($fieldValues['ciqp_agencies'] ?? null);
        if (!is_array($ciqpAgencies)) {
            $ciqpAgencies = null;
        }
        $actionKey = $validated['action_key'] ?? null;

        $allKeys = array_values(array_diff(
            array_keys($fieldValues),
            ['ciqp_agencies', 'ciqp_record', 'ciqp_available_photos', '__action_statuses']
        ));
        if (!empty($validated['photos']) && is_array($validated['photos'])) {
            foreach ($validated['photos'] as $p) {
                if (is_array($p) && !empty($p['field_key'])) {
                    $allKeys[] = (string) $p['field_key'];
                }
            }
        }

        $scopeError = $this->authorizePicResponsibilityScope($request, $checkpoint, $allKeys, $actionKey);
        if ($scopeError) {
            return $scopeError;
        }

        // Verify that all submitted fields/photo slots have scope = CHECKPOINT
        $snapshotFields = collect($checkpoint->template_snapshot['fields'] ?? [])
            ->concat($checkpoint->template_snapshot['photo_slots'] ?? [])
            ->keyBy('field_key');

        foreach ($allKeys as $k) {
            $keyStr = (string) $k;
            if (str_starts_with($keyStr, 'foto_equipment_') || str_starts_with($keyStr, 'equipment_')) {
                continue;
            }
            $sf = $snapshotFields->get($keyStr);
            $fScope = $sf['scope'] ?? 'MOVEMENT';
            if ($fScope !== 'CHECKPOINT') {
                throw new \App\Exceptions\BusinessException(
                    "Field '{$k}' bukan field laporan umum (scope: {$fScope}). Gunakan endpoint armada.",
                    422,
                    'FIELD_SCOPE_MISMATCH'
                );
            }
        }

        $generalPhotoKeys = [];
        if (!empty($validated['photos']) && is_array($validated['photos'])) {
            foreach ($validated['photos'] as $key => $p) {
                if (is_array($p) && !empty($p['field_key'])) {
                    $generalPhotoKeys[] = (string) $p['field_key'];
                } elseif (is_string($key)) {
                    $generalPhotoKeys[] = $key;
                }
            }
        }
        $ciqpError = $this->enforceCiqpClearedGate(
            $checkpoint,
            null,
            $actionKey,
            $fieldValues,
            $generalPhotoKeys,
            $checkpoint->template_snapshot ?? [],
            $snapshotFields,
            collect($checkpoint->template_snapshot['photo_slots'] ?? [])->keyBy('field_key')
        );
        if ($ciqpError) {
            return $ciqpError;
        }

        $photosData = [];
        if (!empty($validated['photos']) && is_array($validated['photos'])) {
            foreach ($validated['photos'] as $key => $p) {
                if (is_array($p) && !empty($p['photo_url'])) {
                    $photosData[] = [
                        'field_key'         => $p['field_key'] ?? (is_string($key) ? $key : null),
                        'action_key'        => $p['action_key'] ?? $actionKey,
                        'client_event_id'   => $p['client_event_id'] ?? null,
                        'template_field_id' => $p['template_field_id'] ?? null,
                        'photo_url'         => $p['photo_url'],
                        'caption'           => $p['caption'] ?? null,
                        'sort_order'        => (int) ($p['sort_order'] ?? 0),
                        'taken_at'          => !empty($p['taken_at']) ? Carbon::parse($p['taken_at']) : Carbon::now(),
                    ];
                }
            }
        }

        $report = $this->movementService->saveGeneralCheckpointReportData(
            $session,
            $checkpoint,
            $fieldValues,
            $photosData,
            (string) $request->user()->id,
            isset($validated['latitude']) ? (float) $validated['latitude'] : null,
            isset($validated['longitude']) ? (float) $validated['longitude'] : null,
            !empty($validated['event_at']) ? Carbon::parse($validated['event_at']) : null,
            $validated['description'] ?? null,
            isset($validated['base_version']) ? (int) $validated['base_version'] : null,
            $ciqpAgencies,
            (bool) ($validated['is_draft'] ?? false),
            $actionKey
        );

        $report->loadMissing(['reportValues.templateField', 'photos.templateField', 'createdBy', 'sessionCheckpoint.pics.user']);

        return $this->created(
            new ReportResource($report),
            'Laporan umum checkpoint berhasil disimpan.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/general-report/complete
     */
    public function completeGeneral(
        Request $request,
        string $sessionId,
        string $checkpointId
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            movementId: null,
            isMutation: true
        );

        if ($authError) {
            return $authError;
        }

        $report = $this->movementService->getOrCreateGeneralReport($session, $checkpoint, (string) $request->user()->id);

        if (!$this->movementService->evaluateGeneralReportCompleteness($checkpoint, $report)) {
            throw new \App\Exceptions\BusinessException(
                'Laporan umum checkpoint belum lengkap. Seluruh field dan foto wajib tingkat checkpoint harus terisi.',
                422,
                'GENERAL_REPORT_INCOMPLETE'
            );
        }

        $report->update(['status' => ReportStatus::COMPLETED]);
        $report->loadMissing(['reportValues.templateField', 'photos.templateField', 'createdBy', 'sessionCheckpoint.pics.user']);

        return $this->success(
            new ReportResource($report),
            'Laporan umum checkpoint berhasil diselesaikan.'
        );
    }

    /**
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report
     */
    public function show(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId,
            isMutation: false
        );

        if ($authError) {
            return $authError;
        }

        $report = $this->movementService->getOrCreateReportForMovement(
            $session,
            $checkpoint,
            $movement,
            (string) $request->user()->id
        );

        $report->loadMissing(['reportValues.templateField', 'photos.templateField', 'createdBy', 'sessionCheckpoint.pics.user']);

        return $this->success(
            new ReportResource($report),
            'Report retrieved successfully.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report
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
            $movementId,
            isMutation: true
        );

        if ($authError) {
            return $authError;
        }

        $validated = $request->validate([
            'base_version'    => ['nullable', 'integer', 'min:1'],
            'action_key'      => ['nullable', 'string', 'max:50'],
            'client_event_id' => ['nullable', 'string', 'max:100'],
            'fields'          => ['nullable', 'array'],
            'latitude'        => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'       => ['nullable', 'numeric', 'between:-180,180'],
            'event_at'           => ['nullable', 'date'],
            'delivery_note_date' => ['nullable', 'date_format:Y-m-d'],
            'fields.delivery_note_date' => ['nullable', 'date_format:Y-m-d'],
            'moved_quantity'     => ['nullable', 'numeric', 'min:0', 'max:999999999.99', 'decimal:0,2'],
            'description'     => ['nullable', 'string', 'max:1000'],
            'photos'          => ['nullable', 'array'],
            'is_draft'        => ['nullable', 'boolean'],
        ]);

        $fieldValues = $validated['fields'] ?? [];
        if (array_key_exists('delivery_note_date', $validated) && !array_key_exists('delivery_note_date', $fieldValues)) {
            $fieldValues['delivery_note_date'] = $validated['delivery_note_date'];
        }
        unset($fieldValues['__action_statuses'], $fieldValues['ciqp_record'], $fieldValues['ciqp_available_photos']);
        $actionKey = $validated['action_key'] ?? null;

        $existingReport = \App\Models\Report::where('movement_id', $movement->id)
            ->where('session_checkpoint_id', $checkpoint->id)
            ->first();
        if ($existingReport && $existingReport->status === ReportStatus::COMPLETED) {
            throw new \App\Exceptions\BusinessException('Laporan armada yang sudah berstatus COMPLETED tidak dapat diubah lagi.', 422, 'REPORT_ALREADY_COMPLETED');
        }

        // Snapshot validation: action_key must exist in template_snapshot or domain actions if specified
        $snapshot = $checkpoint->template_snapshot;
        $validActions = collect($snapshot['actions'] ?? [])->pluck('key')->all();
        $fallbackActions = [
            'preparation', 'persiapan_kapal', 'persiapan_port',
            'ciqp',
            'pbm_movement', 'perjalanan_pbm',
            'discharge_equipment', 'kargo_mv',
            'berthing', 'jadwal_sandar', 'sandar_longside',
            'discharge', 'bongkar_mv', 'discharge_port',
            'storage',
            'lashing',
            'cast_off',
            'custom_inspection',
            'cargo', 'muat_barang',
            'vehicle', 'detail_kendaraan',
            'truk_berangkat',
            'documentation', 'surat_jalan',
            'site_delivery', 'penerimaan_site',
            'trigger_finance',
            'operational',
            'quantity',
        ];
        $validActions = array_unique(array_merge($validActions, $fallbackActions));

        if ($actionKey !== null && !in_array(strtolower($actionKey), $validActions, true)) {
            return $this->unprocessable("Bagian laporan '{$actionKey}' tidak valid untuk tahap ini.");
        }

        // Validate that all submitted fields exist in snapshot or are recognized domain aliases
        $snapshotFields = collect($snapshot['fields'] ?? [])->keyBy('field_key');
        $snapshotPhotoSlots = collect($snapshot['photo_slots'] ?? [])->keyBy('field_key');
        $recognizedDomainKeys = [
            'nama_mv', 'berth_id', 'storage_location_id', 'driver_id', 'driver_name',
            'no_polisi', 'plat_nomor', 'nopol', 'cargo_condition',
            'equipment_notes', 'barge_name', 'vessel_name',
            'anchorage_arrival', 'mother_vessel_arrival', 'pbm_onboard',
            'pbm_arrival_mv', 'pbm_onboard_mv',
            'berthing_confirmed', 'berthing_pelindo', 'barge_berthing_mv',
            'cast_off_confirmed', 'laporan_sandar_confirmed',
            'truck_departure', 'site_arrival',
            'kesiapan_unit', 'equipment_sts', 'status_ciqp', 'ciqp_status', 'catatan_ciqp',
            'waktu_mulai_ciqp', 'waktu_selesai_ciqp', 'instansi_ciqp',
            'nomor_ciqp', 'tanggal_berlaku',
            'pbm_ke_anchorage', 'pbm_tiba_mother_vessel', 'pbm_onboard_mother_vessel',
            'lokasi_discharge_equipment', 'jumlah_kargo_mv', 'jumlah_kargo_naik_mv',
            'nama_tongkang', 'kapasitas_tongkang',
            'sandar_longside', 'status_bongkar', 'status_proses_bongkar',
            'jumlah_dipindah_sesi', 'satuan', 'total_dipindah',
            'status_lashing', 'jenis_pengaman',
            'barge_cast_off', 'event_toggle', 'catatan_tambahan', 'notes',
            'equipment_port', 'jenis_equipment', 'dermaga_pelindo', 'jadwal_sandar_pelindo',
            'waktu_sandar', 'waktu_ukur', 'waktu_timbang',
            'jumlah_referensi_sts', 'jumlah_didischarge_sesi', 'status_discharge',
            'lokasi_storage', 'status_custom_inspection', 'license_plate', 'packing_list_item', 'packing_list_item_id', 'packing_list_items',
            'quantity', 'quantity_moved', 'jumlah_diterima', 'truk_berangkat',
            'nomor_surat_jalan', 'delivery_note_date', 'nomor_dokumen', 'nama_penerima', 'nama_penerima_site',
            'kondisi_barang', 'trigger_finance',
        ];

        $recognizedPhotoSlots = [
            'foto_surat_jalan_pod', 'foto_surat_jalan_ttd_cap', 'foto_truck_depan', 'foto_truck_samping',
            'foto_sim_supir', 'foto_stnk', 'foto_stnk_truk', 'tire_photos', 'foto_lashing_truk', 'foto_truk_berangkat',
            'foto_surat_jalan', 'foto_equipment', 'foto_equipment_lct', 'foto_ciqp_approval',
            'foto_discharge_equipment', 'foto_kargo_mv', 'foto_sandar_longside', 'foto_progress_bongkar',
            'foto_lashing_tongkang', 'foto_barge_cast_off', 'foto_crane_sling_prep', 'foto_berthing_pelindo',
            'foto_proses_sandar_mv', 'foto_discharge_port', 'foto_cargo_temporary_storage',
            'foto_custom_inspection', 'foto_truk_depan', 'foto_truk_samping', 'foto_tiket_timbang', 'foto_muat_barang',
        ];

        $checkpoint->loadMissing('checkpoint');
        $stepSeq = (int) ($checkpoint->checkpoint->sequence ?? 0);
        if (in_array($stepSeq, [1, 2], true)) {
            $legacyDischargeFieldKeys = [
                'jumlah_dipindah_sesi',
                'jumlah_didischarge_sesi',
                'packing_list_item',
                'status_bongkar',
                'status_proses_bongkar',
                'status_discharge',
                'total_dipindah',
                'foto_progress_bongkar',
                'foto_discharge_port',
            ];
            $sentLegacyDischargeFields = array_values(array_intersect(array_keys($fieldValues), $legacyDischargeFieldKeys));
            if (!empty($sentLegacyDischargeFields)) {
                $otherFields = array_diff(array_keys($fieldValues), $legacyDischargeFieldKeys);
                if (empty($otherFields)) {
                    return response()->json([
                        'success' => false,
                        'error_code' => 'LEGACY_DISCHARGE_FIELDS_DISABLED',
                        'message' => 'Gunakan Sesi Bongkar; perbarui aplikasi',
                        'disabled_fields' => $sentLegacyDischargeFields,
                    ], 422);
                }
                foreach ($sentLegacyDischargeFields as $legacyKey) {
                    unset($fieldValues[$legacyKey]);
                }
            }
        }

        foreach (array_keys($fieldValues) as $fk) {
            $fieldDef = $snapshotFields->get((string) $fk) ?? $snapshotPhotoSlots->get((string) $fk);
            $isDynamicOrAlias = str_starts_with((string) $fk, 'equipment_')
                || str_starts_with((string) $fk, 'foto_equipment_')
                || in_array((string) $fk, $recognizedDomainKeys, true)
                || in_array((string) $fk, $recognizedPhotoSlots, true);

            if (!$fieldDef && !$isDynamicOrAlias) {
                return response()->json([
                    'success' => false,
                    'message' => "Bidang data '{$fk}' tidak terdaftar pada template tahap ini.",
                ], 422);
            }
        }

        // Validate that all submitted photo slots exist in snapshot or are recognized dynamic/alias slots
        $snapshotPhotoSlots = collect($snapshot['photo_slots'] ?? [])->keyBy('field_key');
        $allPhotoKeys = [];
        if ($request->hasFile('photos')) {
            $allPhotoKeys = array_merge($allPhotoKeys, array_keys($request->file('photos')));
        }
        if (!empty($validated['photos']) && is_array($validated['photos'])) {
            foreach ($validated['photos'] as $p) {
                if (is_array($p) && !empty($p['field_key'])) {
                    $allPhotoKeys[] = (string) $p['field_key'];
                }
            }
        }

        foreach ($allPhotoKeys as $pk) {
            $slotDef = $snapshotPhotoSlots->get((string) $pk);
            $isDynamicOrAlias = str_starts_with((string) $pk, 'foto_equipment_')
                || str_starts_with((string) $pk, 'equipment_')
                || in_array((string) $pk, $recognizedPhotoSlots, true);
            if (!$slotDef && !$isDynamicOrAlias) {
                return response()->json([
                    'success' => false,
                    'message' => "Slot foto '{$pk}' tidak terdaftar pada template tahap ini.",
                ], 422);
            }
        }

        // Enforce gate_rule ciqp_cleared
        $ciqpError = $this->enforceCiqpClearedGate(
            $checkpoint,
            $movement,
            $actionKey,
            $fieldValues,
            $allPhotoKeys,
            $snapshot,
            $snapshotFields,
            $snapshotPhotoSlots
        );
        if ($ciqpError) {
            return $ciqpError;
        }

        // Role-based authorization for FieldWorker: must be assigned as PIC to this checkpoint
        $allSubmittedKeys = array_unique(array_merge(array_keys($fieldValues), $allPhotoKeys));
        $scopeError = $this->authorizePicResponsibilityScope($request, $checkpoint, $allSubmittedKeys, $actionKey);
        if ($scopeError) {
            return $scopeError;
        }

        $photosData = [];

        // 1. Support multipart file uploads keyed by field_key (single file or array of files)
        if ($request->hasFile('photos')) {
            foreach ($request->file('photos') as $fieldKey => $uploadedItem) {
                $files = is_array($uploadedItem) ? $uploadedItem : [$uploadedItem];
                foreach ($files as $idx => $uploadedFile) {
                    if ($uploadedFile && $uploadedFile->isValid()) {
                        $path = $uploadedFile->store('reports/photos', 'public');
                        $photosData[] = [
                            'field_key'  => (string) $fieldKey,
                            'action_key' => $actionKey,
                            'photo_url'  => Storage::disk('public')->url($path),
                            'taken_at'   => Carbon::now(),
                            'sort_order' => (int) $idx,
                        ];
                    }
                }
            }
        }

        // 2. Support array of photo objects/URLs (JSON payload)
        if (!empty($validated['photos']) && is_array($validated['photos'])) {
            foreach ($validated['photos'] as $key => $p) {
                if (is_array($p) && !empty($p['photo_url'])) {
                    $photosData[] = [
                        'field_key'         => $p['field_key'] ?? (is_string($key) ? $key : null),
                        'action_key'        => $p['action_key'] ?? $actionKey,
                        'client_event_id'   => $p['client_event_id'] ?? null,
                        'template_field_id' => $p['template_field_id'] ?? null,
                        'photo_url'         => $p['photo_url'],
                        'caption'           => $p['caption'] ?? null,
                        'sort_order'        => (int) ($p['sort_order'] ?? 0),
                        'is_cover'          => (bool) ($p['is_cover'] ?? false),
                        'taken_at'          => !empty($p['taken_at']) ? Carbon::parse($p['taken_at']) : Carbon::now(),
                    ];
                }
            }
        }

        // Interceptor for legacy clients: separate CHECKPOINT-scoped fields & photos
        $snapshotMap = collect($checkpoint->template_snapshot['fields'] ?? [])
            ->concat($checkpoint->template_snapshot['photo_slots'] ?? [])
            ->keyBy('field_key');

        $checkpointFields = [];
        $movementFields = [];
        foreach ($fieldValues as $k => $v) {
            $fScope = $snapshotMap->get((string) $k)['scope'] ?? 'MOVEMENT';
            if ($fScope === 'CHECKPOINT') {
                $checkpointFields[$k] = $v;
            } else {
                $movementFields[$k] = $v;
            }
        }

        $checkpointPhotos = [];
        $movementPhotos = [];
        foreach ($photosData as $p) {
            $pk = $p['field_key'] ?? '';
            $pScope = $snapshotMap->get((string) $pk)['scope'] ?? 'MOVEMENT';
            if ($pScope === 'CHECKPOINT') {
                $checkpointPhotos[] = $p;
            } else {
                $movementPhotos[] = $p;
            }
        }

        if (!empty($checkpointFields) || !empty($checkpointPhotos)) {
            \Illuminate\Support\Facades\Log::warning(
                "[DEPRECATION WARNING] Legacy client submitted CHECKPOINT-scoped fields/photos to movement report endpoint. " .
                "Redirecting to general checkpoint report. Planned removal: will return 422 FIELD_SCOPE_MISMATCH after transition period.",
                [
                    'checkpoint_id'     => $checkpoint->id,
                    'movement_id'       => $movement->id,
                    'user_id'           => $request->user()->id,
                    'checkpoint_fields' => array_keys($checkpointFields),
                    'checkpoint_photos' => array_column($checkpointPhotos, 'field_key'),
                ]
            );

            $this->movementService->saveGeneralCheckpointReportData(
                $session,
                $checkpoint,
                $checkpointFields,
                $checkpointPhotos,
                (string) $request->user()->id,
                isset($validated['latitude']) ? (float) $validated['latitude'] : null,
                isset($validated['longitude']) ? (float) $validated['longitude'] : null,
                !empty($validated['event_at']) ? Carbon::parse($validated['event_at']) : null,
                $validated['description'] ?? null,
                null
            );
        }

        $warnings = [];
        $report = \Illuminate\Support\Facades\DB::transaction(function () use (
            $session,
            $checkpoint,
            $movement,
            $movementFields,
            $movementPhotos,
            $request,
            $validated,
            $actionKey,
            &$warnings,
        ) {
            $savedReport = $this->movementService->saveMovementReportData(
                $session,
                $checkpoint,
                $movement,
                $movementFields,
                $movementPhotos,
                (string) $request->user()->id,
                isset($validated['latitude']) ? (float) $validated['latitude'] : null,
                isset($validated['longitude']) ? (float) $validated['longitude'] : null,
                !empty($validated['event_at']) ? Carbon::parse($validated['event_at']) : null,
                isset($validated['moved_quantity']) ? (float) $validated['moved_quantity'] : null,
                $validated['description'] ?? null,
                isset($validated['base_version']) ? (int) $validated['base_version'] : null,
                (bool) ($validated['is_draft'] ?? false),
                $actionKey,
            );

            $qtyResult = $this->packingListProgressService->recordQuantityFromReport(
                $session,
                $checkpoint,
                $movement,
                $savedReport,
                $movementFields,
                (string) $request->user()->id,
                $actionKey,
                $validated['client_event_id'] ?? $request->header('X-Idempotency-Key'),
            );
            $warnings = $qtyResult['warnings'];

            // Non-blocking warning if saving lashing/cast_off while tongkang bongkar is not FINISHED
            $checkpoint->loadMissing('checkpoint');
            $seq = (int) ($checkpoint->checkpoint?->sequence ?? 0);
            $submittedKeys = array_keys($movementFields);
            $isLashingOrCastOff = in_array($actionKey, ['lashing', 'cast_off', 'barge_cast_off'], true)
                || !empty(array_intersect($submittedKeys, ['status_lashing', 'jenis_pengaman', 'barge_cast_off', 'cast_off_confirmed']));
            if (in_array($seq, [1, 2], true) && $movement->movement_type === \App\Enums\MovementType::TRANSFER && $isLashingOrCastOff) {
                $bongkarStatus = app(\App\Services\DischargeSessionService::class)->deriveBongkarStatus($savedReport, $seq);
                if ($bongkarStatus !== 'FINISHED') {
                    $warnings[] = [
                        'code'           => 'bongkar_not_finished',
                        'bongkar_status' => $bongkarStatus,
                        'message'        => 'Proses bongkar belum berstatus FINISHED. Lashing / Cast Off tetap tersimpan, namun penyelesaian tahap tetap menuntut bongkar FINISHED.',
                    ];
                }
            }

            return $savedReport;
        });

        $report->loadMissing(['reportValues.templateField', 'photos.templateField', 'createdBy', 'sessionCheckpoint.pics.user']);

        $responseBody = [
            'success' => true,
            'message' => 'Laporan armada berhasil disimpan.',
            'data'    => new ReportResource($report),
        ];
        if (!empty($warnings)) {
            $responseBody['warnings'] = $warnings;
        }

        return response()->json($responseBody, 200);
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/report/complete
     */
    public function complete(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId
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

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $isSuperAdmin = $user && (
            $user->hasRole(UserRole::SuperAdmin->value) ||
            $user->hasRole('super-admin') ||
            $user->hasRole('Super Admin') ||
            $user->hasRole('Super-Admin')
        );
        $picAssignment = \App\Models\SessionCheckpointPic::where('session_checkpoint_id', $checkpoint->id)
            ->where('user_id', $user->id)
            ->first();
        $isLead = $isSuperAdmin
            || (string) $checkpoint->pic_user_id === (string) $user->id
            || ($picAssignment && $picAssignment->is_primary);
        if (!$isLead) {
            return $this->forbidden('Hanya Petugas PIC Utama yang berwenang menyelesaikan seluruh laporan armada.');
        }

        $report = $this->movementService->completeMovementReport(
            $session,
            $checkpoint,
            $movement,
            (string) $request->user()->id,
            isset($validated['base_version']) ? (int) $validated['base_version'] : null
        );

        $report->loadMissing(['reportValues.templateField', 'photos.templateField', 'createdBy', 'sessionCheckpoint.pics.user']);

        return $this->success(
            new ReportResource($report),
            'Laporan armada berhasil diselesaikan.'
        );
    }

    /**
     * GET /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-progress
     */
    public function getDischargeProgress(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId
    ): JsonResponse {
        [$session, $checkpoint, $movement, $authError] = $this->resolveAndAuthorize(
            $request,
            $sessionId,
            $checkpointId,
            $movementId,
            isMutation: false
        );

        if ($authError) {
            return $authError;
        }

        $result = $this->movementService->getDischargeProgressLogs($session, $checkpoint, $movement);

        return $this->success(
            $result,
            'Riwayat progress pembongkaran berhasil diambil.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-progress
     */
    public function storeDischargeProgress(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId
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

        $user = $request->user();
        if ($scopeError = app(\App\Policies\PicScopePolicy::class)->authorizeAction($user, $checkpoint, 'discharge_progress')) {
            return $scopeError;
        }

        $validated = $request->validate([
            'quantity'             => ['required', 'numeric', 'min:0.01', 'max:999999999.99'],
            'event_at'             => ['nullable', 'date'],
            'notes'                => ['nullable', 'string', 'max:1000'],
            'client_event_id'      => ['nullable', 'string', 'max:100'],
            'packing_list_item_id' => ['nullable', 'string', 'ulid'],
        ]);

        $recorded = $this->movementService->recordDischargeProgress(
            $session,
            $checkpoint,
            $movement,
            (float) $validated['quantity'],
            !empty($validated['event_at']) ? Carbon::parse($validated['event_at']) : null,
            $validated['notes'] ?? null,
            (string) $request->user()->id,
            $validated['client_event_id'] ?? null,
            $validated['packing_list_item_id'] ?? null,
        );
        $log = $recorded['log'];
        $warnings = $recorded['warnings'];

        $summary = $this->movementService->getDischargeProgressLogs($session, $checkpoint, $movement);

        return $this->created(
            [
                'log'            => [
                    'id'                   => (string) $log->id,
                    'quantity'             => (float) $log->quantity,
                    'unit'                 => $log->unit,
                    'packing_list_item_id' => $log->packing_list_item_id ? (string) $log->packing_list_item_id : null,
                    'action_key'           => $log->action_key,
                    'event_at'             => $log->reported_at?->toISOString(),
                    'notes'                => $log->notes,
                    'client_event_id'      => $log->client_event_id,
                ],
                'total_quantity' => $summary['total_quantity'],
                'warnings'       => $warnings,
            ],
            'Progress bongkar berhasil dicatat.'
        );
    }

    /**
     * POST /api/v1/sessions/{session}/checkpoints/{checkpoint}/movements/{movement}/discharge-progress/{log}/void
     */
    public function voidDischargeProgress(
        Request $request,
        string $sessionId,
        string $checkpointId,
        string $movementId,
        string $logId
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

        if ($scopeError = app(\App\Policies\PicScopePolicy::class)->authorizeAction($request->user(), $checkpoint, 'discharge_progress')) {
            return $scopeError;
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $voided = $this->movementService->voidDischargeProgressLog(
            $session,
            $checkpoint,
            $movement,
            $logId,
            (string) $validated['reason'],
            (string) $request->user()->id,
        );

        $summary = $this->movementService->getDischargeProgressLogs($session, $checkpoint, $movement);

        return $this->success(
            [
                'log'            => [
                    'id'          => (string) $voided->id,
                    'voided_at'   => $voided->voided_at?->toISOString(),
                    'voided_by'   => $voided->voided_by ? (string) $voided->voided_by : null,
                    'void_reason' => $voided->void_reason,
                ],
                'total_quantity' => $summary['total_quantity'],
            ],
            'Catatan progress bongkar berhasil di-void.'
        );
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
        ?string $movementId,
        bool $isMutation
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
            if ($isMutation) {
                return [null, null, null, $this->forbidden('Peran ini hanya memiliki hak akses lihat (read-only) untuk laporan.')];
            }
            return [$session, $checkpoint, $movement, null];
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

        return [null, null, null, $this->forbidden('Anda tidak memiliki akses ke laporan armada ini.')];
    }

    /**
     * Authorize PIC responsibility scope for submitted fields and photos.
     * Enforces:
     * - User without a PIC assignment row is rejected with 403 (FORBIDDEN_NOT_PIC).
     * - Action key is derived from template_fields per field_key (NOT trusted from client request).
     * - Exact match only (case-insensitive), NO str_contains.
     * - Any single field outside responsibility_scope rejects the entire request with 403 (FORBIDDEN_SCOPE).
     */
    private function authorizePicResponsibilityScope(
        Request $request,
        SessionCheckpoint $checkpoint,
        array $fieldKeys,
        ?string $clientActionKey = null
    ): ?JsonResponse {
        return app(\App\Policies\PicScopePolicy::class)->authorizeFieldKeys(
            $request->user(),
            $checkpoint,
            $fieldKeys,
            $clientActionKey,
            'Bidang data'
        );
    }

    /**
     * Enforce gate_rule `ciqp_cleared` across both general checkpoint reports and movement reports.
     */
    private function enforceCiqpClearedGate(
        SessionCheckpoint $checkpoint,
        ?Movement $movement,
        ?string $actionKey,
        array $fieldValues,
        array $allPhotoKeys,
        array $snapshot,
        \Illuminate\Support\Collection $snapshotFields,
        \Illuminate\Support\Collection $snapshotPhotoSlots
    ): ?JsonResponse {
        $requiresCiqpCleared = false;
        if ($actionKey !== null) {
            $actionDef = collect($snapshot['actions'] ?? [])->firstWhere('key', $actionKey);
            if (($actionDef['gate_rule'] ?? null) === 'ciqp_cleared' || in_array(strtolower($actionKey), ['perjalanan_pbm'], true)) {
                $requiresCiqpCleared = true;
            }
        }
        if (!$requiresCiqpCleared) {
            foreach (array_keys($fieldValues) as $fk) {
                $def = $snapshotFields->get((string) $fk) ?? $snapshotPhotoSlots->get((string) $fk);
                if (($def['gate_rule'] ?? null) === 'ciqp_cleared') {
                    $requiresCiqpCleared = true;
                    break;
                }
            }
        }
        if (!$requiresCiqpCleared) {
            foreach ($allPhotoKeys as $pk) {
                $def = $snapshotPhotoSlots->get((string) $pk);
                if (($def['gate_rule'] ?? null) === 'ciqp_cleared') {
                    $requiresCiqpCleared = true;
                    break;
                }
            }
        }

        if (!$requiresCiqpCleared) {
            return null;
        }

        $isClearedInPayload = in_array(strtoupper((string) ($fieldValues['status_ciqp'] ?? $fieldValues['ciqp_status'] ?? '')), ['CLEARED'], true);
        $isClearedInDb = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
            ->whereRaw("UPPER(status) = 'CLEARED'")
            ->exists();

        if ($isClearedInPayload || $isClearedInDb) {
            return null;
        }

        $hasClearedInReport = \App\Models\ReportValue::whereHas('report', function ($q) use ($checkpoint, $movement) {
            $q->where('session_checkpoint_id', $checkpoint->id);
            if ($movement !== null) {
                $q->where(fn ($sub) => $sub->where('movement_id', $movement->id)->orWhereNull('movement_id'));
            } else {
                $q->whereNull('movement_id');
            }
        })
            ->whereIn('field_key', ['status_ciqp', 'ciqp_status'])
            ->whereRaw("UPPER(value) = 'CLEARED'")
            ->exists();

        if (!$hasClearedInReport) {
            return response()->json([
                'success'    => false,
                'message'    => 'Proses ini terkunci karena CIQP belum berstatus CLEARED.',
                'error_code' => 'GATE_RULE_CIQP_NOT_CLEARED',
            ], 422);
        }

        return null;
    }

}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\SyncStatus;
use App\Exceptions\BusinessException;
use App\Models\DischargeProgressLog;
use App\Models\Document;
use App\Models\Movement;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\ReportValue;
use App\Models\SessionCheckpoint;
use App\Models\SessionUnit;
use App\Models\ShippingSession;
use App\Models\TemplateField;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Movement Service
 *
 * Manages physical transport movement identities (Tongkang in Steps 1 & 2, Trucks in Steps 3 & 4)
 * with strict multi-modal lineage, persistent identity reuse, and isolated per-Movement Report Instances.
 */
class MovementService extends BaseService
{
    /**
     * Create a new physical movement for an allowed registration checkpoint (Step 1 or Step 3).
     *
     * Invariants:
     * - Step 1 (Kapal): Registers physical Tongkang / Barge movements.
     * - Step 2 (Tongkang): REUSES Step 1 movements. NO new movements allowed.
     * - Step 3 (Pelabuhan): Registers physical Truck movements, linked to parent Tongkang from Step 1.
     * - Step 4 (Site): REUSES Step 3 truck movements. NO new movements allowed.
     *
     * @param  array{
     *     movement_name: string,
     *     movement_type?: string|MovementType,
     *     parent_movement_id?: string|null,
     *     status?: string|MovementStatus
     * }  $data
     *
     * @throws BusinessException
     */
    public function createMovement(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        array $data,
        string $userId,
    ): Movement {
        $this->assertCheckpointBelongsToSession($session, $checkpoint);

        // Physical movement registration is prohibited on completed/skipped checkpoints or delivered sessions
        if (
            $checkpoint->status === SessionCheckpointStatus::COMPLETED
            || $checkpoint->status === SessionCheckpointStatus::SKIPPED
            || $session->status === ShippingSessionStatus::DELIVERED
        ) {
            throw new BusinessException('Registrasi armada tidak diizinkan pada tahap yang sudah selesai atau sesi yang sudah dikirim.');
        }

        $checkpoint->loadMissing('checkpoint');
        $sequence = $checkpoint->checkpoint?->sequence ?? 0;

        // Prohibit registration on Step 2 or Step 4
        if ($sequence === 2 || $sequence === 4) {
            $stageName = $checkpoint->checkpoint?->name ?? "Tahap {$sequence}";
            throw new BusinessException(
                "Tahap {$stageName} tidak mendukung pendaftaran armada baru. Gunakan armada yang sudah terdaftar dari tahap sebelumnya."
            );
        }

        $clientEventId = !empty($data['client_event_id']) ? trim((string) $data['client_event_id']) : null;
        if ($clientEventId !== null) {
            $existingByClientEvent = Movement::where('client_event_id', $clientEventId)->first();
            if ($existingByClientEvent) {
                $existingByClientEvent->loadMissing(['parentMovement', 'sessionCheckpoint.shippingSession']);
                return $existingByClientEvent;
            }
        }

        $customId = !empty($data['id']) ? trim((string) $data['id']) : null;
        if ($customId !== null) {
            if (Movement::where('id', $customId)->exists()) {
                throw new BusinessException('ID armada sudah terdaftar.', 422);
            }
        }

        $bargeId = null;
        $truckId = null;
        $allocatedQuantity = isset($data['allocated_quantity']) ? (float) $data['allocated_quantity'] : null;

        if ($sequence === 1) {
            if (empty($data['barge_id'])) {
                if (!empty($data['movement_name'])) {
                    if (preg_match('/(Random|Tanpa|Liar|No Barge)/i', $data['movement_name'])) {
                        throw new BusinessException('barge_id wajib diisi untuk pendaftaran armada Step 1 (Tongkang).', 422);
                    }
                    $capacityTon = isset($data['capacity_ton']) && (float) $data['capacity_ton'] > 0
                        ? (float) $data['capacity_ton']
                        : 0;
                    $callSign = !empty($data['call_sign']) ? trim((string) $data['call_sign']) : null;
                    $barge = \App\Models\Barge::firstOrCreate(
                        ['name' => trim((string) $data['movement_name'])],
                        [
                            'status'       => 'active',
                            'capacity_ton' => $capacityTon,
                            'call_sign'    => $callSign,
                        ]
                    );
                    $data['barge_id'] = $barge->id;
                } else {
                    throw new BusinessException('barge_id wajib diisi untuk pendaftaran armada Step 1 (Tongkang).', 422);
                }
            }
            $barge = \App\Models\Barge::find($data['barge_id']);
            if (!$barge) {
                throw new BusinessException('Data kapal tongkang tidak ditemukan di master data.', 422);
            }
            if ($barge->status !== 'active') {
                throw new BusinessException('Kapal tongkang tidak berstatus aktif.', 422);
            }
            $bargeId = $barge->id;
            $movementName = !empty($data['movement_name']) && trim((string) $data['movement_name']) !== ''
                ? trim((string) $data['movement_name'])
                : $barge->name;
        } elseif ($sequence === 3) {
            if (empty($data['truck_id'])) {
                if (!empty($data['movement_name'])) {
                    if (preg_match('/(Random|Tanpa|Liar|No Truck)/i', $data['movement_name'])) {
                        throw new BusinessException('truck_id wajib diisi untuk pendaftaran armada Step 3 (Truk).', 422);
                    }
                    $capacityTon = isset($data['capacity_ton']) && (float) $data['capacity_ton'] > 0
                        ? (float) $data['capacity_ton']
                        : null;
                    $brandModel = !empty($data['brand_model']) ? trim((string) $data['brand_model']) : null;
                    $vendorName = !empty($data['vendor_name']) ? trim((string) $data['vendor_name']) : null;
                    $truck = \App\Models\Truck::firstOrCreate(
                        ['license_plate' => trim((string) $data['movement_name'])],
                        [
                            'status'       => 'active',
                            'capacity_ton' => $capacityTon,
                            'brand_model'  => $brandModel,
                            'vendor_name'  => $vendorName,
                        ]
                    );
                    $data['truck_id'] = $truck->id;
                } else {
                    throw new BusinessException('truck_id wajib diisi untuk pendaftaran armada Step 3 (Truk).', 422);
                }
            }
            $truck = \App\Models\Truck::find($data['truck_id']);
            if (!$truck) {
                throw new BusinessException('Data armada truk tidak ditemukan di master data.', 422);
            }
            if ($truck->status !== 'active') {
                throw new BusinessException('Armada truk tidak berstatus aktif.', 422);
            }
            $truckId = $truck->id;
            $movementName = !empty($data['movement_name']) && trim((string) $data['movement_name']) !== ''
                ? trim((string) $data['movement_name'])
                : ($truck->vendor_name ? "{$truck->license_plate} ({$truck->vendor_name})" : $truck->license_plate);
        } else {
            if (empty($data['movement_name']) || trim($data['movement_name']) === '') {
                throw new BusinessException('Nama armada / pergerakan fisik wajib diisi.', 422);
            }
            $movementName = trim($data['movement_name']);
        }

        $parentMovementId = null;
        $movementType = $this->resolveMovementType($sequence, $data['movement_type'] ?? null);

        if ($sequence === 1 && $movementType === MovementType::HAULING) {
            throw new BusinessException('Tahap 1 (Kapal / STS) hanya menerima armada bertipe Tongkang.', 422);
        }

        // Prevent duplicate movement identity across the entire session for the same type (excluding CANCELLED)
        $sessionCheckpointIds = SessionCheckpoint::where('shipping_session_id', $session->id)->pluck('id');
        $duplicateMovement = Movement::whereIn('session_checkpoint_id', $sessionCheckpointIds)
            ->where('movement_type', $movementType->value)
            ->where('status', '!=', MovementStatus::CANCELLED->value)
            ->whereRaw('LOWER(movement_name) = ?', [strtolower($movementName)])
            ->first();

        if ($duplicateMovement) {
            $scopeMsg = $duplicateMovement->session_checkpoint_id === $checkpoint->id
                ? 'sudah terdaftar pada tahap ini.'
                : 'sudah terdaftar pada sesi ini.';
            throw new BusinessException(
                "Armada dengan nama '{$movementName}' {$scopeMsg}",
                422
            );
        }

        // Resolve allocated_unit from explicit payload, primary active packing_list_item, or session unit
        $allocatedUnit = !empty($data['allocated_unit'])
            ? trim((string) $data['allocated_unit'])
            : (\App\Models\PackingListItem::where('shipping_session_id', $session->id)
                ->where('is_active', true)
                ->orderBy('line_no')
                ->value('unit') ?? $session->unit);

        // Step 3 (Trucking): parent_movement_id is optional (legacy clients may still send it);
        // validate only when explicitly provided (no auto-bind, no mandatory requirement).
        if ($sequence === 3) {
            $parentMovementId = $this->resolveAndValidateParentTongkang($session, $data['parent_movement_id'] ?? null);
        }

        return DB::transaction(function () use ($checkpoint, $sequence, $movementName, $movementType, $parentMovementId, $userId, $customId, $bargeId, $truckId, $allocatedQuantity, $allocatedUnit, $clientEventId) {
            $nextSequence = Movement::where('session_checkpoint_id', $checkpoint->id)->count() + 1;

            $status = MovementStatus::IN_PROGRESS;
            if (!empty($data['status'])) {
                $status = $data['status'] instanceof MovementStatus
                    ? $data['status']
                    : MovementStatus::tryFrom($data['status']) ?? MovementStatus::IN_PROGRESS;
            }

            $attributes = [
                'session_checkpoint_id' => $checkpoint->id,
                'parent_movement_id'    => $parentMovementId,
                'barge_id'              => $bargeId,
                'truck_id'              => $truckId,
                'movement_name'         => $movementName,
                'movement_type'         => $movementType,
                'sequence'              => $nextSequence,
                'status'                => $status,
                'created_by'            => $userId,
                'allocated_unit'        => $allocatedUnit,
                'client_event_id'       => $clientEventId,
            ];

            if ($allocatedQuantity !== null) {
                $attributes['allocated_quantity'] = $allocatedQuantity;
            }

            if ($customId !== null) {
                $attributes['id'] = $customId;
            }

            $movement = Movement::create($attributes);

            // Priority 3: Lashing Auto-creation (Idempotent: unique on movement_id + checkpoint_sequence)
            $isTruck = ($sequence === 3 || $movementType === MovementType::HAULING);
            $isTongkang = ($sequence === 1 || ($movementType !== MovementType::HAULING && $sequence !== 3));

            $lashingSeq = $isTongkang ? 1 : ($isTruck ? 3 : null);

            if ($lashingSeq !== null) {
                \App\Models\Lashing::firstOrCreate(
                    [
                        'movement_id'         => $movement->id,
                        'checkpoint_sequence' => $lashingSeq,
                    ],
                    [
                        'status' => 'PENDING',
                    ]
                );
            }

            // Priority 2: CIQP Record Auto-creation / Attachment for Tongkang at Step 1
            if ($isTongkang && $sequence === 1) {
                $unattachedCiqp = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                    ->whereNull('movement_id')
                    ->first();

                if ($unattachedCiqp) {
                    // Promote checkpoint-level CIQP (recorded in General Report prior to barge creation) to this barge
                    $unattachedCiqp->update(['movement_id' => $movement->id]);
                } else {
                    $existingCheckpointCiqp = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                        ->orderByRaw("CASE WHEN status = 'CLEARED' THEN 0 ELSE 1 END")
                        ->latest('updated_at')
                        ->first();

                    \App\Models\CiqpRecord::firstOrCreate(
                        [
                            'session_checkpoint_id' => $checkpoint->id,
                            'movement_id'           => $movement->id,
                        ],
                        [
                            'status'             => $existingCheckpointCiqp?->status ?? 'PENDING',
                            'approval_photo_url' => $existingCheckpointCiqp?->approval_photo_url,
                            'cleared_at'         => $existingCheckpointCiqp?->cleared_at,
                            'created_by'         => $existingCheckpointCiqp?->created_by ?? $userId,
                        ]
                    );
                }
            }

            return $movement;
        });
    }

    /**
     * Resolve all valid movements for a given checkpoint in the session.
     *
     * - Step 1: Returns Tongkang movements created in Step 1.
     * - Step 2: Returns the EXACT SAME Tongkang movements created in Step 1.
     * - Step 3: Returns Truck movements created in Step 3.
     * - Step 4: Returns the EXACT SAME Truck movements created in Step 3.
     *
     * @return Collection<int, Movement>
     *
     * @throws BusinessException
     */
    public function resolveMovementsForCheckpoint(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
    ): Collection {
        $this->assertCheckpointBelongsToSession($session, $checkpoint);

        $checkpoint->loadMissing('checkpoint');
        $sequence = $checkpoint->checkpoint?->sequence ?? 0;

        if ($sequence === 1) {
            return Movement::where('session_checkpoint_id', $checkpoint->id)
                ->with(['parentMovement', 'createdBy'])
                ->orderBy('sequence', 'asc')
                ->get();
        }

        if ($sequence === 2) {
            $step1Checkpoint = $this->findCheckpointBySequence($session, 1);
            if (!$step1Checkpoint) {
                return new Collection();
            }

            return Movement::where('session_checkpoint_id', $step1Checkpoint->id)
                ->with(['parentMovement', 'createdBy'])
                ->orderBy('sequence', 'asc')
                ->get();
        }

        if ($sequence === 3) {
            return Movement::where('session_checkpoint_id', $checkpoint->id)
                ->with(['parentMovement', 'createdBy'])
                ->orderBy('sequence', 'asc')
                ->get();
        }

        if ($sequence === 4) {
            $step3Checkpoint = $this->findCheckpointBySequence($session, 3);
            if (!$step3Checkpoint) {
                return new Collection();
            }

            return Movement::where('session_checkpoint_id', $step3Checkpoint->id)
                ->with(['parentMovement', 'createdBy'])
                ->orderBy('sequence', 'asc')
                ->get();
        }

        return new Collection();
    }

    /**
     * Resolve and validate that a specific movement is legal for reporting at the given checkpoint.
     *
     * @throws BusinessException
     */
    public function resolveMovementForStage(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        string $movementId,
    ): Movement {
        $this->assertCheckpointBelongsToSession($session, $checkpoint);

        $checkpoint->loadMissing('checkpoint');
        $sequence = $checkpoint->checkpoint?->sequence ?? 0;

        $targetOriginSequence = ($sequence === 1 || $sequence === 2) ? 1 : 3;
        $originCheckpoint = $this->findCheckpointBySequence($session, $targetOriginSequence);

        if (!$originCheckpoint) {
            throw new BusinessException('Tahap asal pergerakan tidak ditemukan dalam sesi ini.');
        }

        $movement = Movement::where('id', $movementId)
            ->where('session_checkpoint_id', $originCheckpoint->id)
            ->first();

        if (!$movement) {
            $existsInSession = Movement::where('id', $movementId)
                ->whereHas('sessionCheckpoint', fn ($q) => $q->where('shipping_session_id', $session->id))
                ->first();

            if ($existsInSession) {
                if (($sequence === 1 || $sequence === 2) && $existsInSession->movement_type === MovementType::HAULING) {
                    throw new BusinessException(
                        "Armada '{$existsInSession->movement_name}' bertipe Truk, tidak valid untuk tahap {$sequence} (khusus Tongkang).",
                        422
                    );
                }
                if (($sequence === 3 || $sequence === 4) && $existsInSession->movement_type !== MovementType::HAULING) {
                    throw new BusinessException(
                        "Armada '{$existsInSession->movement_name}' bukan bertipe Truk, tidak valid untuk tahap {$sequence}.",
                        422
                    );
                }
            }

            throw new BusinessException(
                "Movement '{$movementId}' tidak valid atau bukan milik sesi pengiriman ini."
            );
        }

        if ($sequence === 1 || $sequence === 2) {
            if ($movement->movement_type === MovementType::HAULING) {
                throw new BusinessException(
                    "Armada '{$movement->movement_name}' bertipe Truk, tidak valid untuk tahap {$sequence} (khusus Tongkang).",
                    422
                );
            }
        } elseif ($sequence === 3 || $sequence === 4) {
            if ($movement->movement_type !== MovementType::HAULING) {
                throw new BusinessException(
                    "Armada '{$movement->movement_name}' bukan bertipe Truk, tidak valid untuk tahap {$sequence}.",
                    422
                );
            }
        }

        return $movement;
    }

    /**
     * Get the isolated Report instance for a specific physical movement at a given checkpoint.
     */
    public function getReportForMovement(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
    ): ?Report {
        $this->resolveMovementForStage($session, $checkpoint, (string) $movement->id);

        return Report::where('session_checkpoint_id', $checkpoint->id)
            ->where('movement_id', $movement->id)
            ->with(['reportValues.templateField', 'photos.templateField', 'createdBy'])
            ->first();
    }

    /**
     * Get or instantiate an isolated Report instance for a specific physical movement at a given checkpoint.
     */
    public function getOrCreateReportForMovement(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $userId,
    ): Report {
        $validMovement = $this->resolveMovementForStage($session, $checkpoint, (string) $movement->id);

        $templateId = $checkpoint->template_snapshot['template_id']
            ?? $checkpoint->checkpoint?->reportTemplates()->first()?->id;

        if (!$templateId) {
            throw new BusinessException('Template pelaporan tidak ditemukan untuk tahap ini.');
        }

        return Report::firstOrCreate(
            [
                'session_checkpoint_id' => $checkpoint->id,
                'movement_id'           => $validMovement->id,
            ],
            [
                'report_template_id'    => $templateId,
                'status'                => ReportStatus::IN_PROGRESS,
                'report_type'           => ReportType::Movement,
                'scope'                 => 'MOVEMENT',
                'created_by'            => $userId,
                'sync_status'           => SyncStatus::SYNCED,
            ]
        );
    }

    /**
     * Get or instantiate the single authoritative General Report (checkpoint-level) for a session checkpoint.
     */
    public function getOrCreateGeneralReport(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        string $userId
    ): Report {
        if ((string) $checkpoint->shipping_session_id !== (string) $session->id) {
            throw new BusinessException('Tahap checkpoint tidak cocok dengan sesi pengiriman.');
        }

        $templateId = $checkpoint->template_snapshot['template_id']
            ?? $checkpoint->checkpoint?->reportTemplates()->first()?->id;

        if (!$templateId) {
            throw new BusinessException('Template pelaporan tidak ditemukan untuk tahap ini.');
        }

        return Report::firstOrCreate(
            [
                'session_checkpoint_id' => $checkpoint->id,
                'movement_id'           => null,
            ],
            [
                'report_template_id'    => $templateId,
                'status'                => ReportStatus::IN_PROGRESS,
                'report_type'           => ReportType::Checkpoint,
                'scope'                 => 'CHECKPOINT',
                'created_by'            => $userId,
                'sync_status'           => SyncStatus::SYNCED,
            ]
        );
    }

    /**
     * Evaluate if all required fields & photo slots with scope=CHECKPOINT are complete.
     */
    public function evaluateGeneralReportCompleteness(SessionCheckpoint $checkpoint, Report $report): bool
    {
        $snapshot = $checkpoint->template_snapshot;
        $fields = collect($snapshot['fields'] ?? [])->filter(fn($f) => ($f['scope'] ?? 'MOVEMENT') === 'CHECKPOINT' && !empty($f['required']));
        $photos = collect($snapshot['photo_slots'] ?? [])->filter(fn($p) => ($p['scope'] ?? 'MOVEMENT') === 'CHECKPOINT' && !empty($p['required']));

        $report->loadMissing(['reportValues', 'photos']);
        $valueMap = $report->reportValues->keyBy('field_key');
        $photoMap = $report->photos->groupBy('template_field_id');

        foreach ($fields as $rf) {
            $fKey = $rf['field_key'];
            if (in_array($fKey, ['pbm_ke_anchorage', 'pbm_tiba_mother_vessel', 'pbm_onboard_mother_vessel'], true)) {
                $hasTrip = \App\Models\PbmTrip::where('session_checkpoint_id', $checkpoint->id)
                    ->where('status', '!=', 'void')
                    ->exists();
                if ($hasTrip) {
                    continue;
                }
            }
            if ($fKey === 'status_ciqp' || $fKey === 'ciqp_status') {
                $isCleared = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                    ->where('status', 'CLEARED')
                    ->exists();
                if (!$isCleared) {
                    return false;
                }
                continue;
            }

            $valRow = $valueMap->get($fKey);
            if (!$valRow || trim((string)$valRow->value) === '') {
                return false;
            }
        }

        foreach ($photos as $rp) {
            $pId = $rp['id'] ?? null;
            $pKey = $rp['field_key'] ?? null;
            $hasPhoto = false;

            if ($pId && $photoMap->has($pId) && !$photoMap->get($pId)->isEmpty()) {
                $hasPhoto = true;
            }
            if (!$hasPhoto && $pKey) {
                $hasPhoto = $report->photos->contains(function ($p) use ($pKey) {
                    $key = ($p->relationLoaded('templateField') ? $p->templateField?->field_key : null) ?? $p->field_key;
                    if ($key === $pKey) {
                        return true;
                    }
                    if ($pKey === 'foto_crane_sling_prep' && str_starts_with((string) $key, 'foto_equipment_')) {
                        return true;
                    }
                    return false;
                });
            }

            if (!$hasPhoto) {
                return false;
            }
        }

        return true;
    }

    /**
     * Save isolated general report data (scope=CHECKPOINT) directly belonging to a session checkpoint.
     *
     * @param array<string, mixed> $fieldValues
     * @param array<int, array{template_field_id?: int, field_key?: string, photo_url: string, caption?: string|null, taken_at?: string|\DateTimeInterface|null, sort_order?: int}> $photosData
     * @throws BusinessException
     */
    public function saveGeneralCheckpointReportData(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        array $fieldValues,
        array $photosData,
        string $userId,
        ?float $latitude = null,
        ?float $longitude = null,
        ?\DateTimeInterface $eventAt = null,
        ?string $description = null,
        ?int $baseVersion = null,
        ?array $ciqpAgencies = null,
        bool $isDraft = false,
        ?string $actionKey = null,
    ): Report {
        if ($ciqpAgencies === null && isset($fieldValues['ciqp_agencies']) && is_array($fieldValues['ciqp_agencies'])) {
            $ciqpAgencies = $fieldValues['ciqp_agencies'];
        }
        unset($fieldValues['ciqp_agencies'], $fieldValues['ciqp_record'], $fieldValues['ciqp_available_photos'], $fieldValues['__action_statuses']);

        return DB::transaction(function () use (
            $session,
            $checkpoint,
            $fieldValues,
            $photosData,
            $userId,
            $latitude,
            $longitude,
            $eventAt,
            $description,
            $baseVersion,
            $ciqpAgencies,
            $isDraft,
            $actionKey
        ) {
            $report = $this->getOrCreateGeneralReport($session, $checkpoint, $userId);

            // Pessimistic row lock for atomic OCC evaluation
            $report = Report::where('id', $report->id)->lockForUpdate()->firstOrFail();

            // Optimistic Concurrency Control (OCC) Check
            if ($baseVersion !== null && (int) $report->version !== (int) $baseVersion) {
                throw new \App\Exceptions\VersionConflictException(
                    "Versi laporan tidak sesuai (Versi lokal: {$baseVersion}, Versi server: {$report->version}). Data telah diperbarui oleh pengguna lain.",
                    (int) $report->version,
                    []
                );
            }

            $updateData = [];
            if ($latitude !== null) $updateData['latitude'] = $latitude;
            if ($longitude !== null) $updateData['longitude'] = $longitude;
            if ($eventAt !== null) {
                $updateData['event_at'] = $eventAt;
            } elseif ($report->event_at === null) {
                $updateData['event_at'] = Carbon::now();
            }
            if ($description !== null) $updateData['description'] = $description;
            if (!empty($updateData)) $report->update($updateData);

            $snapshot = $checkpoint->template_snapshot;
            $snapshotFields = collect($snapshot['fields'] ?? []);

            foreach ($fieldValues as $key => $val) {
                $fieldKey = is_numeric($key) ? null : $key;
                $fieldId = is_numeric($key) ? (int) $key : null;

                $snapField = null;
                if ($fieldKey !== null) {
                    $snapField = $snapshotFields->firstWhere('field_key', $fieldKey);
                } elseif ($fieldId !== null) {
                    $snapField = $snapshotFields->firstWhere('id', $fieldId);
                }

                $templateFieldId = $snapField['id'] ?? $fieldId;
                $resolvedFieldKey = $snapField['field_key'] ?? $fieldKey;
                $resolvedActionKey = $snapField['action_key'] ?? 'operational';

                // Handle CIQP status (legacy single-status fallback when ciqp_agencies is not supplied)
                if ($ciqpAgencies === null && ($resolvedFieldKey === 'ciqp_status' || $resolvedFieldKey === 'status_ciqp')) {
                    $ciqpStatus = strtoupper(trim(is_array($val) ? ($val['status'] ?? $val['value'] ?? '') : (string) $val));
                    if (!in_array($ciqpStatus, ['CLEARED', 'IN_PROGRESS', 'PENDING', 'REJECTED'], true)) {
                        $ciqpStatus = 'PENDING';
                    }
                    $this->syncCheckpointCiqpState($checkpoint, [
                        'status'     => $ciqpStatus,
                        'cleared_at' => $ciqpStatus === 'CLEARED' ? Carbon::now() : null,
                        'created_by' => $userId,
                    ]);
                }

                if ($templateFieldId) {
                    ReportValue::updateOrCreate(
                        [
                            'report_id'         => $report->id,
                            'template_field_id' => $templateFieldId,
                        ],
                        [
                            'field_key'  => $resolvedFieldKey,
                            'action_key' => $resolvedActionKey,
                            'value'      => is_array($val) ? json_encode($val) : (string) $val,
                        ]
                    );
                }
            }

            if (!empty($photosData)) {
                $photoSlots = collect($snapshot['photo_slots'] ?? []);
                foreach ($photosData as $photoItem) {
                    $pKey = $photoItem['field_key'] ?? null;
                    $clientEventId = $photoItem['client_event_id'] ?? null;

                    if ($clientEventId && ReportPhoto::where('client_event_id', $clientEventId)->exists()) {
                        continue;
                    }

                    $pSlot = $pKey ? $photoSlots->firstWhere('field_key', $pKey) : null;
                    $tFieldId = $pSlot['id'] ?? ($photoItem['template_field_id'] ?? null);
                    $pActionKey = $photoItem['action_key'] ?? ($pSlot['action_key'] ?? 'operational');

                    if (!$tFieldId && $pKey) {
                        $tField = TemplateField::where('field_key', $pKey)->first();
                        $tFieldId = $tField?->id;
                    }

                    $photoUrl = $photoItem['photo_url'];
                    ReportPhoto::create([
                        'report_id'         => $report->id,
                        'template_field_id' => $tFieldId,
                        'field_key'         => $pKey,
                        'action_key'        => $pActionKey,
                        'client_event_id'   => $clientEventId,
                        'photo_url'         => $photoUrl,
                        'caption'           => $photoItem['caption'] ?? null,
                        'taken_at'          => !empty($photoItem['taken_at']) ? Carbon::parse($photoItem['taken_at']) : Carbon::now(),
                        'sort_order'        => $photoItem['sort_order'] ?? 0,
                    ]);

                    if ($ciqpAgencies === null && $pKey === 'foto_ciqp_approval') {
                        $existingCiqp = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)->first();
                        $explicitStatus = $fieldValues['status_ciqp'] ?? $fieldValues['ciqp_status'] ?? null;
                        $resolvedCiqpStatus = $explicitStatus !== null
                            ? strtoupper(trim((string) $explicitStatus))
                            : ($existingCiqp?->status ?? 'PENDING');

                        $this->syncCheckpointCiqpState($checkpoint, [
                            'status'             => $resolvedCiqpStatus,
                            'approval_photo_url' => $photoUrl,
                            'cleared_at'         => $resolvedCiqpStatus === 'CLEARED' ? ($existingCiqp?->cleared_at ?? Carbon::now()) : null,
                            'created_by'         => $userId,
                        ]);
                    }
                }
            }

            if ($ciqpAgencies !== null) {
                app(CiqpService::class)->syncAgenciesAndDeriveStatus(
                    $checkpoint,
                    $ciqpAgencies,
                    $userId,
                    $report
                );
            }

            if ($actionKey !== null && trim($actionKey) !== '') {
                $normalizedAction = trim($actionKey);
                $actionStatuses = is_array($report->action_statuses) ? $report->action_statuses : [];
                if ($normalizedAction === 'ciqp') {
                    $ciqpCleared = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                        ->whereRaw("UPPER(status) = 'CLEARED'")
                        ->exists();
                    $actionStatuses['ciqp'] = $ciqpCleared ? 'completed' : 'draft';
                } else {
                    $actionStatuses[$normalizedAction] = $isDraft ? 'draft' : 'completed';
                }
                $report->update(['action_statuses' => $actionStatuses]);
            }

            // Auto-complete status if all required CHECKPOINT items are complete (unless explicitly saved as draft)
            if (!$isDraft && $this->evaluateGeneralReportCompleteness($checkpoint, $report)) {
                $report->update(['status' => ReportStatus::COMPLETED]);
            }

            if ($actionKey !== null && trim($actionKey) !== '') {
                $normalizedAction = trim($actionKey);
                $actionStatuses = is_array($report->action_statuses) ? $report->action_statuses : [];
                $actionStatuses[$normalizedAction] = $isDraft ? 'draft' : 'completed';
                $report->update(['action_statuses' => $actionStatuses]);
            }

            $report->increment('version');
            $report->touch();

            return $report;
        });
    }

    /**
     * Save isolated movement-specific report data (values and photos) for a specific physical movement.
     *
     * @param  array<string, mixed>  $fieldValues  Key-value map where key can be template_field_id or field_key
     * @param  array<int, array{
     *     template_field_id?: int,
     *     field_key?: string,
     *     photo_url: string,
     *     caption?: string|null,
     *     taken_at?: string|\DateTimeInterface|null,
     *     sort_order?: int,
     *     is_cover?: bool
     * }>  $photosData
     *
     * @throws BusinessException
     */
    public function saveMovementReportData(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        ?Movement $movement,
        array $fieldValues,
        array $photosData,
        string $userId,
        ?float $latitude = null,
        ?float $longitude = null,
        ?\DateTimeInterface $eventAt = null,
        ?float $movedQuantity = null,
        ?string $description = null,
        ?int $baseVersion = null,
        bool $isDraft = false,
        ?string $actionKey = null,
    ): Report {
        if ($movement === null) {
            return $this->saveGeneralCheckpointReportData(
                $session,
                $checkpoint,
                $fieldValues,
                $photosData,
                $userId,
                $latitude,
                $longitude,
                $eventAt,
                $description,
                $baseVersion,
                null,
                $isDraft,
                $actionKey
            );
        }

        return DB::transaction(function () use (
            $session,
            $checkpoint,
            $movement,
            $fieldValues,
            $photosData,
            $userId,
            $latitude,
            $longitude,
            $eventAt,
            $movedQuantity,
            $description,
            $baseVersion,
            $isDraft,
            $actionKey
        ) {
            $report = $this->getOrCreateReportForMovement($session, $checkpoint, $movement, $userId);

            // Pessimistic row lock for atomic OCC evaluation
            $report = Report::where('id', $report->id)->lockForUpdate()->firstOrFail();

            if ($movement->status === MovementStatus::CANCELLED) {
                throw new BusinessException('Laporan tidak dapat dibuat atau diubah untuk armada yang berstatus CANCELLED.');
            }

            // Report already completed check takes precedence per contract
            if ($report->status === ReportStatus::COMPLETED) {
                throw new BusinessException('Laporan armada yang sudah berstatus COMPLETED tidak dapat diubah lagi.', 422, 'REPORT_ALREADY_COMPLETED');
            }

            // Optimistic Concurrency Control (OCC) Check
            if ($baseVersion !== null && (int) $report->version !== (int) $baseVersion) {
                // Per contract: Do not fabricate conflicting_fields when per-field delta is not tracked
                throw new \App\Exceptions\VersionConflictException(
                    "Versi laporan tidak sesuai (Versi lokal: {$baseVersion}, Versi server: {$report->version}). Data telah diperbarui oleh pengguna lain.",
                    (int) $report->version,
                    []
                );
            }

            // 1. Update report header metadata
            $updateData = [];
            if ($latitude !== null) {
                $updateData['latitude'] = $latitude;
            }
            if ($longitude !== null) {
                $updateData['longitude'] = $longitude;
            }
            if ($eventAt !== null) {
                $updateData['event_at'] = $eventAt;
            } else if ($report->event_at === null) {
                $updateData['event_at'] = Carbon::now();
            }
            if ($movedQuantity !== null) {
                if ($movedQuantity < 0) {
                    throw new BusinessException('Kuantitas kargo (moved_quantity) tidak boleh bernilai negatif.', 422);
                }
                if ($movedQuantity > 999999999.99) {
                    throw new BusinessException('Kuantitas kargo (moved_quantity) melebihi batas maksimum 999,999,999.99.', 422);
                }
                if (round($movedQuantity, 2) != $movedQuantity) {
                    throw new BusinessException('Presisi desimal kuantitas kargo (moved_quantity) maksimal 2 digit di belakang koma.', 422);
                }
                $updateData['moved_quantity'] = $movedQuantity;
            }
            if ($description !== null) {
                $updateData['description'] = $description;
            }
            if (array_key_exists('delivery_note_date', $fieldValues)) {
                $rawDnDate = $fieldValues['delivery_note_date'];
                if ($rawDnDate === null || trim((string) $rawDnDate) === '') {
                    $updateData['delivery_note_date'] = null;
                } else {
                    $dnDateStr = trim((string) $rawDnDate);
                    $parsedDnDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $dnDateStr);
                    $dateErrors = \DateTimeImmutable::getLastErrors();
                    if (
                        $parsedDnDate === false ||
                        ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) ||
                        $parsedDnDate->format('Y-m-d') !== $dnDateStr
                    ) {
                        throw new BusinessException('Format Tanggal Surat Jalan harus YYYY-MM-DD yang valid.', 422);
                    }
                    $updateData['delivery_note_date'] = $parsedDnDate->format('Y-m-d');
                }
            }

            if (!empty($updateData)) {
                $report->update($updateData);
            }

            $snapshot = $checkpoint->template_snapshot;
            $snapshotFields = collect($snapshot['fields'] ?? []);

            // 2. Save isolated dynamic field values with snapshot priority
            foreach ($fieldValues as $key => $val) {
                $fieldKey = is_numeric($key) ? null : $key;
                $fieldId = is_numeric($key) ? (int) $key : null;

                $snapField = null;
                if ($fieldKey !== null) {
                    $snapField = $snapshotFields->firstWhere('field_key', $fieldKey);
                    if (!$snapField && $fieldKey === 'berth_id') {
                        $snapField = $snapshotFields->firstWhere('field_key', 'dermaga_pelindo');
                    }
                    if (!$snapField && $fieldKey === 'storage_location_id') {
                        $snapField = $snapshotFields->firstWhere('field_key', 'lokasi_storage');
                    }
                    if (!$snapField && $fieldKey === 'driver_id') {
                        $snapField = $snapshotFields->firstWhere('field_key', 'driver_name') ?? $snapshotFields->firstWhere('field_key', 'driver_id');
                    }
                } elseif ($fieldId !== null) {
                    $snapField = $snapshotFields->firstWhere('id', $fieldId);
                }

                $templateFieldId = $snapField['id'] ?? $fieldId;
                $resolvedFieldKey = $snapField['field_key'] ?? $fieldKey;
                $resolvedActionKey = $snapField['action_key'] ?? 'operational';

                // Fallback to live TemplateField query or create dynamic field if snapshot lacks this field
                if (!$templateFieldId && !empty($resolvedFieldKey)) {
                    $templateField = TemplateField::firstOrCreate(
                        [
                            'template_id' => $report->report_template_id,
                            'field_key'   => $resolvedFieldKey,
                        ],
                        [
                            'field_name'  => $resolvedFieldKey,
                            'action_key'  => $resolvedActionKey,
                            'label'       => ucwords(str_replace('_', ' ', $resolvedFieldKey)),
                            'field_type'  => 'text',
                            'required'    => false,
                            'sort_order'  => 99,
                        ]
                    );
                    $templateFieldId = $templateField->id;
                    $resolvedActionKey = $templateField->action_key ?? $resolvedActionKey;
                }

                // Event Toggle Special Handling (GPS & Event Timestamp enforcement)
                $isEventToggle = ($snapField['field_type'] ?? null) === 'event_toggle'
                    || in_array($resolvedFieldKey, [
                        'anchorage_arrival',
                        'mother_vessel_arrival',
                        'pbm_onboard',
                        'berthing_confirmed',
                        'cast_off_confirmed',
                        'laporan_sandar_confirmed',
                        'truck_departure',
                        'site_arrival',
                    ], true);

                if ($isEventToggle) {
                    $isConfirmed = false;
                    $fieldLat = $latitude;
                    $fieldLng = $longitude;
                    $fieldEventAt = $eventAt;

                    if (is_array($val)) {
                        $isConfirmed = !empty($val['checked']) || !empty($val['status']);
                        $fieldLat = isset($val['latitude']) ? (float) $val['latitude'] : $fieldLat;
                        $fieldLng = isset($val['longitude']) ? (float) $val['longitude'] : $fieldLng;
                        if (!empty($val['event_at'])) {
                            $fieldEventAt = Carbon::parse($val['event_at']);
                        }
                    } elseif (is_bool($val)) {
                        $isConfirmed = $val;
                    } elseif (is_string($val)) {
                        $lowerVal = strtolower(trim($val));
                        $isConfirmed = in_array($lowerVal, ['true', '1', 'confirmed', 'selesai', 'ya', 'yes'], true);
                    } elseif (is_numeric($val)) {
                        $isConfirmed = ((int) $val) === 1;
                    }

                    if ($isConfirmed) {
                        if ($fieldLat === null || $fieldLng === null) {
                            $fieldLabel = $snapField['label'] ?? $resolvedFieldKey;
                            throw new BusinessException(
                                "Koordinat GPS (latitude dan longitude) wajib dicatat saat mengonfirmasi event '{$fieldLabel}'.",
                                422
                            );
                        }

                        $val = [
                            'checked'            => true,
                            'event_at'           => ($fieldEventAt ?? Carbon::now())->toISOString(),
                            'latitude'           => $fieldLat,
                            'longitude'          => $fieldLng,
                            'actor_id'           => $userId,
                            'server_received_at' => Carbon::now()->toISOString(),
                        ];

                        // Update report header gps if empty
                        if ($latitude === null && $fieldLat !== null) {
                            $report->update(['latitude' => $fieldLat, 'longitude' => $fieldLng]);
                        }
                    }
                }

                // Priority 6: Strict validation for kondisi_barang
                if ($resolvedFieldKey === 'kondisi_barang') {
                    $validConditions = ['LENGKAP_DAN_BAIK', 'RUSAK', 'KURANG', 'KEMASAN_SOBEK'];
                    $normalizedVal = strtoupper(trim(str_replace(' ', '_', (string) $val)));
                    if (in_array((string) $val, $validConditions, true)) {
                        // exact enum
                    } elseif (in_array($normalizedVal, $validConditions, true)) {
                        $val = $normalizedVal;
                    } elseif ($val === 'Diterima dalam kondisi prima dan tersegel') {
                        $val = 'LENGKAP_DAN_BAIK';
                    } else {
                        throw new BusinessException(
                            "Nilai kondisi barang '{$val}' tidak valid. Pilihan yang diizinkan: " . implode(', ', $validConditions),
                            422
                        );
                    }
                }

                // Step 2 Master Identity: dermaga_pelindo -> berths
                if ($resolvedFieldKey === 'dermaga_pelindo' || $resolvedFieldKey === 'berth_id') {
                    $rawBerthId = is_array($val) ? ($val['id'] ?? $val['value'] ?? null) : $val;
                    if ($rawBerthId === null || trim((string) $rawBerthId) === '') {
                        throw new BusinessException('Pilihan dermaga wajib diisi dari master data dermaga.', 422);
                    }
                    $rawBerthStr = trim((string) $rawBerthId);
                    $berth = is_numeric($rawBerthStr)
                        ? \App\Models\Berth::find((int) $rawBerthStr)
                        : (\Illuminate\Support\Str::isUuid($rawBerthStr)
                            ? \App\Models\Berth::where('id', $rawBerthStr)->first()
                            : \App\Models\Berth::firstOrCreate(
                                ['name' => $rawBerthStr],
                                ['port_name' => 'Pelindo', 'status' => 'active']
                            ));
                    if (!$berth) {
                        throw new BusinessException(
                            "Nilai dermaga '{$rawBerthStr}' tidak valid; wajib memilih master data dermaga aktif.",
                            422
                        );
                    }
                    if ($berth->status !== 'active') {
                        throw new BusinessException("Dermaga '{$berth->name}' tidak berstatus aktif.", 422);
                    }
                    $berthName = $berth->name;
                    $berthId = (string) $berth->id;
                    $val = ($resolvedFieldKey === 'berth_id' || is_numeric($rawBerthStr) || \Illuminate\Support\Str::isUuid($rawBerthStr)) ? $berthId : $berthName;
                }

                // Step 2 Master Identity: lokasi_storage -> storage_locations
                if ($resolvedFieldKey === 'lokasi_storage' || $resolvedFieldKey === 'storage_location_id') {
                    $rawStorageId = is_array($val) ? ($val['id'] ?? $val['value'] ?? null) : $val;
                    if ($rawStorageId === null || trim((string) $rawStorageId) === '') {
                        throw new BusinessException('Pilihan lokasi storage wajib diisi dari master data.', 422);
                    }
                    $rawStorageStr = trim((string) $rawStorageId);
                    $storage = is_numeric($rawStorageStr)
                        ? \App\Models\StorageLocation::find((int) $rawStorageStr)
                        : (\Illuminate\Support\Str::isUuid($rawStorageStr)
                            ? \App\Models\StorageLocation::where('id', $rawStorageStr)->first()
                            : \App\Models\StorageLocation::firstOrCreate(
                                ['name' => $rawStorageStr],
                                ['area_code' => 'CUSTOM', 'status' => 'active']
                            ));
                    if (!$storage) {
                        throw new BusinessException(
                            "Nilai lokasi storage '{$rawStorageStr}' tidak valid; wajib memilih master data lokasi storage aktif.",
                            422
                        );
                    }
                    if ($storage->status !== 'active') {
                        throw new BusinessException("Lokasi storage '{$storage->name}' tidak berstatus aktif.", 422);
                    }
                    $storageName = $storage->name;
                    $storageId = (string) $storage->id;
                    $val = ($resolvedFieldKey === 'storage_location_id' || is_numeric($rawStorageStr) || \Illuminate\Support\Str::isUuid($rawStorageStr)) ? $storageId : $storageName;
                }

                // Step 3 Master Identity: driver_id / driver_name -> simpan nama supir (teks manual diizinkan)
                if ($resolvedFieldKey === 'driver_id' || $resolvedFieldKey === 'driver_name') {
                    $rawDriverVal = $fieldValues['driver_name']
                        ?? (is_array($val) ? ($val['name'] ?? $val['value'] ?? $val['id'] ?? null) : $val);
                    $strVal = trim((string) ($rawDriverVal ?? ''));
                    if ($strVal === '') {
                        throw new BusinessException('Nama supir wajib diisi untuk laporan armada Step 3 (Truk).', 422);
                    }
                    if (is_numeric($strVal)) {
                        $driver = \App\Models\Driver::find((int) $strVal);
                        $val = $driver ? $driver->name : $strVal;
                    } else {
                        \App\Models\Driver::firstOrCreate(['name' => $strVal], ['status' => 'active']);
                        $val = $strVal;
                    }
                }

                // Priority 2: CIQP Status stored in ciqp_records as authoritative source of truth
                if ($resolvedFieldKey === 'ciqp_status' || $resolvedFieldKey === 'status_ciqp') {
                    $ciqpStatus = strtoupper(trim(is_array($val) ? ($val['status'] ?? $val['value'] ?? '') : (string) $val));
                    if (!in_array($ciqpStatus, ['CLEARED', 'IN_PROGRESS', 'PENDING', 'REJECTED'], true)) {
                        $ciqpStatus = 'PENDING';
                    }
                    \App\Models\CiqpRecord::updateOrCreate(
                        [
                            'session_checkpoint_id' => $checkpoint->id,
                            'movement_id'           => $movement->id,
                        ],
                        [
                            'status'     => $ciqpStatus,
                            'cleared_at' => $ciqpStatus === 'CLEARED' ? Carbon::now() : null,
                            'created_by' => $userId,
                        ]
                    );
                    // Do not leave duplicate authoritative CIQP state in report_values
                    continue;
                }

                if ($templateFieldId) {
                    ReportValue::updateOrCreate(
                        [
                            'report_id'         => $report->id,
                            'template_field_id' => $templateFieldId,
                        ],
                        [
                            'field_key'         => $resolvedFieldKey,
                            'action_key'        => $resolvedActionKey,
                            'value'             => is_array($val) ? json_encode($val) : (string) $val,
                        ]
                    );

                    // Ensure alias keys exist in report_values for seamless dual-key access
                    if ($resolvedFieldKey === 'driver_id' || $resolvedFieldKey === 'driver_name') {
                        $altKey = $resolvedFieldKey === 'driver_id' ? 'driver_name' : 'driver_id';
                        $altVal = (string) $val;
                        $altField = TemplateField::firstOrCreate(
                            [
                                'template_id' => $report->report_template_id,
                                'field_key'   => $altKey,
                            ],
                            [
                                'field_name'  => $altKey,
                                'action_key'  => $resolvedActionKey,
                                'label'       => $altKey === 'driver_id' ? 'Supir ID' : 'Nama Supir',
                                'field_type'  => 'text',
                                'required'    => false,
                                'sort_order'  => 99,
                            ]
                        );
                        ReportValue::updateOrCreate(
                            [
                                'report_id'         => $report->id,
                                'template_field_id' => $altField->id,
                            ],
                            [
                                'field_key'         => $altKey,
                                'action_key'        => $resolvedActionKey,
                                'value'             => (string) $altVal,
                            ]
                        );
                    }

                    if ($resolvedFieldKey === 'dermaga_pelindo' || $resolvedFieldKey === 'berth_id') {
                        $altKey = $resolvedFieldKey === 'dermaga_pelindo' ? 'berth_id' : 'dermaga_pelindo';
                        $altVal = $altKey === 'berth_id' ? $berthId : (string) $val;
                        $altField = TemplateField::firstOrCreate(
                            [
                                'template_id' => $report->report_template_id,
                                'field_key'   => $altKey,
                            ],
                            [
                                'field_name'  => $altKey,
                                'action_key'  => $resolvedActionKey,
                                'label'       => 'Dermaga ID',
                                'field_type'  => 'text',
                                'required'    => false,
                                'sort_order'  => 99,
                            ]
                        );
                        ReportValue::updateOrCreate(
                            [
                                'report_id'         => $report->id,
                                'template_field_id' => $altField->id,
                            ],
                            [
                                'field_key'         => $altKey,
                                'action_key'        => $resolvedActionKey,
                                'value'             => (string) $altVal,
                            ]
                        );
                    }

                    if ($resolvedFieldKey === 'lokasi_storage' || $resolvedFieldKey === 'storage_location_id') {
                        $altKey = $resolvedFieldKey === 'lokasi_storage' ? 'storage_location_id' : 'lokasi_storage';
                        $altVal = $altKey === 'storage_location_id' ? $storageId : (string) $val;
                        $altField = TemplateField::firstOrCreate(
                            [
                                'template_id' => $report->report_template_id,
                                'field_key'   => $altKey,
                            ],
                            [
                                'field_name'  => $altKey,
                                'action_key'  => $resolvedActionKey,
                                'label'       => 'Lokasi Storage ID',
                                'field_type'  => 'text',
                                'required'    => false,
                                'sort_order'  => 99,
                            ]
                        );
                        ReportValue::updateOrCreate(
                            [
                                'report_id'         => $report->id,
                                'template_field_id' => $altField->id,
                            ],
                            [
                                'field_key'         => $altKey,
                                'action_key'        => $resolvedActionKey,
                                'value'             => (string) $altVal,
                            ]
                        );
                    }
                }
            }

            // 3. Save isolated photos (supporting multi-photo collection & client_event_id idempotency)
            $snapshotPhotoSlots = collect($snapshot['photo_slots'] ?? []);
            foreach ($photosData as $photo) {
                $templateFieldId = $photo['template_field_id'] ?? null;
                $fieldKey = $photo['field_key'] ?? null;
                $clientEventId = $photo['client_event_id'] ?? null;

                if ($clientEventId) {
                    $existingByEvent = ReportPhoto::where('client_event_id', $clientEventId)->first();
                    if ($existingByEvent) {
                        continue; // Idempotent duplicate delivery
                    }
                }

                $slot = null;
                if (!empty($fieldKey)) {
                    $slot = $snapshotPhotoSlots->firstWhere('field_key', $fieldKey);
                }
                if ($slot) {
                    $templateFieldId = $templateFieldId ?? $slot['id'] ?? null;
                    $photoActionKey = $photo['action_key'] ?? $slot['action_key'] ?? 'operational';
                } else {
                    $photoActionKey = $photo['action_key'] ?? 'operational';
                }

                if (!$templateFieldId && !empty($fieldKey)) {
                    $templateField = TemplateField::firstOrCreate(
                        [
                            'template_id' => $report->report_template_id,
                            'field_key'   => $fieldKey,
                        ],
                        [
                            'field_name'  => $fieldKey,
                            'action_key'  => $photoActionKey,
                            'label'       => ucwords(str_replace('_', ' ', $fieldKey)),
                            'field_type'  => 'photo',
                            'required'    => false,
                            'sort_order'  => 99,
                        ]
                    );
                    $templateFieldId = $templateField->id;
                }

                ReportPhoto::create([
                    'report_id'         => $report->id,
                    'template_field_id' => $templateFieldId,
                    'field_key'         => $fieldKey,
                    'action_key'        => $photoActionKey,
                    'client_event_id'   => $clientEventId,
                    'photo_url'         => $photo['photo_url'],
                    'caption'           => $photo['caption'] ?? null,
                    'sort_order'        => (int) ($photo['sort_order'] ?? 0),
                    'is_cover'          => (bool) ($photo['is_cover'] ?? false),
                    'taken_at'          => $photo['taken_at'] ?? Carbon::now(),
                ]);

                // Priority 2: Update ciqp_records if approval photo is present in payload
                if ($fieldKey === 'foto_ciqp_approval') {
                    \App\Models\CiqpRecord::updateOrCreate(
                        [
                            'session_checkpoint_id' => $checkpoint->id,
                            'movement_id'           => $movement->id,
                        ],
                        [
                            'approval_photo_url' => $photo['photo_url'],
                            'created_by'         => $userId,
                        ]
                    );
                }

                // Priority 3: Update lashings if lashing photo is present in payload
                if ($fieldKey === 'foto_lashing_tongkang') {
                    \App\Models\Lashing::updateOrCreate(
                        [
                            'movement_id'         => $movement->id,
                            'checkpoint_sequence' => 1,
                        ],
                        [
                            'photo_url'    => $photo['photo_url'],
                            'status'       => 'COMPLETED',
                            'verified_by'  => $userId,
                            'verified_at'  => Carbon::now(),
                        ]
                    );
                } elseif ($fieldKey === 'foto_lashing_truk') {
                    \App\Models\Lashing::updateOrCreate(
                        [
                            'movement_id'         => $movement->id,
                            'checkpoint_sequence' => 3,
                        ],
                        [
                            'photo_url'    => $photo['photo_url'],
                            'status'       => 'COMPLETED',
                            'verified_by'  => $userId,
                            'verified_at'  => Carbon::now(),
                        ]
                    );
                }
            }

            if ($actionKey !== null && trim($actionKey) !== '') {
                $normalizedAction = trim($actionKey);
                $actionStatuses = is_array($report->action_statuses) ? $report->action_statuses : [];
                $actionStatuses[$normalizedAction] = $isDraft ? 'draft' : 'completed';
                $report->update(['action_statuses' => $actionStatuses]);
            }

            $report->increment('version');

            return $report->fresh(['reportValues.templateField', 'photos.templateField']);

        });
    }

    /**
     * Validate whether a report meets all snapshot requirements (fields, photo slots, GPS, timestamp).
     *
     * @return array<int, string> Array of error messages if incomplete, or empty array if complete.
     */
    public function validateReportCompletion(Report $report, SessionCheckpoint $checkpoint): array
    {
        $report->loadMissing(['reportValues.templateField', 'photos.templateField', 'movement.ciqpRecord']);
        $snapshot = $checkpoint->template_snapshot;

        $errors = [];

        // 1. Validate required form fields for MOVEMENT scope
        $requiredFields = collect($snapshot['fields'] ?? [])
            ->where('required', true)
            ->filter(fn ($rf) => ($rf['scope'] ?? 'MOVEMENT') !== 'CHECKPOINT' && !in_array(($rf['action_key'] ?? ''), ['operational', 'preparation'], true));

        $filledValues = $report->reportValues
            ->filter(fn ($rv) => $rv->value !== null && trim((string) $rv->value) !== '')
            ->keyBy(fn ($rv) => $rv->field_key ?? $rv->templateField?->field_key ?? (string) $rv->template_field_id);

        $hasActivePackingList = \App\Models\PackingListItem::where('shipping_session_id', $checkpoint->shipping_session_id)
            ->where('is_active', true)
            ->exists();

        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 0);
        $isTongkangBongkarStage = in_array($sequence, [1, 2], true)
            && $report->movement?->movement_type === MovementType::TRANSFER;
        $deprecatedBongkarKeys = [
            'packing_list_item',
            'status_bongkar',
            'jumlah_dipindah_sesi',
            'satuan',
            'total_dipindah',
            'foto_progress_bongkar',
            'jumlah_referensi_sts',
            'jumlah_didischarge_sesi',
            'status_discharge',
            'foto_discharge_port',
        ];

        foreach ($requiredFields as $rf) {
            $key = $rf['field_key'];
            if (($rf['is_active'] ?? true) === false) {
                continue;
            }
            if ($isTongkangBongkarStage && in_array($key, $deprecatedBongkarKeys, true)) {
                continue;
            }
            if ($isTongkangBongkarStage && in_array($key, ['nama_tongkang', 'kapasitas_tongkang'], true)) {
                continue;
            }
            if ($key === 'ciqp_status' || $key === 'status_ciqp') {
                $ciqpStatus = $report->movement?->ciqpRecord?->status;
                if (empty($ciqpStatus) || $ciqpStatus === 'PENDING') {
                    $label = $rf['label'] ?? $key;
                    $errors[] = "Field '{$label}' wajib diisi.";
                }
                continue;
            }

            if (
                !$hasActivePackingList
                && in_array($key, [
                    'packing_list_item',
                    'jumlah_diterima',
                    'quantity_moved',
                    'jumlah_dipindah_sesi',
                    'jumlah_didischarge_sesi',
                ], true)
            ) {
                continue;
            }

            $hasValue = $filledValues->has($key)
                || ($key === 'nama_tongkang' && ($filledValues->has('barge_name') || !empty($report->movement?->barge?->name)))
                || ($key === 'jumlah_kargo_mv' && $filledValues->has('nama_mv'))
                || ($key === 'status_bongkar' && ($filledValues->has('status_discharge') || (float) $report->moved_quantity > 0));

            if (!$hasValue) {
                $label = $rf['label'] ?? $key;
                $errors[] = "Field '{$label}' wajib diisi.";
                continue;
            }

            // Enforce master active identity during report completion
            if ($key === 'dermaga_pelindo' || $key === 'berth_id') {
                $berthVal = $filledValues->get('berth_id')?->value ?? $filledValues->get('dermaga_pelindo')?->value;
                $berthExists = (is_numeric($berthVal) && \App\Models\Berth::where('id', (int) $berthVal)->where('status', 'active')->exists())
                    || (!empty($berthVal) && \App\Models\Berth::where('name', (string) $berthVal)->where('status', 'active')->exists());
                if (!$berthExists) {
                    $label = $rf['label'] ?? 'Dermaga Pelindo';
                    $errors[] = "Field '{$label}' wajib mereferensikan master dermaga aktif.";
                }
            }

            if ($key === 'lokasi_storage' || $key === 'storage_location_id') {
                $storageVal = $filledValues->get('storage_location_id')?->value ?? $filledValues->get('lokasi_storage')?->value;
                $storageExists = (is_numeric($storageVal) && \App\Models\StorageLocation::where('id', (int) $storageVal)->where('status', 'active')->exists())
                    || (!empty($storageVal) && \App\Models\StorageLocation::where('name', (string) $storageVal)->where('status', 'active')->exists());
                if (!$storageExists) {
                    $label = $rf['label'] ?? 'Lokasi Storage';
                    $errors[] = "Field '{$label}' wajib mereferensikan master lokasi storage aktif.";
                }
            }

            if ($key === 'driver_name' || $key === 'driver_id') {
                $driverVal = $filledValues->get('driver_id')?->value ?? $filledValues->get('driver_name')?->value;
                $driverExists = (is_numeric($driverVal) && \App\Models\Driver::where('id', (int) $driverVal)->where('status', 'active')->exists())
                    || (!empty($driverVal) && \App\Models\Driver::where('name', (string) $driverVal)->where('status', 'active')->exists());
                if (!$driverExists) {
                    $errors[] = "Field 'driver_id' wajib mereferensikan master supir aktif.";
                }
            }
        }

        // 2. Validate required photo slots for MOVEMENT scope
        $requiredPhotoSlots = collect($snapshot['photo_slots'] ?? [])
            ->where('required', true)
            ->filter(fn ($ps) => ($ps['scope'] ?? 'MOVEMENT') !== 'CHECKPOINT'
                && !in_array(($ps['action_key'] ?? ''), ['operational', 'preparation'], true)
                && !str_starts_with((string) ($ps['field_key'] ?? ''), 'foto_equipment_'));

        $uploadedPhotoSlots = $report->photos
            ->filter(fn ($rp) => !empty($rp->photo_url))
            ->map(fn ($rp) => $rp->field_key ?? $rp->templateField?->field_key)
            ->filter()
            ->unique();

        foreach ($requiredPhotoSlots as $ps) {
            $key = $ps['field_key'];
            if (($ps['is_active'] ?? true) === false || ($isTongkangBongkarStage && in_array($key, $deprecatedBongkarKeys, true))) {
                continue;
            }
            if ($key === 'foto_ciqp_approval') {
                $hasCiqpPhoto = !empty($report->movement?->ciqpRecord?->approval_photo_url) || $uploadedPhotoSlots->contains($key);
                if (!$hasCiqpPhoto) {
                    $label = $ps['label'] ?? $key;
                    $errors[] = "Foto '{$label}' wajib diunggah.";
                }
                continue;
            }

            $hasPhoto = $uploadedPhotoSlots->contains($key)
                || ($key === 'foto_discharge_equipment' && ($uploadedPhotoSlots->contains('foto_equipment_lct') || $uploadedPhotoSlots->contains('foto_equipment')))
                || ($key === 'foto_sandar_longside' && ($uploadedPhotoSlots->contains('foto_barge_cast_off') || $uploadedPhotoSlots->contains('foto_lashing_tongkang')));

            if (!$hasPhoto) {
                $label = $ps['label'] ?? $key;
                $errors[] = "Foto '{$label}' wajib diunggah.";
            }
        }

        // 2b. Step 1 & Step 2 Tongkang require bongkar_status === FINISHED (derived from discharge_sessions or legacy FINISHED)
        $hasDischargeSessions = \App\Models\DischargeSession::where('report_id', $report->id)
            ->whereNull('voided_at')
            ->exists();
        if ($isTongkangBongkarStage && ($hasActivePackingList || $hasDischargeSessions)) {
            $bongkarStatus = app(DischargeSessionService::class)->deriveBongkarStatus($report, $sequence);
            if ($bongkarStatus !== 'FINISHED') {
                $errors[] = "Status bongkar armada belum FINISHED (status saat ini: {$bongkarStatus}).";
            }
        }

        // 2a. BULK cargo Step 3 requires Foto Tiket Timbang (Decision 4) — ONLY for BULK item(s)
        $checkpoint->loadMissing(['checkpoint', 'shippingSession']);
        if ((int) ($checkpoint->checkpoint?->sequence ?? 0) === 3 && $hasActivePackingList) {
            $activeItems = \App\Models\PackingListItem::where('shipping_session_id', $checkpoint->shipping_session_id)
                ->where('is_active', true)
                ->orderBy('line_no')
                ->get();

            $selectedItem = null;
            $selectedItemId = $filledValues->get('packing_list_item_id')?->value;
            $selectedItemLabel = $filledValues->get('packing_list_item')?->value;

            if (!empty($selectedItemId)) {
                $selectedItem = $activeItems->firstWhere('id', (string) $selectedItemId);
            }
            if (!$selectedItem && !empty($selectedItemLabel)) {
                $norm = strtolower(trim((string) $selectedItemLabel));
                $selectedItem = $activeItems->first(function ($i) use ($norm) {
                    $nameNorm = strtolower(trim((string) $i->item_name));
                    return strtolower((string) $i->id) === $norm
                        || $nameNorm === $norm
                        || str_starts_with($norm, $nameNorm . ' (');
                });
            }
            if (!$selectedItem && $activeItems->count() === 1) {
                $selectedItem = $activeItems->first();
            }

            $isBulkForThisReport = $selectedItem
                ? $selectedItem->measure_type === \App\Models\PackingListItem::MEASURE_BULK
                : false;

            if ($isBulkForThisReport && !$uploadedPhotoSlots->contains('foto_tiket_timbang')) {
                $errors[] = "Foto 'Foto Tiket Timbang' wajib diunggah untuk kargo BULK pada tahap muat barang.";
            }
        }

        // 2b. Dynamic Equipment Photo Slots Validation (Step 1 Preparation)
        $equipmentVal = $filledValues->get('equipment_selected')?->value;
        if (!empty($equipmentVal)) {
            $selectedEquipment = [];
            if (is_string($equipmentVal)) {
                $decoded = json_decode($equipmentVal, true);
                if (is_array($decoded)) {
                    $selectedEquipment = $decoded;
                } else {
                    $selectedEquipment = array_map('trim', explode(',', $equipmentVal));
                }
            } elseif (is_array($equipmentVal)) {
                $selectedEquipment = $equipmentVal;
            }

            foreach ($selectedEquipment as $equip) {
                $equipKey = strtolower(trim((string) $equip));
                if (empty($equipKey)) {
                    continue;
                }
                $hasEquipPhoto = $report->photos->contains(function ($p) use ($equipKey) {
                    $slotKey = strtolower((string) ($p->field_key ?? $p->templateField?->field_key ?? ''));
                    return $slotKey === "foto_equipment_{$equipKey}"
                        || $slotKey === "equipment_{$equipKey}"
                        || str_contains($slotKey, $equipKey);
                });

                if (!$hasEquipPhoto) {
                    $errors[] = "Foto equipment untuk '{$equip}' wajib diunggah.";
                }
            }
        }

        // 2c. Step 4 Site POD & Recipient Validation
        $checkpoint->loadMissing('checkpoint');
        $sequence = $checkpoint->checkpoint?->sequence ?? 0;
        if ($sequence === 4) {
            $hasPodPhoto = $report->photos->contains(function ($p) {
                $slotKey = strtolower((string) ($p->field_key ?? $p->templateField?->field_key ?? ''));
                return str_contains($slotKey, 'pod') || str_contains($slotKey, 'surat_jalan');
            });
            if (!$hasPodPhoto) {
                $errors[] = "Foto surat jalan bertanda tangan penerima / POD wajib diunggah.";
            }

            $recipientVal = $filledValues->get('nama_penerima')?->value ?? $filledValues->get('nama_penerima_site')?->value;
            if (empty($recipientVal) || trim((string) $recipientVal) === '') {
                $errors[] = "Nama penerima di lokasi site wajib diisi.";
            }
        }

        // 3. Validate GPS coordinates (wajib jika template tahap memiliki milestone/event GPS)
        $hasMilestoneGps = collect($snapshot['fields'] ?? [])
            ->contains(fn ($f) => ($f['field_type'] ?? '') === 'milestone' && ($f['scope'] ?? 'MOVEMENT') !== 'CHECKPOINT');
        if ($hasMilestoneGps && ($report->latitude === null || $report->longitude === null)) {
            $errors[] = 'Koordinat GPS (latitude dan longitude) wajib dicatat.';
        }

        // 4. Validate Event Timestamp
        if ($report->event_at === null) {
            $errors[] = 'Waktu pencatatan laporan (event_at) wajib diisi.';
        }

        return $errors;
    }

    /**
     * Mark a physical movement's report as COMPLETED after strict requirement verification.
     *
     * @throws BusinessException
     */
    public function completeMovementReport(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        ?string $userId = null,
        ?int $baseVersion = null,
    ): Report {
        $validMovement = $this->resolveMovementForStage($session, $checkpoint, (string) $movement->id);

        if ($validMovement->status === MovementStatus::CANCELLED) {
            throw new BusinessException('Laporan tidak dapat diselesaikan untuk armada yang berstatus CANCELLED.');
        }

        return DB::transaction(function () use ($checkpoint, $validMovement, $baseVersion) {
            $report = Report::where('session_checkpoint_id', $checkpoint->id)
                ->where('movement_id', $validMovement->id)
                ->lockForUpdate()
                ->first();

            if (!$report) {
                throw new BusinessException('Laporan belum diisi untuk armada ini.');
            }

            if ($report->status === ReportStatus::COMPLETED) {
                throw new BusinessException('Laporan armada yang sudah berstatus COMPLETED tidak dapat diubah lagi.', 422, 'REPORT_ALREADY_COMPLETED');
            }

            if ($baseVersion !== null && (int) $report->version !== (int) $baseVersion) {
                throw new \App\Exceptions\VersionConflictException(
                    "Versi laporan tidak sesuai saat menyelesaikan laporan (Versi lokal: {$baseVersion}, Versi server: {$report->version}). Data telah diperbarui oleh pengguna lain.",
                    (int) $report->version
                );
            }

            $errors = $this->validateReportCompletion($report, $checkpoint);
            if (!empty($errors)) {
                throw new BusinessException(
                    'Laporan belum lengkap: ' . implode(' ', $errors)
                );
            }

            $report->update([
                'status'  => ReportStatus::COMPLETED,
                'version' => $report->version + 1,
            ]);

            $validMovement->update([
                'status' => MovementStatus::COMPLETED,
            ]);

            return $report->fresh(['reportValues.templateField', 'photos.templateField']);
        });
    }

    /**
     * Upload or replace an isolated photo for a specific photo slot in a movement's report.
     * Enforces exactly 1 active ReportPhoto per slot, replacing any existing photo.
     *
     * @return array{photo: ReportPhoto, old_photo_url: ?string}
     *
     * @throws BusinessException
     */
    public function uploadReportPhoto(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        ?Movement $movement,
        string $fieldKey,
        string $photoUrl,
        string $userId,
        ?string $caption = null,
        ?\DateTimeInterface $takenAt = null,
        ?string $actionKey = null,
        ?string $clientEventId = null,
        bool $allowMultiple = true,
        ?string $dischargeSessionId = null,
        bool $lateUpload = false,
    ): array {
        $validMovement = null;
        if ($movement !== null) {
            $validMovement = $this->resolveMovementForStage($session, $checkpoint, (string) $movement->id);

            if ($validMovement->status === MovementStatus::CANCELLED) {
                throw new BusinessException('Foto tidak dapat diunggah untuk armada yang berstatus CANCELLED.');
            }

            $report = $this->getOrCreateReportForMovement($session, $checkpoint, $validMovement, $userId);
        } else {
            $report = $this->getOrCreateGeneralReport($session, $checkpoint, $userId);
        }

        if ($report->status === ReportStatus::COMPLETED) {
            $reportType = $movement !== null ? 'armada' : 'umum';
            throw new BusinessException("Laporan {$reportType} yang sudah berstatus COMPLETED tidak dapat diubah lagi.", 422, 'REPORT_ALREADY_COMPLETED');
        }

        // Validate slot against checkpoint's frozen template_snapshot
        $snapshot = $checkpoint->template_snapshot;
        $photoSlots = collect($snapshot['photo_slots'] ?? []);
        $slot = $photoSlots->firstWhere('field_key', $fieldKey);

        if (!$slot) {
            $isDynamicOrAlias = str_starts_with($fieldKey, 'foto_equipment_')
                || str_starts_with($fieldKey, 'equipment_')
                || in_array($fieldKey, ['foto_surat_jalan_pod', 'foto_surat_jalan_ttd_cap', 'foto_truck_depan', 'foto_truck_samping', 'foto_sim_supir', 'foto_stnk', 'foto_stnk_truk', 'tire_photos', 'foto_lashing_truk', 'foto_muat_barang', 'foto_truk_berangkat', 'foto_surat_jalan', 'foto_equipment', 'foto_progress_bongkar', 'foto_discharge_port'], true);
            if (!$isDynamicOrAlias) {
                throw new BusinessException("Slot foto '{$fieldKey}' tidak valid untuk tahap ini.");
            }
        }

        $templateFieldId = $slot['id'] ?? null;
        if (!$templateFieldId) {
            $templateField = TemplateField::firstOrCreate(
                [
                    'template_id' => $report->report_template_id,
                    'field_key'   => $fieldKey,
                ],
                [
                    'field_name'  => $fieldKey,
                    'action_key'  => $actionKey ?? $slot['action_key'] ?? 'operational',
                    'label'       => ucwords(str_replace('_', ' ', $fieldKey)),
                    'field_type'  => 'photo',
                    'required'    => false,
                    'sort_order'  => 99,
                ]
            );
            $templateFieldId = $templateField->id;
        }

        // 1. Idempotency guard: return existing photo if client_event_id already processed
        if ($clientEventId) {
            $existingByEvent = ReportPhoto::where('client_event_id', $clientEventId)->first();
            if ($existingByEvent) {
                return [
                    'photo'         => $existingByEvent->loadMissing(['templateField']),
                    'old_photo_url' => null,
                ];
            }
        }

        $resolvedActionKey = $actionKey ?? $slot['action_key'] ?? null;
        $oldPhotoUrl = null;

        $photo = DB::transaction(function () use ($report, $templateFieldId, $fieldKey, $resolvedActionKey, $clientEventId, $photoUrl, $caption, $slot, $takenAt, $allowMultiple, $dischargeSessionId, $lateUpload, &$oldPhotoUrl) {
            if (!$allowMultiple) {
                $existingPhoto = ReportPhoto::where('report_id', $report->id)
                    ->where(function ($q) use ($templateFieldId, $fieldKey) {
                        if ($templateFieldId) {
                            $q->where('template_field_id', $templateFieldId);
                        }
                        $q->orWhereHas('templateField', fn ($tf) => $tf->where('field_key', $fieldKey));
                    })
                    ->first();

                if ($existingPhoto) {
                    $oldPhotoUrl = $existingPhoto->photo_url;
                    $existingPhoto->update([
                        'photo_url'         => $photoUrl,
                        'caption'           => $caption,
                        'template_field_id' => $templateFieldId ?? $existingPhoto->template_field_id,
                        'field_key'         => $fieldKey,
                        'action_key'        => $resolvedActionKey,
                        'taken_at'          => $takenAt ?? Carbon::now(),
                    ]);
                    return $existingPhoto->fresh(['templateField']);
                }
            }

            return ReportPhoto::create([
                'report_id'            => $report->id,
                'discharge_session_id' => $dischargeSessionId,
                'late_upload'          => $lateUpload,
                'template_field_id'    => $templateFieldId,
                'field_key'            => $fieldKey,
                'action_key'           => $resolvedActionKey,
                'client_event_id'      => $clientEventId,
                'photo_url'            => $photoUrl,
                'caption'              => $caption,
                'sort_order'           => (int) ($slot['sort_order'] ?? 0),
                'is_cover'             => false,
                'taken_at'             => $takenAt ?? Carbon::now(),
            ])->loadMissing(['templateField']);
        });

        // Priority 2: Update ciqp_records if approval photo is uploaded
        if ($fieldKey === 'foto_ciqp_approval') {
            $this->syncCheckpointCiqpState(
                $checkpoint,
                [
                    'approval_photo_url' => $photoUrl,
                    'created_by'         => $userId,
                ],
                $validMovement?->id
            );
        }

        // Priority 3: Update lashings if lashing photo is uploaded (movement-scoped)
        if ($validMovement !== null) {
            if ($fieldKey === 'foto_lashing_tongkang') {
                \App\Models\Lashing::updateOrCreate(
                    [
                        'movement_id'         => $validMovement->id,
                        'checkpoint_sequence' => 1,
                    ],
                    [
                        'photo_url'    => $photoUrl,
                        'status'       => 'COMPLETED',
                        'verified_by'  => $userId,
                        'verified_at'  => Carbon::now(),
                    ]
                );
            } elseif ($fieldKey === 'foto_lashing_truk') {
                \App\Models\Lashing::updateOrCreate(
                    [
                        'movement_id'         => $validMovement->id,
                        'checkpoint_sequence' => 3,
                    ],
                    [
                        'photo_url'    => $photoUrl,
                        'status'       => 'COMPLETED',
                        'verified_by'  => $userId,
                        'verified_at'  => Carbon::now(),
                    ]
                );
            }
        }

        return [
            'photo'         => $photo,
            'old_photo_url' => $oldPhotoUrl,
        ];
    }

    /**
     * Delete an isolated photo from a movement's report.
     *
     * @return string The photo_url of the deleted photo for storage cleanup
     *
     * @throws BusinessException
     */
    public function deleteReportPhoto(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        ?Movement $movement,
        string $photoId,
    ): string {
        if ($movement === null) {
            $report = Report::where('session_checkpoint_id', $checkpoint->id)
                ->whereNull('movement_id')
                ->first();

            if (!$report) {
                throw new BusinessException('Laporan umum tidak ditemukan untuk checkpoint ini.');
            }

            if ($report->status === ReportStatus::COMPLETED) {
                throw new BusinessException('Laporan umum yang sudah berstatus COMPLETED tidak dapat diubah lagi.', 422, 'REPORT_ALREADY_COMPLETED');
            }

            $photo = ReportPhoto::where('report_id', $report->id)->where('id', $photoId)->first();
            if (!$photo) {
                throw new BusinessException('Foto tidak ditemukan pada laporan ini.');
            }

            $photoUrl = $photo->photo_url;
            DB::transaction(function () use ($photo, $checkpoint, $report) {
                $fieldKey = $photo->field_key ?? $photo->templateField?->field_key;
                $photo->delete();

                if ($fieldKey === 'foto_ciqp_approval') {
                    \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                        ->update(['approval_photo_url' => null, 'status' => 'PENDING', 'cleared_at' => null]);
                }
            });

            return $photoUrl;
        }

        $validMovement = $this->resolveMovementForStage($session, $checkpoint, (string) $movement->id);

        if ($validMovement->status === MovementStatus::CANCELLED) {
            throw new BusinessException('Foto tidak dapat dihapus untuk armada yang berstatus CANCELLED.');
        }

        $report = Report::where('session_checkpoint_id', $checkpoint->id)
            ->where('movement_id', $validMovement->id)
            ->first();

        // If not in movement report, check general report as transition fallback
        $photo = $report ? ReportPhoto::where('report_id', $report->id)->where('id', $photoId)->first() : null;
        if (!$photo) {
            $generalReport = Report::where('session_checkpoint_id', $checkpoint->id)
                ->whereNull('movement_id')
                ->first();
            if ($generalReport) {
                $genPhoto = ReportPhoto::where('report_id', $generalReport->id)->where('id', $photoId)->first();
                if ($genPhoto) {
                    if ($generalReport->status === ReportStatus::COMPLETED) {
                        throw new BusinessException('Laporan umum yang sudah berstatus COMPLETED tidak dapat diubah lagi.', 422, 'REPORT_ALREADY_COMPLETED');
                    }
                    $photoUrl = $genPhoto->photo_url;
                    DB::transaction(function () use ($genPhoto, $checkpoint) {
                        $fieldKey = $genPhoto->field_key ?? $genPhoto->templateField?->field_key;
                        $genPhoto->delete();
                        if ($fieldKey === 'foto_ciqp_approval') {
                            \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                                ->update(['approval_photo_url' => null, 'status' => 'PENDING', 'cleared_at' => null]);
                        }
                    });
                    return $photoUrl;
                }
            }
        }

        if (!$report) {
            throw new BusinessException('Laporan tidak ditemukan untuk armada ini.');
        }

        if ($report->status === ReportStatus::COMPLETED) {
            throw new BusinessException('Laporan armada yang sudah berstatus COMPLETED tidak dapat diubah lagi.', 422, 'REPORT_ALREADY_COMPLETED');
        }

        if (!$photo) {
            throw new BusinessException('Foto tidak ditemukan pada laporan ini.');
        }

        $photoUrl = $photo->photo_url;

        DB::transaction(function () use ($photo, $validMovement, $checkpoint, $report) {
            $fieldKey = $photo->field_key ?? $photo->templateField?->field_key;
            $photo->delete();

            $remainingPhoto = ReportPhoto::where('report_id', $report->id)
                ->where(function ($q) use ($fieldKey) {
                    $q->where('field_key', $fieldKey)
                        ->orWhereHas('templateField', function ($tf) use ($fieldKey) {
                            $tf->where('field_key', $fieldKey);
                        });
                })
                ->latest('created_at')
                ->first();

            if ($fieldKey === 'foto_lashing_tongkang') {
                if ($remainingPhoto) {
                    \App\Models\Lashing::where('movement_id', $validMovement->id)
                        ->where('checkpoint_sequence', 1)
                        ->update([
                            'status'      => 'COMPLETED',
                            'photo_url'   => $remainingPhoto->photo_url,
                            'verified_by' => $report->created_by,
                            'verified_at' => $remainingPhoto->created_at ?? now(),
                        ]);
                } else {
                    \App\Models\Lashing::where('movement_id', $validMovement->id)
                        ->where('checkpoint_sequence', 1)
                        ->update([
                            'status'      => 'PENDING',
                            'photo_url'   => null,
                            'verified_by' => null,
                            'verified_at' => null,
                        ]);
                }
            } elseif ($fieldKey === 'foto_lashing_truk') {
                if ($remainingPhoto) {
                    \App\Models\Lashing::where('movement_id', $validMovement->id)
                        ->where('checkpoint_sequence', 3)
                        ->update([
                            'status'      => 'COMPLETED',
                            'photo_url'   => $remainingPhoto->photo_url,
                            'verified_by' => $report->created_by,
                            'verified_at' => $remainingPhoto->created_at ?? now(),
                        ]);
                } else {
                    \App\Models\Lashing::where('movement_id', $validMovement->id)
                        ->where('checkpoint_sequence', 3)
                        ->update([
                            'status'      => 'PENDING',
                            'photo_url'   => null,
                            'verified_by' => null,
                            'verified_at' => null,
                        ]);
                }
            } elseif ($fieldKey === 'foto_ciqp_approval') {
                \App\Models\CiqpRecord::where('movement_id', $validMovement->id)
                    ->where('session_checkpoint_id', $checkpoint->id)
                    ->update(['approval_photo_url' => $remainingPhoto?->photo_url]);
            }
        });

        return $photoUrl;
    }


    /**
     * Update a physical movement's details (e.g. movement_name).
     *
     * @param  array{movement_name: string}  $data
     *
     * @throws BusinessException
     */
    public function updateMovement(
        ShippingSession $session,
        Movement $movement,
        array $data,
        string $userId,
    ): Movement {
        $movement->loadMissing('sessionCheckpoint');
        $checkpoint = $movement->sessionCheckpoint;

        if (!$checkpoint || (string) $checkpoint->shipping_session_id !== (string) $session->id) {
            throw new BusinessException('Movement tidak terdaftar dalam sesi pengiriman ini.');
        }

        if (
            $checkpoint->status === SessionCheckpointStatus::COMPLETED
            || $checkpoint->status === SessionCheckpointStatus::SKIPPED
            || $session->status === ShippingSessionStatus::DELIVERED
        ) {
            throw new BusinessException('Perubahan armada tidak diizinkan pada tahap yang sudah selesai atau sesi yang sudah dikirim.');
        }

        if ($movement->status === MovementStatus::COMPLETED || $movement->status === MovementStatus::CANCELLED) {
            throw new BusinessException('Armada yang sudah berstatus ' . $movement->status->value . ' tidak dapat diubah lagi.');
        }

        $movementName = isset($data['movement_name']) && trim((string) $data['movement_name']) !== ''
            ? trim((string) $data['movement_name'])
            : $movement->movement_name;

        if (array_key_exists('movement_name', $data) && trim((string) ($data['movement_name'] ?? '')) === '') {
            throw new BusinessException('Nama armada / pergerakan fisik wajib diisi.');
        }

        // Check duplicate name across same session & type excluding self and CANCELLED
        $sessionCheckpointIds = SessionCheckpoint::where('shipping_session_id', $session->id)->pluck('id');
        $typeValue = $movement->movement_type instanceof \BackedEnum
            ? $movement->movement_type->value
            : (string) $movement->movement_type;

        $isDuplicate = Movement::whereIn('session_checkpoint_id', $sessionCheckpointIds)
            ->where('id', '!=', $movement->id)
            ->where('movement_type', $typeValue)
            ->where('status', '!=', MovementStatus::CANCELLED->value)
            ->whereRaw('LOWER(movement_name) = ?', [strtolower($movementName)])
            ->exists();

        if ($isDuplicate) {
            throw new BusinessException(
                "Armada dengan nama '{$movementName}' sudah terdaftar pada sesi ini."
            );
        }

        $updatePayload = [
            'movement_name' => $movementName,
        ];
        if (array_key_exists('allocated_quantity', $data)) {
            $updatePayload['allocated_quantity'] = $data['allocated_quantity'];
        }
        if (array_key_exists('allocated_unit', $data)) {
            $updatePayload['allocated_unit'] = $data['allocated_unit'];
        }

        $movement->update($updatePayload);

        $movement->loadMissing('parentMovement');

        return $movement;
    }

    /**
     * Find non-cancelled movements in the same session and type whose names are similar
     * (Levenshtein distance <= 2 or normalized substring match) for soft duplicate warning.
     *
     * @return array<int, string>
     */
    public function findSimilarMovementNames(
        ShippingSession $session,
        MovementType $movementType,
        string $candidateName,
        ?string $excludeId = null,
    ): array {
        $normCandidate = preg_replace('/[^a-z0-9]/', '', strtolower(trim($candidateName))) ?? '';
        if (strlen($normCandidate) < 3) {
            return [];
        }

        $sessionCheckpointIds = SessionCheckpoint::where('shipping_session_id', $session->id)->pluck('id');
        $query = Movement::whereIn('session_checkpoint_id', $sessionCheckpointIds)
            ->where('movement_type', $movementType->value)
            ->where('status', '!=', MovementStatus::CANCELLED->value);

        if ($excludeId !== null) {
            $query->where('id', '!=', $excludeId);
        }

        $similar = [];
        foreach ($query->pluck('movement_name') as $existingName) {
            $normExisting = preg_replace('/[^a-z0-9]/', '', strtolower(trim((string) $existingName))) ?? '';
            if ($normExisting === '' || $normExisting === $normCandidate) {
                continue;
            }
            $dist = levenshtein($normCandidate, $normExisting);
            $isSub = strlen($normExisting) >= 4 && (str_contains($normExisting, $normCandidate) || str_contains($normCandidate, $normExisting));
            if ($dist <= 2 || $isSub) {
                $similar[] = (string) $existingName;
            }
        }

        return $similar;
    }

    /**
     * Cancel a wrong-input physical movement (status = CANCELLED) ONLY if it has
     * no substantive reports, no non-void quantity logs, no discharge logs, and no active child movements.
     *
     * @throws BusinessException
     */
    public function cancelMovement(
        ShippingSession $session,
        Movement $movement,
        string $reason,
        ?string $cancelledBy = null,
    ): Movement {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason) > 255) {
            throw new BusinessException('Alasan pembatalan armada wajib diisi (maksimal 255 karakter).', 422);
        }

        $movement->loadMissing('sessionCheckpoint');
        if ((string) $movement->sessionCheckpoint?->shipping_session_id !== (string) $session->id) {
            throw new BusinessException('Movement tidak terdaftar dalam sesi pengiriman ini.');
        }

        if (
            $movement->sessionCheckpoint?->status === SessionCheckpointStatus::COMPLETED
            || $session->status === ShippingSessionStatus::DELIVERED
        ) {
            throw new BusinessException('Pembatalan armada tidak diizinkan pada tahap yang sudah selesai atau sesi yang sudah dikirim.');
        }

        if ($movement->status === MovementStatus::COMPLETED || $movement->status === MovementStatus::CANCELLED) {
            throw new BusinessException('Armada yang sudah berstatus ' . $movement->status->value . ' tidak dapat dibatalkan.');
        }

        $hasActivity = $movement->quantityLogs()->whereNull('voided_at')->exists()
            || $movement->dischargeProgressLogs()->exists()
            || $movement->reports()
                ->where(function ($q) {
                    $q->whereIn('status', ['completed', 'submitted'])
                        ->orWhereNotNull('moved_quantity')
                        ->orWhere(function ($dq) {
                            $dq->whereNotNull('description')->where('description', '!=', '');
                        })
                        ->orWhereNotNull('event_at')
                        ->orWhereHas('values')
                        ->orWhereHas('photos');
                })
                ->exists();

        if ($hasActivity) {
            throw new BusinessException('Armada yang sudah memiliki laporan atau catatan kuantitas tidak dapat dibatalkan.');
        }

        if ($movement->childMovements()->where('status', '!=', MovementStatus::CANCELLED->value)->exists()) {
            throw new BusinessException('Armada tongkang yang masih memiliki armada truk aktif tidak dapat dibatalkan.');
        }

        $movement->update([
            'status'        => MovementStatus::CANCELLED,
            'cancelled_at'  => Carbon::now(),
            'cancelled_by'  => $cancelledBy,
            'cancel_reason' => $trimmedReason,
        ]);

        activity('movement')
            ->performedOn($movement)
            ->causedBy($cancelledBy ? \App\Models\User::find($cancelledBy) : null)
            ->withProperties([
                'cancelled_by' => $cancelledBy,
                'reason'       => $trimmedReason,
                'status'       => MovementStatus::CANCELLED->value,
            ])
            ->log('cancel_movement');

        $movement->loadMissing('parentMovement');

        return $movement;
    }

    /**
     * Delete a physical movement if it has no associated reports and no dependent child movements.
     *
     * @throws BusinessException
     */
    public function deleteMovement(ShippingSession $session, Movement $movement): void
    {
        $movement->loadMissing('sessionCheckpoint');
        if ($movement->sessionCheckpoint?->shipping_session_id !== $session->id) {
            throw new BusinessException('Movement tidak terdaftar dalam sesi pengiriman ini.');
        }

        if (
            $movement->sessionCheckpoint?->status === SessionCheckpointStatus::COMPLETED
            || $session->status === ShippingSessionStatus::DELIVERED
        ) {
            throw new BusinessException('Penghapusan armada tidak diizinkan pada tahap yang sudah selesai atau sesi yang sudah dikirim.');
        }

        if ($movement->status === MovementStatus::COMPLETED || $movement->status === MovementStatus::CANCELLED) {
            throw new BusinessException('Armada yang sudah berstatus ' . $movement->status->value . ' tidak dapat dihapus.');
        }

        $hasSubstantiveReport = $movement->dischargeProgressLogs()->exists()
            || $movement->reports()
                ->where(function ($q) {
                    $q->whereIn('status', ['completed', 'submitted'])
                        ->orWhereNotNull('moved_quantity')
                        ->orWhere(function ($dq) {
                            $dq->whereNotNull('description')->where('description', '!=', '');
                        })
                        ->orWhereNotNull('event_at')
                        ->orWhereHas('values')
                        ->orWhereHas('photos');
                })
                ->exists();

        if ($hasSubstantiveReport) {
            throw new BusinessException('Armada yang sudah memiliki laporan aktivitas tidak dapat dihapus.');
        }

        if ($movement->childMovements()->exists()) {
            throw new BusinessException('Armada tongkang yang sudah memiliki armada truk turunan tidak dapat dihapus.');
        }

        DB::transaction(function () use ($movement) {
            $movement->reports()->delete();
            $movement->lashings()->delete();
            $movement->delete();
        });
    }

    /**
     * Optionally validate that a provided parent_movement_id belongs to a Step 1 Tongkang
     * in the SAME session. Returns null when omitted/empty (trucks are no longer required
     * to be bound to a Tongkang and are never auto-bound).
     *
     * @throws BusinessException
     */
    private function resolveAndValidateParentTongkang(ShippingSession $session, ?string $parentMovementId): ?string
    {
        if ($parentMovementId === null || trim($parentMovementId) === '') {
            return null;
        }

        $parentMovementId = trim($parentMovementId);

        $step1Checkpoint = $this->findCheckpointBySequence($session, 1);
        if (!$step1Checkpoint) {
            throw new BusinessException('Tahap Kapal / Tongkang asal tidak ditemukan pada sesi ini.');
        }

        $checkParent = Movement::find($parentMovementId);
        if ($checkParent && ($checkParent->movement_type === MovementType::HAULING || $checkParent->parent_movement_id !== null)) {
            throw new BusinessException('Armada Tongkang asal tidak valid atau bukan berasal dari sesi pengiriman ini: Armada truck tidak boleh menjadi parent dari armada truck lainnya.');
        }

        $parentMovement = Movement::where('id', $parentMovementId)
            ->where('session_checkpoint_id', $step1Checkpoint->id)
            ->first();

        if (!$parentMovement) {
            throw new BusinessException(
                'Armada Tongkang asal tidak valid atau bukan berasal dari sesi pengiriman ini.'
            );
        }

        return (string) $parentMovement->id;
    }

    /**
     * Record a repeated discharge progress entry for a tongkang movement into the single
     * quantity_logs ledger (action_key: bongkar_mv on Step 1, discharge_port on Step 2).
     * Exceeding allocated_quantity or previous step produces non-blocking warnings (NOT 422 rejection).
     *
     * @return array{log: \App\Models\QuantityLog, warnings: array<int, array<string, mixed>>}
     *
     * @throws BusinessException
     */
    public function recordDischargeProgress(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        float $quantity,
        ?\DateTimeInterface $eventAt,
        ?string $notes,
        string $userId,
        ?string $clientEventId = null,
        ?string $packingListItemId = null,
    ): array {
        $validMovement = $this->resolveMovementForStage($session, $checkpoint, (string) $movement->id);

        if ($validMovement->movement_type === MovementType::HAULING) {
            throw new BusinessException('Progress bongkar muatan hanya berlaku untuk armada Tongkang.', 422);
        }

        if ($validMovement->status === MovementStatus::CANCELLED) {
            throw new BusinessException('Progress bongkar tidak dapat dicatat untuk armada yang berstatus CANCELLED.');
        }

        $report = $this->getOrCreateReportForMovement($session, $checkpoint, $validMovement, $userId);

        if ($report->status === ReportStatus::COMPLETED) {
            throw new BusinessException('Laporan armada yang sudah berstatus COMPLETED tidak dapat ditambah progress baru.', 422, 'REPORT_ALREADY_COMPLETED');
        }

        if ($quantity <= 0) {
            throw new BusinessException('Kuantitas progress bongkar harus lebih besar dari 0.', 422);
        }

        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);
        $actionKey = $sequence === 2 ? 'discharge_port' : 'bongkar_mv';

        // Resolve optional packing_list_item (auto-pick when session has exactly 1 active item; allow null if none)
        $activeItems = \App\Models\PackingListItem::where('shipping_session_id', $session->id)
            ->where('is_active', true)
            ->orderBy('line_no')
            ->get();

        $resolvedItem = null;
        if ($packingListItemId !== null && trim($packingListItemId) !== '') {
            $resolvedItem = $activeItems->firstWhere('id', trim($packingListItemId));
            if (!$resolvedItem) {
                throw new BusinessException('Item packing list tidak ditemukan atau tidak aktif pada sesi ini.', 422);
            }
        } elseif ($activeItems->count() === 1) {
            $resolvedItem = $activeItems->first();
        }

        if ($resolvedItem && $resolvedItem->measure_type === \App\Models\PackingListItem::MEASURE_COUNT && abs($quantity - round($quantity)) > 0.00001) {
            throw new BusinessException(
                "Barang \"{$resolvedItem->item_name}\" bertipe COUNT ({$resolvedItem->unit}) harus berupa bilangan bulat positif.",
                422,
                'INVALID_COUNT_QUANTITY'
            );
        }

        $effectiveEventId = ($clientEventId && trim($clientEventId) !== '')
            ? trim($clientEventId)
            : 'dpl:' . (string) $report->id . ':' . \Illuminate\Support\Str::ulid();

        $existing = \App\Models\QuantityLog::where('client_event_id', $effectiveEventId)->first();
        if ($existing) {
            return [
                'log'      => $existing,
                'warnings' => $this->evaluateDischargeWarnings($session, $checkpoint, $validMovement, $report, $resolvedItem),
            ];
        }

        $unit = $resolvedItem?->unit
            ?? $validMovement->allocated_unit
            ?? $session->unit
            ?? 'TON';

        return DB::transaction(function () use (
            $session,
            $checkpoint,
            $validMovement,
            $report,
            $quantity,
            $eventAt,
            $notes,
            $userId,
            $effectiveEventId,
            $actionKey,
            $resolvedItem,
            $unit
        ) {
            $lockedMovement = Movement::where('id', $validMovement->id)->lockForUpdate()->firstOrFail();
            $lockedReport = Report::where('id', $report->id)->lockForUpdate()->firstOrFail();

            $existing = \App\Models\QuantityLog::where('client_event_id', $effectiveEventId)->first();
            if ($existing) {
                return [
                    'log'      => $existing,
                    'warnings' => $this->evaluateDischargeWarnings($session, $checkpoint, $lockedMovement, $lockedReport, $resolvedItem),
                ];
            }

            $legacySession = app(DischargeSessionService::class)->wrapLegacySessionForLog(
                $session,
                $checkpoint,
                $lockedMovement,
                $lockedReport,
                $userId,
                $eventAt,
                $notes,
                $effectiveEventId,
            );

            $log = \App\Models\QuantityLog::create([
                'shipping_session_id'   => $session->id,
                'session_checkpoint_id' => $checkpoint->id,
                'movement_id'           => $lockedMovement->id,
                'packing_list_item_id'  => $resolvedItem?->id,
                'report_id'             => $lockedReport->id,
                'discharge_session_id'  => $legacySession->id,
                'action_key'            => $actionKey,
                'quantity'              => $quantity,
                'unit'                  => $unit,
                'notes'                 => $notes,
                'client_event_id'       => $effectiveEventId,
                'reported_by'           => $userId,
                'reported_at'           => $eventAt ?? Carbon::now(),
            ]);

            $newTotal = (float) \App\Models\QuantityLog::where('report_id', $lockedReport->id)
                ->whereNull('voided_at')
                ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
                ->sum('quantity');

            $lockedReport->update(['moved_quantity' => $newTotal]);

            $warnings = $this->evaluateDischargeWarnings($session, $checkpoint, $lockedMovement, $lockedReport, $resolvedItem);

            return [
                'log'      => $log,
                'warnings' => $warnings,
            ];
        });
    }

    /**
     * Void a non-void quantity_log entry (immutable correction) and recompute report moved_quantity.
     *
     * @throws BusinessException
     */
    public function voidDischargeProgressLog(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $logId,
        string $reason,
        ?string $voidedBy = null,
    ): \App\Models\QuantityLog {
        $trimmedReason = trim($reason);
        if ($trimmedReason === '' || mb_strlen($trimmedReason) > 255) {
            throw new BusinessException('Alasan void wajib diisi (maksimal 255 karakter).', 422);
        }

        $validMovement = $this->resolveMovementForStage($session, $checkpoint, (string) $movement->id);
        $report = $this->getReportForMovement($session, $checkpoint, $validMovement);

        if (!$report) {
            throw new BusinessException('Laporan armada tidak ditemukan pada tahap ini.', 404);
        }
        if ($report->status === ReportStatus::COMPLETED) {
            throw new BusinessException('Laporan armada yang sudah berstatus COMPLETED tidak dapat di-void.', 422, 'REPORT_ALREADY_COMPLETED');
        }

        return DB::transaction(function () use ($report, $logId, $trimmedReason, $voidedBy) {
            $lockedReport = Report::where('id', $report->id)->lockForUpdate()->firstOrFail();
            $log = \App\Models\QuantityLog::where('id', $logId)
                ->where('report_id', $lockedReport->id)
                ->lockForUpdate()
                ->first();

            if (!$log) {
                throw new BusinessException('Catatan kuantitas tidak ditemukan pada laporan ini.', 404);
            }

            if ($log->voided_at === null) {
                $log->update([
                    'voided_at'   => Carbon::now(),
                    'voided_by'   => $voidedBy,
                    'void_reason' => $trimmedReason,
                ]);

                activity('quantity_log')
                    ->performedOn($log)
                    ->causedBy($voidedBy ? \App\Models\User::find($voidedBy) : null)
                    ->withProperties([
                        'voided_by'   => $voidedBy,
                        'void_reason' => $trimmedReason,
                        'quantity'    => (float) $log->quantity,
                        'unit'        => $log->unit,
                    ])
                    ->log('void_discharge_progress');
            }

            $newTotal = (float) \App\Models\QuantityLog::where('report_id', $lockedReport->id)
                ->whereNull('voided_at')
                ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
                ->sum('quantity');

            $lockedReport->update(['moved_quantity' => $newTotal]);

            return $log->fresh();
        });
    }

    /**
     * Evaluate non-blocking warnings when a discharge log exceeds movement allocation or previous step.
     *
     * @return array<int, array<string, mixed>>
     */
    private function evaluateDischargeWarnings(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        Report $report,
        ?\App\Models\PackingListItem $item,
    ): array {
        $warnings = [];
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);

        $currentTotal = (float) \App\Models\QuantityLog::where('report_id', $report->id)
            ->whereNull('voided_at')
            ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
            ->sum('quantity');

        if ($item !== null) {
            $unitWarn = app(PackingListProgressService::class)->evaluateMovementUnitMismatchWarning(
                $movement,
                (string) $item->unit,
                $item,
            );
            if ($unitWarn !== null) {
                $warnings[] = $unitWarn;
            }
        }

        if ($movement->allocated_quantity !== null && (float) $movement->allocated_quantity > 0) {
            $alloc = (float) $movement->allocated_quantity;
            if ($currentTotal > $alloc + 0.0005) {
                $unit = $movement->allocated_unit ?? $item?->unit ?? $session->unit ?? 'TON';
                $warnings[] = [
                    'code'               => 'exceeds_allocated_quantity',
                    'movement_id'        => (string) $movement->id,
                    'total_quantity'     => round($currentTotal, 3),
                    'allocated_quantity' => round($alloc, 3),
                    'unit'               => $unit,
                    'message'            => "Total progress bongkar ({$currentTotal} {$unit}) melebihi alokasi tongkang ({$alloc} {$unit}).",
                ];
            }
        }

        if ($item !== null && $sequence > 1) {
            $prevCheckpoint = SessionCheckpoint::where('shipping_session_id', $session->id)
                ->whereHas('checkpoint', fn ($q) => $q->where('sequence', $sequence - 1))
                ->first();
            if ($prevCheckpoint) {
                $currItemDone = (float) \App\Models\QuantityLog::where('shipping_session_id', $session->id)
                    ->where('session_checkpoint_id', $checkpoint->id)
                    ->where('packing_list_item_id', $item->id)
                    ->whereNull('voided_at')
                    ->sum('quantity');
                $prevItemDone = (float) \App\Models\QuantityLog::where('shipping_session_id', $session->id)
                    ->where('session_checkpoint_id', $prevCheckpoint->id)
                    ->where('packing_list_item_id', $item->id)
                    ->whereNull('voided_at')
                    ->sum('quantity');
                if ($currItemDone > $prevItemDone + 0.0005) {
                    $warnings[] = [
                        'code'                 => 'exceeds_previous_step',
                        'packing_list_item_id' => (string) $item->id,
                        'item_name'            => $item->item_name,
                        'current_step'         => $sequence,
                        'current_done'         => round($currItemDone, 3),
                        'previous_step'        => $sequence - 1,
                        'previous_done'        => round($prevItemDone, 3),
                        'unit'                 => $item->unit,
                        'message'              => "Jumlah kumulatif \"{$item->item_name}\" di Tahap {$sequence} ({$currItemDone} {$item->unit}) melebihi Tahap " . ($sequence - 1) . " ({$prevItemDone} {$item->unit}).",
                    ];
                }
            }
        }

        return $warnings;
    }

    /**
     * Retrieve all non-void discharge progress logs from the consolidated quantity_logs ledger.
     *
     * @return array{logs: array<int, mixed>, total_quantity: float}
     *
     * @throws BusinessException
     */
    public function getDischargeProgressLogs(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
    ): array {
        $validMovement = $this->resolveMovementForStage($session, $checkpoint, (string) $movement->id);
        $report = $this->getReportForMovement($session, $checkpoint, $validMovement);

        if (!$report) {
            return [
                'logs'           => [],
                'total_quantity' => 0.0,
            ];
        }

        $logs = \App\Models\QuantityLog::where('report_id', $report->id)
            ->whereNull('voided_at')
            ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
            ->with(['reporter:id,name', 'packingListItem:id,item_name,unit'])
            ->orderBy('reported_at', 'asc')
            ->get();

        $totalQuantity = (float) $logs->sum('quantity');

        return [
            'logs'           => $logs->map(fn ($l) => [
                'id'                   => (string) $l->id,
                'quantity'             => (float) $l->quantity,
                'unit'                 => $l->unit,
                'packing_list_item_id' => $l->packing_list_item_id ? (string) $l->packing_list_item_id : null,
                'item_name'            => $l->packingListItem?->item_name,
                'action_key'           => $l->action_key,
                'event_at'             => $l->reported_at?->toISOString(),
                'notes'                => $l->notes,
                'client_event_id'      => $l->client_event_id,
                'created_by'           => [
                    'id'   => (string) $l->reporter?->id,
                    'name' => $l->reporter?->name,
                ],
                'created_at'           => $l->created_at?->toISOString(),
            ])->all(),
            'total_quantity' => $totalQuantity,
        ];
    }

    /**
     * Resolve valid Packing List items for the session from session_units or verified documents.
     * Guarantees non-empty options for Step 3 selection.
     *
     * @return array<int, array{id: string, label: string, quantity: float, unit: string}>
     */
    public function getPackingListItemsForSession(ShippingSession $session): array
    {
        $items = [];

        // 0. Authoritative source: active packing_list_items table
        $plItems = \App\Models\PackingListItem::where('shipping_session_id', $session->id)
            ->where('is_active', true)
            ->orderBy('line_no')
            ->get();

        foreach ($plItems as $pl) {
            $qty = (float) $pl->total_quantity;
            $qtyStr = abs($qty - round($qty)) < 0.0001 ? (string) (int) round($qty) : (string) $qty;
            $marks = trim((string) ($pl->marks_number ?? ''));
            $displayHead = $marks !== '' ? "{$marks} — {$pl->item_name}" : $pl->item_name;
            $items[] = [
                'id'           => (string) $pl->id,
                'line_no'      => (int) $pl->line_no,
                'label'        => $displayHead . ' (' . $qtyStr . ' ' . $pl->unit . ')',
                'raw_name'     => $pl->item_name,
                'marks_number' => $marks !== '' ? $marks : null,
                'quantity'     => $qty,
                'unit'         => $pl->unit,
                'measure_type' => $pl->measure_type,
            ];
        }

        if (!empty($items)) {
            return $items;
        }

        // 1. Check session_units
        $units = SessionUnit::where('shipping_session_id', $session->id)->get();
        foreach ($units as $u) {
            $items[] = [
                'id'       => (string) $u->id,
                'label'    => $u->unit_name . ' (' . $u->quantity . ' ' . ($session->unit ?? 'UNIT') . ')',
                'raw_name' => $u->unit_name,
                'quantity' => (float) $u->quantity,
                'unit'     => $session->unit ?? 'UNIT',
            ];
        }

        // 2. Check verified Packing List / Commercial Invoice documents with structured JSON
        if (empty($items)) {
            $packingDoc = Document::where('shipping_session_id', $session->id)
                ->whereHas('documentType', fn ($q) => $q->where('name', 'like', '%Packing%'))
                ->where('status', 'VERIFIED')
                ->latest()
                ->first();

            if ($packingDoc && !empty($packingDoc->document_data['items']) && is_array($packingDoc->document_data['items'])) {
                foreach ($packingDoc->document_data['items'] as $idx => $item) {
                    $name = $item['name'] ?? $item['description'] ?? 'Item #' . ($idx + 1);
                    $qty = (float) ($item['quantity'] ?? 1);
                    $unit = $item['unit'] ?? $session->unit ?? 'PCS';
                    $items[] = [
                        'id'       => 'DOC-PL-' . ($idx + 1),
                        'label'    => $name . ' (' . $qty . ' ' . $unit . ')',
                        'raw_name' => $name,
                        'quantity' => $qty,
                        'unit'     => $unit,
                    ];
                }
            }

            // Support real SubmitBerkas document_data['cargoDetail'] structure (Packing List -> Commercial Invoice fallback)
            if (empty($items)) {
                $cargoDetails = $packingDoc?->document_data['cargoDetail'] ?? null;

                if (empty($cargoDetails) || !is_array($cargoDetails)) {
                    $ciDoc = Document::where('shipping_session_id', $session->id)
                        ->whereHas('documentType', fn ($q) => $q->where('name', 'like', '%Invoice%'))
                        ->where('status', 'VERIFIED')
                        ->latest()
                        ->first();
                    $cargoDetails = $ciDoc?->document_data['cargoDetail'] ?? null;
                }

                if (!empty($cargoDetails) && is_array($cargoDetails)) {
                    $plProgressService = app(PackingListProgressService::class);
                    foreach ($cargoDetails as $idx => $cargo) {
                        if (!is_array($cargo)) {
                            continue;
                        }
                        $name = trim((string) ($cargo['descriptionOfGoods'] ?? $cargo['name'] ?? ''));
                        if ($name === '') {
                            continue;
                        }
                        $marksRaw = trim((string) ($cargo['marksNumber'] ?? $cargo['marks_number'] ?? $cargo['marking_number'] ?? ''));
                        $marks = ($marksRaw !== '' && strtoupper($marksRaw) !== 'N/M') ? $marksRaw : null;
                        [$qty, $unit] = $plProgressService->resolveCargoQuantityAndUnit($cargo, $session->unit);
                        if ($qty <= 0) {
                            $qty = 1.0;
                        }
                        $displayHead = $marks !== null ? "{$marks} — {$name}" : $name;

                        $items[] = [
                            'id'           => 'DOC-CARGO-' . ($idx + 1),
                            'label'        => $displayHead . ' (' . $qty . ' ' . $unit . ')',
                            'raw_name'     => $name,
                            'marks_number' => $marks,
                            'quantity'     => $qty,
                            'unit'         => $unit,
                        ];
                    }
                }
            }
        }

        return $items;
    }

    /**
     * Synchronize CIQP record state across a checkpoint (supports both pre-movement CHECKPOINT scope and movement-attached rows).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function syncCheckpointCiqpState(
        SessionCheckpoint $checkpoint,
        array $attributes,
        ?string $preferredMovementId = null,
    ): \App\Models\CiqpRecord {
        $existingRecords = \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)->get();

        if ($existingRecords->isNotEmpty()) {
            \App\Models\CiqpRecord::where('session_checkpoint_id', $checkpoint->id)->update($attributes);

            if ($preferredMovementId !== null) {
                $matched = $existingRecords->firstWhere('movement_id', $preferredMovementId);
                if ($matched) {
                    return $matched->fresh();
                }
            }

            return $existingRecords->first()->fresh();
        }

        $movementId = $preferredMovementId ?? $checkpoint->movements()->orderBy('sequence')->value('id');

        return \App\Models\CiqpRecord::create(array_merge([
            'session_checkpoint_id' => $checkpoint->id,
            'movement_id'           => $movementId,
            'status'                => 'PENDING',
        ], $attributes));
    }

    /**
     * Assert that the checkpoint belongs to the given session.
     *
     * @throws BusinessException
     */
    private function assertCheckpointBelongsToSession(ShippingSession $session, SessionCheckpoint $checkpoint): void
    {
        if ($checkpoint->shipping_session_id !== $session->id) {
            throw new BusinessException('Checkpoint tidak terdaftar dalam sesi pengiriman ini.');
        }
    }

    /**
     * Find SessionCheckpoint by its checkpoint sequence number.
     */
    private function findCheckpointBySequence(ShippingSession $session, int $sequence): ?SessionCheckpoint
    {
        return SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', $sequence))
            ->first();
    }

    /**
     * Resolve default or provided MovementType for a stage sequence.
     */
    private function resolveMovementType(int $sequence, mixed $type): MovementType
    {
        if ($type instanceof MovementType) {
            return $type;
        }

        if (is_string($type) && $resolved = MovementType::tryFrom($type)) {
            return $resolved;
        }

        return ($sequence === 3)
            ? MovementType::HAULING
            : MovementType::TRANSFER;
    }
}

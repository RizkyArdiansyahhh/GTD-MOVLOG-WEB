<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MovementStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\SyncStatus;
use App\Exceptions\BusinessException;
use App\Models\Checkpoint;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use App\Enums\UserStatus;
use App\Services\Notifications\SessionNotificationDispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Session Checkpoint Service
 *
 * Manages the sequential checkpoint progression (Kapal -> Tongkang -> Pelabuhan -> Site)
 * using the standard ERD session_checkpoints & checkpoints tables.
 */
class SessionCheckpointService extends BaseService
{
    /**
     * Initialize session checkpoints for a newly created session.
     *
     * The first checkpoint starts as IN_PROGRESS (aktif) and gets assigned to the provided PIC.
     * Subsequent checkpoints start as PENDING.
     * Each checkpoint captures an immutable template_snapshot from the active master ReportTemplate.
     *
     * @param  array{pic_user_id?: string}|null  $initialAssignment
     */
    public function createCheckpointsForSession(
        ShippingSession $session,
        ?array $initialAssignment = null,
    ): void {
        DB::transaction(function () use ($session, $initialAssignment) {
            $now = Carbon::now();
            $checkpoints = Checkpoint::with(['reportTemplates.templateFields', 'reportTemplates.checkpoint'])->orderBy('sequence', 'asc')->get();

            $firstCheckpoint = null;

            foreach ($checkpoints as $index => $checkpoint) {
                $isFirst = ($index === 0);

                // Build immutable template snapshot from active master template
                $template = $checkpoint->reportTemplates->sortByDesc('created_at')->first();
                $snapshot = $template ? self::buildTemplateSnapshotForTemplate($template) : null;

                $sc = SessionCheckpoint::create([
                    'shipping_session_id' => $session->id,
                    'checkpoint_id'       => $checkpoint->id,
                    'pic_user_id'         => $isFirst && !empty($initialAssignment['pic_user_id']) ? $initialAssignment['pic_user_id'] : null,
                    'status'              => $isFirst ? SessionCheckpointStatus::IN_PROGRESS : SessionCheckpointStatus::PENDING,
                    'actual_start'        => $isFirst ? $now : null,
                    'sync_status'         => SyncStatus::SYNCED,
                    'template_snapshot'   => $snapshot,
                ]);

                if ($isFirst && !empty($initialAssignment['pic_user_id'])) {
                    \App\Models\SessionCheckpointPic::create([
                        'session_checkpoint_id' => $sc->id,
                        'user_id'               => $initialAssignment['pic_user_id'],
                        'responsibility_scope'  => 'ALL',
                        'is_primary'            => true,
                        'assigned_at'           => $now,
                    ]);
                }

                if ($isFirst) {
                    $firstCheckpoint = $checkpoint;
                }
            }

            if ($firstCheckpoint) {
                $session->update([
                    'current_checkpoint_id' => $firstCheckpoint->id,
                    'status'                => ShippingSessionStatus::IN_TRANSIT,
                ]);
            }
        });
    }

    /**
     * Build an immutable template snapshot array for a ReportTemplate.
     */
    public static function buildTemplateSnapshotForTemplate(\App\Models\ReportTemplate $template): array
    {
        $fields = $template->templateFields()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();
        $formFields = [];
        $photoSlots = [];

        $actionTitles = [
            'persiapan_kapal'     => 'Persiapan Kapal & Unit',
            'ciqp'                => 'CIQP Clearance',
            'perjalanan_pbm'      => 'Perjalanan PBM',
            'discharge_equipment' => 'Discharge Equipment',
            'kargo_mv'            => 'Kargo on Mother Vessel',
            'sandar_longside'     => 'Sandar Longside',
            'bongkar_mv'          => 'Bongkar MV ke Tongkang',
            'lashing'             => 'Pemeriksaan Lashing',
            'cast_off'            => 'Barge Cast Off',

            'persiapan_port'      => 'Persiapan Port',
            'jadwal_sandar'       => 'Jadwal Sandar Pelindo',
            'berthing'            => 'Berthing & Sandar',
            'discharge_port'      => 'Pembongkaran (Discharge Port)',
            'storage'             => 'Temporary Storage Area',

            'custom_inspection'   => 'Custom Inspection',
            'detail_kendaraan'    => 'Detail Kendaraan & Driver',
            'muat_barang'         => 'Muat Barang ke Truk',
            'truk_berangkat'      => 'Truk Berangkat',
            'surat_jalan'         => 'Dokumentasi & Surat Jalan',

            'penerimaan_site'     => 'Penerimaan Site & POD',
            'trigger_finance'     => 'Trigger Finance',

            'preparation'         => 'Persiapan & Peralatan',
            'operational'         => 'Data Operasional',
            'quantity'            => 'Kuantitas & Muatan',
            'documentation'       => 'Dokumentasi & Surat Jalan',
        ];

        $actionsMap = [];
        $sequence = (int) ($template->checkpoint?->sequence ?? 0);
        $sessionModeActions = config('packing_list.session_mode_actions', [])[$sequence] ?? [];

        foreach ($fields as $field) {
            $actionKey = !empty($field->action_key)
                ? $field->action_key
                : self::inferActionKey($field->field_key ?? $field->field_name);

            if (!isset($actionsMap[$actionKey])) {
                $actionsMap[$actionKey] = [
                    'key'           => $actionKey,
                    'action_key'    => $actionKey,
                    'title'         => $actionTitles[$actionKey] ?? ucwords(str_replace('_', ' ', $actionKey)),
                    'label'         => $actionTitles[$actionKey] ?? ucwords(str_replace('_', ' ', $actionKey)),
                    'scope'         => $field->scope ?? 'MOVEMENT',
                    'movement_type' => $field->movement_type,
                    'is_repeatable' => (bool) $field->is_repeatable,
                    'gate_rule'     => $field->gate_rule,
                    'sort_order'    => (int) $field->sort_order,
                    'fields'        => [],
                    'photo_slots'   => [],
                ];
            } elseif (!empty($field->gate_rule)) {
                $actionsMap[$actionKey]['gate_rule'] = $field->gate_rule;
            }

            $isReq = (bool) ($field->is_required ?? $field->required);
            $fieldData = [
                'id'             => $field->id,
                'field_key'      => $field->field_key ?? $field->field_name,
                'action_key'     => $actionKey,
                'scope'          => $field->scope ?? 'MOVEMENT',
                'movement_type'  => $field->movement_type,
                'label'          => $field->label ?? $field->field_name,
                'field_type'     => $field->field_type,
                'input_type'     => $field->input_type ?? $field->field_type,
                'required'       => $isReq,
                'is_required'    => $isReq,
                'allow_multiple' => (bool) $field->allow_multiple,
                'is_repeatable'  => (bool) $field->is_repeatable,
                'options'        => $field->options,
                'options_source' => $field->options_source,
                'options_json'   => $field->options_json ?? $field->options,
                'gate_rule'      => $field->gate_rule,
                'sort_order'     => (int) $field->sort_order,
            ];

            if ($field->input_type === 'photo_multi' || $field->field_type === 'photo') {
                $fieldData['min_photos'] = $isReq ? 1 : 0;
                $fieldData['max_photos'] = $field->allow_multiple ? null : 1;
                $photoSlots[] = $fieldData;
                $actionsMap[$actionKey]['photo_slots'][] = $fieldData;
            } else {
                $formFields[] = $fieldData;
                $actionsMap[$actionKey]['fields'][] = $fieldData;
            }
        }

        // Inject configured session-mode actions (e.g. bongkar_mv / discharge_port => discharge_sessions)
        foreach ($sessionModeActions as $actionKey => $cfg) {
            $title = (string) ($cfg['title'] ?? $actionTitles[$actionKey] ?? ucwords(str_replace('_', ' ', $actionKey)));
            $actionsMap[$actionKey] = [
                'key'           => $actionKey,
                'action_key'    => $actionKey,
                'title'         => $title,
                'label'         => $title,
                'scope'         => (string) ($cfg['scope'] ?? 'MOVEMENT'),
                'movement_type' => $cfg['movement_type'] ?? 'TONGKANG',
                'is_repeatable' => (bool) ($cfg['is_repeatable'] ?? true),
                'gate_rule'     => $cfg['gate_rule'] ?? null,
                'mode'          => (string) ($cfg['mode'] ?? 'discharge_sessions'),
                'sort_order'    => (int) ($cfg['sort_order'] ?? 99),
                'fields'        => [],
                'photo_slots'   => [],
            ];
        }

        // Keep actions that have active fields/photo_slots OR an explicit session mode
        $activeActions = array_values(array_filter(
            $actionsMap,
            fn ($a) => !empty($a['fields']) || !empty($a['photo_slots']) || !empty($a['mode'])
        ));
        usort($activeActions, fn ($a, $b) => ($a['sort_order'] ?? 999) <=> ($b['sort_order'] ?? 999));

        return [
            'template_id'   => $template->id,
            'template_name' => $template->name,
            'version'       => 3,
            'actions'       => $activeActions,
            'fields'        => array_values($formFields),
            'photo_slots'   => array_values($photoSlots),
        ];
    }

    /**
     * Helper to infer action_key based on field key naming heuristics.
     */
    public static function inferActionKey(string $key): string
    {
        $k = strtolower($key);
        if (str_contains($k, 'prep') || str_contains($k, 'equipment')) {
            return 'preparation';
        }
        if (str_contains($k, 'ciqp')) {
            return 'ciqp';
        }
        if (str_contains($k, 'pbm') || str_contains($k, 'anchorage')) {
            return 'pbm_movement';
        }
        if (str_contains($k, 'berth') || str_contains($k, 'sandar')) {
            return 'berthing';
        }
        if (str_contains($k, 'discharge') || str_contains($k, 'bongkar')) {
            return 'discharge';
        }
        if (str_contains($k, 'lashing')) {
            return 'lashing';
        }
        if (str_contains($k, 'cast_off') || str_contains($k, 'closing')) {
            return 'cast_off';
        }
        if (str_contains($k, 'truck') || str_contains($k, 'truk') || str_contains($k, 'driver') || str_contains($k, 'supir') || str_contains($k, 'polisi') || str_contains($k, 'stnk') || str_contains($k, 'sim')) {
            return 'vehicle';
        }
        if (str_contains($k, 'qty') || str_contains($k, 'quantity') || str_contains($k, 'tonase') || str_contains($k, 'cargo') || str_contains($k, 'barang') || str_contains($k, 'packing')) {
            return 'cargo';
        }
        if (str_contains($k, 'surat_jalan') || str_contains($k, 'pod') || str_contains($k, 'site') || str_contains($k, 'penerima')) {
            return 'site_delivery';
        }
        if (str_contains($k, 'berkas') || str_contains($k, 'doc')) {
            return 'documentation';
        }
        return 'operational';
    }

    /**
     * Assign PIC to a session checkpoint.
     *
     * @throws BusinessException
     */
    public function assignCheckpoint(
        SessionCheckpoint $sessionCheckpoint,
        string $picUserId,
        string $scope = 'ALL',
        bool $isPrimary = true,
    ): void {
        $newlyAssigned = false;

        DB::transaction(function () use ($sessionCheckpoint, $picUserId, $scope, $isPrimary, &$newlyAssigned) {
            $lockedCheckpoint = SessionCheckpoint::where('id', $sessionCheckpoint->id)
                ->lockForUpdate()
                ->firstOrFail();

            $user = User::find($picUserId);
            $isActive = $user && ($user->status === UserStatus::Active || (is_string($user->status) && $user->status === 'active'));
            if (!$isActive) {
                throw new BusinessException('Petugas PIC tidak ditemukan atau akun sedang tidak aktif.');
            }

            if ($lockedCheckpoint->status === SessionCheckpointStatus::COMPLETED) {
                throw new BusinessException(
                    'Tahap yang sudah selesai tidak dapat diubah petugas PIC-nya.'
                );
            }

            $alreadyAssigned = $lockedCheckpoint->pic_user_id === $picUserId
                || SessionCheckpointPic::where('session_checkpoint_id', $lockedCheckpoint->id)
                    ->where('user_id', $picUserId)
                    ->exists();

            if ($isPrimary) {
                // Unset previous primary flags on this checkpoint to preserve single primary invariant
                SessionCheckpointPic::where('session_checkpoint_id', $lockedCheckpoint->id)
                    ->where('user_id', '!=', $picUserId)
                    ->update(['is_primary' => false]);

                $lockedCheckpoint->update([
                    'pic_user_id' => $picUserId,
                ]);
            } elseif (empty($lockedCheckpoint->pic_user_id)) {
                $lockedCheckpoint->update([
                    'pic_user_id' => $picUserId,
                ]);
            }

            SessionCheckpointPic::updateOrCreate(
                [
                    'session_checkpoint_id' => $lockedCheckpoint->id,
                    'user_id'               => $picUserId,
                ],
                [
                    'responsibility_scope'  => $scope,
                    'is_primary'            => $isPrimary,
                    'assigned_at'           => Carbon::now(),
                ]
            );

            $newlyAssigned = !$alreadyAssigned;
        });

        if ($newlyAssigned && config('notifications.pipeline', 'legacy') === 'legacy') {
            $assignee = User::query()->find($picUserId);
            if ($assignee instanceof User) {
                $sessionCheckpoint->loadMissing(['checkpoint', 'shippingSession']);
                app(InternalNotificationService::class)->notifyStageAssigned($sessionCheckpoint, $assignee);
            }
        }
    }


    /**
     * Complete the active checkpoint and auto-activate the next checkpoint in sequence.
     *
     * @throws BusinessException
     */
    public function completeCheckpoint(
        SessionCheckpoint $sessionCheckpoint,
        ?\App\Models\User $actor = null,
        bool $forceComplete = false,
        ?string $forceReason = null,
    ): void {
        $completedResult = null;

        DB::transaction(function () use ($sessionCheckpoint, $actor, $forceComplete, $forceReason, &$completedResult) {
            $lockedCheckpoint = SessionCheckpoint::where('id', $sessionCheckpoint->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedCheckpoint->status !== SessionCheckpointStatus::IN_PROGRESS) {
                throw new BusinessException(
                    'Hanya checkpoint dengan status aktif yang bisa diselesaikan.'
                );
            }

            if (empty($lockedCheckpoint->pic_user_id)) {
                throw new BusinessException(
                    'Checkpoint harus memiliki PIC sebelum diselesaikan.'
                );
            }

            $session = $lockedCheckpoint->shippingSession;
            $currentSeq = $lockedCheckpoint->checkpoint->sequence;

            // Verify prior checkpoints are completed
            $incompletePrior = SessionCheckpoint::where('shipping_session_id', $session->id)
                ->whereHas('checkpoint', function ($query) use ($currentSeq) {
                    $query->where('sequence', '<', $currentSeq);
                })
                ->where('status', '!=', SessionCheckpointStatus::COMPLETED->value)
                ->exists();

            if ($incompletePrior) {
                throw new BusinessException(
                    'Tidak bisa menyelesaikan checkpoint ini — checkpoint sebelumnya belum selesai.'
                );
            }

            $movementService = app(MovementService::class);

            // 1. Validasi Armada Fisik (Movements)
            $movements = $movementService->resolveMovementsForCheckpoint($session, $lockedCheckpoint);

            if ($movements->isEmpty()) {
                throw new BusinessException(
                    'Tidak bisa menyelesaikan tahap ini karena belum ada armada fisik yang terdaftar.'
                );
            }

            $activeMovements = $movements->filter(fn ($m) => $m->status !== MovementStatus::CANCELLED);
            if ($activeMovements->isEmpty()) {
                throw new BusinessException(
                    'Tidak bisa menyelesaikan tahap ini karena seluruh armada fisik berstatus CANCELLED. Minimal harus ada 1 armada aktif yang selesai.'
                );
            }

            // 2. Validasi Laporan Umum (Scope CHECKPOINT)
            $generalReport = \App\Models\Report::where('session_checkpoint_id', $lockedCheckpoint->id)
                ->whereNull('movement_id')
                ->first();

            $hasRequiredCheckpointFields = collect($lockedCheckpoint->template_snapshot['fields'] ?? [])
                ->concat($lockedCheckpoint->template_snapshot['photo_slots'] ?? [])
                ->contains(fn($item) => ($item['scope'] ?? 'MOVEMENT') === 'CHECKPOINT' && !empty($item['required']));

            if ($hasRequiredCheckpointFields) {
                if (!$generalReport || !$movementService->evaluateGeneralReportCompleteness($lockedCheckpoint, $generalReport)) {
                    throw new BusinessException(
                        'Laporan umum (tingkat checkpoint) belum selesai. Harap lengkapi seluruh field dan foto wajib sebelum menyelesaikan tahap ini.',
                        422,
                        'GENERAL_REPORT_NOT_COMPLETED'
                    );
                }
            }

            // 3. Validasi Gate ciqp_cleared jika ada
            $hasCiqpGate = collect($lockedCheckpoint->template_snapshot['actions'] ?? [])
                ->contains(fn($a) => ($a['gate_rule'] ?? null) === 'ciqp_cleared');

            if ($hasCiqpGate) {
                $ciqpCleared = \App\Models\CiqpRecord::where('session_checkpoint_id', $lockedCheckpoint->id)
                    ->where('status', 'CLEARED')
                    ->exists();
                if (!$ciqpCleared) {
                    throw new BusinessException(
                        'Tahap ini membutuhkan CIQP Clearance dengan status CLEARED sebelum dapat diselesaikan.',
                        422,
                        'CIQP_NOT_CLEARED'
                    );
                }
            }

            // 4. Validasi Lashing (Step 1 & Step 3) — dievaluasi sebelum status generic report agar error_code spesifik
            if ($currentSeq === 1 || $currentSeq === 3) {
                foreach ($activeMovements as $mov) {
                    $lashing = \App\Models\Lashing::where('movement_id', $mov->id)
                        ->where('checkpoint_sequence', $currentSeq)
                        ->first();
                    if ($lashing && !in_array($lashing->status, ['DONE', 'COMPLETED'], true)) {
                        throw new BusinessException(
                            "Pemeriksaan lashing untuk armada '{$mov->movement_name}' belum selesai (status: {$lashing->status}). Status harus DONE.",
                            422,
                            'LASHING_NOT_DONE'
                        );
                    }
                }
            }

            // 5. Validasi Bongkar / Discharge (Step 1 bongkar_mv & Step 2 discharge_port)
            if ($currentSeq === 1 || $currentSeq === 2) {
                foreach ($activeMovements as $mov) {
                    $movReport = \App\Models\Report::where('session_checkpoint_id', $lockedCheckpoint->id)
                        ->where('movement_id', $mov->id)
                        ->with('reportValues')
                        ->first();

                    if ($movReport && $mov->movement_type === \App\Enums\MovementType::TRANSFER) {
                        $bongkarStatus = app(\App\Services\DischargeSessionService::class)->deriveBongkarStatus($movReport, $currentSeq);
                        if ($bongkarStatus !== 'FINISHED') {
                            throw new BusinessException(
                                "Status operasional bongkar untuk armada '{$mov->movement_name}' belum selesai ({$bongkarStatus}). Status harus FINISHED.",
                                422,
                                'DISCHARGE_NOT_FINISHED'
                            );
                        }
                    }
                }
            }

            // 6. Validasi Laporan Tiap Armada Aktif Harus COMPLETED
            foreach ($activeMovements as $mov) {
                $report = \App\Models\Report::where('session_checkpoint_id', $lockedCheckpoint->id)
                    ->where('movement_id', $mov->id)
                    ->first();

                if (!$report || $report->status !== \App\Enums\ReportStatus::COMPLETED) {
                    throw new BusinessException(
                        "Armada '{$mov->movement_name}' belum menyelesaikan seluruh laporan/foto pada tahap ini."
                    );
                }
            }

            // 7. Validasi Kelengkapan Packing List (opsional via config packing_list.completion_gate_enabled, default false)
            $gateEnabled = (bool) config('packing_list.completion_gate_enabled', false);
            $trimmedForceReason = $forceReason !== null ? trim($forceReason) : '';

            if ($forceComplete) {
                $canForce = $actor !== null && (
                    $actor->hasRole('super-admin')
                    || $actor->hasRole('supervisor')
                );
                if (!$canForce) {
                    throw new BusinessException(
                        'Hanya super-admin atau supervisor yang dapat menutup tahap secara manual dengan alasan.',
                        403,
                        'FORBIDDEN_FORCE_COMPLETE'
                    );
                }
                if ($trimmedForceReason === '') {
                    throw new BusinessException(
                        'Alasan wajib diisi untuk menutup tahap secara manual.',
                        422,
                        'FORCE_COMPLETE_REASON_REQUIRED'
                    );
                }
            }

            if ($gateEnabled && !$forceComplete) {
                $hasActivePackingList = \App\Models\PackingListItem::where('shipping_session_id', $session->id)
                    ->where('is_active', true)
                    ->exists();

                if ($hasActivePackingList) {
                    $plProgress = app(\App\Services\PackingListProgressService::class)
                        ->getCheckpointProgress($session, $lockedCheckpoint);

                    $tolerance = (float) config('packing_list.quantity_tolerance_percent', 0.5);
                    $minPct = max(0.0, 100.0 - $tolerance);

                    $incompleteItems = collect($plProgress['items'] ?? [])
                        ->filter(fn (array $item) => !empty($item['is_active']))
                        ->filter(fn (array $item) => ((float) ($item['percentage'] ?? 0)) < $minPct && empty($item['is_within_tolerance']))
                        ->values();

                    if ($incompleteItems->isNotEmpty()) {
                        $first = $incompleteItems->first();
                        throw new BusinessException(
                            sprintf(
                                'Tidak bisa menyelesaikan tahap ini karena Packing List belum memenuhi batas toleransi (%s: %s dari %s %s).',
                                $first['item_name'] ?? 'Item',
                                $first['done_quantity'] ?? 0,
                                $first['total_quantity'] ?? 0,
                                $first['unit'] ?? ''
                            ),
                            422,
                            'PACKING_LIST_INCOMPLETE'
                        );
                    }
                }
            }

            $now = Carbon::now();

            $lockedCheckpoint->update([
                'status'        => SessionCheckpointStatus::COMPLETED,
                'actual_finish' => $now,
            ]);

            if ($forceComplete) {
                activity('checkpoint')
                    ->performedOn($lockedCheckpoint)
                    ->causedBy($actor)
                    ->event('force_completed')
                    ->withProperties([
                        'shipping_session_id' => (string) $session->id,
                        'checkpoint_sequence' => $currentSeq,
                        'force_reason'        => $trimmedForceReason,
                    ])
                    ->log("Tahap {$currentSeq} ditutup secara manual dengan alasan: {$trimmedForceReason}");
            }

            // Find next checkpoint
            $nextSessionCheckpoint = SessionCheckpoint::where('shipping_session_id', $session->id)
                ->whereHas('checkpoint', function ($query) use ($currentSeq) {
                    $query->where('sequence', '>', $currentSeq);
                })
                ->with('checkpoint')
                ->get()
                ->sortBy(fn ($sc) => $sc->checkpoint->sequence)
                ->first();

            if ($nextSessionCheckpoint) {
                $nextSessionCheckpoint->update([
                    'status'       => SessionCheckpointStatus::IN_PROGRESS,
                    'actual_start' => $now,
                ]);

                $session->update([
                    'current_checkpoint_id' => $nextSessionCheckpoint->checkpoint_id,
                ]);

                app(SessionNotificationDispatcher::class)->dispatchUpdated(
                    $session->fresh(),
                    $lockedCheckpoint->fresh(),
                    $nextSessionCheckpoint->fresh(),
                    auth()->id() !== null ? (string) auth()->id() : null,
                );
            } else {
                // All checkpoints finished
                $session->update([
                    'status' => ShippingSessionStatus::DELIVERED,
                ]);

                // Idempotently trigger Finance settlement report
                try {
                    $this->triggerFinanceSettlement(
                        $session,
                        (string) ($lockedCheckpoint->pic_user_id ?? $session->created_by),
                        'Otomatis dipicu saat penyelesaian Step 4 (Site)'
                    );
                } catch (\Throwable $e) {
                    // Log or preserve exception without blocking delivery if already processed
                }

                app(SessionNotificationDispatcher::class)->dispatchCompleted(
                    $session->fresh(),
                    $lockedCheckpoint->fresh(),
                    auth()->id() !== null ? (string) auth()->id() : null,
                );
            }

            $completedResult = [
                'session' => $session,
                'completed' => $lockedCheckpoint,
                'next' => $nextSessionCheckpoint,
            ];
        });

        if (is_array($completedResult) && config('notifications.pipeline', 'legacy') === 'legacy') {
            $completedResult['completed']->loadMissing(['checkpoint', 'shippingSession']);
            app(InternalNotificationService::class)->notifyStageCompleted(
                $completedResult['session'],
                $completedResult['completed'],
                $completedResult['next'],
            );
        }
    }

    /**
     * Trigger Finance settlement report idempotently for a completed shipping session.
     *
     * @return array{status: string, triggered_at: string, message: string}
     *
     * @throws BusinessException
     */
    public function triggerFinanceSettlement(
        ShippingSession $session,
        string $userId,
        ?string $notes = null
    ): array {
        return DB::transaction(function () use ($session, $userId, $notes) {
            $lockedSession = ShippingSession::where('id', $session->id)->lockForUpdate()->firstOrFail();

            // 1. Idempotency guard: return existing timestamp if already triggered
            if ($lockedSession->finance_triggered_at !== null) {
                return [
                    'status'       => 'ALREADY_TRIGGERED',
                    'triggered_at' => $lockedSession->finance_triggered_at->toISOString(),
                    'message'      => 'Laporan finance sudah pernah dipicu sebelumnya.',
                ];
            }

            // 2. Validate Step 4 checkpoint
            $step4 = SessionCheckpoint::where('shipping_session_id', $lockedSession->id)
                ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 4))
                ->first();

            if (!$step4) {
                throw new BusinessException('Tahap Site (Step 4) tidak ditemukan pada sesi pengiriman ini.', 422);
            }

            $movementService = app(MovementService::class);
            $movements = $movementService->resolveMovementsForCheckpoint($lockedSession, $step4);

            if ($movements->isEmpty()) {
                throw new BusinessException('Trigger Finance ditolak: belum ada armada terdaftar pada tahap Site.', 422);
            }

            foreach ($movements as $mov) {
                $report = \App\Models\Report::where('session_checkpoint_id', $step4->id)
                    ->where('movement_id', $mov->id)
                    ->with(['photos', 'reportValues'])
                    ->first();

                if (!$report) {
                    throw new BusinessException("Trigger Finance ditolak: armada '{$mov->movement_name}' belum memiliki laporan Site.", 422);
                }

                $hasPod = $report->photos->contains(function ($p) {
                    $slotKey = strtolower((string) ($p->field_key ?? $p->templateField?->field_key ?? ''));
                    return str_contains($slotKey, 'pod') || str_contains($slotKey, 'surat_jalan');
                });

                if (!$hasPod) {
                    throw new BusinessException('Trigger Finance ditolak: foto surat jalan bertanda tangan penerima / POD belum tersedia.', 422);
                }

                $hasRecipient = $report->reportValues->contains(function ($rv) {
                    $k = strtolower((string) ($rv->field_key ?? ''));
                    return (str_contains($k, 'penerima') || $k === 'nama_penerima') && !empty($rv->value);
                });

                if (!$hasRecipient) {
                    throw new BusinessException('Trigger Finance ditolak: nama penerima barang di lokasi site belum terisi.', 422);
                }
            }

            $now = Carbon::now()->startOfSecond();
            $lockedSession->update([
                'finance_triggered_at' => $now,
                'finance_triggered_by' => $userId,
                'finance_notes'        => $notes ?? 'Pemicu penyelesaian finance.',
            ]);

            return [
                'status'       => 'TRIGGERED',
                'triggered_at' => $lockedSession->fresh()->finance_triggered_at?->toISOString() ?? $now->toISOString(),
                'message'      => 'Laporan finance berhasil dipicu.',
            ];
        });
    }
}

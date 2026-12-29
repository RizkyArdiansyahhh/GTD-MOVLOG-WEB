<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Exceptions\BusinessException;
use App\Exceptions\VersionConflictException;
use App\Models\DischargeSession;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\ReportTemplate;
use App\Models\ReportValue;
use App\Models\SessionCheckpoint;
use App\Models\SessionUnit;
use App\Models\ShippingSession;
use App\Models\TemplateField;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DischargeSessionService
{
    public function __construct(
        private readonly PackingListProgressService $packingListProgressService,
    ) {}

    /**
     * Derive operational bongkar status from discharge_sessions (or legacy report values).
     *
     * Returns one of: NOT_STARTED, IN_PROGRESS, FINISHED.
     */
    public function deriveBongkarStatus(Report $report, int $sequence): string
    {
        $targetKey = $sequence === 2 ? 'status_discharge' : 'status_bongkar';
        $report->loadMissing('reportValues');

        $activeSessions = DischargeSession::where('report_id', $report->id)
            ->whereNull('voided_at')
            ->get(['id', 'status']);

        $statusVal = strtoupper(trim((string) ($report->reportValues->firstWhere('field_key', $targetKey)?->value ?? '')));

        if ($activeSessions->isNotEmpty()) {
            $hasOpen = $activeSessions->contains(fn ($s) => $s->status === DischargeSession::STATUS_OPEN);
            $hasClosed = $activeSessions->contains(fn ($s) => $s->status === DischargeSession::STATUS_CLOSED);

            if ($hasClosed && !$hasOpen) {
                if ($statusVal === 'FINISHED') {
                    return 'FINISHED';
                }

                // If not explicitly reopened to IN_PROGRESS, treat as FINISHED when
                // the checkpoint's active Packing List is already 100% fulfilled.
                if ($statusVal !== 'IN_PROGRESS') {
                    $report->loadMissing('sessionCheckpoint.shippingSession');
                    $sc = $report->sessionCheckpoint;
                    $ss = $sc?->shippingSession;
                    if ($sc && $ss && $this->isCheckpointPackingListFulfilled($ss, $sc)) {
                        return 'FINISHED';
                    }
                }
            }

            return 'IN_PROGRESS';
        }

        // Legacy reports without discharge_sessions
        if ($statusVal === 'FINISHED' || $report->status === ReportStatus::COMPLETED) {
            return 'FINISHED';
        }

        $hasLegacyLogs = QuantityLog::where('report_id', $report->id)
            ->whereNull('voided_at')
            ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
            ->exists();

        if ($hasLegacyLogs || (float) $report->moved_quantity > 0 || in_array($statusVal, ['START', 'IN_PROGRESS'], true)) {
            return 'IN_PROGRESS';
        }

        return 'NOT_STARTED';
    }

    /**
     * List all discharge sessions (including voided) plus legacy unlinked logs & photos.
     *
     * @return array<string, mixed>
     */
    public function listSessions(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
    ): array {
        $validMovement = $this->resolveTongkangMovement($session, $checkpoint, $movement);
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);

        $report = Report::where('session_checkpoint_id', $checkpoint->id)
            ->where('movement_id', $validMovement->id)
            ->first();

        if (!$report) {
            return [
                'bongkar_status'     => 'NOT_STARTED',
                'can_finish_bongkar' => false,
                'can_reopen_bongkar' => false,
                'total_quantity'     => 0.0,
                'sessions'           => [],
                'legacy_notes'       => null,
            ];
        }

        $sessions = DischargeSession::where('report_id', $report->id)
            ->with([
                'quantityLogs.packingListItem',
                'quantityLogs.reporter:id,name',
                'quantityLogs.voidedBy:id,name',
                'photos',
                'openedByUser:id,name',
                'closedByUser:id,name',
                'updatedByUser:id,name',
                'voidedByUser:id,name',
                'reopenedByUser:id,name',
            ])
            ->orderBy('session_number')
            ->get();

        $legacyLogs = QuantityLog::where('report_id', $report->id)
            ->whereNull('discharge_session_id')
            ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
            ->with(['packingListItem', 'reporter:id,name', 'voidedBy:id,name'])
            ->orderBy('reported_at')
            ->get();

        $legacyPhotos = ReportPhoto::where('report_id', $report->id)
            ->whereNull('discharge_session_id')
            ->whereIn('field_key', ['foto_progress_bongkar', 'foto_discharge_port', 'foto_discharge_equipment'])
            ->orderBy('created_at')
            ->get();

        $bongkarStatus = $this->deriveBongkarStatus($report, $sequence);
        $activeSessions = $sessions->whereNull('voided_at');
        $hasOpen = $activeSessions->contains(fn ($s) => $s->status === DischargeSession::STATUS_OPEN);
        $hasClosed = $activeSessions->contains(fn ($s) => $s->status === DischargeSession::STATUS_CLOSED);

        $totalQuantity = (float) QuantityLog::where('report_id', $report->id)
            ->whereNull('voided_at')
            ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
            ->sum('quantity');

        $legacyNotes = null;
        if ($legacyLogs->isNotEmpty() || $legacyPhotos->isNotEmpty()) {
            $legacyNotes = [
                'label'          => 'Catatan Sebelumnya (Legacy)',
                'total_quantity' => round((float) $legacyLogs->whereNull('voided_at')->sum('quantity'), 3),
                'items'          => $legacyLogs->map(fn (QuantityLog $log) => $this->formatLog($log))->values()->all(),
                'photos'         => $legacyPhotos->map(fn (ReportPhoto $p) => $this->formatPhoto($p))->values()->all(),
            ];
        }

        return [
            'bongkar_status'     => $bongkarStatus,
            'can_finish_bongkar' => $bongkarStatus !== 'FINISHED' && $hasClosed && !$hasOpen && $report->status !== ReportStatus::COMPLETED,
            'can_reopen_bongkar' => $bongkarStatus === 'FINISHED',
            'total_quantity'     => round($totalQuantity, 3),
            'sessions'           => $sessions->map(fn (DischargeSession $ds) => $this->formatSession($ds))->values()->all(),
            'legacy_notes'       => $legacyNotes,
        ];
    }

    /**
     * Create a new OPEN discharge session (auto-creating Report in DRAFT if missing without touching report.version).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{session: array<string, mixed>, warnings: array<int, array<string, mixed>>, bongkar_status: string}
     *
     * @throws BusinessException
     */
    public function createSession(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $userId,
        array $items = [],
        ?string $notes = null,
        ?\DateTimeInterface $startedAt = null,
        ?string $clientEventId = null,
    ): array {
        $validMovement = $this->resolveTongkangMovement($session, $checkpoint, $movement);
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);
        $actionKey = $sequence === 2 ? 'discharge_port' : 'bongkar_mv';

        $effectiveEventId = ($clientEventId && trim($clientEventId) !== '')
            ? trim($clientEventId)
            : 'ds:' . (string) $validMovement->id . ':' . (string) Str::ulid();

        $existing = DischargeSession::where('client_event_id', $effectiveEventId)
            ->with(['quantityLogs.packingListItem', 'photos', 'openedByUser:id,name', 'closedByUser:id,name', 'updatedByUser:id,name'])
            ->first();

        if ($existing) {
            $existingReport = Report::find($existing->report_id);
            return [
                'session'        => $this->formatSession($existing),
                'warnings'       => [],
                'bongkar_status' => $existingReport ? $this->deriveBongkarStatus($existingReport, $sequence) : 'IN_PROGRESS',
            ];
        }

        return DB::transaction(function () use (
            $session,
            $checkpoint,
            $validMovement,
            $sequence,
            $actionKey,
            $userId,
            $items,
            $notes,
            $startedAt,
            $effectiveEventId,
        ) {
            $report = $this->getOrCreateReportWithoutVersionBump($session, $checkpoint, $validMovement, $userId);
            $lockedReport = Report::where('id', $report->id)->lockForUpdate()->firstOrFail();

            if ($lockedReport->status === ReportStatus::COMPLETED) {
                throw new BusinessException('Laporan armada yang sudah berstatus COMPLETED tidak dapat ditambah sesi baru.', 422, 'REPORT_ALREADY_COMPLETED');
            }

            // Prevent creating duplicate empty OPEN sessions when user taps "Buka Sesi Bongkar Baru"
            if (empty($items)) {
                $existingEmptyOpen = DischargeSession::where('report_id', $lockedReport->id)
                    ->whereNull('voided_at')
                    ->where('status', DischargeSession::STATUS_OPEN)
                    ->whereDoesntHave('quantityLogs', fn ($q) => $q->whereNull('voided_at'))
                    ->whereDoesntHave('photos')
                    ->exists();

                if ($existingEmptyOpen) {
                    throw new BusinessException(
                        'Masih ada sesi kosong yang sedang berjalan. Lengkapi atau batalkan sesi tersebut terlebih dulu.',
                        422,
                        'EMPTY_OPEN_SESSION_EXISTS'
                    );
                }
            }

            $maxNumber = (int) DischargeSession::where('report_id', $lockedReport->id)->max('session_number');
            $nextNumber = $maxNumber + 1;

            $ds = DischargeSession::create([
                'shipping_session_id'   => $session->id,
                'session_checkpoint_id' => $checkpoint->id,
                'movement_id'           => $validMovement->id,
                'report_id'             => $lockedReport->id,
                'action_key'            => $actionKey,
                'session_number'        => $nextNumber,
                'status'                => DischargeSession::STATUS_OPEN,
                'source'                => DischargeSession::SOURCE_SESSION_API,
                'version'               => 1,
                'started_at'            => $startedAt ?? Carbon::now(),
                'notes'                 => $notes,
                'client_event_id'       => $effectiveEventId,
                'opened_by'             => $userId,
                'updated_by'            => $userId,
            ]);

            $warnings = [];
            if (!empty($items)) {
                $warnings = $this->insertSessionItems(
                    $session,
                    $checkpoint,
                    $validMovement,
                    $lockedReport,
                    $ds,
                    $items,
                    $actionKey,
                    $userId,
                );
            }

            $this->syncMovedQuantityOnly($lockedReport);

            // Re-open bongkar status to IN_PROGRESS if previously marked FINISHED via legacy value
            $targetKey = $sequence === 2 ? 'status_discharge' : 'status_bongkar';
            $statusVal = $lockedReport->reportValues()->where('field_key', $targetKey)->first();
            if ($statusVal && strtoupper(trim((string) $statusVal->value)) === 'FINISHED') {
                $statusVal->update(['value' => 'IN_PROGRESS']);
            }

            $ds->load(['quantityLogs.packingListItem', 'quantityLogs.reporter:id,name', 'photos', 'openedByUser:id,name', 'updatedByUser:id,name']);

            return [
                'session'        => $this->formatSession($ds),
                'warnings'       => $warnings,
                'bongkar_status' => $this->deriveBongkarStatus($lockedReport->fresh(), $sequence),
            ];
        });
    }

    /**
     * Add, replace (immutable void + new log with replaced_by_log_id), or remove items in an OPEN session.
     *
     * @param  array<int, array<string, mixed>>  $addItems
     * @param  array<int, array<string, mixed>>  $replaceItems
     * @param  array<int, string>                $removeLogIds
     * @return array{session: array<string, mixed>, warnings: array<int, array<string, mixed>>, bongkar_status: string}
     */
    public function updateSessionItems(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $sessionId,
        int $baseVersion,
        string $userId,
        array $addItems = [],
        array $replaceItems = [],
        array $removeLogIds = [],
        ?string $notes = null,
    ): array {
        $validMovement = $this->resolveTongkangMovement($session, $checkpoint, $movement);
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);
        $actionKey = $sequence === 2 ? 'discharge_port' : 'bongkar_mv';

        return DB::transaction(function () use (
            $session,
            $checkpoint,
            $validMovement,
            $sequence,
            $actionKey,
            $sessionId,
            $baseVersion,
            $userId,
            $addItems,
            $replaceItems,
            $removeLogIds,
            $notes,
        ) {
            $ds = DischargeSession::where('id', $sessionId)
                ->where('movement_id', $validMovement->id)
                ->where('session_checkpoint_id', $checkpoint->id)
                ->lockForUpdate()
                ->first();

            if (!$ds) {
                throw new BusinessException('Sesi bongkar tidak ditemukan.', 404);
            }

            if ((int) $ds->version !== $baseVersion) {
                throw new VersionConflictException(
                    "Versi sesi bongkar tidak sesuai (Versi lokal: {$baseVersion}, Versi server: {$ds->version}).",
                    (int) $ds->version
                );
            }

            if ($ds->voided_at !== null) {
                throw new BusinessException('Sesi bongkar yang sudah dibatalkan tidak dapat diubah.', 422, 'DISCHARGE_SESSION_VOIDED');
            }

            if ($ds->status !== DischargeSession::STATUS_OPEN) {
                throw new BusinessException('Hanya sesi bongkar berstatus OPEN yang dapat diubah.', 422, 'DISCHARGE_SESSION_CLOSED');
            }

            $lockedReport = Report::where('id', $ds->report_id)->lockForUpdate()->firstOrFail();
            if ($lockedReport->status === ReportStatus::COMPLETED) {
                throw new BusinessException('Laporan armada sudah berstatus COMPLETED.', 422, 'REPORT_ALREADY_COMPLETED');
            }

            $warnings = [];

            // 1. Replace existing items (immutable void old row + create new row + link replaced_by_log_id)
            foreach ($replaceItems as $rep) {
                $oldLogId = (string) ($rep['log_id'] ?? '');
                $oldLog = QuantityLog::where('id', $oldLogId)
                    ->where('discharge_session_id', $ds->id)
                    ->whereNull('voided_at')
                    ->lockForUpdate()
                    ->first();

                if (!$oldLog) {
                    throw new BusinessException("Item log '{$oldLogId}' tidak ditemukan atau sudah di-void pada sesi ini.", 404);
                }

                $newItemArray = [
                    'packing_list_item_id' => array_key_exists('packing_list_item_id', $rep)
                        ? $rep['packing_list_item_id']
                        : $oldLog->packing_list_item_id,
                    'quantity' => $rep['quantity'] ?? $oldLog->quantity,
                    'unit'     => $rep['unit'] ?? $oldLog->unit,
                    'notes'    => $rep['notes'] ?? $oldLog->notes,
                ];

                // Void old log before inserting replacement so cumulative COUNT validation
                // does not double-count the old log within this transaction.
                $oldLog->update([
                    'voided_at'   => Carbon::now(),
                    'voided_by'   => $userId,
                    'void_reason' => 'diubah',
                ]);

                $inserted = $this->insertSessionItems(
                    $session,
                    $checkpoint,
                    $validMovement,
                    $lockedReport,
                    $ds,
                    [$newItemArray],
                    $actionKey,
                    $userId,
                    returnLogs: true,
                );
                $warnings = array_merge($warnings, $inserted['warnings']);
                $newLog = $inserted['logs'][0];

                $oldLog->update([
                    'replaced_by_log_id' => $newLog->id,
                ]);
            }

            // 2. Remove (void) specific item logs
            foreach ($removeLogIds as $remId) {
                $remLog = QuantityLog::where('id', (string) $remId)
                    ->where('discharge_session_id', $ds->id)
                    ->whereNull('voided_at')
                    ->lockForUpdate()
                    ->first();
                if ($remLog) {
                    $remLog->update([
                        'voided_at'   => Carbon::now(),
                        'voided_by'   => $userId,
                        'void_reason' => 'dihapus dari sesi',
                    ]);
                }
            }

            // 3. Add new items
            if (!empty($addItems)) {
                $addWarnings = $this->insertSessionItems(
                    $session,
                    $checkpoint,
                    $validMovement,
                    $lockedReport,
                    $ds,
                    $addItems,
                    $actionKey,
                    $userId,
                );
                $warnings = array_merge($warnings, $addWarnings);
            }

            $updatePayload = [
                'version'    => (int) $ds->version + 1,
                'updated_by' => $userId,
            ];
            if ($notes !== null) {
                $updatePayload['notes'] = $notes;
            }
            $ds->update($updatePayload);

            $this->syncMovedQuantityOnly($lockedReport);

            $ds->load([
                'quantityLogs.packingListItem',
                'quantityLogs.reporter:id,name',
                'quantityLogs.voidedBy:id,name',
                'photos',
                'openedByUser:id,name',
                'closedByUser:id,name',
                'updatedByUser:id,name',
            ]);

            return [
                'session'        => $this->formatSession($ds),
                'warnings'       => $warnings,
                'bongkar_status' => $this->deriveBongkarStatus($lockedReport->fresh(), $sequence),
            ];
        });
    }

    /**
     * Close an OPEN discharge session. Emits non-blocking `session_without_photo` warning if 0 photos.
     *
     * @return array{session: array<string, mixed>, warnings: array<int, array<string, mixed>>, bongkar_status: string}
     */
    public function closeSession(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $sessionId,
        int $baseVersion,
        string $userId,
        ?\DateTimeInterface $endedAt = null,
    ): array {
        $validMovement = $this->resolveTongkangMovement($session, $checkpoint, $movement);
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);

        return DB::transaction(function () use (
            $session,
            $checkpoint,
            $validMovement,
            $sequence,
            $sessionId,
            $baseVersion,
            $userId,
            $endedAt,
        ) {
            $ds = DischargeSession::where('id', $sessionId)
                ->where('movement_id', $validMovement->id)
                ->where('session_checkpoint_id', $checkpoint->id)
                ->lockForUpdate()
                ->first();

            if (!$ds) {
                throw new BusinessException('Sesi bongkar tidak ditemukan.', 404);
            }

            if ((int) $ds->version !== $baseVersion) {
                throw new VersionConflictException(
                    "Versi sesi bongkar tidak sesuai (Versi lokal: {$baseVersion}, Versi server: {$ds->version}).",
                    (int) $ds->version
                );
            }

            if ($ds->voided_at !== null) {
                throw new BusinessException('Sesi bongkar yang sudah dibatalkan tidak dapat ditutup.', 422, 'DISCHARGE_SESSION_VOIDED');
            }

            if ($ds->status === DischargeSession::STATUS_CLOSED) {
                throw new BusinessException('Sesi bongkar sudah berstatus CLOSED.', 422, 'DISCHARGE_SESSION_ALREADY_CLOSED');
            }

            $ds->update([
                'status'     => DischargeSession::STATUS_CLOSED,
                'ended_at'   => $endedAt ?? Carbon::now(),
                'closed_by'  => $userId,
                'updated_by' => $userId,
                'version'    => (int) $ds->version + 1,
            ]);

            $warnings = [];
            $photoCount = ReportPhoto::where('discharge_session_id', $ds->id)->count();
            if ($photoCount === 0) {
                $warnings[] = [
                    'code'    => 'session_without_photo',
                    'message' => "Sesi #{$ds->session_number} ditutup tanpa foto dokumentasi.",
                ];
            }

            $lockedReport = Report::find($ds->report_id);

            // Auto-finish bongkar/discharge when the checkpoint's active Packing List items
            // are 100% fulfilled (within tolerance, no COUNT over-100). If any remaining OPEN
            // sessions on this movement are completely empty (0 active items & 0 photos), auto-void them first.
            if ($lockedReport && $lockedReport->status !== ReportStatus::COMPLETED) {
                if ($this->isCheckpointPackingListFulfilled($session, $checkpoint)) {
                    $emptyOpenSessions = DischargeSession::where('report_id', $lockedReport->id)
                        ->whereNull('voided_at')
                        ->where('status', DischargeSession::STATUS_OPEN)
                        ->whereDoesntHave('quantityLogs', fn ($q) => $q->whereNull('voided_at'))
                        ->whereDoesntHave('photos')
                        ->lockForUpdate()
                        ->get();

                    foreach ($emptyOpenSessions as $emptyOpen) {
                        $emptyOpen->update([
                            'voided_at'   => Carbon::now(),
                            'voided_by'   => $userId,
                            'void_reason' => 'Sesi kosong dibatalkan otomatis karena muatan telah 100%.',
                            'updated_by'  => $userId,
                            'version'     => (int) $emptyOpen->version + 1,
                        ]);
                    }

                    $hasOpenSessions = DischargeSession::where('report_id', $lockedReport->id)
                        ->whereNull('voided_at')
                        ->where('status', DischargeSession::STATUS_OPEN)
                        ->exists();

                    if (!$hasOpenSessions) {
                        $targetKey = $sequence === 2 ? 'status_discharge' : 'status_bongkar';
                        $this->upsertReportStatusValue($lockedReport, $checkpoint, $targetKey, 'FINISHED');
                        $lockedReport->update(['version' => (int) $lockedReport->version + 1]);
                    }
                }
            }

            $ds->load([
                'quantityLogs.packingListItem',
                'quantityLogs.reporter:id,name',
                'quantityLogs.voidedBy:id,name',
                'photos',
                'openedByUser:id,name',
                'closedByUser:id,name',
                'updatedByUser:id,name',
            ]);

            return [
                'session'        => $this->formatSession($ds),
                'warnings'       => $warnings,
                'bongkar_status' => $lockedReport ? $this->deriveBongkarStatus($lockedReport, $sequence) : 'IN_PROGRESS',
            ];
        });
    }

    /**
     * Void a discharge session (idempotent if already voided, requires reason >= 5 chars, SuperAdmin if report COMPLETED).
     *
     * @return array{session: array<string, mixed>, bongkar_status: string}
     */
    public function voidSession(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $sessionId,
        int $baseVersion,
        string $reason,
        string $userId,
        bool $isSuperAdmin = false,
    ): array {
        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 5) {
            throw new BusinessException('Alasan void sesi wajib diisi (minimal 5 karakter).', 422, 'VOID_REASON_TOO_SHORT');
        }

        $validMovement = $this->resolveTongkangMovement($session, $checkpoint, $movement);
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);

        return DB::transaction(function () use (
            $checkpoint,
            $validMovement,
            $sequence,
            $sessionId,
            $baseVersion,
            $trimmedReason,
            $userId,
            $isSuperAdmin,
        ) {
            $ds = DischargeSession::where('id', $sessionId)
                ->where('movement_id', $validMovement->id)
                ->where('session_checkpoint_id', $checkpoint->id)
                ->lockForUpdate()
                ->first();

            if (!$ds) {
                throw new BusinessException('Sesi bongkar tidak ditemukan.', 404);
            }

            $lockedReport = Report::where('id', $ds->report_id)->lockForUpdate()->firstOrFail();

            // Idempotent: if already voided, return 200 OK with current state
            if ($ds->voided_at !== null) {
                $ds->load([
                    'quantityLogs.packingListItem',
                    'quantityLogs.reporter:id,name',
                    'quantityLogs.voidedBy:id,name',
                    'photos',
                    'openedByUser:id,name',
                    'closedByUser:id,name',
                    'updatedByUser:id,name',
                    'voidedByUser:id,name',
                ]);

                return [
                    'session'        => $this->formatSession($ds),
                    'bongkar_status' => $this->deriveBongkarStatus($lockedReport, $sequence),
                ];
            }

            if ($lockedReport->status === ReportStatus::COMPLETED && !$isSuperAdmin) {
                throw new BusinessException(
                    'Hanya Super Admin yang dapat membatalkan (void) sesi setelah laporan armada berstatus COMPLETED.',
                    403,
                    'FORBIDDEN_AFTER_COMPLETED'
                );
            }

            if ((int) $ds->version !== $baseVersion) {
                throw new VersionConflictException(
                    "Versi sesi bongkar tidak sesuai (Versi lokal: {$baseVersion}, Versi server: {$ds->version}).",
                    (int) $ds->version
                );
            }

            $now = Carbon::now();
            $ds->update([
                'voided_at'   => $now,
                'voided_by'   => $userId,
                'void_reason' => $trimmedReason,
                'updated_by'  => $userId,
                'version'     => (int) $ds->version + 1,
            ]);

            QuantityLog::where('discharge_session_id', $ds->id)
                ->whereNull('voided_at')
                ->update([
                    'voided_at'   => $now,
                    'voided_by'   => $userId,
                    'void_reason' => "Sesi #{$ds->session_number} dibatalkan: {$trimmedReason}",
                ]);

            $this->syncMovedQuantityOnly($lockedReport);

            activity('discharge_session')
                ->performedOn($ds)
                ->causedBy(User::find($userId))
                ->withProperties([
                    'session_number' => $ds->session_number,
                    'void_reason'    => $trimmedReason,
                ])
                ->log('void_discharge_session');

            $ds->load([
                'quantityLogs.packingListItem',
                'quantityLogs.reporter:id,name',
                'quantityLogs.voidedBy:id,name',
                'photos',
                'openedByUser:id,name',
                'closedByUser:id,name',
                'updatedByUser:id,name',
                'voidedByUser:id,name',
            ]);

            return [
                'session'        => $this->formatSession($ds),
                'bongkar_status' => $this->deriveBongkarStatus($lockedReport->fresh(), $sequence),
            ];
        });
    }

    /**
     * Mark movement bongkar as FINISHED (requires >=1 CLOSED session and 0 OPEN sessions).
     *
     * @return array{bongkar_status: string, report_version: int}
     */
    public function finishBongkar(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $userId,
    ): array {
        $validMovement = $this->resolveTongkangMovement($session, $checkpoint, $movement);
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);
        $targetKey = $sequence === 2 ? 'status_discharge' : 'status_bongkar';

        return DB::transaction(function () use ($checkpoint, $validMovement, $sequence, $targetKey, $userId) {
            $report = Report::where('session_checkpoint_id', $checkpoint->id)
                ->where('movement_id', $validMovement->id)
                ->lockForUpdate()
                ->first();

            if (!$report) {
                throw new BusinessException('Belum ada sesi bongkar untuk armada ini.', 422, 'NO_CLOSED_DISCHARGE_SESSION');
            }

            if ($report->status === ReportStatus::COMPLETED) {
                throw new BusinessException('Laporan armada sudah berstatus COMPLETED.', 422, 'REPORT_ALREADY_COMPLETED');
            }

            $activeSessions = DischargeSession::where('report_id', $report->id)
                ->whereNull('voided_at')
                ->get(['id', 'status']);

            if ($activeSessions->contains(fn ($s) => $s->status === DischargeSession::STATUS_OPEN)) {
                throw new BusinessException('Masih terdapat sesi bongkar berstatus OPEN. Tutup seluruh sesi sebelum Selesai Bongkar.', 422, 'DISCHARGE_SESSION_STILL_OPEN');
            }

            if (!$activeSessions->contains(fn ($s) => $s->status === DischargeSession::STATUS_CLOSED)) {
                throw new BusinessException('Minimal satu sesi bongkar CLOSED diperlukan sebelum Selesai Bongkar.', 422, 'NO_CLOSED_DISCHARGE_SESSION');
            }

            $this->upsertReportStatusValue($report, $checkpoint, $targetKey, 'FINISHED');
            $report->update(['version' => (int) $report->version + 1]);

            activity('discharge_session')
                ->performedOn($report)
                ->causedBy(User::find($userId))
                ->withProperties(['action' => 'finish_bongkar', 'field_key' => $targetKey])
                ->log('finish_bongkar');

            return [
                'bongkar_status' => 'FINISHED',
                'report_version' => (int) $report->version,
            ];
        });
    }

    /**
     * Reopen bongkar from FINISHED to IN_PROGRESS (requires reason >= 5 chars; SuperAdmin only after report COMPLETED).
     *
     * @return array{bongkar_status: string, report_version: int}
     */
    public function reopenBongkar(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $reason,
        string $userId,
        bool $isSuperAdmin = false,
    ): array {
        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 5) {
            throw new BusinessException('Alasan buka kembali wajib diisi (minimal 5 karakter).', 422, 'REOPEN_REASON_TOO_SHORT');
        }

        $validMovement = $this->resolveTongkangMovement($session, $checkpoint, $movement);
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);
        $targetKey = $sequence === 2 ? 'status_discharge' : 'status_bongkar';

        return DB::transaction(function () use ($checkpoint, $validMovement, $targetKey, $trimmedReason, $userId, $isSuperAdmin) {
            $report = Report::where('session_checkpoint_id', $checkpoint->id)
                ->where('movement_id', $validMovement->id)
                ->lockForUpdate()
                ->first();

            if (!$report) {
                throw new BusinessException('Laporan armada tidak ditemukan.', 404);
            }

            if ($report->status === ReportStatus::COMPLETED) {
                if (!$isSuperAdmin) {
                    throw new BusinessException(
                        'Hanya Super Admin yang dapat membuka kembali bongkar setelah laporan armada COMPLETED.',
                        403,
                        'FORBIDDEN_AFTER_COMPLETED'
                    );
                }
                $report->status = ReportStatus::DRAFT;
                $validMovement->update(['status' => MovementStatus::IN_PROGRESS]);
            }

            $this->upsertReportStatusValue($report, $checkpoint, $targetKey, 'IN_PROGRESS');
            $report->version = (int) $report->version + 1;
            $report->save();

            // Record reopen metadata on latest non-voided session if present
            $latestSession = DischargeSession::where('report_id', $report->id)
                ->whereNull('voided_at')
                ->orderByDesc('session_number')
                ->first();
            if ($latestSession) {
                $latestSession->update([
                    'reopened_at'   => Carbon::now(),
                    'reopened_by'   => $userId,
                    'reopen_reason' => $trimmedReason,
                ]);
            }

            activity('discharge_session')
                ->performedOn($report)
                ->causedBy(User::find($userId))
                ->withProperties(['reopen_reason' => $trimmedReason, 'field_key' => $targetKey])
                ->log('reopen_bongkar');

            return [
                'bongkar_status' => 'IN_PROGRESS',
                'report_version' => (int) $report->version,
            ];
        });
    }

    /**
     * Wrap a legacy /discharge-progress call in an auto-closed DischargeSession (source = legacy_api).
     */
    public function wrapLegacySessionForLog(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        Report $lockedReport,
        string $userId,
        ?\DateTimeInterface $eventAt,
        ?string $notes,
        ?string $clientEventId = null,
    ): DischargeSession {
        $maxNumber = (int) DischargeSession::where('report_id', $lockedReport->id)->max('session_number');
        $when = $eventAt ?? Carbon::now();

        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);
        $actionKey = $sequence === 2 ? 'discharge_port' : 'bongkar_mv';

        return DischargeSession::create([
            'shipping_session_id'   => $session->id,
            'session_checkpoint_id' => $checkpoint->id,
            'movement_id'           => $movement->id,
            'report_id'             => $lockedReport->id,
            'action_key'            => $actionKey,
            'session_number'        => $maxNumber + 1,
            'status'                => DischargeSession::STATUS_CLOSED,
            'source'                => DischargeSession::SOURCE_LEGACY_API,
            'version'               => 1,
            'started_at'            => $when,
            'ended_at'              => $when,
            'notes'                 => $notes,
            'client_event_id'       => $clientEventId ? ('legacy-ds:' . $clientEventId) : null,
            'opened_by'             => $userId,
            'closed_by'             => $userId,
            'updated_by'            => $userId,
        ]);
    }

    /**
     * Validate and resolve discharge_session_id for photo upload, returning ['session' => DischargeSession, 'late_upload' => bool].
     *
     * @return array{session: DischargeSession, late_upload: bool}
     */
    public function resolveSessionForPhotoUpload(
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $dischargeSessionId,
    ): array {
        $ds = DischargeSession::where('id', $dischargeSessionId)
            ->where('session_checkpoint_id', $checkpoint->id)
            ->where('movement_id', $movement->id)
            ->first();

        if (!$ds) {
            throw new BusinessException('Sesi bongkar tidak ditemukan pada armada ini.', 404);
        }

        if ($ds->voided_at !== null) {
            throw new BusinessException('Sesi bongkar yang sudah dibatalkan tidak dapat menerima foto.', 422, 'DISCHARGE_SESSION_VOIDED');
        }

        $report = Report::find($ds->report_id);
        if ($report && $report->status === ReportStatus::COMPLETED) {
            throw new BusinessException('Laporan armada sudah COMPLETED. Foto susulan tidak dapat ditambahkan.', 422, 'REPORT_ALREADY_COMPLETED');
        }

        return [
            'session'     => $ds,
            'late_upload' => $ds->status === DischargeSession::STATUS_CLOSED,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, mixed>
     */
    private function insertSessionItems(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        Report $report,
        DischargeSession $ds,
        array $items,
        string $actionKey,
        string $userId,
        bool $returnLogs = false,
    ): array {
        $activeItems = PackingListItem::where('shipping_session_id', $session->id)
            ->where('is_active', true)
            ->orderBy('line_no')
            ->get();

        $warnings = [];
        $createdLogs = [];
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);

        foreach ($items as $itemData) {
            $qty = (float) ($itemData['quantity'] ?? 0);
            if ($qty <= 0) {
                throw new BusinessException('Kuantitas item sesi bongkar harus lebih besar dari 0.', 422);
            }

            $pliId = isset($itemData['packing_list_item_id']) && trim((string) $itemData['packing_list_item_id']) !== ''
                ? trim((string) $itemData['packing_list_item_id'])
                : null;

            $resolvedItem = null;
            if ($pliId !== null) {
                $resolvedItem = $activeItems->firstWhere('id', $pliId);
                if (!$resolvedItem) {
                    $fallbackHandled = false;
                    $resolvedItem = $this->resolveFallbackPackingListItem($session, $pliId, $activeItems->isEmpty(), $fallbackHandled);
                    if (!$fallbackHandled) {
                        throw new BusinessException('Item packing list tidak ditemukan atau tidak aktif pada sesi ini.', 422);
                    }
                    if ($resolvedItem) {
                        $activeItems->push($resolvedItem);
                    }
                }
            }

            if ($resolvedItem && $resolvedItem->measure_type === PackingListItem::MEASURE_COUNT && abs($qty - round($qty)) > 0.00001) {
                throw new BusinessException(
                    "Barang \"{$resolvedItem->item_name}\" bertipe COUNT ({$resolvedItem->unit}) harus berupa bilangan bulat positif.",
                    422,
                    'INVALID_COUNT_QUANTITY'
                );
            }

            $unit = trim((string) ($itemData['unit'] ?? $resolvedItem?->unit ?? $movement->allocated_unit ?? $session->unit ?? 'TON'));
            if ($unit === '') {
                $unit = 'TON';
            }

            $log = QuantityLog::create([
                'shipping_session_id'   => $session->id,
                'session_checkpoint_id' => $checkpoint->id,
                'movement_id'           => $movement->id,
                'packing_list_item_id'  => $resolvedItem?->id,
                'report_id'             => $report->id,
                'discharge_session_id'  => $ds->id,
                'action_key'            => $actionKey,
                'quantity'              => $qty,
                'unit'                  => $unit,
                'notes'                 => isset($itemData['notes']) ? (string) $itemData['notes'] : null,
                'client_event_id'       => 'dsi:' . (string) $ds->id . ':' . (string) Str::ulid(),
                'reported_by'           => $userId,
                'reported_at'           => Carbon::now(),
            ]);

            $createdLogs[] = $log;

            // Evaluate non-blocking warnings using PackingListProgressService & movement bounds
            if ($resolvedItem !== null) {
                $unitWarn = $this->packingListProgressService->evaluateMovementUnitMismatchWarning(
                    $movement,
                    (string) $resolvedItem->unit,
                    $resolvedItem,
                );
                if ($unitWarn !== null) {
                    $warnings[] = $unitWarn;
                }

                $itemStageTotal = (float) QuantityLog::where('shipping_session_id', $session->id)
                    ->where('session_checkpoint_id', $checkpoint->id)
                    ->where('packing_list_item_id', $resolvedItem->id)
                    ->whereNull('voided_at')
                    ->sum('quantity');

                $plannedQty = (float) ($resolvedItem->total_quantity ?? 0);
                if ($plannedQty > 0 && $itemStageTotal > $plannedQty + 0.0005) {
                    $warnings[] = [
                        'code'                 => 'exceeds_remaining',
                        'packing_list_item_id' => (string) $resolvedItem->id,
                        'item_name'            => $resolvedItem->item_name,
                        'total_quantity'       => round($itemStageTotal, 3),
                        'planned_quantity'     => round($plannedQty, 3),
                        'unit'                 => $resolvedItem->unit,
                        'message'              => "Total bongkar \"{$resolvedItem->item_name}\" ({$itemStageTotal} {$resolvedItem->unit}) melebihi sisa packing list ({$plannedQty} {$resolvedItem->unit}).",
                    ];
                }

                if ($sequence > 1) {
                    $prevCheckpoint = SessionCheckpoint::where('shipping_session_id', $session->id)
                        ->whereHas('checkpoint', fn ($q) => $q->where('sequence', $sequence - 1))
                        ->first();
                    if ($prevCheckpoint) {
                        $prevDone = (float) QuantityLog::where('shipping_session_id', $session->id)
                            ->where('session_checkpoint_id', $prevCheckpoint->id)
                            ->where('packing_list_item_id', $resolvedItem->id)
                            ->whereNull('voided_at')
                            ->sum('quantity');
                        if ($itemStageTotal > $prevDone + 0.0005) {
                            $warnings[] = [
                                'code'                 => 'exceeds_previous_step',
                                'packing_list_item_id' => (string) $resolvedItem->id,
                                'item_name'            => $resolvedItem->item_name,
                                'current_done'         => round($itemStageTotal, 3),
                                'previous_done'        => round($prevDone, 3),
                                'unit'                 => $resolvedItem->unit,
                                'message'              => "Jumlah kumulatif \"{$resolvedItem->item_name}\" di Tahap {$sequence} ({$itemStageTotal} {$resolvedItem->unit}) melebihi Tahap " . ($sequence - 1) . " ({$prevDone} {$resolvedItem->unit}).",
                            ];
                        }
                    }
                }
            }
        }

        // Movement-level allocation warning
        if ($movement->allocated_quantity !== null && (float) $movement->allocated_quantity > 0) {
            $movementTotal = (float) QuantityLog::where('report_id', $report->id)
                ->whereNull('voided_at')
                ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
                ->sum('quantity');
            $alloc = (float) $movement->allocated_quantity;
            if ($movementTotal > $alloc + 0.0005) {
                $unit = $movement->allocated_unit ?? $session->unit ?? 'TON';
                $warnings[] = [
                    'code'               => 'exceeds_allocated_quantity',
                    'movement_id'        => (string) $movement->id,
                    'total_quantity'     => round($movementTotal, 3),
                    'allocated_quantity' => round($alloc, 3),
                    'unit'               => $unit,
                    'message'            => "Total progress bongkar ({$movementTotal} {$unit}) melebihi alokasi tongkang ({$alloc} {$unit}).",
                ];
            }
        }

        if ($returnLogs) {
            return ['logs' => $createdLogs, 'warnings' => $warnings];
        }

        return $warnings;
    }

    private function resolveTongkangMovement(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
    ): Movement {
        if ($checkpoint->shipping_session_id !== $session->id) {
            throw new BusinessException('Checkpoint tidak terdaftar dalam sesi pengiriman ini.', 404);
        }

        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 0);
        if (!in_array($sequence, [1, 2], true)) {
            throw new BusinessException('Sesi bongkar tongkang hanya tersedia pada Tahap 1 dan Tahap 2.', 422);
        }

        $movement->loadMissing('sessionCheckpoint.checkpoint');
        $belongsToSession = $movement->sessionCheckpoint?->shipping_session_id === $session->id;
        $movSeq = (int) ($movement->sessionCheckpoint?->checkpoint?->sequence ?? 0);
        $validStage = $movement->session_checkpoint_id === $checkpoint->id
            || ($sequence === 2 && $belongsToSession && $movSeq === 1);

        if (!$belongsToSession || !$validStage) {
            throw new BusinessException('Armada tidak terdaftar pada tahap ini.', 404);
        }
        if ($movement->movement_type === MovementType::HAULING) {
            throw new BusinessException('Sesi bongkar hanya berlaku untuk armada Tongkang.', 422);
        }
        if ($movement->status === MovementStatus::CANCELLED) {
            throw new BusinessException('Armada berstatus CANCELLED tidak dapat dicatat sesi bongkarnya.', 422);
        }

        return $movement;
    }

    private function getOrCreateReportWithoutVersionBump(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        Movement $movement,
        string $userId,
    ): Report {
        $existing = Report::where('session_checkpoint_id', $checkpoint->id)
            ->where('movement_id', $movement->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $snapshot = $checkpoint->template_snapshot ?? [];
        $templateId = $snapshot['template_id']
            ?? ReportTemplate::where('checkpoint_id', $checkpoint->checkpoint_id)
                ->value('id');

        if (!$templateId) {
            throw new BusinessException('Template laporan tidak ditemukan untuk tahap ini.', 422);
        }

        return Report::create([
            'session_checkpoint_id' => $checkpoint->id,
            'movement_id'           => $movement->id,
            'report_template_id'    => $templateId,
            'report_type'           => $snapshot['applies_to_report_type'] ?? \App\Enums\ReportType::Movement,
            'scope'                 => 'MOVEMENT',
            'status'                => ReportStatus::DRAFT,
            'version'               => 1,
            'created_by'            => $userId,
            'sync_status'           => \App\Enums\SyncStatus::SYNCED,
        ]);
    }

    private function syncMovedQuantityOnly(Report $report): void
    {
        $newTotal = (float) QuantityLog::where('report_id', $report->id)
            ->whereNull('voided_at')
            ->whereIn('action_key', ['bongkar_mv', 'discharge_port'])
            ->sum('quantity');

        // Direct update on moved_quantity ONLY without touching reports.version
        Report::where('id', $report->id)->update(['moved_quantity' => $newTotal]);
    }

    private function upsertReportStatusValue(
        Report $report,
        SessionCheckpoint $checkpoint,
        string $fieldKey,
        string $value,
    ): void {
        $snapshot = $checkpoint->template_snapshot ?? [];
        $templateId = $snapshot['template_id']
            ?? ReportTemplate::where('checkpoint_id', $checkpoint->checkpoint_id)
                ->value('id');

        $tfId = TemplateField::where('field_key', $fieldKey)
            ->when($templateId, fn ($q) => $q->where('template_id', $templateId))
            ->value('id');

        ReportValue::updateOrCreate(
            [
                'report_id' => $report->id,
                'field_key' => $fieldKey,
            ],
            [
                'template_field_id' => $tfId,
                'value'             => $value,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * Check whether all active Packing List items for a checkpoint are 100% fulfilled
     * (or within configured tolerance) with no COUNT item exceeding 100%.
     */
    private function isCheckpointPackingListFulfilled(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
    ): bool {
        $plProgress = $this->packingListProgressService->getCheckpointProgress($session, $checkpoint);
        $activePlItems = collect($plProgress['items'] ?? [])
            ->filter(fn (array $item) => !empty($item['is_active']));

        return $activePlItems->isNotEmpty()
            && $activePlItems->every(function (array $item): bool {
                $isInvalidOver = strtoupper((string) ($item['measure_type'] ?? '')) === PackingListItem::MEASURE_COUNT
                    && !empty($item['is_over_100']);
                return !$isInvalidOver
                    && (((float) ($item['percentage'] ?? 0)) >= 100.0 || !empty($item['is_within_tolerance']));
            });
    }

    /**
     * Resolve fallback packing list identifiers returned by
     * MovementService::getPackingListItemsForSession() when packing_list_items
     * has not yet been populated (e.g. SessionUnit IDs, DOC-PL-*, CARGO-MAIN).
     */
    private function resolveFallbackPackingListItem(
        ShippingSession $session,
        string $pliId,
        bool $hasNoActiveItems,
        bool &$handled,
    ): ?PackingListItem {
        $handled = false;

        $sessionUnit = SessionUnit::where('shipping_session_id', $session->id)
            ->where('id', $pliId)
            ->first();

        if ($sessionUnit) {
            $handled = true;
            $unit = trim((string) ($session->unit ?? 'UNIT')) ?: 'UNIT';
            $bulkUnits = ['TON', 'MT', 'KG', 'KGS', 'M3', 'CBM'];
            $measureType = in_array(strtoupper($unit), $bulkUnits, true)
                ? PackingListItem::MEASURE_BULK
                : PackingListItem::MEASURE_COUNT;

            $existing = PackingListItem::where('shipping_session_id', $session->id)
                ->where('item_name', $sessionUnit->unit_name)
                ->first();
            if ($existing) {
                if (!$existing->is_active) {
                    $existing->update(['is_active' => true]);
                }
                return $existing;
            }

            $nextLineNo = ((int) PackingListItem::where('shipping_session_id', $session->id)->max('line_no')) + 1;
            return PackingListItem::create([
                'shipping_session_id' => $session->id,
                'line_no'             => $nextLineNo,
                'item_name'           => $sessionUnit->unit_name,
                'total_quantity'      => max(0.0, (float) $sessionUnit->quantity),
                'unit'                => $unit,
                'measure_type'        => $measureType,
                'is_active'           => true,
            ]);
        }

        if ($hasNoActiveItems && ($pliId === 'CARGO-MAIN' || str_starts_with($pliId, 'DOC-PL-'))) {
            $handled = true;
            return null;
        }

        return null;
    }

    private function formatSession(DischargeSession $ds): array
    {
        $activeLogs = $ds->quantityLogs->whereNull('voided_at');
        $totalQty = (float) $activeLogs->sum('quantity');

        // Group active items by packing_list_item_id + unit for per-session summary
        $summary = $activeLogs
            ->groupBy(fn (QuantityLog $log) => ($log->packing_list_item_id ?? 'unlinked') . '|' . ($log->unit ?? ''))
            ->map(function ($group) {
                $first = $group->first();
                return [
                    'packing_list_item_id' => $first->packing_list_item_id,
                    'item_name'            => $first->packingListItem?->item_name ?? 'Kargo Umum (Tanpa Packing List)',
                    'marks_number'         => $first->packingListItem?->marks_number,
                    'unit'                 => $first->unit,
                    'total_quantity'       => round((float) $group->sum('quantity'), 3),
                ];
            })
            ->values()
            ->all();

        return [
            'id'             => (string) $ds->id,
            'session_number' => (int) $ds->session_number,
            'status'         => $ds->status,
            'is_voided'      => $ds->voided_at !== null,
            'source'         => $ds->source,
            'version'        => (int) $ds->version,
            'started_at'     => $ds->started_at?->toISOString(),
            'ended_at'       => $ds->ended_at?->toISOString(),
            'notes'          => $ds->notes,
            'total_quantity' => round($totalQty, 3),
            'opened_by'      => $ds->openedByUser ? ['id' => (string) $ds->openedByUser->id, 'name' => $ds->openedByUser->name] : null,
            'closed_by'      => $ds->closedByUser ? ['id' => (string) $ds->closedByUser->id, 'name' => $ds->closedByUser->name] : null,
            'updated_by'     => $ds->updatedByUser ? ['id' => (string) $ds->updatedByUser->id, 'name' => $ds->updatedByUser->name] : null,
            'voided_at'      => $ds->voided_at?->toISOString(),
            'voided_by'      => $ds->voidedByUser ? ['id' => (string) $ds->voidedByUser->id, 'name' => $ds->voidedByUser->name] : null,
            'void_reason'    => $ds->void_reason,
            'reopened_at'    => $ds->reopened_at?->toISOString(),
            'reopened_by'    => $ds->reopenedByUser ? ['id' => (string) $ds->reopenedByUser->id, 'name' => $ds->reopenedByUser->name] : null,
            'reopen_reason'  => $ds->reopen_reason,
            'summary'        => $summary,
            'items'          => $ds->quantityLogs->map(fn (QuantityLog $log) => $this->formatLog($log))->values()->all(),
            'photos'         => $ds->photos->map(fn (ReportPhoto $p) => $this->formatPhoto($p))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatLog(QuantityLog $log): array
    {
        return [
            'id'                   => (string) $log->id,
            'packing_list_item_id' => $log->packing_list_item_id,
            'item_name'            => $log->packingListItem?->item_name ?? 'Kargo Umum (Tanpa Packing List)',
            'marks_number'         => $log->packingListItem?->marks_number,
            'measure_type'         => $log->packingListItem?->measure_type,
            'quantity'             => round((float) $log->quantity, 3),
            'unit'                 => $log->unit,
            'notes'                => $log->notes,
            'reported_at'          => $log->reported_at?->toISOString(),
            'reported_by'          => $log->reporter?->name,
            'voided_at'            => $log->voided_at?->toISOString(),
            'void_reason'          => $log->void_reason,
            'replaced_by_log_id'   => $log->replaced_by_log_id,
            'is_modified'          => $log->replaced_by_log_id !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPhoto(ReportPhoto $photo): array
    {
        return [
            'id'          => (string) $photo->id,
            'field_key'   => $photo->field_key,
            'photo_url'   => $photo->photo_url,
            'caption'     => $photo->caption,
            'taken_at'    => $photo->taken_at?->toISOString(),
            'late_upload' => (bool) $photo->late_upload,
        ];
    }
}

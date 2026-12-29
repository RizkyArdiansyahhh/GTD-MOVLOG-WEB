<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\CiqpAgencyClearance;
use App\Models\CiqpRecord;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\ReportValue;
use App\Models\SessionCheckpoint;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CiqpService
{
    /**
     * Sync per-agency CIQP clearances, link shared/existing photos,
     * and derive overall CiqpRecord status on the server.
     *
     * @param  array<int|string, array<string, mixed>>  $agenciesPayload
     * @throws BusinessException
     */
    public function syncAgenciesAndDeriveStatus(
        SessionCheckpoint $checkpoint,
        array $agenciesPayload,
        string $userId,
        ?Report $report = null,
    ): CiqpRecord {
        return DB::transaction(function () use ($checkpoint, $agenciesPayload, $userId, $report) {
            $record = CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
                ->lockForUpdate()
                ->first();

            if (!$record) {
                $movementId = $checkpoint->movements()->orderBy('sequence')->value('id');
                $record = CiqpRecord::create([
                    'session_checkpoint_id' => $checkpoint->id,
                    'movement_id'           => $movementId,
                    'status'                => 'PENDING',
                    'created_by'            => $userId,
                ]);
            }

            $now = Carbon::now();

            // Ensure all 4 standard agencies exist on this record
            foreach (array_keys(CiqpAgencyClearance::AGENCIES) as $code) {
                CiqpAgencyClearance::firstOrCreate(
                    [
                        'ciqp_record_id' => $record->id,
                        'agency_code'    => $code,
                    ],
                    [
                        'is_required' => true,
                        'status'      => 'PENDING',
                    ]
                );
            }

            // Normalize payload (supports list of objects or map keyed by agency_code)
            foreach ($agenciesPayload as $key => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $rawCode = (string) ($item['agency_code'] ?? $item['code'] ?? (is_string($key) ? $key : ''));
                $agencyCode = CiqpAgencyClearance::normalizeAgencyCode($rawCode);
                if ($agencyCode === null) {
                    continue;
                }

                $agency = CiqpAgencyClearance::where('ciqp_record_id', $record->id)
                    ->where('agency_code', $agencyCode)
                    ->lockForUpdate()
                    ->first();

                if (!$agency) {
                    continue;
                }

                $isRequired = array_key_exists('is_required', $item)
                    ? filter_var($item['is_required'], FILTER_VALIDATE_BOOLEAN)
                    : $agency->is_required;

                $status = strtoupper(trim((string) ($item['status'] ?? $agency->status)));
                if (!in_array($status, CiqpAgencyClearance::STATUSES, true)) {
                    throw new BusinessException(
                        "Status CIQP instansi '{$agencyCode}' tidak valid: {$status}.",
                        422,
                        'INVALID_CIQP_STATUS'
                    );
                }

                $notesVal = array_key_exists('notes', $item)
                    ? ($item['notes'] !== null ? trim((string) $item['notes']) : null)
                    : $agency->notes;

                if ($isRequired && $status === 'REJECTED' && ($notesVal === null || $notesVal === '')) {
                    $label = CiqpAgencyClearance::labelForCode($agencyCode);
                    throw new BusinessException(
                        "Catatan alasan penolakan wajib diisi untuk instansi {$label}.",
                        422,
                        'CIQP_REJECT_NOTES_REQUIRED'
                    );
                }

                $clearedAt = null;
                if ($isRequired && $status === 'CLEARED') {
                    $clearedAt = $agency->cleared_at ?? $now;
                }

                $agency->update([
                    'is_required'     => $isRequired,
                    'status'          => $status,
                    'document_number' => array_key_exists('document_number', $item)
                        ? ($item['document_number'] !== null ? trim((string) $item['document_number']) : null)
                        : $agency->document_number,
                    'valid_until'     => array_key_exists('valid_until', $item)
                        ? ($item['valid_until'] !== null ? trim((string) $item['valid_until']) : null)
                        : $agency->valid_until,
                    'notes'           => $notesVal,
                    'cleared_at'      => $clearedAt,
                    'updated_by'      => $userId,
                ]);

                // Link photos by ID and/or client_event_id if provided (supports photo reuse across agencies)
                if (array_key_exists('photo_ids', $item) || array_key_exists('photo_client_event_ids', $item)) {
                    $this->syncAgencyPhotos(
                        $checkpoint,
                        $agency,
                        is_array($item['photo_ids'] ?? null) ? $item['photo_ids'] : [],
                        is_array($item['photo_client_event_ids'] ?? null) ? $item['photo_client_event_ids'] : [],
                    );
                }

                if ($isRequired && $status === 'CLEARED') {
                    $hasPhoto = DB::table('ciqp_agency_photos')
                        ->where('ciqp_agency_clearance_id', $agency->id)
                        ->exists();
                    if (!$hasPhoto) {
                        $label = CiqpAgencyClearance::labelForCode($agencyCode);
                        throw new BusinessException(
                            "Instansi {$label} wajib memiliki minimal 1 bukti foto sebelum berstatus CLEARED.",
                            422,
                            'CIQP_CLEARED_PHOTO_REQUIRED'
                        );
                    }
                }
            }

            $allAgencies = CiqpAgencyClearance::where('ciqp_record_id', $record->id)->get();
            $requiredAgencies = $allAgencies->where('is_required', true);

            if ($requiredAgencies->isEmpty()) {
                throw new BusinessException(
                    'Minimal satu instansi CIQP harus dipilih sebagai diperlukan.',
                    422,
                    'CIQP_AGENCY_REQUIRED'
                );
            }

            $overallStatus = $this->deriveOverallStatus($requiredAgencies->pluck('status')->all());
            $overallClearedAt = $overallStatus === 'CLEARED' ? ($record->cleared_at ?? $now) : null;

            // Update all CiqpRecord rows for this checkpoint (in case legacy rows exist)
            CiqpRecord::where('session_checkpoint_id', $checkpoint->id)->update([
                'status'     => $overallStatus,
                'cleared_at' => $overallClearedAt,
            ]);

            if ($report !== null) {
                $this->syncDerivedReportValues($checkpoint, $report, $overallStatus, $requiredAgencies->pluck('agency_code')->all());
            }

            return $record->fresh(['agencies.photos', 'agencies.updatedByUser']);
        });
    }

    /**
     * Link newly uploaded photos (by client_event_id) to agencies after photos are persisted.
     *
     * @param  array<int|string, array<string, mixed>>  $agenciesPayload
     */
    public function linkUploadedPhotosByClientEventId(
        SessionCheckpoint $checkpoint,
        array $agenciesPayload,
    ): void {
        $record = CiqpRecord::where('session_checkpoint_id', $checkpoint->id)->first();
        if (!$record) {
            return;
        }

        foreach ($agenciesPayload as $key => $item) {
            if (!is_array($item) || empty($item['photo_client_event_ids']) || !is_array($item['photo_client_event_ids'])) {
                continue;
            }
            $rawCode = (string) ($item['agency_code'] ?? $item['code'] ?? (is_string($key) ? $key : ''));
            $agencyCode = CiqpAgencyClearance::normalizeAgencyCode($rawCode);
            if ($agencyCode === null) {
                continue;
            }
            $agency = CiqpAgencyClearance::where('ciqp_record_id', $record->id)
                ->where('agency_code', $agencyCode)
                ->first();
            if (!$agency) {
                continue;
            }

            $photoIds = ReportPhoto::whereHas('report', fn ($q) => $q->where('session_checkpoint_id', $checkpoint->id))
                ->whereIn('client_event_id', array_values(array_filter(array_map('strval', $item['photo_client_event_ids']))))
                ->pluck('id')
                ->all();

            foreach ($photoIds as $pid) {
                DB::table('ciqp_agency_photos')->updateOrInsert(
                    [
                        'ciqp_agency_clearance_id' => $agency->id,
                        'report_photo_id'          => $pid,
                    ],
                    [
                        'id'         => (string) Str::ulid(),
                        'created_at' => Carbon::now(),
                    ]
                );
            }
        }
    }

    /**
     * @param  array<int, string>  $statuses
     */
    public function deriveOverallStatus(array $statuses): string
    {
        if (empty($statuses)) {
            return 'PENDING';
        }
        $normalized = array_map(fn ($s) => strtoupper(trim((string) $s)), $statuses);

        if (in_array('REJECTED', $normalized, true)) {
            return 'REJECTED';
        }

        $allCleared = collect($normalized)->every(fn ($s) => $s === 'CLEARED');
        if ($allCleared) {
            return 'CLEARED';
        }

        $anyProgress = collect($normalized)->contains(fn ($s) => in_array($s, ['IN_PROGRESS', 'CLEARED'], true));
        if ($anyProgress) {
            return 'IN_PROGRESS';
        }

        return 'PENDING';
    }

    /**
     * Format CIQP record + agencies for API & Inertia responses.
     *
     * @return array<string, mixed>|null
     */
    public function formatSummary(SessionCheckpoint $checkpoint): ?array
    {
        $record = CiqpRecord::with(['agencies.photos', 'agencies.updatedByUser'])
            ->where('session_checkpoint_id', $checkpoint->id)
            ->first();

        if (!$record) {
            return null;
        }

        $agenciesByCode = $record->agencies->keyBy('agency_code');
        $agenciesList = [];
        $requiredCount = 0;
        $clearedCount = 0;

        foreach (CiqpAgencyClearance::AGENCIES as $code => $label) {
            /** @var CiqpAgencyClearance|null $agency */
            $agency = $agenciesByCode->get($code);
            $isRequired = $agency ? (bool) $agency->is_required : true;
            $status = $agency ? strtoupper((string) $agency->status) : strtoupper((string) $record->status);

            if ($isRequired) {
                $requiredCount++;
                if ($status === 'CLEARED') {
                    $clearedCount++;
                }
            }

            $agenciesList[] = [
                'id'              => $agency ? (string) $agency->id : null,
                'agency_code'     => $code,
                'label'           => $label,
                'is_required'     => $isRequired,
                'status'          => $status,
                'document_number' => $agency?->document_number,
                'valid_until'     => $agency?->valid_until,
                'notes'           => $agency?->notes,
                'cleared_at'      => $agency?->cleared_at?->toIso8601String(),
                'updated_by_name' => $agency?->updatedByUser?->name,
                'updated_at'      => $agency?->updated_at?->toIso8601String(),
                'photos'          => $agency
                    ? $agency->photos->map(fn (ReportPhoto $p) => [
                        'id'              => (string) $p->id,
                        'photo_url'       => $p->photo_url,
                        'caption'         => $p->caption,
                        'client_event_id' => $p->client_event_id,
                        'taken_at'        => $p->taken_at?->toIso8601String(),
                    ])->values()->all()
                    : [],
            ];
        }

        return [
            'id'             => (string) $record->id,
            'status'         => strtoupper((string) $record->status),
            'cleared_at'     => $record->cleared_at?->toIso8601String(),
            'notes'          => $record->notes,
            'required_count' => $requiredCount,
            'cleared_count'  => $clearedCount,
            'agencies'       => $agenciesList,
        ];
    }

    /**
     * @param  array<int, mixed>  $photoIds
     * @param  array<int, mixed>  $clientEventIds
     */
    private function syncAgencyPhotos(
        SessionCheckpoint $checkpoint,
        CiqpAgencyClearance $agency,
        array $photoIds,
        array $clientEventIds,
    ): void {
        $validPhotoIds = [];

        $cleanIds = array_values(array_filter(array_map('strval', $photoIds)));
        if (!empty($cleanIds)) {
            $validPhotoIds = ReportPhoto::whereHas('report', fn ($q) => $q->where('session_checkpoint_id', $checkpoint->id))
                ->whereIn('id', $cleanIds)
                ->pluck('id')
                ->all();
        }

        $cleanEventIds = array_values(array_filter(array_map('strval', $clientEventIds)));
        if (!empty($cleanEventIds)) {
            $matchedByEvent = ReportPhoto::whereHas('report', fn ($q) => $q->where('session_checkpoint_id', $checkpoint->id))
                ->whereIn('client_event_id', $cleanEventIds)
                ->pluck('id')
                ->all();
            $validPhotoIds = array_values(array_unique(array_merge($validPhotoIds, $matchedByEvent)));
        }

        DB::table('ciqp_agency_photos')
            ->where('ciqp_agency_clearance_id', $agency->id)
            ->delete();

        $now = Carbon::now();
        foreach ($validPhotoIds as $pid) {
            DB::table('ciqp_agency_photos')->insert([
                'id'                       => (string) Str::ulid(),
                'ciqp_agency_clearance_id' => $agency->id,
                'report_photo_id'          => $pid,
                'created_at'               => $now,
            ]);
        }
    }

    /**
     * Keep ReportValue status_ciqp & instansi_ciqp aligned with derived CiqpRecord state.
     *
     * @param  array<int, string>  $requiredCodes
     */
    private function syncDerivedReportValues(
        SessionCheckpoint $checkpoint,
        Report $report,
        string $overallStatus,
        array $requiredCodes,
    ): void {
        $fields = collect($checkpoint->template_snapshot['fields'] ?? []);

        $statusField = $fields->firstWhere('field_key', 'status_ciqp') ?? $fields->firstWhere('field_key', 'ciqp_status');
        if ($statusField && !empty($statusField['id'])) {
            ReportValue::updateOrCreate(
                [
                    'report_id'         => $report->id,
                    'template_field_id' => $statusField['id'],
                ],
                [
                    'field_key'  => $statusField['field_key'],
                    'action_key' => 'ciqp',
                    'value'      => $overallStatus,
                ]
            );
        }

        $instansiField = $fields->firstWhere('field_key', 'instansi_ciqp');
        if ($instansiField && !empty($instansiField['id'])) {
            $labels = array_values(array_map(
                fn ($code) => CiqpAgencyClearance::labelForCode($code),
                $requiredCodes
            ));
            ReportValue::updateOrCreate(
                [
                    'report_id'         => $report->id,
                    'template_field_id' => $instansiField['id'],
                ],
                [
                    'field_key'  => 'instansi_ciqp',
                    'action_key' => 'ciqp',
                    'value'      => json_encode($labels),
                ]
            );
        }
    }
}

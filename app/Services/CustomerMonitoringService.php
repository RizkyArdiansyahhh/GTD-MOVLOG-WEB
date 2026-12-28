<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Models\Checkpoint;
use App\Models\Document;
use App\Models\ReportPhoto;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * CustomerMonitoringService
 *
 * Single server-side allow-list transformer for Customer Portal monitoring data.
 * - Synchronizes shipment status, progress, milestones, packing list progress,
 *   discharge summaries, and allowed operational documentation photos.
 * - Completely excludes all documents (BL, CI, PL, COO, Insurance, scanned IDs/docs),
 *   employee identities, internal notes, financial fields, GPS coordinates, and
 *   internal technical metadata.
 */
class CustomerMonitoringService
{
    /**
     * Strict allow-list of operational documentation photo slot keys.
     * Scanned documents / personal IDs (SIM, STNK, Surat Jalan, CIQP Approval,
     * Tiket Timbang) are intentionally excluded.
     *
     * @var array<int, string>
     */
    private const ALLOWED_PHOTO_FIELD_KEYS = [
        // Stage 1: Vessel Loading (Kapal)
        'foto_equipment_lct',
        'foto_equipment',
        'foto_discharge_equipment',
        'foto_kargo_mv',
        'foto_sandar_longside',
        'foto_proses_sandar_mv',
        'foto_progress_bongkar',
        'foto_lashing_tongkang',
        'foto_barge_cast_off',
        // Stage 2: Barge Transfer / Transit (Tongkang)
        'foto_crane_sling_prep',
        'foto_berthing_pelindo',
        'foto_discharge_port',
        'foto_cargo_temporary_storage',
        // Stage 3: Port Unloading (Pelabuhan)
        'foto_custom_inspection',
        'foto_truk_depan',
        'foto_truck_depan',
        'foto_truk_samping',
        'foto_truck_samping',
        'foto_lashing_truk',
        'foto_truk_berangkat',
        // Stage 4: Site Receipt (Site) - operational cargo/site documentation only
        'foto_bongkar_site',
        'foto_kargo_site',
        'foto_serah_terima_kargo',
        'foto_penerimaan_site',
    ];

    /**
     * Explicit substrings that indicate scanned documents or sensitive internal files.
     *
     * @var array<int, string>
     */
    private const DENIED_DOCUMENT_TOKENS = [
        'pdf_dokumen',
        'documents/',
        'surat_jalan',
        'surat-jalan',
        'sim_supir',
        'sim-',
        'stnk',
        'ciqp',
        'tiket_timbang',
        'bill_of_lading',
        'commercial_invoice',
        'packing_list',
        'certificate_of_origin',
        'insurance',
        'invoice',
    ];

    /**
     * Allowed image extensions and MIME types for operational photos.
     *
     * @var array<int, string>
     */
    private const ALLOWED_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /** @var array<int, string> */
    private const ALLOWED_IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function __construct(
        private readonly MovementService $movementService,
        private readonly PackingListProgressService $packingListProgressService,
        private readonly DischargeSessionService $dischargeSessionService,
    ) {}

    /**
     * Retrieve master checkpoints ordered by sequence (Kapal -> Tongkang -> Pelabuhan -> Site).
     *
     * @return Collection<int, Checkpoint>
     */
    public function getMasterCheckpoints(): Collection
    {
        return Checkpoint::query()->orderBy('sequence', 'asc')->get();
    }

    /**
     * Normalize enum or string status to uppercase string.
     */
    public function normalizeStatus(mixed $status): string
    {
        if (is_object($status)) {
            return strtoupper((string) ($status->value ?? $status));
        }

        return strtoupper((string) $status);
    }

    /**
     * Map internal cargo_type enum/string to customer-friendly label.
     */
    public function formatCargoType(?string $cargoType): string
    {
        return match (strtoupper(trim((string) $cargoType))) {
            'BULK'  => 'Bulk',
            'MIXED' => 'Mixed',
            'COUNT' => 'Unit / Count',
            default => 'Standard Cargo',
        };
    }

    /**
     * Customer-facing label for the four intermodal stages.
     */
    public function stageLabelForSequence(int $sequence): string
    {
        return match ($sequence) {
            1 => 'Vessel Loading',
            2 => 'Barge Transfer / Transit',
            3 => 'Port Unloading',
            4 => 'Site Receipt',
            default => 'Operations Stage',
        };
    }

    /**
     * Determine whether a ReportPhoto is a genuine, customer-safe operational photo
     * (fail-closed allow-list: excludes document scans, ID scans, and unknown slots).
     */
    public function isAllowedOperationalPhoto(ReportPhoto $photo): bool
    {
        $fieldKey = strtolower(trim((string) ($photo->field_key ?? '')));
        if ($fieldKey === '') {
            return false;
        }

        foreach (self::DENIED_DOCUMENT_TOKENS as $deniedToken) {
            if (str_contains($fieldKey, $deniedToken)) {
                return false;
            }
        }

        $isAllowedKey = in_array($fieldKey, self::ALLOWED_PHOTO_FIELD_KEYS, true)
            || str_starts_with($fieldKey, 'foto_equipment_')
            || str_starts_with($fieldKey, 'equipment_');

        if (!$isAllowedKey) {
            return false;
        }

        $urlLower = strtolower(trim((string) ($photo->photo_url ?? '')));
        if ($urlLower === '' || str_contains($urlLower, '..') || str_contains($urlLower, "\0")) {
            return false;
        }

        foreach (self::DENIED_DOCUMENT_TOKENS as $deniedToken) {
            if (str_contains($urlLower, $deniedToken)) {
                return false;
            }
        }

        $pathOnly = parse_url($urlLower, PHP_URL_PATH) ?: $urlLower;
        $ext = strtolower(pathinfo($pathOnly, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_IMAGE_EXTENSIONS, true)) {
            return false;
        }

        return true;
    }

    /**
     * Resolve an operational photo's physical storage file safely.
     * Checks private ('local') disk first, then falls back to 'public' disk
     * for existing photos uploaded by internal mobile API without modifying internal uploads.
     * Prevents path traversal and non-image serving.
     *
     * @return array{disk: string, relative_path: string, full_path: string, mime: string}|null
     */
    public function resolvePhotoStoragePath(?string $photoUrl): ?array
    {
        if ($photoUrl === null) {
            return null;
        }

        $raw = trim($photoUrl);
        if ($raw === '' || str_contains($raw, "\0") || str_contains($raw, '..')) {
            return null;
        }

        $relative = $raw;
        if (str_contains($raw, '/storage/')) {
            $relative = Str::after($raw, '/storage/');
        } elseif (filter_var($raw, FILTER_VALIDATE_URL)) {
            // Never proxy arbitrary external URLs
            return null;
        }

        $relative = ltrim(rawurldecode($relative), '/');
        if ($relative === '' || str_contains($relative, '..') || str_contains($relative, '\\')) {
            return null;
        }

        $relativeLower = strtolower($relative);
        foreach (self::DENIED_DOCUMENT_TOKENS as $deniedToken) {
            if (str_contains($relativeLower, $deniedToken)) {
                return null;
            }
        }

        $ext = strtolower(pathinfo($relativeLower, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_IMAGE_EXTENSIONS, true)) {
            return null;
        }

        foreach (['local', 'public'] as $diskName) {
            $disk = Storage::disk($diskName);
            if (!$disk->exists($relative)) {
                continue;
            }

            $rootReal = realpath($disk->path(''));
            $fileReal = realpath($disk->path($relative));
            if ($rootReal === false || $fileReal === false) {
                continue;
            }

            $normalizedRoot = rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (!str_starts_with($fileReal, $normalizedRoot) || !is_file($fileReal)) {
                continue;
            }

            $mime = @mime_content_type($fileReal) ?: '';
            if (!in_array(strtolower($mime), self::ALLOWED_IMAGE_MIMES, true)) {
                continue;
            }

            return [
                'disk'          => $diskName,
                'relative_path' => $relative,
                'full_path'     => $fileReal,
                'mime'          => strtolower($mime),
            ];
        }

        return null;
    }

    /**
     * Sanitize photo caption so no internal remarks or document references leak.
     */
    public function sanitizePhotoCaption(?string $caption): ?string
    {
        if ($caption === null) {
            return null;
        }

        $clean = trim(strip_tags($caption));
        if ($clean === '') {
            return null;
        }

        $lower = strtolower($clean);
        $blockedTerms = [
            'sim ',
            'stnk',
            'surat jalan',
            'ciqp',
            'tiket timbang',
            'invoice',
            'bill of lading',
            'packing list',
            'certificate of origin',
            'insurance',
            'internal note',
            'catatan internal',
            'supervisor note',
            'void',
            'reopen',
            'gps',
        ];

        foreach ($blockedTerms as $term) {
            if (str_contains($lower, $term)) {
                return null;
            }
        }

        return mb_substr($clean, 0, 120);
    }

    /**
     * Calculate shipment progress percentage aligned with Internal Monitoring.
     *
     * - DELIVERED / COMPLETED session status is always 100%.
     * - Uses master checkpoint count (fallback 4) so missing rows never yield false 100%.
     * - COMPLETED / SELESAI / SKIPPED / DILEWATI contributes full step weight.
     * - IN_PROGRESS / AKTIF contributes partial weight based on completed reports ratio (5%..stepWeight).
     */
    public function calculateProgress(ShippingSession $session, ?Collection $masterCheckpoints = null): int
    {
        $sessionStatus = strtolower($this->normalizeStatus($session->status));
        if (in_array($sessionStatus, ['delivered', 'completed'], true)) {
            return 100;
        }
        if ($sessionStatus === 'cancelled') {
            return 0;
        }

        $totalSteps = $masterCheckpoints?->count() ?? 0;
        if ($totalSteps === 0) {
            $totalSteps = max(4, $session->sessionCheckpoints->count());
        }

        $stepWeight = 100.0 / max(1, $totalSteps);
        $totalProgress = 0.0;

        foreach ($session->sessionCheckpoints as $sc) {
            $statusUpper = $this->normalizeStatus($sc->status);

            if (in_array($statusUpper, ['COMPLETED', 'SELESAI', 'SKIPPED', 'DILEWATI'], true)) {
                $totalProgress += $stepWeight;
            } elseif (in_array($statusUpper, ['IN_PROGRESS', 'AKTIF'], true)) {
                $reports = $sc->relationLoaded('reports') ? $sc->reports : collect();
                $totalReportsCount = $reports->count();

                if ($totalReportsCount > 0) {
                    $completedReportsCount = $reports->filter(function ($r) {
                        return $this->normalizeStatus($r->status) === strtoupper(ReportStatus::COMPLETED->value);
                    })->count();
                    $ratio = $completedReportsCount / $totalReportsCount;
                    $stepProgress = $ratio * $stepWeight;
                    $totalProgress += max(5.0, min($stepWeight, $stepProgress));
                } else {
                    $totalProgress += min(5.0, $stepWeight);
                }
            }
        }

        return (int) round(min(100.0, max(0.0, $totalProgress)));
    }

    /**
     * Count completed vs total checkpoints using master checkpoints as baseline.
     *
     * @return array{completed: int, total: int}
     */
    public function countCheckpoints(ShippingSession $session, ?Collection $masterCheckpoints = null): array
    {
        $master = $masterCheckpoints ?? $this->getMasterCheckpoints();
        $total = $master->count() > 0 ? $master->count() : max(1, $session->sessionCheckpoints->count());

        $sessionStatus = strtolower($this->normalizeStatus($session->status));
        if (in_array($sessionStatus, ['delivered', 'completed'], true)) {
            return ['completed' => $total, 'total' => $total];
        }

        $byCheckpointId = $session->sessionCheckpoints->keyBy('checkpoint_id');
        $completed = 0;

        if ($master->count() > 0) {
            foreach ($master as $cp) {
                $sc = $byCheckpointId->get($cp->id);
                if ($sc && in_array($this->normalizeStatus($sc->status), ['COMPLETED', 'SELESAI', 'SKIPPED', 'DILEWATI'], true)) {
                    $completed++;
                }
            }
        } else {
            $completed = $session->sessionCheckpoints->filter(function ($sc) {
                return in_array($this->normalizeStatus($sc->status), ['COMPLETED', 'SELESAI', 'SKIPPED', 'DILEWATI'], true);
            })->count();
        }

        return ['completed' => $completed, 'total' => $total];
    }

    /**
     * Get the latest operational timestamp across session checkpoints (aligned with Internal Monitoring).
     */
    public function getLastUpdatedAt(ShippingSession $session): ?Carbon
    {
        $lastUpdated = null;

        foreach ($session->sessionCheckpoints as $sc) {
            $candidate = $sc->actual_finish ?? $sc->actual_start ?? $sc->updated_at;
            if ($candidate && (!$lastUpdated || $candidate->gt($lastUpdated))) {
                $lastUpdated = $candidate;
            }
        }

        if (!$lastUpdated && $session->updated_at) {
            $lastUpdated = $session->updated_at;
        }

        return $lastUpdated;
    }

    /**
     * Estimate ETA based on remaining master checkpoints (2 days per remaining checkpoint).
     * Returns 'Delivered' for completed/delivered shipments and '-' for cancelled ones.
     */
    public function estimateEta(ShippingSession $session, ?Collection $masterCheckpoints = null): string
    {
        $sessionStatus = strtolower($this->normalizeStatus($session->status));
        if (in_array($sessionStatus, ['delivered', 'completed'], true)) {
            return 'Delivered';
        }
        if ($sessionStatus === 'cancelled') {
            return '-';
        }

        $counts = $this->countCheckpoints($session, $masterCheckpoints);
        $remaining = max(0, $counts['total'] - $counts['completed']);
        $days = $remaining * 2;

        return now()->addDays($days)->format('d M Y');
    }

    /**
     * Extract ONLY plain contract number and total gross weight strings server-side
     * from verified records. Never returns document objects, filenames, types, statuses,
     * verification timestamps, remarks, or URLs to the Customer Portal.
     *
     * @return array{contract_no: ?string, total_weight: ?string}
     */
    public function extractVerifiedCargoSummary(ShippingSession $session): array
    {
        if (!$session->relationLoaded('documents')) {
            return ['contract_no' => null, 'total_weight' => null];
        }

        $verifiedDocs = $session->documents->filter(function (Document $doc) {
            return in_array($this->normalizeStatus($doc->status), ['VERIFIED', 'APPROVED'], true);
        });

        $findDoc = function (string $name, int $fallbackId) use ($verifiedDocs): ?Document {
            $byName = $verifiedDocs->first(function (Document $doc) use ($name) {
                $docTypeName = $doc->relationLoaded('documentType') ? ($doc->documentType?->name ?? '') : '';

                return strcasecmp(trim((string) $docTypeName), $name) === 0;
            });

            return $byName ?? $verifiedDocs->firstWhere('document_type_id', $fallbackId);
        };

        $bolDoc = $findDoc('Bill of Lading', 1);
        $ciDoc = $findDoc('Commercial Invoice', 2);
        $plDoc = $findDoc('Packing List', 3);

        $bolData = is_array($bolDoc?->document_data) ? $bolDoc->document_data : [];
        $ciData = is_array($ciDoc?->document_data) ? $ciDoc->document_data : [];
        $plData = is_array($plDoc?->document_data) ? $plDoc->document_data : [];

        $contractNo = $ciData['documentDetail']['shipmentContractNumber']
            ?? $plData['documentDetail']['shipmentContractNumber']
            ?? $bolData['documentDetail']['number']
            ?? $ciData['document_number']
            ?? $bolData['document_number']
            ?? null;

        if (is_string($contractNo)) {
            $contractNo = trim($contractNo);
            if ($contractNo === '' || $contractNo === '-') {
                $contractNo = null;
            }
        } else {
            $contractNo = null;
        }

        $totalWeight = null;
        if (!empty($bolData['quantity']['totalGrossWeight'])) {
            $unit = trim((string) ($bolData['quantity']['totalGrossWeightUnit'] ?? 'kg'));
            $totalWeight = trim((string) $bolData['quantity']['totalGrossWeight'] . ' ' . $unit);
        } elseif (!empty($plData['cargoDetail']) && is_array($plData['cargoDetail'])) {
            $sumNet = array_reduce($plData['cargoDetail'], function ($carry, $item) {
                return $carry + (is_array($item) ? (float) ($item['netWeight'] ?? 0) : 0.0);
            }, 0.0);
            if ($sumNet > 0) {
                $totalWeight = rtrim(rtrim(number_format($sumNet, 2, '.', ','), '0'), '.') . ' kg';
            }
        } elseif (!empty($plData['total_gross_weight'])) {
            $totalWeight = (string) $plData['total_gross_weight'];
        } elseif (!empty($bolData['total_gross_weight'])) {
            $totalWeight = (string) $bolData['total_gross_weight'];
        }

        return [
            'contract_no'  => $contractNo,
            'total_weight' => $totalWeight,
        ];
    }

    /**
     * Build allow-listed list item payload for Customer Cargo Monitoring table.
     *
     * @return array<string, mixed>
     */
    public function buildListItem(ShippingSession $session, Collection $masterCheckpoints): array
    {
        $counts = $this->countCheckpoints($session, $masterCheckpoints);
        $lastUpdated = $this->getLastUpdatedAt($session);
        $cargoMeta = $this->extractVerifiedCargoSummary($session);

        return [
            'id'                    => (string) $session->id,
            'assignment_no'         => (string) $session->assignment_no,
            'contract_no'           => $cargoMeta['contract_no'],
            'customer_name'         => (string) ($session->customer?->company_name ?? '-'),
            'cargo_name'            => (string) $session->cargo_name,
            'cargo_type'            => $this->formatCargoType($session->cargo_type),
            'origin'                => (string) ($session->origin ?? '-'),
            'destination'           => (string) ($session->destination ?? '-'),
            'status'                => $this->normalizeStatus($session->status),
            'quantity'              => (float) ($session->total_quantity ?? 0),
            'unit'                  => (string) ($session->unit ?? 'MT'),
            'current_checkpoint'    => $session->currentCheckpoint?->name ?? 'Pending assignment',
            'progress_percent'      => $this->calculateProgress($session, $masterCheckpoints),
            'completed_checkpoints' => $counts['completed'],
            'total_checkpoints'     => $counts['total'],
            'eta'                   => $this->estimateEta($session, $masterCheckpoints),
            'last_updated_at'       => $lastUpdated?->format('d M Y H:i'),
            'last_updated_iso'      => $lastUpdated?->toISOString(),
            'created_at'            => $session->created_at ? $session->created_at->format('d M Y') : '-',
            'units'                 => $session->units->map(fn ($u) => [
                'name' => (string) $u->unit_name,
                'qty'  => (int) $u->quantity,
            ])->values()->all(),
        ];
    }

    /**
     * Build allow-listed summary payload for Customer Dashboard recent shipments.
     *
     * @return array<string, mixed>
     */
    public function buildDashboardSummary(ShippingSession $session, Collection $masterCheckpoints): array
    {
        $counts = $this->countCheckpoints($session, $masterCheckpoints);
        $lastUpdated = $this->getLastUpdatedAt($session);

        return [
            'id'                    => (string) $session->id,
            'assignment_no'         => (string) $session->assignment_no,
            'cargo_name'            => (string) $session->cargo_name,
            'origin'                => (string) ($session->origin ?? '-'),
            'destination'           => (string) ($session->destination ?? '-'),
            'status'                => $this->normalizeStatus($session->status),
            'quantity'              => (float) ($session->total_quantity ?? 0),
            'unit'                  => (string) ($session->unit ?? 'MT'),
            'current_checkpoint'    => $session->currentCheckpoint?->name ?? 'Pending assignment',
            'progress_percent'      => $this->calculateProgress($session, $masterCheckpoints),
            'completed_checkpoints' => $counts['completed'],
            'total_checkpoints'     => $counts['total'],
            'eta'                   => $this->estimateEta($session, $masterCheckpoints),
            'updated_at'            => $lastUpdated?->toISOString(),
            'units'                 => $session->units->map(fn ($u) => [
                'name' => (string) $u->unit_name,
                'qty'  => (int) $u->quantity,
            ])->values()->all(),
        ];
    }

    /**
     * Build full allow-listed customer shipment detail payload bundle.
     * No documents or document metadata are included.
     *
     * @return array{
     *     shipment: array<string, mixed>,
     *     units: array<int, array<string, mixed>>,
     *     cargo_progress: ?array<string, mixed>,
     *     timeline: array<int, array<string, mixed>>,
     *     operational_photos: array<int, array<string, mixed>>
     * }
     */
    public function buildDetailPayload(ShippingSession $session, ?Collection $masterCheckpoints = null): array
    {
        $master = $masterCheckpoints ?? $this->getMasterCheckpoints();
        $counts = $this->countCheckpoints($session, $master);
        $lastUpdated = $this->getLastUpdatedAt($session);
        $cargoMeta = $this->extractVerifiedCargoSummary($session);

        $timeline = $this->buildTimeline($session, $master);
        $currentCargoProgress = $this->resolveCurrentCargoProgress($session, $timeline);

        $operationalPhotos = collect($timeline)
            ->flatMap(fn (array $step) => $step['photos'] ?? [])
            ->values()
            ->all();

        $units = $session->units->map(fn ($u) => [
            'unit_name' => (string) $u->unit_name,
            'quantity'  => (int) $u->quantity,
            'notes'     => $u->notes ? (string) $u->notes : null,
        ])->values()->all();

        $shipment = [
            'id'                    => (string) $session->id,
            'assignment_no'         => (string) $session->assignment_no,
            'contract_no'           => $cargoMeta['contract_no'],
            'customer_name'         => (string) ($session->customer?->company_name ?? '-'),
            'cargo_name'            => (string) $session->cargo_name,
            'cargo_type'            => $this->formatCargoType($session->cargo_type),
            'total_quantity'        => (float) $session->total_quantity,
            'total_weight'          => $cargoMeta['total_weight'],
            'unit'                  => (string) ($session->unit ?? 'MT'),
            'origin'                => (string) ($session->origin ?? '-'),
            'destination'           => (string) ($session->destination ?? '-'),
            'status'                => $this->normalizeStatus($session->status),
            'created_at'            => $session->created_at ? $session->created_at->format('d M Y') : '-',
            'last_updated_at'       => $lastUpdated?->format('d M Y H:i'),
            'progress_percent'      => $this->calculateProgress($session, $master),
            'completed_checkpoints' => $counts['completed'],
            'total_checkpoints'     => $counts['total'],
            'eta'                   => $this->estimateEta($session, $master),
            'current_checkpoint'    => $session->currentCheckpoint?->name ?? 'GTD Operations Post',
        ];

        return [
            'shipment'           => $shipment,
            'units'              => $units,
            'cargo_progress'     => $currentCargoProgress,
            'timeline'           => $timeline,
            'operational_photos' => $operationalPhotos,
        ];
    }

    /**
     * Build allow-listed timeline across all master checkpoints.
     * Excludes PIC names, template snapshots, GPS coordinates, field notes, and raw form values.
     * Includes only authorized, allow-listed operational photos per checkpoint.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildTimeline(ShippingSession $session, Collection $masterCheckpoints): array
    {
        $byCheckpointId = $session->sessionCheckpoints->keyBy('checkpoint_id');

        $checkpointsSource = $masterCheckpoints->count() > 0
            ? $masterCheckpoints->values()
            : $session->sessionCheckpoints->sortBy(fn ($sc) => $sc->checkpoint?->sequence ?? 0)->values();

        return $checkpointsSource->map(function ($entry, int $index) use ($session, $byCheckpointId, $masterCheckpoints) {
            if ($masterCheckpoints->count() > 0) {
                /** @var Checkpoint $checkpoint */
                $checkpoint = $entry;
                /** @var SessionCheckpoint|null $sc */
                $sc = $byCheckpointId->get($checkpoint->id);
                $sequence = (int) ($checkpoint->sequence ?? ($index + 1));
                $checkpointName = (string) $checkpoint->name;
            } else {
                /** @var SessionCheckpoint $sc */
                $sc = $entry;
                $sequence = (int) ($sc->checkpoint?->sequence ?? ($index + 1));
                $checkpointName = (string) ($sc->checkpoint?->name ?? 'Operations Post');
            }

            $status = $sc ? $this->normalizeStatus($sc->status) : 'PENDING';
            $latestReportAt = null;
            if ($sc && $sc->relationLoaded('reports') && $sc->reports->isNotEmpty()) {
                $latestReport = $sc->reports->sortByDesc(fn ($r) => $r->event_at?->timestamp ?? 0)->first();
                $latestReportAt = $latestReport?->event_at?->format('d M Y H:i');
            }

            $movementData = $sc
                ? $this->buildCustomerMovementsSummary($session, $sc)
                : ['total' => 0, 'completed' => 0, 'items' => [], 'raw' => collect()];

            $packingListProgress = $sc
                ? $this->buildCustomerPackingListProgress($session, $sc)
                : null;

            $dischargeSummary = ($sc && in_array($sequence, [1, 2], true))
                ? $this->buildCustomerDischargeSummary($session, $sc, $movementData['raw'])
                : null;

            $photos = $sc
                ? $this->buildCheckpointPhotos($session, $sc, $sequence, $checkpointName)
                : [];

            return [
                'checkpoint_name'       => $checkpointName,
                'stage_label'           => $this->stageLabelForSequence($sequence),
                'sequence'              => $sequence,
                'status'                => $status,
                'actual_start'          => $sc?->actual_start ? $sc->actual_start->format('d M Y H:i') : null,
                'actual_finish'         => $sc?->actual_finish ? $sc->actual_finish->format('d M Y H:i') : null,
                'latest_activity_at'    => $sc?->actual_finish?->format('d M Y H:i') ?? $latestReportAt ?? $sc?->actual_start?->format('d M Y H:i'),
                'movements_total'       => $movementData['total'],
                'movements_completed'   => $movementData['completed'],
                'movements'             => $movementData['items'],
                'packing_list_progress' => $packingListProgress,
                'discharge_summary'     => $dischargeSummary,
                'photos'                => $photos,
            ];
        })->values()->all();
    }

    /**
     * Extract strictly allow-listed operational documentation photos for a checkpoint.
     * Excludes scanned documents, IDs, cancelled movements, internal metadata, uploader info,
     * and raw storage paths.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildCheckpointPhotos(
        ShippingSession $session,
        SessionCheckpoint $sc,
        int $sequence,
        string $checkpointName,
    ): array {
        if (!$sc->relationLoaded('reports')) {
            return [];
        }

        $stageLabel = $this->stageLabelForSequence($sequence);
        $photosOut = [];

        foreach ($sc->reports as $report) {
            if ($report->relationLoaded('movement') && $report->movement) {
                $movementStatus = $this->normalizeStatus($report->movement->status);
                if ($movementStatus === strtoupper(MovementStatus::CANCELLED->value)) {
                    continue;
                }
                $movementName = (string) $report->movement->movement_name;
            } else {
                $movementName = null;
            }

            if (!$report->relationLoaded('photos')) {
                continue;
            }

            foreach ($report->photos as $photo) {
                if (!$photo instanceof ReportPhoto) {
                    continue;
                }

                if (!$this->isAllowedOperationalPhoto($photo)) {
                    continue;
                }

                if ($this->resolvePhotoStoragePath($photo->photo_url) === null) {
                    continue;
                }

                $takenAt = $photo->taken_at ?? $report->event_at ?? $photo->created_at;

                $photosOut[] = [
                    'id'              => (string) $photo->id,
                    'url'             => route('customer.shipment.photo', [
                        'session' => (string) $session->id,
                        'photo'   => (string) $photo->id,
                    ], false),
                    'caption'         => $this->sanitizePhotoCaption($photo->caption),
                    'taken_at'        => $takenAt ? $takenAt->format('d M Y H:i') : null,
                    'stage_sequence'  => $sequence,
                    'stage_label'     => $stageLabel,
                    'checkpoint_name' => $checkpointName,
                    'movement_name'   => $movementName,
                ];
            }
        }

        return $photosOut;
    }

    /**
     * Build simplified non-cancelled movements summary for a checkpoint.
     * Excludes internal IDs, parent links, allocation targets, cancel reasons, and user actors.
     *
     * @return array{total: int, completed: int, items: array<int, array<string, string>>, raw: Collection}
     */
    private function buildCustomerMovementsSummary(ShippingSession $session, SessionCheckpoint $sc): array
    {
        try {
            $movements = $this->movementService->resolveMovementsForCheckpoint($session, $sc);
        } catch (\Throwable) {
            return ['total' => 0, 'completed' => 0, 'items' => [], 'raw' => collect()];
        }

        $activeMovements = $movements->filter(function ($movement) {
            return $this->normalizeStatus($movement->status) !== strtoupper(MovementStatus::CANCELLED->value);
        })->values();

        $completedCount = $activeMovements->filter(function ($movement) {
            return in_array($this->normalizeStatus($movement->status), ['COMPLETED', 'SELESAI'], true);
        })->count();

        $items = $activeMovements->map(function ($movement) {
            $typeVal = is_object($movement->movement_type)
                ? (string) ($movement->movement_type->value ?? $movement->movement_type)
                : (string) $movement->movement_type;

            return [
                'name'   => (string) $movement->movement_name,
                'type'   => strtolower($typeVal),
                'status' => $this->normalizeStatus($movement->status),
            ];
        })->values()->all();

        return [
            'total'     => $activeMovements->count(),
            'completed' => $completedCount,
            'items'     => $items,
            'raw'       => $activeMovements,
        ];
    }

    /**
     * Build simplified customer-safe packing list progress for a checkpoint.
     * Filters to active items only and omits internal warnings, tolerances, allocations, and template keys.
     *
     * @return array<string, mixed>|null
     */
    private function buildCustomerPackingListProgress(ShippingSession $session, SessionCheckpoint $sc): ?array
    {
        try {
            $progress = $this->packingListProgressService->getCheckpointProgress($session, $sc);
        } catch (\Throwable) {
            return null;
        }

        $overall = is_array($progress['overall'] ?? null) ? $progress['overall'] : [];
        $rawItems = is_array($progress['items'] ?? null) ? $progress['items'] : [];

        $activeItems = collect($rawItems)
            ->filter(fn ($item) => is_array($item) && (bool) ($item['is_active'] ?? true))
            ->map(function (array $item) {
                $pct = (float) ($item['percentage'] ?? 0.0);

                return [
                    'item_name'          => (string) ($item['item_name'] ?? 'Cargo Item'),
                    'measure_type'       => (string) ($item['measure_type'] ?? 'COUNT'),
                    'unit'               => (string) ($item['unit'] ?? 'UNIT'),
                    'total_quantity'     => round((float) ($item['total_quantity'] ?? 0.0), 3),
                    'done_quantity'      => round((float) ($item['done_quantity'] ?? 0.0), 3),
                    'remaining_quantity' => round((float) ($item['remaining_quantity'] ?? 0.0), 3),
                    'percentage'         => min(100.0, max(0.0, round($pct, 1))),
                    'status_label'       => $this->formatProgressBadge((string) ($item['status_badge'] ?? ''), $pct),
                ];
            })
            ->values()
            ->all();

        $mode = (string) ($overall['calculation_mode'] ?? 'empty');
        if ($mode === 'empty' && empty($activeItems)) {
            return null;
        }

        $overallPct = (float) ($overall['percentage'] ?? 0.0);

        return [
            'overall' => [
                'calculation_mode'   => $mode,
                'total_quantity'     => isset($overall['total_quantity']) && $overall['total_quantity'] !== null
                    ? round((float) $overall['total_quantity'], 3)
                    : null,
                'done_quantity'      => isset($overall['done_quantity']) && $overall['done_quantity'] !== null
                    ? round((float) $overall['done_quantity'], 3)
                    : null,
                'remaining_quantity' => isset($overall['remaining_quantity']) && $overall['remaining_quantity'] !== null
                    ? round((float) $overall['remaining_quantity'], 3)
                    : null,
                'unit'               => isset($overall['unit']) && $overall['unit'] !== null
                    ? (string) $overall['unit']
                    : null,
                'percentage'         => min(100.0, max(0.0, round($overallPct, 1))),
                'status_label'       => $this->formatProgressBadge((string) ($overall['status_badge'] ?? ''), $overallPct),
            ],
            'items' => $activeItems,
        ];
    }

    /**
     * Build simplified discharge session summary for Step 1 & Step 2 transfer movements.
     * Excludes voided sessions, actors, reasons, internal notes, legacy records, audit flags, and photos.
     *
     * @param  Collection<int, mixed>  $activeMovements
     * @return array<string, mixed>|null
     */
    private function buildCustomerDischargeSummary(
        ShippingSession $session,
        SessionCheckpoint $sc,
        Collection $activeMovements,
    ): ?array {
        $transferMovements = $activeMovements->filter(function ($movement) {
            $typeVal = is_object($movement->movement_type)
                ? (string) ($movement->movement_type->value ?? $movement->movement_type)
                : (string) $movement->movement_type;

            return strtolower($typeVal) === MovementType::TRANSFER->value;
        });

        if ($transferMovements->isEmpty()) {
            return null;
        }

        $statuses = [];
        $totalQuantity = 0.0;
        $sessionsOut = [];

        foreach ($transferMovements as $movement) {
            try {
                $data = $this->dischargeSessionService->listSessions($session, $sc, $movement);
            } catch (\Throwable) {
                continue;
            }

            $statuses[] = strtoupper((string) ($data['bongkar_status'] ?? 'NOT_STARTED'));
            $totalQuantity += (float) ($data['total_quantity'] ?? 0.0);

            foreach (($data['sessions'] ?? []) as $ds) {
                if (!is_array($ds) || !empty($ds['is_voided'])) {
                    continue;
                }

                $summaryItems = collect($ds['summary'] ?? [])
                    ->filter(fn ($s) => is_array($s))
                    ->map(fn (array $s) => [
                        'item_name'      => (string) ($s['item_name'] ?? 'General Cargo'),
                        'unit'           => (string) ($s['unit'] ?? ''),
                        'total_quantity' => round((float) ($s['total_quantity'] ?? 0.0), 3),
                    ])
                    ->values()
                    ->all();

                $sessionsOut[] = [
                    'movement_name'  => (string) $movement->movement_name,
                    'session_number' => (int) ($ds['session_number'] ?? 0),
                    'status'         => strtoupper((string) ($ds['status'] ?? 'OPEN')),
                    'started_at'     => $this->formatIsoTimestamp($ds['started_at'] ?? null),
                    'ended_at'       => $this->formatIsoTimestamp($ds['ended_at'] ?? null),
                    'total_quantity' => round((float) ($ds['total_quantity'] ?? 0.0), 3),
                    'summary'        => $summaryItems,
                ];
            }
        }

        if (empty($statuses) && empty($sessionsOut)) {
            return null;
        }

        $bongkarStatus = 'NOT_STARTED';
        if (in_array('IN_PROGRESS', $statuses, true)) {
            $bongkarStatus = 'IN_PROGRESS';
        } elseif (!empty($statuses) && collect($statuses)->every(fn ($s) => $s === 'FINISHED')) {
            $bongkarStatus = 'FINISHED';
        } elseif (in_array('FINISHED', $statuses, true)) {
            $bongkarStatus = 'IN_PROGRESS';
        }

        return [
            'bongkar_status'       => $bongkarStatus,
            'status_label'         => $this->formatDischargeStatusLabel($bongkarStatus),
            'active_session_count' => count($sessionsOut),
            'total_quantity'       => round($totalQuantity, 3),
            'sessions'             => $sessionsOut,
        ];
    }

    /**
     * Resolve the most relevant packing list progress snapshot for the Cargo Manifest card.
     * Prefers the current active checkpoint, otherwise the latest step with progress.
     *
     * @param  array<int, array<string, mixed>>  $timeline
     * @return array<string, mixed>|null
     */
    private function resolveCurrentCargoProgress(ShippingSession $session, array $timeline): ?array
    {
        $currentCheckpointName = $session->currentCheckpoint?->name;

        if ($currentCheckpointName) {
            foreach ($timeline as $step) {
                if (($step['checkpoint_name'] ?? null) === $currentCheckpointName && !empty($step['packing_list_progress'])) {
                    return array_merge(
                        ['stage_name' => $step['checkpoint_name']],
                        $step['packing_list_progress']
                    );
                }
            }
        }

        foreach (array_reverse($timeline) as $step) {
            if (!empty($step['packing_list_progress'])) {
                $pct = (float) ($step['packing_list_progress']['overall']['percentage'] ?? 0.0);
                if ($pct > 0) {
                    return array_merge(
                        ['stage_name' => $step['checkpoint_name']],
                        $step['packing_list_progress']
                    );
                }
            }
        }

        foreach ($timeline as $step) {
            if (!empty($step['packing_list_progress'])) {
                return array_merge(
                    ['stage_name' => $step['checkpoint_name']],
                    $step['packing_list_progress']
                );
            }
        }

        return null;
    }

    private function formatProgressBadge(string $rawBadge, float $percentage): string
    {
        $normalized = strtolower(trim($rawBadge));
        if (str_contains($normalized, 'melebihi') || $percentage >= 100.0) {
            return 'Completed';
        }
        if (str_contains($normalized, 'toleransi')) {
            return 'Completed (Within Tolerance)';
        }
        if (str_contains($normalized, 'selesai')) {
            return 'Completed';
        }
        if (str_contains($normalized, 'proses') || $percentage > 0.0) {
            return 'In Progress';
        }

        return 'Not Started';
    }

    private function formatDischargeStatusLabel(string $status): string
    {
        return match (strtoupper($status)) {
            'FINISHED'    => 'Completed',
            'IN_PROGRESS' => 'In Progress',
            default       => 'Not Started',
        };
    }

    private function formatIsoTimestamp(?string $iso): ?string
    {
        if (!$iso) {
            return null;
        }

        try {
            return Carbon::parse($iso)->format('d M Y H:i');
        } catch (\Throwable) {
            return null;
        }
    }
}
